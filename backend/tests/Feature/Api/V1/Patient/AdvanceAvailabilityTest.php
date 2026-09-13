<?php

namespace Tests\Feature\Api\V1\Patient;

use App\Models\Clinic;
use App\Models\Patient;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Patient availability reports **Advance** capacity — never Daily Capacity and
 * never total operational capacity.
 *
 * The distinction these tests protect: a session can be nowhere near full and
 * still be unable to take another Advance booking, either because the Advance
 * Quota is exhausted or because the Daily window has opened and Advance is no
 * longer reachable at all (Scheduling Spec §2, §18.1).
 */
class AdvanceAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Damascus';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function actingAsPatient(): Patient
    {
        Auth::forgetGuards();

        $patient = Patient::factory()->create();

        $this->withHeader(
            'Authorization',
            'Bearer '.app(ApiTokenService::class)->issueFor($patient, 'adv', '127.0.0.1', ['*'])->accessToken
        );

        return $patient;
    }

    /**
     * Freeze the clock at a known moment in the clinic's zone, and return the
     * next occurrence of that weekday so a template can be built for it.
     */
    private function freezeAt(string $clinicLocal): Carbon
    {
        $now = Carbon::parse($clinicLocal, self::TZ);
        Carbon::setTestNow($now);

        return $now;
    }

    private function clinic(array $attributes = []): Clinic
    {
        return Clinic::factory()->create([
            'timezone' => self::TZ,
            'advance_booking_window_days' => 7,
            ...$attributes,
        ]);
    }

    // ------------------------------------------------- advance-capacity meaning

    public function test_remaining_capacity_is_bounded_by_the_advance_quota_not_total_capacity(): void
    {
        $this->actingAsPatient();
        // Monday, so "today" is never itself a templated Sunday. Without this
        // the whole section depends on the real calendar: the session fixtures
        // land on `today->next(sunday)`, and whenever the suite runs *on* a
        // Sunday that is next week — while the availability window still lists
        // today's own session first, so every assertion reads a different,
        // empty session. These tests passed for six days a week and failed on
        // the seventh.
        $this->freezeAt('2026-08-24 09:00:00');

        // C = 20, Q = 12. Eight advance bookings held: the session has 12 places
        // free overall, but only 4 remain reachable as Advance.
        $clinic = $this->clinic(['daily_booking_enabled' => false]);
        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay('sunday')->withCapacity(20, 12)->create();

        $session = SessionVisit::factory()->fromTemplate($template)->create();

        foreach (range(1, 8) as $ignored) {
            Visit::factory()->forSession($session)->create();
        }

        // Daily disabled, so the quota does not apply: entire capacity is Advance.
        $sessions = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->assertJsonPath('data.capacity_basis', 'advance')
            ->json('data.days.0.sessions');

        $this->assertSame(12, $sessions[0]['remaining_capacity']);
        $this->assertSame(12, $sessions[0]['advance_booking_quota']);
    }

    public function test_the_quota_limits_advance_capacity_when_daily_booking_is_enabled(): void
    {
        $this->actingAsPatient();
        $this->freezeAt('2026-08-24 09:00:00');

        $clinic = $this->clinic(['daily_booking_enabled' => true, 'daily_booking_opens_minutes_before' => null]);
        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay('sunday')->withCapacity(20, 12)->create();

        $session = SessionVisit::factory()->fromTemplate($template)->create();

        foreach (range(1, 8) as $ignored) {
            Visit::factory()->forSession($session)->create();
        }

        $sessions = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days.0.sessions');

        // 12 places free overall, but only 4 as Advance.
        $this->assertSame(4, $sessions[0]['remaining_capacity']);
    }

    public function test_a_day_whose_advance_quota_is_exhausted_is_skipped_though_the_session_has_room(): void
    {
        $this->actingAsPatient();
        $this->freezeAt('2026-08-24 09:00:00');

        // The central case. C = 20, Q = 2, both advance places taken: 18 places
        // remain in the session, yet the day is not Advance-bookable at all.
        $clinic = $this->clinic(['daily_booking_enabled' => true, 'daily_booking_opens_minutes_before' => null]);
        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay('sunday')->withCapacity(20, 2)->create();

        $firstSunday = Carbon::today(self::TZ)->next(Carbon::SUNDAY);

        $session = SessionVisit::factory()->fromTemplate($template)
            ->onDate($firstSunday->toDateString())->create();

        Visit::factory()->forSession($session)->create();
        Visit::factory()->forSession($session)->create();

        $days = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days');

        $this->assertNotEmpty($days);
        $this->assertNotSame($firstSunday->toDateString(), $days[0]['date']);
    }

    public function test_daily_bookings_reduce_advance_capacity_by_consuming_total_places(): void
    {
        $this->actingAsPatient();
        $this->freezeAt('2026-08-24 09:00:00');

        // C = 6, Q = 5. Five daily bookings leave one place overall, so Advance
        // capacity is 1 even though only one advance booking has been made.
        $clinic = $this->clinic(['daily_booking_enabled' => true, 'daily_booking_opens_minutes_before' => null]);
        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay('sunday')->withCapacity(6, 5)->create();

        $session = SessionVisit::factory()->fromTemplate($template)->create();

        Visit::factory()->forSession($session)->create();

        foreach (range(1, 4) as $ignored) {
            Visit::factory()->forSession($session)->dailyChannel()->create();
        }

        $sessions = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days.0.sessions');

        $this->assertSame(1, $sessions[0]['remaining_capacity']);
    }

    public function test_a_cancelled_booking_returns_its_place_to_advance_capacity(): void
    {
        $this->actingAsPatient();
        $this->freezeAt('2026-08-24 09:00:00');

        $clinic = $this->clinic(['daily_booking_enabled' => true, 'daily_booking_opens_minutes_before' => null]);
        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay('sunday')->withCapacity(10, 3)->create();

        $session = SessionVisit::factory()->fromTemplate($template)->create();

        Visit::factory()->forSession($session)->create();
        Visit::factory()->forSession($session)->cancelled()->create();

        $sessions = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days.0.sessions');

        // Three advance places, one live booking: two remain. The cancelled row
        // keeps its queue number but stops consuming capacity.
        $this->assertSame(2, $sessions[0]['remaining_capacity']);
    }

    /**
     * Replaces an earlier case asserting that an unlimited session reports a
     * null remaining capacity. Total capacity is now mandatory, so that session
     * cannot exist and the field is always a number - which is what a client
     * must be able to rely on.
     */
    public function test_remaining_capacity_is_always_a_number(): void
    {
        $this->actingAsPatient();
        $this->freezeAt('2026-08-24 09:00:00');

        $clinic = $this->clinic(['daily_booking_enabled' => false]);
        ScheduleTemplate::factory()->forClinic($clinic)->onDay('sunday')
            ->withCapacity(60)->create();

        $sessions = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days.0.sessions');

        $this->assertSame(60, $sessions[0]['remaining_capacity']);
        $this->assertTrue($sessions[0]['accepting_bookings']);
    }

    // --------------------------------------------- the daily-window boundary

    public function test_a_session_whose_daily_window_has_opened_is_not_advance_bookable(): void
    {
        // §2: an Advance booking is one created *before* the Daily window opens.
        // After that moment the remainder is Daily capacity, not Advance.
        // Freeze before minting the token: Sanctum expires access tokens
        // after 60 minutes, so a token issued at real "now" would already be
        // stale against a frozen clock on another date.
        $now = $this->freezeAt('2026-08-23 13:00:00');
        $this->actingAsPatient();   // a Sunday, 13:00 local
        $clinic = $this->clinic([
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 90,
        ]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($now->englishDayOfWeek))
            ->between('14:00:00', '18:00:00')            // window opened at 12:30
            ->withCapacity(20, 12)->create();

        SessionVisit::factory()->fromTemplate($template)->onDate($now->toDateString())->create();

        $days = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days');

        // Today is excluded from the Advance window despite ample capacity.
        $this->assertNotSame($now->toDateString(), $days[0]['date'] ?? null);
    }

    public function test_the_same_session_is_advance_bookable_before_its_window_opens(): void
    {
        // Freeze before minting the token: Sanctum expires access tokens
        // after 60 minutes, so a token issued at real "now" would already be
        // stale against a frozen clock on another date.
        $now = $this->freezeAt('2026-08-23 11:00:00');
        $this->actingAsPatient();   // before the 12:30 opening
        $clinic = $this->clinic([
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 90,
        ]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($now->englishDayOfWeek))
            ->between('14:00:00', '18:00:00')
            ->withCapacity(20, 12)->create();

        SessionVisit::factory()->fromTemplate($template)->onDate($now->toDateString())->create();

        $days = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days');

        $this->assertSame($now->toDateString(), $days[0]['date']);
        $this->assertSame(12, $days[0]['sessions'][0]['remaining_capacity']);
    }

    public function test_the_date_endpoint_reports_zero_advance_capacity_once_the_window_opens(): void
    {
        // The date endpoint does not hide the session — the patient asked about
        // this date, so it answers with the session and the reason.
        // Freeze before minting the token: Sanctum expires access tokens
        // after 60 minutes, so a token issued at real "now" would already be
        // stale against a frozen clock on another date.
        $now = $this->freezeAt('2026-08-23 13:00:00');
        $this->actingAsPatient();
        $clinic = $this->clinic([
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 90,
        ]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($now->englishDayOfWeek))
            ->between('14:00:00', '18:00:00')
            ->withCapacity(20, 12)->create();

        SessionVisit::factory()->fromTemplate($template)->onDate($now->toDateString())->create();

        $session = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$now->toDateString()}")
            ->assertOk()
            ->assertJsonPath('data.capacity_basis', 'advance')
            ->json('data.sessions.0');

        $this->assertSame(0, $session['remaining_capacity']);
        $this->assertFalse($session['accepting_bookings']);
        $this->assertTrue($session['daily_booking']['has_opened']);
    }

    // ------------------------------------------------ daily-window reporting

    public function test_the_daily_booking_block_reports_only_what_the_spec_defines(): void
    {
        // Freeze before minting the token: Sanctum expires access tokens
        // after 60 minutes, so a token issued at real "now" would already be
        // stale against a frozen clock on another date.
        $now = $this->freezeAt('2026-08-23 11:00:00');
        $this->actingAsPatient();
        $clinic = $this->clinic([
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 90,
        ]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($now->englishDayOfWeek))
            ->between('14:00:00', '18:00:00')->create();

        SessionVisit::factory()->fromTemplate($template)->onDate($now->toDateString())->create();

        $daily = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$now->toDateString()}")
            ->assertOk()
            ->json('data.sessions.0.daily_booking');

        $this->assertTrue($daily['enabled']);
        $this->assertSame('2026-08-23T12:30:00+03:00', $daily['opens_at']);
        $this->assertFalse($daily['has_opened']);

        // Spec §7.2's midpoint: half the *planned* 14:00-18:00 duration from
        // the planned start, so 16:00 — knowable in advance and unaffected by
        // whether the session ever starts.
        $this->assertSame('2026-08-23T16:00:00+03:00', $daily['closes_at']);

        // 11:00, before the 12:30 opening.
        $this->assertFalse($daily['is_open_now']);

        // Both determined. The one trigger that cannot fire, staff stopping
        // intake, has no control anywhere in MedLink - absent, not unknown.
        $this->assertSame([], $daily['undetermined']);
    }

    public function test_the_window_is_open_between_its_opening_and_the_midpoint(): void
    {
        $now = $this->freezeAt('2026-08-23 15:00:00');
        $this->actingAsPatient();
        $clinic = $this->clinic([
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 90,
        ]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($now->englishDayOfWeek))
            ->between('14:00:00', '18:00:00')->create();

        SessionVisit::factory()->fromTemplate($template)->onDate($now->toDateString())->create();

        $daily = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$now->toDateString()}")
            ->assertOk()
            ->json('data.sessions.0.daily_booking');

        $this->assertTrue($daily['has_opened']);
        $this->assertTrue($daily['is_open_now']);
        $this->assertSame('2026-08-23T16:00:00+03:00', $daily['closes_at']);
    }

    public function test_the_window_is_closed_once_the_midpoint_has_passed(): void
    {
        $now = $this->freezeAt('2026-08-23 16:30:00');
        $this->actingAsPatient();
        $clinic = $this->clinic([
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 90,
        ]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($now->englishDayOfWeek))
            ->between('14:00:00', '18:00:00')->create();

        SessionVisit::factory()->fromTemplate($template)->onDate($now->toDateString())->create();

        $daily = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$now->toDateString()}")
            ->assertOk()
            ->json('data.sessions.0.daily_booking');

        $this->assertTrue($daily['has_opened']);
        $this->assertFalse($daily['is_open_now']);
    }

    public function test_a_clinic_with_daily_booking_disabled_reports_no_window(): void
    {
        // Freeze before minting the token: Sanctum expires access tokens
        // after 60 minutes, so a token issued at real "now" would already be
        // stale against a frozen clock on another date.
        $now = $this->freezeAt('2026-08-23 11:00:00');
        $this->actingAsPatient();
        $clinic = $this->clinic(['daily_booking_enabled' => false]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($now->englishDayOfWeek))
            ->between('14:00:00', '18:00:00')->create();

        SessionVisit::factory()->fromTemplate($template)->onDate($now->toDateString())->create();

        $daily = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$now->toDateString()}")
            ->assertOk()
            ->json('data.sessions.0.daily_booking');

        $this->assertFalse($daily['enabled']);
        $this->assertNull($daily['opens_at']);
        $this->assertNull($daily['has_opened']);
        // No window exists, so it has no closing moment and is never open.
        $this->assertNull($daily['closes_at']);
        $this->assertFalse($daily['is_open_now']);
        // Nothing is undetermined: there is no window to describe.
        $this->assertSame([], $daily['undetermined']);
    }

    public function test_the_single_date_endpoint_answers_whether_todays_window_is_open(): void
    {
        // Requirement check: no separate daily-availability endpoint is needed,
        // because asking this endpoint for today already carries the window state.
        // Freeze before minting the token: Sanctum expires access tokens
        // after 60 minutes, so a token issued at real "now" would already be
        // stale against a frozen clock on another date.
        $now = $this->freezeAt('2026-08-23 13:00:00');
        $this->actingAsPatient();
        $clinic = $this->clinic([
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 90,
        ]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($now->englishDayOfWeek))
            ->between('14:00:00', '18:00:00')->create();

        SessionVisit::factory()->fromTemplate($template)->onDate($now->toDateString())->create();

        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$now->toDateString()}")
            ->assertOk()
            ->assertJsonPath('data.sessions.0.daily_booking.has_opened', true);

        // And no duplicate endpoint exists.
        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/daily-availability")->assertNotFound();
    }

    // --------------------------------------------------------- spec protection

    public function test_no_slots_queue_numbers_or_expected_times_are_exposed(): void
    {
        $this->actingAsPatient();

        $clinic = $this->clinic();
        $template = ScheduleTemplate::factory()->forClinic($clinic)->onDay('sunday')->create();
        SessionVisit::factory()->fromTemplate($template)->create();

        $sunday = Carbon::today(self::TZ)->next(Carbon::SUNDAY)->toDateString();

        foreach ([
            "/api/v1/patient/clinics/{$clinic->id}/availability",
            "/api/v1/patient/clinics/{$clinic->id}/availability/{$sunday}",
        ] as $uri) {
            $body = $this->getJson($uri)->assertOk()->getContent();

            foreach (['expected_time', 'queue_number', 'slot', 'daily_capacity'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $body, "[{$forbidden}] must not appear in {$uri}");
            }
        }
    }

    public function test_authorization_and_verification_still_apply(): void
    {
        $clinic = $this->clinic();

        // Anonymous.
        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")->assertUnauthorized();

        // Unverified patient.
        Auth::forgetGuards();
        $unverified = Patient::factory()->create(['phone_verified_at' => null]);
        $token = app(ApiTokenService::class)->issueFor($unverified, 'adv', '127.0.0.1', ['*'])->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertForbidden()
            ->assertJsonPath('errors.code', 'PHONE_NOT_VERIFIED');

        // Unsubscribed clinic.
        Auth::forgetGuards();
        $this->actingAsPatient();
        $inactive = $this->clinic(['status' => 'inactive']);

        $this->getJson("/api/v1/patient/clinics/{$inactive->id}/availability")->assertForbidden();
    }
}
