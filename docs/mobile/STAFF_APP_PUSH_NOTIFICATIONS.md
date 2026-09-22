# Staff / Doctor App — FCM / Notifications Integration Guide

Audience: the Flutter developer of `moblie/scrmedlink_doctor`.

Status: **not integrated.** The backend is fully ready for this app (device-token registration endpoint, notification history endpoint, and five staff-facing notification types already fire in production code). This app has no Firebase Messaging dependency at all today — this document is a from-zero integration guide.

---

## 1. The current gap

`lib/controllers/notifications_controller.dart` is the only "notifications" code in this app, and it's a local, in-memory `GetX` list of strings the UI itself creates (e.g. "patient added"). It carries this comment:

> "إشعار واحد داخل التطبيق (محلي بالكامل حاليًا — لا يوجد API إشعارات حقيقي بعد في الباكند)"
> ("A notification, entirely local for now — no real notifications API exists in the backend yet")

**That comment is no longer true.** The backend has a complete, tested FCM pipeline and staff-facing endpoints. `pubspec.yaml` has no `firebase_core` or `firebase_messaging` dependency — this app cannot receive a push today under any circumstances, regardless of what the backend sends.

## 2. What the backend already provides for you

- `POST /api/v1/staff/device-tokens` — register this device's FCM token. Body: `{"token": "<fcm token>", "platform": "android"|"ios"|"web"}`. Guard: `auth:staff`. Idempotent upsert (safe to call on every launch).
- `GET /api/v1/staff/notifications` — read-only history of what was sent to the calling staff member (for a notifications screen, if you want one beyond push itself).
- Five notification types already fire and will reach a registered device the moment you integrate:

| Type key | Fires when |
|---|---|
| `staff_consultation_open` | A consultation has run past its planned duration and hasn't been closed (repeats every 7 min) |
| `staff_session_not_started` | Today's session passed its planned start and nobody pressed Start (repeats every 15 min) |
| `staff_patient_cancelled` | A patient cancels their own appointment |
| `staff_capacity_reached` | A booking takes the session to or past its planned capacity |
| `staff_postponement` | Staff postpones a patient's appointment — same-day or a different day |

All five are **data-only** (no server-side title/body) — you write the Arabic text client-side, same convention as the patient app.

## 3. Step-by-step integration

### 3.1 Dependencies (`pubspec.yaml`)

Add the same packages the patient app (`moblie/scrmedlink`) already uses successfully:

```yaml
dependencies:
  firebase_core: ^<match the patient app's pinned version>
  firebase_messaging: ^<match the patient app's pinned version>
  flutter_local_notifications: ^<match the patient app's pinned version>
```

Check `moblie/scrmedlink/pubspec.lock` for the exact versions in use, so both apps stay on a compatible Firebase BOM — there's no reason for them to drift.

### 3.2 Firebase project setup

**Use the same Firebase project as the patient app and the backend's service account** — do not create a second Firebase project. The backend authenticates to FCM once, per-project, via a service-account credential (`FCM_PROJECT_ID` / `FCM_CREDENTIALS_PATH`); a token registered under a different Firebase project will never be reachable from that backend.

**Two concrete problems already exist in this app's Android config — fix both, they will otherwise block Firebase from working even after you add the dependencies:**

1. **The `applicationId` was never rebranded from the Flutter template default.** `android/app/build.gradle.kts` currently has `applicationId = "com.example.scrmedlink"` — the stock value every new Flutter project starts with. Compare against the patient app, which was correctly rebranded to `applicationId = "com.medlink.patient"`. Registering a Firebase Android app under `com.example.scrmedlink` works technically, but shipping a production app under the Flutter template's default id is very likely not what you want long-term — confirm the intended production id with whoever owns app store listings before registering Firebase against it, since changing it later means re-registering.
2. **The existing Firebase config file is misnamed.** `android/app/google-services (1).json` — note the literal `" (1)"` in the filename, the signature of a second download that was never renamed. The Google Services Gradle plugin looks for the file at exactly `android/app/google-services.json`; a file named anything else, including this one, **is silently ignored by the build**. Whatever this file currently contains is not wired into the app at all today.

Steps, once the `applicationId` question above is settled:

3. In the Firebase console, under the existing MedLink project, register (or confirm an existing registration for) an Android app with this app's real `applicationId`, and an iOS app with its bundle identifier if targeting iOS.
4. Download the resulting `google-services.json` and place it at exactly `moblie/scrmedlink_doctor/android/app/google-services.json` — replacing or removing the stray `google-services (1).json` rather than leaving both present.
5. For iOS, download `GoogleService-Info.plist` and add it via Xcode to the runner target, per the standard `firebase_core` setup instructions.
6. Confirm the Android `applicationId` in `android/app/build.gradle.kts` **exactly matches** what's registered in Firebase — a mismatch here is the most common reason a token silently never receives anything, with no error anywhere in the app.

### 3.3 Initialize, request permission, obtain and register the token

Mirror the patient app's `PushNotificationService` structure (`moblie/scrmedlink/lib/services/push_notification_service.dart`) rather than inventing a different shape — same `init()` / `registerDevice()` split, same background-handler pattern:

