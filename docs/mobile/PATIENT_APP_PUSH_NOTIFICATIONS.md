# Patient App — FCM / Notifications Integration Guide

Audience: the Flutter developer of the patient app (`moblie/scrmedlink`).

Status: **already integrated for the existing type set.** This document is (1) what changed on the backend that you need to react to, and (2) a full checklist so you can verify the whole pipeline end to end.

---

## 1. What changed on the backend

A new notification type, **`postponement`**, now fires when staff postpones a patient's appointment (Scheduling Spec §11a) — same-day or a different day, one type either way. You need to add a body-text case and a tap-routing case for it (see §3 below). This is the only new type; everything else in this guide describes the integration you already have.

## 2. Current integration status

`lib/services/push_notification_service.dart` already:
- Initializes Firebase and `firebase_messaging` on app start (`init()`).
- Registers a background message handler.
- Creates the Android notification channel `medlink_default`.
- Calls `registerDevice()` — **after login only**, which requests OS permission, obtains the FCM token, and `POST`s it to the backend.
- Listens for `onTokenRefresh` and re-sends automatically.
- Renders foreground messages as a local notification (FCM does not auto-display data-only messages while the app is foregrounded).
- Routes a notification tap via `onMessageOpenedApp` / `getInitialMessage()` to the queue-tracking screen, keyed on `data['type']` and `data['visit_id']`.

You do not need to re-integrate Firebase. The gap is purely in the **type dictionaries** inside `push_notification_service.dart` — they need two additions.

## 3. Required client updates

### 3.1 Add the `postponement` type to `_bodyFor()`

Current dictionary (lines ~196-206):

```dart
static String? _bodyFor(Map<String, dynamic> data) {
  return switch (data['type']) {
    'booking_confirmation' => 'تم تأكيد حجز موعدك.',
    'appointment_reminder' => 'تذكير: موعدك بعد ساعتين.',
    'appointment_reminder_24h' => 'تذكير: موعدك غدًا.',
    'delay_notice' => _delayBody(data['delay_minutes']),
    'emergency_notice' => 'طرأ تغيير عاجل على جلسة موعدك، يرجى فتح التطبيق.',
    'cancellation' => 'تم إلغاء موعدك.',
    _ => null,
  };
}
```

Two cases are missing today, independent of this change — add both while you're in this file:

```dart
static String? _bodyFor(Map<String, dynamic> data) {
  return switch (data['type']) {
    'booking_confirmation' => 'تم تأكيد حجز موعدك.',
    'appointment_reminder' => 'تذكير: موعدك بعد ساعتين.',
    'appointment_reminder_30m' => 'يقترب دورك، يرجى الحضور إلى العيادة.', // was already being sent by the backend but had no body here
    'appointment_reminder_24h' => 'تذكير: موعدك غدًا.',
    'delay_notice' => _delayBody(data['delay_minutes']),
    'emergency_notice' => 'طرأ تغيير عاجل على جلسة موعدك، يرجى فتح التطبيق.',
    'cancellation' => 'تم إلغاء موعدك.',
    'postponement' => _postponementBody(data),
    _ => null,
  };
}

static String _postponementBody(Map<String, dynamic> data) {
  final isDifferentDay = data['is_different_day'] == '1';
  final doctor = data['doctor_name'] as String?;
  final who = doctor == null ? 'الطبيب' : 'د. $doctor';

  return isDifferentDay
      ? 'تم تأجيل موعدك مع $who إلى يوم آخر. افتح التطبيق لمعرفة الموعد الجديد.'
      : 'تم تأجيل موعدك مع $who إلى وقت لاحق ضمن نفس اليوم.';
}
```

Wording above is a suggestion, not a mandate — confirm final copy with whoever owns product text before shipping; the backend sends **no body text of its own** for this type (data-only, exactly like every other push), so the Arabic phrasing is entirely a client decision.

### 3.2 Add `postponement` to the tap-routing set

Current set in `_openFor()` (line ~169-175):

```dart
final bool tracksQueue = visitId != null &&
    const {
      'booking_confirmation',
      'appointment_reminder',
      'appointment_reminder_24h',
      'delay_notice',
    }.contains(type);
```

Add `'appointment_reminder_30m'` and `'postponement'`:

```dart
final bool tracksQueue = visitId != null &&
    const {
      'booking_confirmation',
      'appointment_reminder',
      'appointment_reminder_30m',
      'appointment_reminder_24h',
      'delay_notice',
      'postponement',
    }.contains(type);
```

For `postponement`, `data['visit_id']` is the **new** appointment's id (the one the patient now holds) — use it directly, it is already correct for opening `QueueTrackingScreen`. `data['previous_visit_id']` (the old, now-cancelled appointment) is included for completeness/logging only; there's no screen to open for a cancelled visit.

## 4. Payload shapes (data-only, no title/body from the server)

Every push is a data-only FCM message — `{"type": ..., ...ids}` — the app builds all visible text.

