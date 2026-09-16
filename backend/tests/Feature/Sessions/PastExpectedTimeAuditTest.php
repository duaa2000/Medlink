<?php

namespace Tests\Feature\Sessions;

use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Regression coverage for a bug found by manual testing: same-day
 * postponement, staff booking with an explicit time, and plain auto-placed
 * booking could all publish an Expected Time already in the past relative to
 * the current moment.
 *
 * Root cause: `PositionClaimService::insertIntoGapAfter()` (route a, §8.5)
 * and `appendBeyondMap()` (§8.3.1) never compared their result against
 * `$now`, unlike routes (b)/(c). Fixed two ways, decided with the project
 * owner:
 *
 *  - An explicit requested time (`requested_time` on a manual booking,
 *    `target_time`/`shift_minutes` on a same-day postponement) that has
 *    already elapsed is now refused outright (REQUESTED_TIME_IN_PAST /
 *    POSTPONE_TIME_IN_PAST) rather than silently redirected.
 *  - Automatic placement (no explicit time) still takes the nearest actual
 *    non-elapsed moment: `ExpectedTimeResolver::forVisit()` floors its result
 *    at "now" on every read, which cannot violate the never-earlier rule
 *    (§12.6) since "now" only ever advances.
 */
class PastExpectedTimeAuditTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsStaff(): ClinicStaff
    {
        Auth::forgetGuards();

        $staff = ClinicStaff::factory()->create(['role' => 'secretary', 'status' => 'active']);
        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'audit-test', '127.0.0.1', ['*'])
            ->accessToken;
        $this->withHeader('Authorization', 'Bearer '.$token);

        return $staff;
    }

    private function expectedTimeOf(Visit $visit): ?CarbonImmutable
    {
        $resolver = new ExpectedTimeResolver(app(ExpectedTimeCalculator::class), app(SessionSchedule::class));

        return $resolver->forVisit($visit->fresh(['sessionVisit.clinic']));
    }

    public function test_a_same_day_postponement_onto_a_claimed_elapsed_slot_is_refused(): void
    {
        $now = CarbonImmutable::parse('2026-09-16 13:00:00', 'Asia/Damascus');
        CarbonImmutable::setTestNow($now);

        $staff = $this->actingAsStaff();

        $session = SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->today()
            ->withCapacity(60)
            ->create(['start_time' => '09:00:00', 'end_time' => '13:00:00']);

        $toMove = Visit::factory()->forSession($session)->create();   // position 1, 09:00
        Visit::factory()->forSession($session)->create();             // position 2, 09:15 ($blocker)

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $toMove->id,
            'target_time' => '09:20', // maps to position 2, already claimed
            'confirm' => true,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'POSTPONE_TIME_IN_PAST');

        $this->assertSame('booked', $toMove->fresh()->status);

        CarbonImmutable::setTestNow();
    }

    public function test_a_staff_walk_in_with_an_elapsed_requested_time_is_refused(): void
    {
        $now = CarbonImmutable::parse('2026-09-16 13:00:00', 'Asia/Damascus');
        CarbonImmutable::setTestNow($now);

        $staff = $this->actingAsStaff();

        $session = SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->today()
            ->withCapacity(60)
            ->create(['start_time' => '09:00:00', 'end_time' => '13:00:00']);

        Visit::factory()->forSession($session)->create(); // position 1, 09:00 (filler)
        Visit::factory()->forSession($session)->create(); // position 2, 09:15 (blocker)

        $this->postJson("/api/v1/staff/sessions/{$session->id}/visits", [
            'phone' => '0955500001',
            'attendee_name' => 'مريض اختبار',
            'requested_time' => '09:20',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.code', 'REQUESTED_TIME_IN_PAST');

        $this->assertSame(2, Visit::query()->where('session_visit_id', $session->id)->count());

        CarbonImmutable::setTestNow();
    }

    public function test_a_plain_walk_in_with_no_requested_time_never_gets_a_past_expected_time(): void
    {
        $now = CarbonImmutable::parse('2026-09-16 13:00:00', 'Asia/Damascus');
        CarbonImmutable::setTestNow($now);

        $staff = $this->actingAsStaff();

        // Small, realistic capacity: the map itself only spans 09:00-11:30 at
        // 15-minute slots, so an empty session appended-beyond-map at midday
        // is exactly the configuration that reproduced the bug.
        $session = SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->today()
            ->withCapacity(10)
            ->create(['start_time' => '09:00:00', 'end_time' => '13:00:00']);

        $response = $this->postJson("/api/v1/staff/sessions/{$session->id}/visits", [
            'phone' => '0955500002',
            'attendee_name' => 'مريض اختبار 2',
            // no requested_time at all
        ])->assertCreated();

        $created = Visit::query()->find($response->json('data.id'));
        $expectedTime = $this->expectedTimeOf($created);

        $this->assertNotNull($expectedTime);
        $this->assertTrue(
            $expectedTime->greaterThanOrEqualTo($now),
            'Expected time '.$expectedTime->toIso8601String().' is before now '.$now->toIso8601String(),
        );

        CarbonImmutable::setTestNow();
    }

    public function test_gap_insertion_is_refused_even_once_the_session_is_actually_started(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-16 09:05:00', 'Asia/Damascus'));

        $staff = $this->actingAsStaff();

        $session = SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->today()
            ->withCapacity(60)
            ->create(['start_time' => '09:00:00', 'end_time' => '13:00:00']);

        $toMove = Visit::factory()->forSession($session)->create();   // position 1, 09:00
        Visit::factory()->forSession($session)->create();             // position 2, 09:15 ($blocker)

        // Start at 09:05 -> frozen pre-start delay = 5 minutes (§21.10's own
        // reference case), so Delta is genuinely non-trivial here, not 0.
        $this->postJson("/api/v1/staff/sessions/{$session->id}/start")->assertOk();
        $this->assertSame(300, $session->fresh()->accumulated_delay_seconds);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-16 13:00:00', 'Asia/Damascus'));

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $toMove->id,
            'target_time' => '09:20',
            'confirm' => true,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'POSTPONE_TIME_IN_PAST');

        CarbonImmutable::setTestNow();
    }
}
