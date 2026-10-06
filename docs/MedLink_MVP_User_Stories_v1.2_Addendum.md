# MedLink — MVP User Stories, Addendum for Policy v1.2 / Scheduling Spec v5

**Status:** Addendum. **Date:** 2026-08-25
**Amends:** `MedLink_MVP_User_Stories (1).pdf` (MVP.0.1)

> **Why this is a separate file.** The user stories are held as a PDF with no editable source in the repository, so the revisions below could not be made in place without re-authoring the document. This addendum is normative: where it and the PDF disagree, **this addendum governs**. Fold it into the PDF at the next revision of that document.

**Companion documents:** [`SCHEDULING_ALGORITHM_SPECIFICATION.md`](SCHEDULING_ALGORITHM_SPECIFICATION.md) (v5) · `MedLink_Booking_Policy.docx` (v1.2) · [`STAFF_API_DOCS.md`](STAFF_API_DOCS.md) · [`PATIENT_API_DOCS.md`](PATIENT_API_DOCS.md)

---

## 1. New stories

### Clinic Secretary

**US-S23 — Start today's appointment session.**
As a clinic secretary, I want to press a **Start Today's Appointment Session** button when the doctor is actually ready to begin seeing patients, so that patients are told examinations have genuinely started rather than assuming it from the clock.

*Acceptance:*
- The button is visible on the secretary's home screen for today's session.
- Pressing it records the actual start and confirms the doctor has arrived.
- It assigns no queue numbers and changes nobody's number or position.
- Pressing it twice, or two staff pressing at once, is safe — the recorded start time never changes.

**US-S24 — Be prevented from starting early, with a reason.**
As a clinic secretary, I want the Start button to be unavailable before the session's planned start time and to tell me why, so that I understand it is a rule rather than a fault.

*Acceptance:*
- Before the planned start, the button is **disabled and still visible**, showing the planned start time. It is not hidden.
- If a request is made anyway, it is rejected with a clear message naming the planned start time, and nothing is started.
- At or after the planned start, the button becomes available.

**US-S25 — See how late the doctor is.**
As a clinic secretary, I want to see how delayed the session is while the doctor has not yet arrived, so that I can answer patients asking at the desk and know that they are seeing the same figure.

*Acceptance:*
- Once the planned start has passed and the session has not been started, a delay is displayed.
- It increases in whole five-minute steps: 0 for the first four minutes, 5 from the fifth, 10 from the tenth.
- It is the same figure patients see in their app.

### Patient

**US-P20 — Know the doctor has not started yet.**
As a patient, I want to be told plainly that the doctor has not started examinations yet, so that I do not travel to the clinic believing the queue is moving.

*Acceptance:*
- The app never states or implies that examinations are underway merely because the planned start time has passed.
- The not-started state is shown until a clinic employee confirms the doctor has begun.
- The state is visible from the appointment card and the queue-tracking screen.

**US-P21 — See how delayed the doctor is.**
As a patient, I want to see how late the start is running, so that I can plan when to leave for the clinic.

*Acceptance:*
- The delay is shown in whole five-minute steps and only once genuinely elapsed — a patient is never told the doctor is five minutes late one second past the hour.
- The delay only ever increases while the session has not started.
- My expected time never moves earlier as a result of anything.

---

## 2. Revised stories

### US-S10 — separating two different "start" actions

**Original:** *"…I want to see the current patient being examined, along with their queue number and a 'Finish Examination' button, so that I can manage the examination flow efficiently."*

**Revision.** Unchanged in substance, but the following distinction must be explicit in the UI, because two different things are both called "starting":

| Action | Scope | Story |
|---|---|---|
| **Start Today's Appointment Session** | The whole session, once per day. Confirms the doctor has arrived | US-S23 (new) |
| **Start an examination** / Finish Examination | One appointment, many times per day. Moves that patient through the queue | US-S10, US-S11 |

They must not share a label, a button, or a place in the layout. The session-level action belongs in the day header; the per-appointment actions belong on the patient row.

*Note, 2026-10-05 (Scheduling Spec v11).* The current-patient card shows the patient's queue number — **except for a patient the secretary chose to examine out of turn**, ahead of someone who is still waiting. That appointment gives up its number and its place (the place becomes free for the next booking), so it has **no number** for the rest of the day and the card shows a dash instead. A patient who is simply next in line keeps their number. The quoted original text above is unchanged; see Scheduling Spec §10 and `OPERATIONAL_MODEL_EXAMINE_NOW.md` §12.