**`postponement`** (new):
```json
{
  "type": "postponement",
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
Note: no `patient_name` field, deliberately — the app already knows its own logged-in patient's name and doesn't need it repeated over FCM. `doctor_name` is included because it's public clinic-directory information, not personal data. `queue_number` and `expected_time` are omitted (not empty-string) when not yet assigned/derivable — same `array_filter` convention as every other type.

Existing types, unchanged: `booking_confirmation`, `appointment_reminder`, `appointment_reminder_30m`, `appointment_reminder_24h`, `delay_notice`, `emergency_notice`, `cancellation` — see `NOTIFICATION_SYSTEM_PLAN.md` §2.1 for each one's exact field list.

## 5. When to call `registerDevice()`

- **After login only** — the endpoint requires a valid patient auth token, and the device token must bind to the correct patient. Calling it before login has no effect (or would associate a token with the wrong session if you're not careful — don't call it before authentication completes).
- Safe to call on **every app launch** post-login — the backend endpoint is an idempotent upsert keyed on the FCM token itself, so a repeat call updates rather than duplicates.
- `onTokenRefresh` is already wired to re-send automatically — no action needed from you there.

## 6. Token refresh

Handled automatically by `messaging.onTokenRefresh.listen(_sendToken)` inside `registerDevice()`. This fires on reinstall, app data clear, or FCM's own periodic rotation. Nothing further to implement.

## 7. Logout / unregister — known backend gap, current behavior

**There is no unregister/delete endpoint on the backend today** (`DELETE /patient/device-tokens` does not exist). Logging out does **not** stop push delivery to that device.

Current, actual behavior:
- The device keeps receiving that patient's notifications until either (a) a different patient logs in on the same device and registers the same FCM token — which **reassigns** the token server-side, or (b) the token goes unseen for 60 days and is pruned.
- On a **personal device** (the common case) this is low-impact: the same person is the only one who'll see the notification tray regardless of app login state.
- On a **shared/kiosk device**, this is a real gap: patient B could see patient A's push notifications after A logs out and before B logs in (or if B never opens the app).

**Recommended client-side mitigation until the backend adds an unregister endpoint:** on logout, stop rendering/acting on incoming pushes locally (e.g., skip `_showLocal()` when no authenticated session is active) rather than relying on the server to stop sending. This does not stop delivery to the device but prevents the logged-out session from acting on stale notifications. Flag this to the backend team if a shared-device patient flow becomes a real use case — it is tracked as a known, non-blocking gap.

## 8. Foreground / background / terminated behavior

| State | What happens | What FCM does | What you do |
|---|---|---|---|
| Foreground | `FirebaseMessaging.onMessage` fires | Does **not** auto-display (data-only message) | `_showLocal()` already renders it via `flutter_local_notifications` — no action needed |
| Background | OS shows nothing itself (data-only); tap opens the app | Delivers the message to the background handler | `firebaseMessagingBackgroundHandler` (deliberately a no-op beyond `Firebase.initializeApp()`) — tap handling happens in `onMessageOpenedApp` |
| Terminated | App cold-starts on tap | FCM launches the app with the message attached | `getInitialMessage()` reads it once, deferred to after the first frame (`addPostFrameCallback`) since the Navigator isn't ready during `init()` |

All three paths already exist and don't need new code for `postponement` beyond the two dictionary additions in §3.

## 9. Relationship to SSE — do not confuse the two

- **FCM (this document)**: reaches the device when the app is backgrounded, closed, or the phone is locked. Requires the two-step integration above.
- **SSE** (`PATIENT_SSE_DOCS.md`): a live stream that only delivers while the patient has an open connection (app foregrounded and the queue-tracking screen open, or a Blade tab open). It updates the UI in real time without a push notification at all.

Both can fire off the *same* backend domain event (e.g. a postponement triggers both an SSE `visit.changed` event for an open queue screen, and a `postponement` FCM push for a closed/backgrounded app) — but through completely separate listeners. **Do not assume one implies the other fired.** If the patient has the queue screen open, they'll see the move via SSE in real time; the FCM push is what reaches them if they don't.

## 10. End-to-end verification checklist

Against a running backend with a live queue worker (`docker exec medlink_queue_worker` should already be up in the dev stack — confirm with `docker ps`):

1. Confirm `FCM_PROJECT_ID` and `FCM_CREDENTIALS_PATH` are set in the backend's `.env` (ask a backend developer — these are not committed).
2. Log in as a test patient in the app; call `registerDevice()`; confirm no error in `debugPrint` and that `device_tokens` gained a row for that patient (`SELECT * FROM device_tokens WHERE owner_id = <patient_id> AND owner_type = 'patient'`).
3. Have staff postpone that patient's appointment (same-day, then separately a different-day move) via the staff dashboard/app.
4. Confirm the device receives a system/local notification for `postponement`, and that tapping it opens the queue-tracking screen for the **new** visit id.
5. Confirm the app in the foreground still shows the local banner (test with the app open, not backgrounded).
6. Kill the app fully, repeat step 3, relaunch by tapping the OS notification, and confirm `getInitialMessage()` routes correctly.
7. Check `notifications` table: the row's `status` should move from `pending` to `sent` within a few seconds of the queue worker processing the job (`SELECT status, purpose, sent_at FROM notifications ORDER BY id DESC LIMIT 5`).

If step 7 never reaches `sent`, check with a backend developer whether the queue worker is running and whether FCM credentials are configured — the job fails safely (`fcm_not_configured` / `no_token`) rather than throwing, so a silent no-delivery state is diagnosable from that column, not from an app-side error.
