# Mobile Staff App — Optional Cancellation Reason (Delta Document)

**Status: IMPLEMENTED on the backend (2026-10-06), awaiting deployment.** Do not ship the app change in §4 before the backend deployment is announced: an app that omits the reason against a backend that does not have this change yet receives `422 VALIDATION_FAILED`. **Audience:** Flutter clinic-staff app developers (and, for §5, patient-app developers) · **Web counterpart:** the cancel dialog on the Blade home page and the appointments table (same endpoint, same rule).

Related: [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md) §8.2 (the contract) and §7.4 (pause / resume) · [`MOBILE_STAFF_API_SSE_CHANGES.md`](./MOBILE_STAFF_API_SSE_CHANGES.md) (previous staff delta, v11).

---

## 1. What changes, in one paragraph

**Staff may now cancel an appointment without writing a reason.** `POST /api/v1/staff/visits/{visit}/cancel` changes the `cancellation_reason` field from required to optional. Nothing else about cancellation changed: who may cancel, which statuses can be cancelled, the vacated-place and renumbering rules (Spec v8), the response shape, the realtime events and the notification the patient receives are all exactly as before. The web home page also **stopped offering the pause / resume control**; that touches no endpoint and needs nothing from the app (§6).

## 2. Is this required?

**No — it is a relaxation.** A build that keeps sending a reason on every cancellation keeps working unchanged. Adopting it removes the requirement that the secretary or doctor type a reason before the Cancel button works, which is what the web dashboard now does; the recommended path is to match it so both surfaces behave the same.

## 3. The changed request

```
POST /api/v1/staff/visits/{visit}/cancel
Authorization: Bearer <staff token>
```

| | Before | Now |
|---|---|---|
| `cancellation_reason` | `required\|string\|max:255` | `nullable\|string\|max:255` |

What the server does with each form of the body:

| Body | Result |
|---|---|
| `{ "cancellation_reason": "المريض اعتذر عن الحضور" }` | Cancelled; the reason is stored and returned, exactly as before. |
| *(no body)* or `{}` | **Cancelled; `cancellation_reason` is `null`.** |
| `{ "cancellation_reason": null }` | Same: cancelled, `null`. |
| `{ "cancellation_reason": "" }` or whitespace only (`"   "`) | Same: cancelled, `null` (the server trims, and a blank value is treated as none). |
| `{ "cancellation_reason": <not a string> }` or longer than 255 characters | `422 VALIDATION_FAILED`. Nothing is cancelled. |

### Response `200`

The shape is unchanged; `cancellation_reason` is simply `null` when none was given:

```json
{
  "success": true, "message": "تم إلغاء الموعد.", "errors": null,
  "data": { "id": 9004, "internal_queue_number": 4000, "queue_number": null, "status": "cancelled",
            "cancellation_reason": null,
            "cancelled_on_appointment_day": true,
            "session": { "id": 812, "status": "open" } }
}
```

### Errors — all unchanged

| Status | `errors.code` | When |
|---|---|---|
| 401 | `UNAUTHENTICATED` | No or invalid token (a patient token included). Checked **before** anything else — omitting the reason does not loosen it. |
| 403 | `FORBIDDEN` | Another clinic's appointment. Also unchanged by the missing reason. |
| 409 | `CANCELLATION_NOT_ALLOWED` | Already completed or cancelled (and `in_progress`). |
| 422 | `VALIDATION_FAILED` | Only a reason that is not a string or exceeds 255 characters — **a missing or blank reason is no longer an error.** |

## 4. What the app should do

1. **Make the reason optional in the cancel dialog.** The Cancel / «تأكيد الإلغاء» button must work with an empty text field. Suggested copy (the web's): body «سيتم إلغاء موعد X. يمكنك كتابة سبب الإلغاء إن رغبت.», field hint «سبب الإلغاء (اختياري)», confirm label «تأكيد الإلغاء».
2. **Send no reason when there is none.** Trim the text; if it is empty, **omit the field** (or send `null`). Do **not** send a placeholder such as `"-"` or `"بدون سبب"` to get past the old rule — the server would store it and show it as if someone had written it.
3. **Treat "back out" and "no reason" as different things.** Dismissing the dialog cancels nothing; confirming with an empty field cancels. Do not use "the reason is empty" as the test for "the user backed out".
4. **Render a cancelled appointment without a reason.** `cancellation_reason` was already `null` for every non-cancelled appointment; it can now also be `null` on a **cancelled** one. Do not print `null`, and do not hide the cancellation because the reason is empty.
5. Keep the 255-character limit on the field.

## 5. Patient app

No change is required. The patient's own cancel (`POST /api/v1/patient/visits/{visit}/cancel`) already took an optional `reason`. One observable effect: `GET /api/v1/patient/visits/{visit}` for an appointment **cancelled by the clinic** may now return `cancellation_reason: null`. A patient screen that shows "reason for cancellation" must hide the line when it is `null`. The push notification a patient receives when the clinic cancels carries no reason (ids only) and is unchanged.

## 6. The web pause / resume control was removed — no mobile impact

On 2026-10-06 the web home page stopped showing the «إيقاف الاستقبال مؤقتاً / استئناف الاستقبال» button (a product decision). **No endpoint, status, error code, event or delay rule changed:** `POST /sessions/{id}/pause` and `…/resume` behave exactly as in `STAFF_API_DOCS.md` §7.4, so the app's own control keeps working and keeps its rules. Two things worth knowing when testing both surfaces together:

- A session **paused from the app** is still visible on the web (the session chip reads «الاستقبال متوقف مؤقتاً»).
- The web can no longer resume it with a button; the web resumes it only through "Examine now" with `confirm_session_activation` (`STAFF_API_DOCS.md` §8.1a). Resuming from the app works as before.

## 7. Checks before release

- [ ] Cancel with a reason → `200`, reason echoed.
- [ ] Cancel with the field empty → `200`, `cancellation_reason: null`; the appointment's `queue_number` is `null` and nobody else is renumbered.
- [ ] Dismissing the dialog sends no request.
- [ ] A cancelled appointment with no reason renders without the word "null".
- [ ] A reason over 255 characters is stopped by the field (or shows the `422`).
- [ ] The app's pause / resume control still works against the deployed backend.

## 8. Verification (backend)

Feature tests cover: cancellation with a reason (stored and returned), with the field omitted, `null`, empty and whitespace-only (each cancels, stores `null`, releases the number, renumbers nobody), a non-string and an over-long reason (`422`, nothing cancelled), cancelling twice (`409 CANCELLATION_NOT_ALLOWED`), another clinic's appointment with and without a reason (`403`), a missing or patient token (`401`), the same through the web mount (`/staff/api/visits/{visit}/cancel`), and a patient notification still being sent when staff cancel without a reason. The web scripts are pinned by `StaffDashboardScriptTest`.
