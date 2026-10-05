# Scheduling Algorithm v7 — Implementation Plan and Handover

**Status:** Implemented on branch `feature/scheduling-v7`, pending product-owner sign-off on the v7 redline in `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` and pending the automated verification listed in §6 — **no test suite, static analysis, or migration was actually run against a database in producing this implementation**, because no PHP runtime is available in this environment (see §6 for the exact commands and why). Do not treat this branch as verified until those commands have been run and passed.

> **Superseded in part by Spec v8 (2026-10-05, vacated places — `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §8.3.2, §12.2a, §21.17).** A vacated visit now gives up its `queue_number` (so the "fresh number" correction below no longer applies: the occupant of a vacated canonical position takes that position's number), the cascade ranks places rather than rows, and the forward search skips a vacated place only when its cascaded Expected Time has elapsed. The text below is retained as the record of the v7.5 implementation.

> **Superseded in part by Spec v10 (2026-10-05, `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §8.3, §8.4a, §12.2b):** typed times are no longer mapped onto the delay-adjusted grid to a position — they are located among the published appointments — and `gap_collision_shift` is replaced by `placed_after_overlap`; wherever this record describes the grid mapping, a vacated typed time gap-inserting after its occupant, or the schedule-drift adjustments, read Spec §8.3 and §8.4a instead.

