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

    /** A directed slot claim stores its own snapped grid time and publishes it with no Δ. */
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

        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson($this->url($session), [
                'phone' => '0922222222', 'attendee_name' => 'ثاني', 'requested_time' => '09:33',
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
    // Decision B (2026-09-21) — same-gap spacing for gap insertions
    // ===================================================================

    /** Two gap insertions colliding on the same literal time are spaced apart by at least one consultation duration. */
    public function test_two_gap_insertions_requesting_the_same_time_are_spaced_apart(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        // Claim position 3 (09:30) first.
        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0911111111', 'attendee_name' => 'أول', 'requested_time' => '09:30',
            ])->assertCreated();

        // First gap insertion, literal 09:33.
        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson($this->url($session), [
                'phone' => '0922222222', 'attendee_name' => 'ثاني', 'requested_time' => '09:33',
            ])->assertCreated();

        // Second gap insertion into the SAME gap, also requesting 09:33 —
        // Decision B must shift it clear of the first by at least D=15min.
        $this->withHeader('Idempotency-Key', 'k3')
            ->postJson($this->url($session), [
                'phone' => '0933333333', 'attendee_name' => 'ثالث', 'requested_time' => '09:33',
            ])->assertCreated();

        $inserted = Visit::query()->orderBy('id')->get()->slice(1)->values();

        $this->assertSame('09:33', $this->clinicTime($inserted[0]->requested_slot_time, $session));
        $this->assertSame('09:48', $this->clinicTime($inserted[1]->requested_slot_time, $session), 'Shifted exactly one duration (15min) later.');

        // The §8.5 cap (3 per gap) is unaffected by Decision B: a 3rd
        // insertion (k4) still fits, but a 4th (k5) is refused outright,
        // never silently placed elsewhere.
        $this->withHeader('Idempotency-Key', 'k4')
            ->postJson($this->url($session), [
                'phone' => '0944444444', 'attendee_name' => 'رابع', 'requested_time' => '09:33',
            ])->assertCreated();

        $this->withHeader('Idempotency-Key', 'k5')
            ->postJson($this->url($session), [
                'phone' => '0955555555', 'attendee_name' => 'خامس', 'requested_time' => '09:33',
            ])->assertStatus(422);
    }

    /**
     * Decision A + Decision B interacting: a pre-Start session with two
     * colliding gap insertions still spaces them apart by D, and their
     * published Expected Times both incorporate the session's live pre-start
     * delay via the virtual predecessor (Decision A) once genuinely nothing
     * ahead of them absorbs it.
     */
    public function test_decision_a_and_decision_b_interact_in_a_pre_start_session(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff, ['start_time' => '09:00:00']);
        $this->authenticate($staff);

        Carbon::setTestNow(Carbon::parse(now()->toDateString().' 09:00:00', $session->clinic->timezone));
        // The session's own planned start has not been reached relative to
        // "today" in this factory setup (session_date is tomorrow), so the
        // pre-start-delay virtual-predecessor mechanism is exercised purely
        // via a session whose planned start has already passed relative to
        // "now" — reuse today's date instead.
        $session->forceFill(['session_date' => Carbon::today($session->clinic->timezone)->toDateString()])->save();

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0911111111', 'attendee_name' => 'أول', 'requested_time' => '09:30',
            ])->assertCreated();

        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson($this->url($session), [
                'phone' => '0922222222', 'attendee_name' => 'ثاني', 'requested_time' => '09:33',
            ])->assertCreated();

        $this->withHeader('Idempotency-Key', 'k3')
            ->postJson($this->url($session), [
                'phone' => '0933333333', 'attendee_name' => 'ثالث', 'requested_time' => '09:33',
            ])->assertCreated();

        $inserted = Visit::query()->orderBy('id')->get()->slice(1)->values();
        $this->assertSame('09:33', $this->clinicTime($inserted[0]->requested_slot_time, $session));
        $this->assertSame('09:48', $this->clinicTime($inserted[1]->requested_slot_time, $session));

        // Now move the clock forward well past planned start, still unstarted.
        Carbon::setTestNow(Carbon::parse(now()->toDateString().' 13:00:00', $session->clinic->timezone));

        $resolver = $this->freshResolver();
        $firstExpected = $resolver->forVisit($inserted[0]->fresh());
        $secondExpected = $resolver->forVisit($inserted[1]->fresh());

        // Both must be at least D apart still (Decision B's guarantee holds
        // even after Decision A's live delay is layered on by the cascade),
        // and neither may be earlier than its own stored literal time.
        $this->assertTrue($secondExpected->diffInMinutes($firstExpected, true) >= 15);
        $this->assertFalse($firstExpected->lessThan($inserted[0]->requested_slot_time));
        $this->assertFalse($secondExpected->lessThan($inserted[1]->requested_slot_time));
    }
}
