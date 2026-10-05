# Live Delivery of Decision 2's Live-Derived Delay Values over SSE — Handover

**Status:** Implemented on branch `feature/scheduling-v7`. Additive delivery-mechanism change, not a scheduling-rule change — no domain behavior, derivation formula, or spec text changed.

## What changed and why

Two values are, by design, derived on read and never written to the database while they accrue: the pre-start delay (Spec §12.3a) and the v7 cascading model's live in-progress-overrun term (Spec §12.2a). Neither causes a database commit, so neither causes a Laravel event, so a connected SSE client previously only saw a fresh value when some unrelated mutation happened to recompute it incidentally. Confirmed this gap was still real by reading the actual current `app/Events/*`, `app/Listeners/Realtime/*`, and the SSE stream/publisher code (`RealtimePublisher`, `SseStream`) — the docs' "dispatch after commit" description was accurate, and no periodic broadcast mechanism existed anywhere in the codebase.

Added a new scheduled command, `sessions:broadcast-live-delay-ticks`, run every minute, that recomputes both values using the exact existing derivation and triggers the exact existing broadcast pipeline — never a second formula, never a new persisted domain value.

## Verification performed before writing code

- Read `app/Events/{VisitChanged,SessionLifecycleChanged,SessionQueueRecalculated}.php`, their listeners in `app/Listeners/Realtime/*`, `app/Services/Realtime/{RealtimeNotifier,RealtimePublisher,RealtimeChannel,SseStream}.php`, and the event registration in `app/Providers/AppServiceProvider.php` — all in full, not assumed from the docs.
- Confirmed `RealtimeNotifier::snapshotExpectedTimes()` and `::queueMayHaveShifted()` already expose exactly what this task needs — a live snapshot of every active visit's Expected Time in a session, and a diff-and-dispatch against a prior snapshot. **No new accessor was needed on `ExpectedTimeCalculator` or `ExpectedTimeResolver`** — the task's own fallback instruction (add the smallest possible accessor if the derivation doesn't expose what's needed) did not need to be invoked.
- Read `SessionDelayService::preStartDelayMinutes()` (unchanged since the v7 work) and confirmed it is still the sole source for the pre-start figure.
- Confirmed no existing periodic "sweep active sessions" job exists for this purpose — checked `app/Console/Commands/*` and `routes/console.php` in full. `notifications:check-sessions-not-started` (`CheckSessionsNotStarted`) is the closest analog and its candidate-selection scope was reused directly for this command's pre-start half, per the task's instruction to reuse rather than reinvent scoping.
- Confirmed the project's default cache store: `.env` sets `CACHE_STORE=redis`, `phpunit.xml` overrides it to `array` for tests. Used the plain `Cache` facade with no explicit store, so it follows whatever the environment configures — no new cache infrastructure introduced.
- Confirmed `SendDelayNotice` (a notification listener bound to `SessionQueueRecalculated`) is safe to receive extra dispatches from this job's re-triggering: it computes its bucket from `session.accumulated_delay_seconds` (unaffected by this job, which writes nothing) and its dispatch is deduped by a `(patient, session, bucket)` unique key — re-dispatching the same event with an unchanged bucket sends nothing new. Verified by reading `NotificationDispatcher`/`NotificationDedupeKey` in full; not just assumed.

## Design decisions and trade-offs (constraint 3 — event type choice)

Constraint 3 asked whether reusing `session.queue_recalculated` for both new cases is workable, and to flag it rather than deciding silently if not. Investigated by reading every resource that exposes delay information (`SessionVisitResource`, `VisitResource`) and which controllers use them:

- **In-progress overrun** *(reuses `session.queue_recalculated`, unchanged shape)*: this term only ever reaches a client through the per-visit `expected_time` values it shifts via the cascade. That is exactly what `session.queue_recalculated`'s existing `{visit_id, patient_id, expected_time}` payload already carries. Reuse is not just workable, it is the correct semantic fit.
- **Pre-start delay** *(new event, `session.delay_ticked`, staff-only)*: this value is a **session-level** minutes figure (`SessionVisitResource.delay_minutes`), exposed **only to staff** today — confirmed `SessionVisitResource` is instantiated only in `app/Http/Controllers/Api/V1/Staff/SessionController.php`, never in any patient controller, and `VisitResource` (the patient's own appointment view) has no delay field at all. Forcing this into `session.queue_recalculated`'s per-visit `changes` array would be actively misleading — there is no visit whose Expected Time changed, only a session-level figure — so a new event was introduced instead, deliberately mirroring `SessionLifecycleChanged`'s existing staff-only pattern (whose own docblock already states "there is no patient-facing equivalent... a transition that shifts a patient's own Expected Time reaches them instead as `SessionQueueRecalculated`" — the identical reasoning this task's own investigation reached independently).

## Constraint 7 — deduplication granularity (a real subtlety found during implementation)

Found, by reading `ExpectedTimeCalculator::cascadingStartTimes()` as actually implemented, that the live in-progress-overrun term uses the **exact, unfloored current instant** (`$now`, full second precision) — correct behavior per that code's own docblock (it is not a patient-facing rounding case like §12.3a's five-minute floor), but it means two calls to the resolver at different real moments will almost always produce different ISO8601 strings, purely from elapsed seconds. A naive dedup comparing raw snapshot values would therefore see "a change" on nearly every tick, defeating deduplication.