> **Superseded in part by Spec v9 (2026-10-05, `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §12.3a).** The §12.2a "base case for rank 1" (`effective_finish(0)`) and the flat treatment of the frozen pre-start seed described below are replaced: the start delay is a floor applied through a virtual predecessor both before and after Start, and only interruptions remain a flat term.

This document is the `CLAUDE.md` §13-shaped handover for the three approved-direction amendments in the v7 redline, now implemented in code. Decision 4 (zero Advance ⇒ all Daily) required no specification or code change and is noted only for completeness.

## Since drafting: what changed during implementation

Two corrections surfaced only once real code was written, both already folded into the spec redline (`docs/SCHEDULING_ALGORITHM_SPECIFICATION.md`) and reflected below:

1. **Decision 1's numbering had a real bug.** The vacated position's own `queue_number` stays permanently reserved by the visit that vacated it (`v_sv_qn_uq`, still scoped to `is_active`). A naive "ordinary slot claim" would have tried to reissue that same number, colliding with the unique index. Fixed: the new booking takes a **genuinely fresh number** (the same computation `§8.3.1`'s append-past-the-map already uses), while still taking the reused position's own key and clock time.
2. **Decision 2's recurrence is simpler than first drafted.** The originally-drafted three-way `max()` (slot time, previously-published time, cascading term) is actually a two-way `max()` — the "previously published" term is structurally redundant, for the same reason the pre-v7 flat model never needed one (§12.4's own argument, extended by induction over the cascade). And §12.1a's old "rank time" term needs no separate formula at all: applying the recurrence uniformly to every rank, not only a late one, reproduces it automatically. The implementation is the single formula in §12.2a below, not three terms.

---

## 0. Verification performed before drafting

- Re-read `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` in full (all sections listed in the originating task, plus surrounding context) against the live file, not from memory or summary.
- Confirmed the file's own top-of-file header (`v6.4`) was stale relative to its own §22 change log's top row (`v6.5`) — both dated `2026-09-16`. **v6.5 is the actual latest approved text on `main`**, and v7 is drafted as an increment on it. The header is corrected as a non-behavioral fix.
- Confirmed via `git branch -a` / `git status`: `main` is checked out, 4 commits ahead of `origin/main`, working tree otherwise clean. `feature/staff-web-revisions` exists but is **not merged**.
- Read `docs/OPERATIONAL_MODEL_EXAMINE_NOW.md` in full. Confirmed its §7/§9 both remain open: gap-inserted `queue_number`-at-call-time (spec §5) has never been implemented on any branch, and `feature/staff-web-revisions`'s own docs reference a spec **v6.10** that does not exist in this checkout.
- Read the actual current implementation of `ExpectedTimeCalculator`, `ExpectedTimeResolver`, `PlacementMapBuilder`, `DistributionCalculator`, `PositionClaimService`, `SessionPlacement`, `SessionDelayService`, `PostponementService`, `SessionLifecycleService`, `SessionCapacityCalculator`, `VisitStatusService`, the `app/Services/Booking/*` family, and the relevant migrations, to verify every mechanism this plan touches or must preserve.

---

## 1. Decision 1 — Vacated-slot reuse for route (c)

### What changes and why

Today, a position vacated by a `cancelled`, `no_show`, or same-day-postponed-away visit is not an "available slot" (§8.3) — a no-time-specified booking cannot claim it, even though the position's clock time has already passed and the map otherwise looks exhausted around it. The clinic wants a no-time booking (patient or staff) to be able to fill that gap directly, at the earliest such position, rather than only via a staff-directed gap insertion or being appended past the map.

### Redline

See `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §8.3 ("Available slot," amendment 2026-09-20), §11 (per-event table amendment), §4.1 (named `is_live` side effect), §20.1 R10, §20.3 G5, §21.15.

### Schema change required (the task's original framing assumed none; verification found the unique index does not, as-is, support the intended mechanism)

`v_sv_sk_uq` is currently `(session_visit_id, sort_key, is_active)`, and `is_active` is `IF(deleted_at IS NULL, 1, NULL)` — it reflects soft-deletion, not `status`. A cancelled-but-undeleted visit stays `is_active = 1`, so it already blocks a live row from sharing its `sort_key`. **User-approved resolution:** re-scope `v_sv_sk_uq` to `(session_visit_id, sort_key, is_live)`, reusing the `is_live` generated column already introduced by `2026_09_12_000001_exclude_cancelled_visits_from_attendee_unique_index.php` (currently `IF(deleted_at IS NULL AND status <> 'cancelled', 1, NULL)`), and **widen `is_live`'s definition** to also exclude `no_show`.

**Migration implemented**, `database/migrations/2026_09_20_000001_widen_is_live_and_rescope_sort_key_unique_index.php`:

```php
Schema::table('visits', function (Blueprint $table) {
    $table->dropUnique('v_sv_sk_uq');
});
DB::statement("ALTER TABLE visits MODIFY is_live BOOLEAN AS (IF(deleted_at IS NULL AND status NOT IN ('cancelled', 'no_show'), 1, NULL)) STORED");
Schema::table('visits', function (Blueprint $table) {
    $table->unique(['session_visit_id', 'sort_key', 'is_live'], 'v_sv_sk_uq');
});
```

Reversible: `down()` restores the original `is_live` definition (excluding only `cancelled`) and re-scopes `v_sv_sk_uq` back to `is_active`.

**`v_sv_qn_uq` was left untouched** — still scoped to `is_active`, per §20.3 G5, so a vacated visit's `queue_number` is never reissued. Confirmed by reading `database/migrations/2026_08_11_000012_create_visits_table.php`: no migration in this change touches it.

**Named side effect, confirmed present, needs explicit product-owner sign-off:** widening `is_live` also affects `v_sv_cp_an_uq` (attendee uniqueness, already scoped to `is_live` since `2026_09_12_000001`) — a `no_show` visit's attendee name becomes bookable again by the same account in the same session, not only a `cancelled` visit's, as today.

### Files changed

- `database/migrations/2026_09_20_000001_widen_is_live_and_rescope_sort_key_unique_index.php` — new, as above.
- `app/Services/Scheduling/SessionPlacement.php` — new `?array $liveClaimedKeys` constructor parameter (defaults to `$claimedKeys` when omitted, reproducing pre-v7 behavior exactly) and new `isPositionAvailableForForwardSearch(int $position): bool`, checked against `liveClaimedKeys` rather than `claimedKeys`. `isPositionClaimed()` itself is **unchanged** and still checks `claimedKeys` — every other caller (route (b), the gap-insertion cap, §8.3.1's sizing) keeps using it unmodified.
- `app/Services/Scheduling/SessionPlacementBuilder.php` — `forSession()` now issues one query fetching both `sort_key` and `status` (previously `sort_key` alone), builds `claimedKeys` from every row as before, and additionally builds `liveClaimedKeys` by rejecting `cancelled`/`no_show` rows (`VisitStatus::Cancelled`/`VisitStatus::NoShow`).
- `app/Services/Scheduling/PositionClaimService.php` — `claimFirstForwardPosition()`'s availability check changed from `isPositionClaimed()` to `isPositionAvailableForForwardSearch()`. When the chosen position *is* claimed in the ordinary sense (i.e. it is a vacated position, since it passed the new availability check) the method takes the `PlacementResult::slotClaim(..., $freshQueueNumber)` branch instead of the ordinary `queue_number = position` branch — see the numbering fix below. `appendBeyondMap()`'s "highest claimed position" computation was extracted into a shared private `nextFreshQueueNumber()`, now called by both `appendBeyondMap()` and the vacated-position branch — both need the same "lowest number nothing has ever taken" arithmetic.
- `app/Services/Scheduling/PlacementResult.php` — `slotClaim()` gained an optional 4th parameter, `?int $queueNumber = null`, defaulting to `$position` exactly as before when omitted.

### Numbering fix, found only while writing the code

A naive port of "ordinary slot claim, forward search found it" would set `queue_number = position` — but the vacated visit sitting at that same position already permanently holds that exact number (`v_sv_qn_uq`, still `is_active`-scoped), so a second row claiming the same number would violate the unique index. Fixed: when the forward search lands on a *vacated* (not ordinarily-unclaimed) position, the new booking's `queue_number` is computed the same way `appendBeyondMap()` already computes a fresh one — one past the highest canonical position ever claimed in the session, live or vacated. The booking's `sort_key` and Expected Time are still the reused position's own; only its patient-facing number differs from the position number, and only in this one case.

### Tests written (not executed — see §6)

- `tests/Feature/Booking/VacatedSlotReuseTest.php` — new: a no-time booking claims a cancelled position's exact `sort_key` with a fresh `queue_number` (not the vacated visit's own), and the vacated row is left completely untouched; a staff-directed time landing exactly on a vacated position still gap-inserts (route (b) unaffected).

### Acceptance criteria still to add as executable tests (not yet written)

- A `no_show` source (as opposed to `cancelled`) reusing its position — the written test only exercises `cancelled`; the underlying mechanism (`VisitStatus::vacated status set` in `SessionPlacementBuilder`) is identical for both, but no_show was not separately exercised end-to-end.
- A same-day-postponed-away source reusing its position — postponement's `vacate()` sets `status = cancelled` with `cancellation_reason = 'postponed'`, so it is covered by the same `cancelled`-status path as the plain cancellation test, but this was not separately exercised end-to-end either.
- Cross-session isolation (a vacated position in session A must not be considered available when booking into session B) — not separately tested; `SessionPlacementBuilder::forSession()` already scopes its query to one session, so this should hold by construction, but no test asserts it explicitly for this new behavior.

---

## 2. Decision 2 — Per-appointment cascading delay model

### What changes and why

The current model accumulates one session-wide scalar `Δ` and adds it flatly to every remaining appointment's Expected Time whenever any consultation overruns. The clinic wants only the actual chain of affected appointments to shift, by exactly the overrun, with a naturally-slack later appointment absorbing the delay and stopping the cascade — and wants a live, in-progress overrun visible minute-by-minute, not only after completion.

### Redline

See `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` new §12.2a (the recurrence, worked example, emergency/interruption reconciliation, and compliance notes), amendment notes on §12.3/§12.4 (tombstoned, not deleted), §14.1/§14.2 cross-references, §20.1 R11, and the §21.4 monotonicity-suite addendum.

### Classes to change

| Class | Change |
|---|---|
| `app/Services/Scheduling/RankState.php` | **New.** A pure, immutable per-rank snapshot (`slotPosition`, `isCompleted`, `endedAt`, `isInProgress`) — what `cascadingStartTimes()` needs and nothing more, keeping the calculator DB-agnostic. |
| `app/Services/Scheduling/ExpectedTimeCalculator.php` | New method `cascadingStartTimes(plannedStart, durationMinutes, flatDelaySeconds, list<RankState> $ranks, now): list<CarbonImmutable>`, implementing the two-term recurrence (§12.2a). `forRank()` is unchanged and still called internally for each rank's `nominal_slot_time`. `forKey()`/`rankOf()`/`assumedEndFor()`/`assumedEndForKey()` (the pre-v7 flat model) are **retained but no longer called** by the resolver — removing them would require rewriting their still-passing dedicated unit tests (`tests/Unit/Services/Scheduling/ExpectedTimeCalculatorTest.php`), which is out of this change's scope; flagged in §5 as follow-up cleanup. |
| `app/Services/Scheduling/ExpectedTimeResolver.php` | `forVisit()` now looks up the visit's rank and reads its start time from a per-session cascade computed once per request (`cascadingStartsFor()`/`loadSessionState()`, replacing the old single `orderedKeysFor()` query with one that also fetches `status`/`started_at`/`ended_at`). The existing "floor a keyless rank's time at `now`" post-processing is unchanged — it now floors the cascade's output instead of `forKey()`'s. |
| `app/Services/Sessions/SessionDelayService.php` | **Unchanged.** Its pure methods remain correct: `frozenDelaySeconds()` still seeds rank 1 via `start()`, `interruptionSeconds()` still feeds the flat pause/resume term via `resume()`. |
| `app/Services/Visits/VisitStatusService.php` | `accumulateSlip()` **removed entirely**, along with its two call sites (`updateStatus()`'s completion path, `examineNow()`'s forced-completion path) and the now-unused `SessionDelayService`/`ExpectedTimeCalculator`/`SessionSchedule` constructor dependencies. Ordinary slip is derived on read; nothing is written at completion time any more. |
| `app/Services/Sessions/SessionLifecycleService.php` | **Unchanged.** `accumulateDelay()` is still called from exactly two places, both already flat-by-design: `start()` (frozen pre-start seed) and `resume()` (pause/resume interruption). |

### Migration required

**None.** `visits.started_at`/`ended_at` already exist. `session_visits.accumulated_delay_seconds` is not dropped — its *meaning* narrows (pause/resume + frozen pre-start seed only) purely by no longer being written to on ordinary completion; no DDL change.

### Tests written (not executed — see §6)

- `tests/Unit/Services/Scheduling/CascadingStartTimesTest.php` — new, pure unit tests directly against `cascadingStartTimes()`: ordinary cascade, full absorption by a natural gap, absorption not carrying over to a later rank, a delay large enough to reach a non-consecutive rank, a live in-progress overrun before completion, an in-progress visit within its own slot cascading nothing, a keyless gap-inserted rank still consuming one duration, and an on-time completion cascading nothing.
- `tests/Feature/Sessions/DelayAccumulationTest.php` — the pre-existing "slip" tests (§12.2, five tests) rewritten for the cascade: they now assert `accumulated_delay_seconds` stays untouched by ordinary completion and instead assert the *next* appointment's `ExpectedTimeResolver`-derived time reflects the cascade, plus a new natural-gap-absorption test and a new live-in-progress-overrun test. The pre-existing accumulator/interruption tests (§14.2) are untouched — they already only exercise the still-flat pause/resume path.

### Acceptance criteria still to add as executable tests (not yet written)

3. **Property test:** across randomized completions, cancellations, no-shows, insertions, out-of-turn consultations, and interruptions, no Expected Time ever decreases (extending the existing §21.4-style monotonicity suite, if one exists as an executable test — not confirmed during this pass).
5. **Interaction with the §8.3.1 append-past-the-map case** as an integration test (the unit test covers the pure arithmetic; an end-to-end test through `PositionClaimService`/`BookingService` was not written).
6. **Interaction with pause/resume** as an integration test composing a real pause/resume cycle with a real cascading slip in the same session.

### Open, confirmable assumption (not a silent decision)

The live in-progress overrun term (case 2 of `effective_finish`) defaults to **exact-minute reporting, no flooring** — matching the literal "دقيقة بدقيقة" request. §12.3a's 5-minute floor was a deliberate, pre-start-specific, patient-facing rounding choice, not a general rule, so it is not inherited here by default. **If the product owner wants the same 5-minute floor for UI consistency with the pre-start indicator, this is a one-line change** to the new recurrence's case-2 term — confirm before implementation.

---

## 3. Decision 3 — Schedule-drift proposal (§8.4a)

### What changes and why

Today, a staff-directed booking (or same-day postponement) whose literal requested time has already elapsed is hard-refused (`REQUESTED_TIME_IN_PAST`/`POSTPONE_TIME_IN_PAST`), per the v6.4 amendment. Verification during this drafting pass found the **current code does not actually enforce that hard refusal in the schedule-drift case** — `PositionClaimService::claimAtRequestedTime()` silently falls through to route (c)'s forward search when the requested time itself is still `>= now` but the position it maps to has a canonical nominal time already `< now` (which happens whenever accumulated delay has moved the real slot later than the literal clock value typed). This is a **pre-existing implementation defect**, not something v7 introduces. The v7 redline both specifies the intended behavior (propose-then-confirm for genuine drift, unchanged hard refusal for a literally-elapsed time) and closes this defect in the same mechanism.

### Redline

See `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` new §8.4a, the §8.4 route (b) corollary amendment, the §8.5 v6.4-amendment cross-reference, and §21.16.

### Classes changed

| Class | Change |
|---|---|
| `app/Services/Scheduling/PlacementResult.php` | New `?self $proposedAlternative` field, `proposedAlternative(self $alternative)` factory, and `needsConfirmation()`. `isPlaced()` now also returns `false` when a proposal is pending. `slotClaim()` gained an optional 4th `?int $queueNumber` parameter (also used by Decision 1's fresh-number fix), defaulting to `$position` — backward compatible with every existing 3-argument call. |
| `app/Services/Scheduling/PositionClaimService.php` | `claim()` gained `bool $confirmProposedAlternative = false`. `claimAtRequestedTime()` now takes `$channel`/`$confirmProposedAlternative`: when an unclaimed position's nominal time is `< now` but the requested time itself was `>= now` (already checked upstream), it returns a `proposedAlternative` wrapping the forward-search result — unless `$confirmProposedAlternative` is `true`, in which case it falls through to that same forward search, which is naturally recomputed fresh under whatever lock the caller holds. If the forward search itself finds nothing, no proposal is manufactured — the caller's own fallback (append-past-the-map for staff) runs instead. |
| `app/Services/Booking/BookingService.php` | `create()` passes `confirmProposedAlternative: $request->confirmScheduleDrift` and, when `$placement->needsConfirmation()`, throws `ScheduleDriftConfirmationRequiredException` carrying the alternative's position/number and its nominal clock time (via `SessionPlacement::nominalTimeFor()`) — before the existing `isPlaced()` refusal check. |
| `app/Services/Sessions/PostponementService.php` | `moveWithinTheDay()` passes `confirmProposedAlternative: $request->confirmScheduleDrift` and throws `PostponeScheduleDriftConfirmationRequiredException` identically. The already-vacated source row rolls back automatically — the throw happens inside `postpone()`'s enclosing `DB::transaction()`. |
| `app/Services/Booking/BookingRequest.php`, `app/Services/Sessions/PostponementRequest.php` | New `bool $confirmScheduleDrift = false` field on each. |
| `app/Exceptions/Booking/ScheduleDriftConfirmationRequiredException.php`, `app/Exceptions/Postponement/PostponeScheduleDriftConfirmationRequiredException.php` | **New**, mirroring `OverCapacityConfirmationRequiredException`'s shape. Automatically rendered by the existing `ApiExceptionRenderer` (it dispatches on the `DomainRuleException` base class — no renderer change needed). |
| `app/Enums/ApiErrorCode.php` | New `SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` and `POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED`, both HTTP 409 (same family as `OVER_CAPACITY_CONFIRMATION_REQUIRED`/`POSTPONE_CONFIRMATION_REQUIRED`). |
| `app/Http/Requests/Api/V1/Staff/StoreSessionVisitRequest.php`, `app/Http/Requests/Api/V1/Staff/PostponeSessionRequest.php` | New `confirm_schedule_drift` (`sometimes`, `boolean`) validation rule. |
| `app/Http/Controllers/Api/V1/Staff/SessionController.php` | `storeVisit()`/`postpone()` pass `confirm_schedule_drift` through to the DTOs. |

### Migration required

**None.**

### Tests written (not executed — see §6)

- `tests/Feature/Booking/ScheduleDriftProposalTest.php` — new: drift is proposed (409, nothing created, alternative position reported) rather than silently substituted; confirming the proposal creates the booking at the alternative; a literally-elapsed requested time is still hard-refused (unaffected regression).
- Verified by reading (not by an added regression test): `tests/Feature/Sessions/PastExpectedTimeAuditTest.php`'s existing four scenarios all use a literal requested/target time already before `now`, so they hit the unchanged case-2 hard-refusal path before ever reaching `PositionClaimService` — none of them exercise the new case-1 branch, and none should change behavior.

### Acceptance criteria still to add as executable tests (not yet written)

- Gap-insertion neighbour-pair drift (§8.5) receiving the same case-1 treatment — the current implementation only added the case-1 branch to `claimAtRequestedTime()` (route b); `insertIntoGapAfter()` (route a) still has no time-elapsed check at all, matching its pre-v7 behavior. Confirmed by reading the code that no such check exists today — this is a **separate, pre-existing gap** in gap insertion's own handling of elapsed neighbours, distinct from the route-(b) defect this change closes, and is **not** fixed by this pass. Flagged in §5.
- §8.5 step 4's existing automatic later-shifting of neighbours for an exact staff-typed time between two claimed appointments — not separately regression-tested here; existing gap-insertion tests (e.g. `StaffBookingTest`) were not modified and should still cover the shape.

---

## 4. Decision 4 — Zero Advance ⇒ all Daily

**No change.** `DistributionCalculator::distribute()`'s `allDaily()` branch is confirmed, by reading the code, to fire exactly when `$advanceCount === 0`. Recommendation: confirm or add an explicit regression test for this branch so Decisions 1–3 above cannot silently break it (Decision 2's Expected Time recalculation path is the most likely place a regression could hide, since it touches every rank's derivation).

---

## 5. Risks and open questions

1. **Decision 1's schema change has a named, confirmed side effect** on attendee-uniqueness behavior (a `no_show` visit's attendee name becomes reusable in-session) — needs explicit product-owner sign-off as part of approving the v7 redline, not discovered later in QA.
2. **Spec version lineage is split across branches.** `main`'s v6.5 (this branch's base) and `feature/staff-web-revisions`'s referenced v6.10 are unreconciled (`OPERATIONAL_MODEL_EXAMINE_NOW.md` §9). This blocks *merging* `feature/scheduling-v7` cleanly if `feature/staff-web-revisions` also touches Expected Time or `§8`/`§12` — recommend resolving which version is authoritative before either branch's scheduling changes are merged, and rebasing/re-diffing this branch against that resolution before merge.
3. **Decision 3 closes one pre-existing implementation defect but not a related one found alongside it.** Route (b)'s silent-substitution defect is fixed. Route (a) (gap insertion) still has **no** elapsed-time check of any kind on its neighbour pair — confirmed by reading `PositionClaimService::insertIntoGapAfter()`, which contains no comparison against `now` at all. This is a distinct, still-open gap relative to what the v6.4 spec text claims for gap insertion, not introduced by this change and not fixed by it. Worth its own follow-up decision (hard refusal vs. §8.4a-style proposal) rather than silently assuming §8.4a already covers it.
4. **Decision 2 narrows `accumulated_delay_seconds`'s meaning** without a DDL change. A search for other consumers assuming it represents *all* delay found none beyond the services already changed (`grep` for `accumulated_delay_seconds` across `app/` — see the files listed in §2 above) — but this was a text search, not a runtime verification, since no test suite could be run.
5. **`ExpectedTimeCalculator::forKey()`/`rankOf()`/`assumedEndFor()`/`assumedEndForKey()` are now dead code from the resolver's perspective**, retained only because removing them means rewriting `tests/Unit/Services/Scheduling/ExpectedTimeCalculatorTest.php`, which was out of scope for this pass. Flagged as a deliberate, disclosed compromise — not an oversight — but should be cleaned up in a follow-up once that test file is migrated or retired.
6. **Gap-inserted `queue_number`-at-call-time remains unresolved** (`OPERATIONAL_MODEL_EXAMINE_NOW.md` §7) and is untouched by this change. Decision 1's new route is unaffected, since it is a route (c) slot claim and always assigns a number at creation.
7. **`session_visits.is_over_capacity`** — a dead boolean column (always `false`, never read after provisioning) was noticed during verification. Unrelated to any of the four decisions; flagged once here as a housekeeping opportunity, not something this change touches.
8. **Decision 2's exact-minute-vs-floored default** for live in-progress overrun was implemented as exact-minute, no flooring, per the redline's stated default — still a confirmable assumption, not a final product decision.
9. **No integration test exercises Decision 2's interaction with pause/resume, or with §8.3.1's append-past-the-map case, in one composed scenario** — the pure unit test (`CascadingStartTimesTest`) covers the arithmetic for a keyless rank in isolation; a real `SessionLifecycleService::pause()`/`resume()` cycle composed with a real cascading slip was not exercised end-to-end.

---

## 6. Tests and checks actually run

**None.** No PHP runtime, Composer, or `artisan` is available in the environment this implementation was produced in (verified: `php`, `composer` both absent from `PATH` in both the Bash and PowerShell shells available here). Every test file listed in §1–§3 above was written to compile logically against the actual current code (read in full before editing, and re-read after editing where a signature changed) but **has not been executed**, and no migration was run against a real database. Do not treat any test as passing, and do not treat the migration as verified against real MySQL DDL, until the commands below are actually run.

**Commands to run, in this order, before trusting this branch:**

```bash
cd backend
composer install
php artisan migrate --database=<test-or-local-connection>
vendor/bin/phpunit tests/Unit/Services/Scheduling/CascadingStartTimesTest.php
vendor/bin/phpunit tests/Feature/Booking/VacatedSlotReuseTest.php
vendor/bin/phpunit tests/Feature/Booking/ScheduleDriftProposalTest.php
vendor/bin/phpunit tests/Feature/Sessions/DelayAccumulationTest.php
vendor/bin/phpunit tests/Feature/Sessions/PastExpectedTimeAuditTest.php
vendor/bin/phpunit   # full suite — this change touches shared services
                      # (ExpectedTimeResolver, VisitStatusService, PositionClaimService)
                      # used well beyond the files above
```

If the project has a static-analysis or lint command configured (check `composer.json` scripts for `phpstan`/`larastan`/`pint`), run that too — none was run here for the same reason.

## 7. What is actually true right now

- The branch `feature/scheduling-v7` contains the code and migration described above, plus the tests listed in §1–§3.
- The two spec/plan documents have been kept in sync with two corrections found only during implementation (§ "Since drafting," near the top of this document).
- Nothing has been committed. `git status` on this branch should show the migration, the changed `app/` files, the new/changed test files, and the two doc files as modified/untracked.
- **This branch is unverified** until §6's commands are run and reviewed. In particular: the generated-column `ALTER TABLE ... MODIFY` syntax in the new migration has not been executed against MySQL and should be checked against the project's actual MySQL version before relying on it.