### US-S11 — per-appointment, not per-session

**Original:** *"…with quick actions to cancel, postpone, or start an examination…"*

**Revision.** "Start an examination" here means moving **one appointment** into consultation. It is not the session-level Start of US-S23. See the table above.

*Also note:* the **postpone** quick action is specified (Scheduling Spec §11a) and now contracted (`STAFF_API_DOCS.md` §7.7), but is not yet built — see §3.

### US-P14 — the booking number is issued immediately

**Original:** *"…I want to see a confirmation screen with the booking number, appointment date, and time…"*

**Revision.** The booking number is now issued **at the moment of booking** and appears on the confirmation screen straight away, together with an expected time. Earlier designs deferred it to the day of the session; that is withdrawn. Once shown, the number never changes.

### US-P18 — a patient may legitimately have no number yet

**Original:** *"…I want to see my queue number, the number currently being examined, and the expected entry time…"*

**Revision.** Almost every patient has a number from the moment they book. **One case has no number:** a patient whom clinic staff inserted between two patients who already hold numbers. They cannot be given a number without either misrepresenting their position or renumbering someone else, so they receive one when they are called.

*Acceptance:*
- For such a patient the screen shows *"Queue number will be assigned when you are called"* — never a placeholder, never a provisional number, and never their position in the list rendered as a number.
- Their expected time is shown normally.

### US-P17, US-P19 — queue tracking and a late doctor

**Revision.** The queue-tracking screen becomes available at the session's **planned** start time. If the doctor has not arrived, it shows the not-started state and the accruing delay (US-P20, US-P21) rather than a moving queue. Real-time updating (US-P19) applies to the delay as well as to the queue.

### US-S14, US-S15, US-S16 — now implementable, with two clarifications

These stories — adding an appointment by phone and name, choosing the date, and specifying a time — are **unblocked** and specified in `STAFF_API_DOCS.md` §7.9. Two points the original stories did not settle:

1. **An existing phone number reuses the existing patient.** A second patient record for the same phone is not created, and could not be. The name entered is attached to the appointment; the patient's own account name is never overwritten, so a clinic cannot rename a patient.
2. **A staff-created booking is not automatically a "daily" booking.** It is classified by when it was created, exactly as a patient's would be.

### US-S04, US-S05 — capacity settings become fixed once a session has bookings

**Revision.** The number of advance appointments (US-S04) and the daily capacity settings (US-S05) remain configurable, but **once a session already holds bookings, its capacity settings are fixed for that session.** Changing them would shift where every patient sits and renumber people, which is forbidden. Changes take effect for sessions not yet booked.

---

## 3. Stories still not implemented

Recorded here so the gap is explicit rather than silent.

| Story | Status |
|---|---|
| **US-S12** — postpone one or more appointments to a new hour or day | **Built, both halves.** `POST /sessions/{sessionVisit}/postpone` moves one appointment or a time range, to a later hour the same day or to another day. Spec v6.2 unblocked the same-day case by withdrawing v6's rule that it kept the patient's `queue_number`; a postponed patient now always receives a new number, and no other patient is affected |
| **US-S13** — choose a postponement strategy (reschedule or cancel) | **Built.** Both branches of Spec §11a.2 are live: shift a group later in place within the day, or cancel it in the source session and re-book it in the target under that session's ordinary rules |
| **US-S22** — postpone from the schedule screen | **Backend built, screen not wired.** The *view* and *cancel* halves already shipped; postpone now has an endpoint, but the Flutter screen still drives in-memory state only |

**What the contract adds.** Beyond the rule, §7.7 settles what the rule deliberately left to the API. A postponement **never moves an appointment's position**: the original is cancelled in place, keeping its internal key (and, from Spec v8, giving up its number) so the patient's old place still reserves its time and nobody behind them is pulled earlier, and a second appointment takes the new position. The appointment's id therefore changes in both cases. The required staff confirmation is a **two-step exchange** — an unconfirmed request returns the list of what would change, and only a second, explicitly confirmed request applies it. The vacated place is not filled by pulling anyone forward; from Spec v8 a later booking with no time given may occupy it, and staff may also fill it deliberately with "Consult this patient now" or by adding a patient at a typed time.