Resolved **without touching the calculator** (forbidden by this task): `BroadcastLiveDelayTicks::changedByAtLeastAMinute()` floors both the cached "before" and freshly-computed "after" snapshots to the minute purely for the *decision* of whether to broadcast. When it decides yes, the actual broadcast still goes through `RealtimeNotifier::queueMayHaveShifted()` against the *true, unrounded* previous snapshot, so the dispatched payload is exactly what a real mutation would have produced — nothing about the derivation or the wire format is altered, only this job's own decision of when to bother re-triggering it.

## Files changed

| File | Change |
|---|---|
| `app/Console/Commands/Sessions/BroadcastLiveDelayTicks.php` | **New.** `sessions:broadcast-live-delay-ticks` — the command described above. |
| `app/Events/SessionDelayTicked.php` | **New.** Staff-only event for the pre-start-delay case. |
| `app/Listeners/Realtime/PublishSessionDelayTicked.php` | **New.** Publishes to the staff clinic channel only, mirroring `PublishSessionLifecycleChanged`. |
| `app/Providers/AppServiceProvider.php` | One new `Event::listen(SessionDelayTicked::class, PublishSessionDelayTicked::class)` registration. |
| `routes/console.php` | New `Schedule::command('sessions:broadcast-live-delay-ticks')->everyMinute()->withoutOverlapping()->timeout(50)`. |
| `docs/PATIENT_SSE_DOCS.md` | §2 and §7.2 amended (not silently rewritten) to note the new periodic trigger; new `v3` change-log row. |
| `docs/STAFF_SSE_DOCS.md` | §2 and §7.3 amended; new §7.4 documenting `session.delay_ticked`; new `v3` change-log row. |

No migration. No existing derivation logic, event, listener, resource, or controller was modified beyond the one new `Event::listen()` registration.

## Amendment (2026-09-21) — Decision A changes what the pre-start figure means, not (yet) how it is broadcast

Scheduling Spec §12.2b, Decision A (`docs/SCHEDULING_ALGORITHM_SPECIFICATION.md`, `docs/REQUESTED_TIME_DELAY_ISOLATION_PLAN.md`) makes the pre-start delay a genuine input to each visit's own `expected_time` (via `ExpectedTimeResolver::loadSessionState()`), not only to the session-level `delay_minutes` figure this document's "Design decisions" section above reasoned about. That reasoning is now **partially stale**: the claim that pre-start delay "only ever reaches a client... as a session-level figure, never a visit-level `expected_time` change" no longer holds.

**Not yet resolved by this amendment, left as a known follow-up:** `BroadcastLiveDelayTicks::tickPreStartDelays()` was not changed by Decision A and still only dispatches `SessionDelayTicked`, never `RealtimeNotifier::queueMayHaveShifted()`. A connected SSE client during the pre-start window will therefore not see a visit's `expected_time` update live as the delay accrues — it is correct only on the next fetch or the next event that happens to re-trigger `queueMayHaveShifted()` for an unrelated reason. Fixing this is a real, separate broadcasting change (teaching `tickPreStartDelays()` to also call `queueMayHaveShifted()`, mirroring `tickInProgressOverruns()`) and was intentionally left out of the requested-time-delay-isolation feature's scope. See `backend/tests/Feature/Sessions/DelayedSessionExpectedTimeReproductionTest.php::test_pre_start_ticks_never_broadcast_session_queue_recalculated` for the regression coverage of the current (now-partially-stale-by-design) behavior.

> **Superseded in part by Spec v9 (2026-10-05, `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §12.3a).** Decision A's premise — the pre-start delay as a flat input to *every* visit's `expected_time` — is withdrawn: the delay is now a start floor (a virtual predecessor) that moves only the appointments it overlaps, and a booking made while the session is late keeps its promised time. The known follow-up above therefore affects only those appointments. The sweep itself and `SessionDelayTicked` are unchanged by this documentation pass.

> **Amendment (2026-10-05, Spec v11, `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §12.2a).** The in-progress half of the sweep also covers a consultation held **outside the queue**. A patient examined out of turn (`docs/STAFF_API_DOCS.md` §8.1a) is `in_progress` with **no Expected Time of their own** and no place in the cascade, yet their consultation occupies the room: the derived room-busy floor (`ExpectedTimeCalculator::roomBusyUntil()`) is `max(started_at + D, now)` while they are in the room, so once the consultation has run past one consultation duration it keeps moving the waiting appointments it overlaps, with the clock. The existing candidate query (any `open` session with any `in_progress` visit) and the snapshot diff over every non-terminal visit already handle this, including an `in_progress` visit whose `expected_time` is `null` — the command itself is unchanged by v11 — and the broadcast is the same `session.queue_recalculated`, whose `changes` can now list **many** waiting visits. A `paused` session is still not ticked.