```dart
@pragma('vm:entry-point')
Future<void> firebaseMessagingBackgroundHandler(RemoteMessage message) async {
  await Firebase.initializeApp();
}

class StaffPushNotificationService {
  // ... same init() as the patient app: Firebase.initializeApp(),
  // onBackgroundMessage, local-notification channel setup, onMessage /
  // onMessageOpenedApp / getInitialMessage wiring.

  /// Call after staff login only.
  Future<void> registerDevice() async {
    final messaging = FirebaseMessaging.instance;
    final settings = await messaging.requestPermission();
    if (settings.authorizationStatus == AuthorizationStatus.denied) return;

    final token = await messaging.getToken();
    if (token != null) await _sendToken(token);

    messaging.onTokenRefresh.listen(_sendToken);
  }

  Future<void> _sendToken(String token) async {
    await _apiClient.postEnveloped(
      ApiConstants.staffDeviceTokens, // add this constant — see §3.4
      body: {'token': token, 'platform': _platform},
    );
  }
}
```

### 3.4 The POST body and endpoint constant

Add to `api_constants.dart`:

```dart
static const String staffDeviceTokens = '$v1BaseUrl/staff/device-tokens';
```

Request body — identical shape to the patient endpoint:
```json
{ "token": "<fcm registration token>", "platform": "android" }
```
`platform` must be exactly `"android"`, `"ios"`, or `"web"` (server-validated allowlist; anything else is rejected with 422).

### 3.5 When to register

- **After staff login only** — same reasoning as the patient app: the endpoint needs a valid staff auth token, and the device token must bind to the correct staff member's clinic.
- Safe on every launch post-login (idempotent upsert).
- `onTokenRefresh` handles rotation automatically once wired.

### 3.6 Handling the data-only payload

Example `staff_postponement` payload:
```json
{
  "type": "staff_postponement",
  "visit_id": "456",
  "previous_visit_id": "123",
  "session_id": "78",
  "clinic_id": "12",
  "is_different_day": "0",
  "queue_number": "5",
  "expected_time": "2026-09-23T11:00:00+03:00",
  "doctor_name": "أحمد الشامي"
}
```

Write a `_bodyFor(Map<String, dynamic> data)` switch over `data['type']` covering all five staff types, same pattern as the patient app's version. Suggested (confirm final Arabic copy with product before shipping):

```dart
static String? _bodyFor(Map<String, dynamic> data) {
  return switch (data['type']) {
    'staff_consultation_open' => 'معاينة لم يتم إنهاؤها بعد.',
    'staff_session_not_started' => 'الجلسة لم تبدأ بعد رغم تجاوز الوقت المحدد.',
    'staff_patient_cancelled' => 'ألغى مريض موعده.',
    'staff_capacity_reached' => 'اكتملت السعة المخططة لهذه الجلسة.',
    'staff_postponement' => 'تم تأجيل موعد أحد المرضى.',
    _ => null,
  };
}
```

### 3.7 Foreground local notification display

Same as the patient app: FCM does not auto-display a data-only message while the app is foregrounded, so `FirebaseMessaging.onMessage.listen(...)` must render it yourself via `flutter_local_notifications`, using the same high-importance Android channel pattern.

### 3.8 Logout behavior

Same backend gap as the patient app: **no unregister endpoint exists** (`DELETE /staff/device-tokens` is not implemented). A clinic device that changes hands between staff members (a shared clinic tablet, in particular) will keep receiving the previous staff member's notifications until a different staff member registers the same token (which reassigns it) or 60 days of inactivity prunes it. This matters more here than for the patient app, since clinic devices are more likely to be shared — flag this to the backend team if a shared-device staff workflow is a real deployment pattern for you; it's a known, tracked, non-blocking gap.

## 4. Production checklist

- [ ] `firebase_core` + `firebase_messaging` + `flutter_local_notifications` added to `pubspec.yaml`, versions aligned with the patient app.
- [ ] `applicationId` rebranded from the Flutter template default (`com.example.scrmedlink`) to a real production id, confirmed with whoever owns app store listings.
- [ ] This app registered as its own Firebase app entry (own `applicationId`) inside the **same Firebase project** the backend's service account and the patient app use.
- [ ] `google-services.json` (exact filename, no suffix) placed at `android/app/google-services.json`; the stray `google-services (1).json` removed or replaced, not left alongside it.
- [ ] Android `applicationId` in `build.gradle.kts` matches Firebase's registration exactly.
- [ ] iOS `GoogleService-Info.plist` added via Xcode, if targeting iOS.
- [ ] `registerDevice()` called after staff login, not before.
- [ ] `POST /api/v1/staff/device-tokens` confirmed reachable and returning success (check `device_tokens` table for a `clinic_staff` row after registering).
- [ ] All five staff type keys have a body-text case and, where relevant, a tap-routing case.
- [ ] Foreground, background, and terminated-tap paths all tested manually against a real backend + running queue worker (see the patient app guide's §10 verification checklist — same procedure, staff endpoint instead).
- [ ] Team informed of the no-unregister-on-logout gap so shared-device deployment decisions account for it.
