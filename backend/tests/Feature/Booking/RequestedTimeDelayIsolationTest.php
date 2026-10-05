<?php

namespace Tests\Feature\Booking;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec §12.2b (Decision date 2026-09-21) — requested-time delay
 * isolation. Companion document: docs/REQUESTED_TIME_DELAY_ISOLATION_PLAN.md.
 *
 * End-to-end (HTTP) coverage for the baseline rule (§3.2/§4): a directed slot
 * claim or a gap insertion's own `nominal_slot_time` at creation is the
 * literal requested clock time, no Δ term, stored in `visits.requested_slot_time`.
 */
class RequestedTimeDelayIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staffAt(array $clinicOverrides = []): ClinicStaff
    {
        $clinic = Clinic::factory()->create(array_merge([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 15,
            'timezone' => 'Asia/Damascus',
        ], $clinicOverrides));

        return ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);
    }

    private function authenticate(ClinicStaff $staff): void
    {
        Auth::forgetGuards();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'requested-time-isolation-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function openSession(ClinicStaff $staff, array $overrides = []): SessionVisit
    {
        $timezone = $staff->clinic->timezone ?: config('app.timezone');

        return SessionVisit::factory()->create(array_merge([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($timezone)->addDay()->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '19:00:00',
            'status' => 'open',
            'max_patients' => 40,
            'advance_booking_quota' => 40,
            'consultation_duration_minutes' => 15,
        ], $overrides));
    }

    private function url(SessionVisit $session): string
    {
        return "/api/v1/staff/sessions/{$session->id}/visits";
    }

    private function postponeUrl(SessionVisit $session): string
    {
        return "/api/v1/staff/sessions/{$session->id}/postpone";
    }

    /**
     * A fresh resolver per read, never the container's `scoped` singleton —
     * same reasoning as PostponementService::freshResolver() and the
     * Decision A tests in DelayedSessionExpectedTimeReproductionTest.
     */
    private function freshResolver(): ExpectedTimeResolver
    {
        return new ExpectedTimeResolver(
            app(ExpectedTimeCalculator::class),
            app(SessionSchedule::class),
        );
    }

    /**
     * "HH:MM" in the clinic's own timezone. `requested_slot_time` is stored
     * normalized to UTC (see BookingService::create()'s `->utc()` note), so a
     * value freshly read off a model must be re-expressed in the clinic's
     * timezone before its digits mean anything to a human — `->format()`
     * alone would show the UTC-shifted digits, not the wall-clock time
     * staff actually typed.
     */
    private function clinicTime(Carbon|CarbonImmutable $time, SessionVisit $session): string
    {
        return $time->clone()->setTimezone($session->clinic->timezone ?: config('app.timezone'))->format('H:i');
    }

    // ===================================================================
    // Baseline (§3.2/§4) — directed slot claim
    // ===================================================================

    /** A directed slot claim stores the exact time typed and publishes it with no Δ. */
    public function test_a_directed_slot_claim_stores_and_publishes_the_literal_requested_time(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        // Position 4 sits at 09:45 for a 09:00 start with 15-minute slots.
        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678',
                'attendee_name' => 'أحمد',
                'requested_time' => '09:45',
            ])->assertCreated();

        $visit = Visit::query()->firstOrFail();

        $this->assertNotNull($visit->requested_slot_time);
        $this->assertSame('09:45', $this->clinicTime($visit->requested_slot_time, $session));

        $expected = $this->freshResolver()->forVisit($visit->fresh());
        $this->assertSame('09:45', $this->clinicTime($expected, $session));
    }

    /** An ordinary forward-search (route c) booking never gets a `requested_slot_time`. */
    public function test_an_ordinary_booking_has_no_requested_slot_time(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678',
                'attendee_name' => 'أحمد',
            ])->assertCreated();

        $visit = Visit::query()->firstOrFail();
        $this->assertNull($visit->requested_slot_time);
    }

    /** Route (a): a gap insertion stores the literal typed time, unsnapped. */
    public function test_a_gap_insertion_stores_the_literal_time_unsnapped(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0911111111', 'attendee_name' => 'أول', 'requested_time' => '09:30',
            ])->assertCreated();

        // The neighbour behind, so no position is free between the two.
        $this->withHeader('Idempotency-Key', 'k0')
            ->postJson($this->url($session), [
                'phone' => '0900000000', 'attendee_name' => 'تالٍ', 'requested_time' => '09:45',
            ])->assertCreated();

        // 09:33 is inside the first appointment: placed after it, confirmed.
        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson($this->url($session), [
                'phone' => '0922222222', 'attendee_name' => 'ثاني', 'requested_time' => '09:33',
                'confirm_schedule_drift' => true,
            ])->assertCreated();

        $inserted = Visit::query()->orderByDesc('id')->firstOrFail();

        $this->assertSame(3500, $inserted->sort_key);
        $this->assertNotNull($inserted->requested_slot_time);
        $this->assertSame('09:33', $this->clinicTime($inserted->requested_slot_time, $session));
    }

    /**
     * Baseline (§3.2): a directed booking made mid-delay shows the literal
     * requested time, not the delay-inflated one — the defect the whole
     * feature exists to fix. A session started late (accumulated_delay_seconds
     * frozen), a directed booking placed afterward at a position with no
     * genuine overrun immediately ahead of it.
     */
    public function test_a_directed_booking_made_mid_delay_shows_the_literal_time_not_the_inflated_one(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        // Simulate an already-frozen, large accumulated delay (as if Start
        // happened hours late) with no other visits ahead in the queue —
        // this isolates §3.2's rule from the cascade's own max() ceiling.
        $session->forceFill([
            'status' => 'open',
            'actual_started_at' => now(),
            'accumulated_delay_seconds' => 255 * 60,
        ])->save();

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678',
                'attendee_name' => 'أحمد',
                'requested_time' => '15:45',
            ])->assertCreated();

        $visit = Visit::query()->firstOrFail();
        $expected = $this->freshResolver()->forVisit($visit->fresh());

        // Not 20:00 (15:45 + 4h15m) — the literal requested time, because
        // nothing else in the session is genuinely running behind it.
        $this->assertSame('15:45', $this->clinicTime($expected, $session));
    }

    // ===================================================================
    // Baseline — same-day postponement (§7's PostponementService change)
    // ===================================================================

    /** A same-day postponement to a literal time stores it as `requested_slot_time`, and `booked_at` is the postponement moment. */
    public function test_a_same_day_postponement_stores_requested_slot_time_and_booked_at(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678', 'attendee_name' => 'أحمد', 'requested_time' => '09:15',
            ])->assertCreated();

        $original = Visit::query()->firstOrFail();

        Carbon::setTestNow(Carbon::parse(now()->toDateString().' 09:05:00', $session->clinic->timezone));

        $this->withHeader('Idempotency-Key', 'p1')
            ->postJson($this->postponeUrl($session), [
                'mode' => 'single',
                'visit_id' => $original->id,
                'target_time' => '10:00',
                'confirm' => true,
            ])->assertOk();

        $newVisit = Visit::query()->where('id', '!=', $original->id)->firstOrFail();

        $this->assertNotNull($newVisit->requested_slot_time);
        $this->assertSame('10:00', $this->clinicTime($newVisit->requested_slot_time, $session));
        $this->assertTrue($newVisit->booked_at->equalTo(now()));
    }

    /**
     * §11a.3 rejection 1 / §12.6 — a same-day postponement whose literal
     * requested time is earlier than the target visit's currently-published
     * Expected Time is rejected, and the payload carries the exact promised
     * time the employee must retry against (companion document §9 Q3).
     */
    public function test_postponing_earlier_than_the_published_time_is_rejected_with_the_promised_time(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        // Position 30: nominal 09:00 + 29*15min = 16:15, booked far in
        // advance via the ordinary forward search (route c, unaffected —
        // created directly, never through a `requested_time` request, so it
        // carries no `requested_slot_time` and is fully subject to the flat
        // Δ term, exactly like every other route c appointment). It is the
        // ONLY visit in the session, so its vacated slot (after postponing)
        // imposes no ceiling on anything ahead of it in rank order.
        $visit = Visit::factory()->create([
            'clinic_id' => $session->clinic_id,
            'session_visit_id' => $session->id,
            'sort_key' => 30000,
            'queue_number' => 30,
            'status' => 'booked',
        ]);

        // Simulate a session running 110 minutes behind (frozen, already Started).
        $session->forceFill([
            'actual_started_at' => now(),
            'accumulated_delay_seconds' => 110 * 60,
        ])->save();

        // Published Expected Time is now 16:15 + 110min = 18:05.
        $published = $this->freshResolver()->forVisit($visit->fresh());
        $this->assertSame('18:05', $this->clinicTime($published, $session));

        // Postponed to 11:15 — a position (10) *numerically before* the
        // vacated original (30). This is the case that actually exercises
        // the rejection: the new row becomes rank 1 (nothing precedes it in
        // sort-key order, since the vacated key stays at 30000, well after
        // it), so its own literal nominal (§12.2b, no Δ) is not raised by
        // any predecessor's cascade — exactly the scenario §11a.3 rejection
        // 1 exists to catch. A target landing immediately after the vacated
        // slot would instead inherit its own inflated finish via max() and
        // never trigger the rejection at all — not a bug, but a reminder
        // that "postpone later" is enforced by this comparison, not by any
        // requirement that the new position outrank the old one numerically.
        $response = $this->withHeader('Idempotency-Key', 'p1')
            ->postJson($this->postponeUrl($session), [
                'mode' => 'single',
                'visit_id' => $visit->id,
                'target_time' => '11:15',
                'confirm' => true,
            ])->assertStatus(409);

        $response->assertJsonPath('errors.code', 'POSTPONE_WOULD_MOVE_EARLIER');
        $response->assertJsonPath('errors.details.published_expected_time', $published->toIso8601String());
    }

    // ===================================================================
    // Typed times inside an appointment (Spec §8.3, v10; Decision B withdrawn)
    // ===================================================================

    /**
     * Insertions typed for the same time keep the time typed (never shifted at
     * creation) and the order they arrived in; the cascade keeps them at least
     * one consultation apart (§12.7), and the cap of three keys per gap stands.
     */
    public function test_insertions_for_the_same_time_keep_arrival_order_the_typed_time_and_the_cap(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        // Positions 3 (09:30) and 4 (09:45), with nothing free between them.
        foreach ([['k1', '0911111111', '09:30'], ['k0', '0900000000', '09:45']] as [$key, $phone, $time]) {
            $this->withHeader('Idempotency-Key', $key)
                ->postJson($this->url($session), [
                    'phone' => $phone, 'attendee_name' => 'مريض', 'requested_time' => $time,
                ])->assertCreated();
        }

        // First insertion for 09:33: inside position 3, so it goes after it and
        // the employee confirms the later time (nothing is created before).
        $first = $this->withHeader('Idempotency-Key', 'k2')
            ->postJson($this->url($session), [
                'phone' => '0922222222', 'attendee_name' => 'ثاني', 'requested_time' => '09:33',
            ]);
        $first->assertStatus(409);
        $this->assertSame(['placed_after_overlap'], $first->json('errors.details.adjustments'));
        $this->assertSame(2, Visit::query()->count());

        foreach ([['k2b', '0922222222'], ['k3', '0933333333'], ['k4', '0944444444']] as [$key, $phone]) {
            $this->withHeader('Idempotency-Key', $key)
                ->postJson($this->url($session), [
                    'phone' => $phone, 'attendee_name' => 'مريض', 'requested_time' => '09:33',
                    'confirm_schedule_drift' => true,
                ])->assertCreated();
        }

        $inserted = Visit::query()->whereNull('queue_number')->orderBy('id')->get();

        $this->assertSame([3500, 3750, 3875], $inserted->pluck('sort_key')->all(), 'In the order they arrived.');

        foreach ($inserted as $visit) {
            $this->assertSame('09:33', $this->clinicTime($visit->requested_slot_time, $session), 'The time typed is stored, never shifted.');
        }

        $resolver = $this->freshResolver();
        $times = $inserted->map(fn (Visit $visit) => $resolver->forVisit($visit->fresh()))->all();

        $this->assertTrue($times[1]->diffInMinutes($times[0], true) >= 15, 'Kept a consultation apart by the cascade.');
        $this->assertTrue($times[2]->diffInMinutes($times[1], true) >= 15);

        // The cap: a fourth key in the gap is refused outright.
        $this->withHeader('Idempotency-Key', 'k5')
            ->postJson($this->url($session), [
                'phone' => '0955555555', 'attendee_name' => 'خامس', 'requested_time' => '09:33',
                'confirm_schedule_drift' => true,
            ])->assertStatus(422);
    }

    /**
     * Pre-start, with the session's live delay running: insertions for the same
     * time still keep the time typed, never earlier than it, and a duration apart.
     */
    public function test_insertions_in_a_pre_start_session_keep_their_typed_times_and_stay_apart(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff, ['start_time' => '09:00:00']);
        $this->authenticate($staff);

        Carbon::setTestNow(Carbon::parse(now()->toDateString().' 09:00:00', $session->clinic->timezone));
        // Reuse today's date so the planned start can pass while unstarted.
        $session->forceFill(['session_date' => Carbon::today($session->clinic->timezone)->toDateString()])->save();

        foreach ([['k1', '0911111111', '09:30'], ['k0', '0900000000', '09:45']] as [$key, $phone, $time]) {
            $this->withHeader('Idempotency-Key', $key)
                ->postJson($this->url($session), [
                    'phone' => $phone, 'attendee_name' => 'مريض', 'requested_time' => $time,
                ])->assertCreated();
        }

        foreach ([['k2', '0922222222'], ['k3', '0933333333']] as [$key, $phone]) {
            $this->withHeader('Idempotency-Key', $key)
                ->postJson($this->url($session), [
                    'phone' => $phone, 'attendee_name' => 'مريض', 'requested_time' => '09:33',
                    'confirm_schedule_drift' => true,
                ])->assertCreated();
        }

        $inserted = Visit::query()->whereNull('queue_number')->orderBy('id')->get();
        $this->assertSame('09:33', $this->clinicTime($inserted[0]->requested_slot_time, $session));
        $this->assertSame('09:33', $this->clinicTime($inserted[1]->requested_slot_time, $session));

        // Now move the clock well past the planned start, still unstarted.
        Carbon::setTestNow(Carbon::parse(now()->toDateString().' 13:00:00', $session->clinic->timezone));

        $resolver = $this->freshResolver();
        $firstExpected = $resolver->forVisit($inserted[0]->fresh());
        $secondExpected = $resolver->forVisit($inserted[1]->fresh());

        $this->assertTrue($secondExpected->diffInMinutes($firstExpected, true) >= 15);
        $this->assertFalse($firstExpected->lessThan($inserted[0]->requested_slot_time));
        $this->assertFalse($secondExpected->lessThan($inserted[1]->requested_slot_time));
    }
}