## Constraint compliance, explicitly

1. **No new stored domain truth** — the only new state is two `Cache::put()` keys (`live-delay-tick:pre-start:{id}`, `live-delay-tick:queue-snapshot:{id}`), disposable and rebuildable from nothing; nothing is added to any table.
2. **Reuses the existing derivation verbatim** — `SessionDelayService::preStartDelayMinutes()` and `RealtimeNotifier::queueMayHaveShifted()`/`snapshotExpectedTimes()`, neither modified.
3. **Event type** — see above; reused where it fit, a new one added where it didn't, with the reasoning stated rather than decided silently.
4. **Read-only, no row lock** — confirmed by reading every method in this command's call graph (`SessionVisit::query()` reads, `RealtimeNotifier`'s methods, `SessionDelayService`'s pure method): no `lockForUpdate()`, `sharedLock()`, or raw `FOR UPDATE` anywhere in the path.
5. **Bounded scope** — pre-start half reuses `CheckSessionsNotStarted`'s exact candidate scope; in-progress half is deliberately coarser than a perfectly precise filter would be, with the simplification named explicitly in the command's own docblock (see below).
6. **Cadence** — every minute, as recommended. Not profiled against a real dataset (no running environment available — see Tests), but the query shapes (`whereHas`/`whereDoesntHave` over `SessionVisit`, bounded by status and today's date) are the same shape as the existing every-minute `sessions:complete-finished` job already in this codebase, and typical session sizes are small (`max_patients` defaults to 60) — no reason found to expect this to be expensive.
7. **De-duplication** — see the minute-granularity discussion above.
8. **Pause/resume** — both candidate queries filter `status = 'open'` explicitly, excluding `paused` sessions entirely from either half. A dedicated test covers a `paused` session with a leftover `in_progress` visit producing no broadcast.

## Deliberate simplification — disclosed, not silent

Precisely determining "is this in-progress visit's assumed end already in the past" requires running the full cascade (`cascadingStartTimes()`) — there is no cheaper SQL-level proxy, since the assumed end depends on every preceding rank's own state, not on this visit's own `started_at`. Rather than duplicate that computation in this command (which the task's own constraints forbid), the in-progress candidate query is coarser than ideal: *any* `open` session with *any* `in_progress` visit is a candidate, and the cache-based diff is what actually decides whether anything changed. Given small session sizes, this is cheap; stated explicitly in `BroadcastLiveDelayTicks`'s own docblock as a documented trade-off.

## Tests written (not executed — see below)

`tests/Feature/Console/BroadcastLiveDelayTicksTest.php`:

- Pre-start: broadcasts on a new 5-minute step; does not broadcast below the first step; does not repeat an unchanged step; broadcasts again on the next step; not ticked before planned start; not ticked once started; not ticked for a completed or cancelled session.
- In-progress overrun: broadcasts `SessionQueueRecalculated` for a later visit when the current one overruns; does not repeat an unchanged broadcast (the minute-floor case above, verified with a 30-second-later re-tick); no broadcast for a paused session with a leftover in-progress visit; no broadcast for a session with no in-progress visit.
- Concurrency (constraint 4): **a genuine cross-connection lock-contention test was attempted and abandoned.** This suite's `RefreshDatabase` wraps every test in an outer, uncommitted transaction on the shared connection (confirmed by reading `tests/TestCase.php`, which does not override `$connectionsToTransact`), so a second, independent PDO connection cannot see a row created inside that transaction — `SELECT ... FOR UPDATE` on it matches zero rows and locks nothing, making such a test pass without testing anything. No existing test in this suite works around this for any other command either. Verification for this constraint is by code inspection instead, documented as a comment in the test file with the exact `grep` command to re-verify: no `lockForUpdate`/`sharedLock`/`FOR UPDATE` appears anywhere in `BroadcastLiveDelayTicks` or the `RealtimeNotifier`/`SessionDelayService` methods it calls.

**Not executed.** No PHP/Composer/MySQL runtime is available in this environment (consistent with every other task on this branch). Commands to run before trusting this:

```bash
cd backend
vendor/bin/phpunit tests/Feature/Console/BroadcastLiveDelayTicksTest.php
vendor/bin/phpunit   # full suite — the new Event::listen() registration and
                      # the new event/listener classes are process-wide
```

If profiling the every-minute cadence against a realistic dataset (constraint 6) is desired before relying on this in production, that also requires a running environment this task did not have access to — flagged rather than silently assumed safe at scale beyond the reasoning given above.

## Open questions / things not fully resolved from the code alone

- **Cadence at scale** — recommended and implemented as specified (every minute), but not empirically profiled, per the note above.
- **`session.delay_ticked` naming** — chosen to read naturally alongside `session.lifecycle_changed`/`session.queue_recalculated`; no existing naming convention document was found to check it against beyond the events already in the codebase.
- Everything else asked to be verified or resolved explicitly by the task (event-type choice, dedup granularity, pause/resume interaction, row-lock safety, cache store choice) was resolved with a stated reason above — none were left silent.