**What the approved rule gives these stories.** Postponement is same-day or different-day. A postponed patient always receives a new `queue_number` — under this session's rules when they stay in the same session, under the target session's rules when they move to another day (v6.2 withdrew the earlier same-day exception; v8 retains the new-number rule as an explicit choice). **No other patient is ever renumbered.** A group may be selected by time range — for example everything from 12:00 onward — and either shifted later as a block or moved to another day. Attempting to move anyone to a time earlier than the time they have already been shown is rejected, as is postponing a finished appointment or one in a closed session. The staff member must confirm explicitly before anything is applied.

Cancelling the whole day is available and is a different operation from postponing it: cancelling does not move anyone to another date.

---

## 4. Change log

| Version | Date | Change |
|---|---|---|
| v1.2 addendum, rev. 7 | 2026-10-05 | **"Examine now" out of turn (Scheduling Spec v11).** A secretary may examine a waiting patient ahead of others; that appointment then gives up its queue number and its place and has no number for the rest of the day. Nobody else is renumbered, nobody is moved earlier, and the patients whose time overlaps the consultation are shown a later time at once. If the session has not been started or is paused, "Examine now" asks the secretary to confirm starting or resuming it and admits only the chosen patient. US-S10's current-patient card is annotated accordingly (the quoted original is unchanged); no other story text changes. |
| v1.2 addendum, rev. 6 | 2026-10-05 | **Vacated places (Scheduling Spec v8).** When a clinic employee cancels an appointment, or it becomes a no-show or is postponed away, the appointment is kept as a record only and **gives its queue number back to the place**; the next patient who takes that place receives that number, and nobody else is ever renumbered. The place keeps reserving its time, so no patient behind it is moved earlier — a cancellation still advances nobody. A later booking with no time given may take the vacated place; a place that was a staff insertion (which has no number) can only be taken by staff. Postponement still always gives the postponed patient a new number. No story text changes; US-S11, US-S12, US-S13 and US-S22 are unaffected apart from the numbering wording above. |
| v1.2 addendum, rev. 5 | 2026-09-12 | **Same-day postponement built.** US-S12 is now complete in both halves and US-S13 in both branches. Scheduling Spec v6.2 withdrew v6's rule that a same-day postponement keeps the patient's `queue_number` — it could not be honoured, since the vacated appointment must keep its own number to keep reserving it. A postponed patient now always receives a new number, in both cases, and no other patient is ever renumbered. |
| v1.2 addendum, rev. 4 | 2026-09-10 | **Postponement implemented for the different-day case.** US-S12 and US-S13 move to built; US-S22's backend is built and only the Flutter screen remains. The same-day case is refused with `501` because implementation surfaced a contradiction between Spec §11a.1 and §12.4 — a moved position pulls the appointments behind it earlier, which §11a.4 forbids, and the storage §12.4 says would fix it is forbidden by §20.2 F5. |
| v1.2 addendum, rev. 3 | 2026-09-09 | **Postponement is now contracted.** `STAFF_API_DOCS.md` §7.7 specifies the route, request schema, response, and error codes, so US-S12, US-S13, and US-S22 move from "Rule approved, not yet built" to "Contracted, not yet built" — nothing about these requirements remains open, and what is left is implementation. Adds a note on the two things the contract settles beyond the rule: a different-day postponement cancels and re-books rather than moving the appointment, and confirmation is a two-step exchange. US-S11's note updated to match. No story text otherwise changes. |
| v1.2 addendum, rev. 2 | 2026-08-25 | **Postponement is no longer blocked.** Scheduling Spec §11a approves the rule in full, so US-S12, US-S13, and US-S22 move from "Deferred — rule not yet approved" to "Rule approved, not yet built", with a summary of what the rule gives them. US-S11's note updated to match. No story text otherwise changes. |
| v1.2 addendum | 2026-08-25 | Adds US-S23, US-S24, US-S25, US-P20, US-P21 for explicit session start and doctor delay. Revises US-S10 and US-S11 to separate the session-level Start from per-appointment examination actions. Revises US-P14 and US-P18 for booking-time queue numbers and the one remaining unnumbered case. Revises US-P17 and US-P19 for queue tracking during a delayed start. Clarifies US-S14–US-S16 for phone-based patient identity and channel classification. Revises US-S04 and US-S05 so capacity settings are fixed once a session holds bookings. Records US-S12, US-S13, and US-S22 as deferred. |
