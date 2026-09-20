<?php

namespace Tests\Feature\Notifications;

use App\Enums\NotificationPurpose;
use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\Notification;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §3.4 — the three scheduled commands: that they
 * notify when the catalogue says, repeat on the buckets it specifies, and
 * change no domain state whatsoever.
 */
class ScheduledNotificationJobsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function sessionToday(array $overrides = []): SessionVisit
    {
        $clinic = Clinic::factory()->create(['status' => 'active', 'timezone' => 'UTC']);

        return SessionVisit::factory()->create(array_merge([
            'clinic_id' => $clinic->id,
            'session_date' => CarbonImmutable::now('UTC')->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'status' => 'open',
            'max_patients' => 20,
            'advance_booking_quota' => 20,
            'consultation_duration_minutes' => 15,
        ], $overrides));
    }

    private function secretaryFor(SessionVisit $session): ClinicStaff
    {
        return ClinicStaff::factory()->create([
            'clinic_id' => $session->clinic_id,
            'doctor_id' => $session->clinic->doctor_id,
            'role' => 'secretary',
        ]);
    }

    /**
     * Built directly rather than through BookingService: these commands read
     * committed rows, and going through the booking path would also fire the
     * Phase 2 listeners and muddy the counts.
     */
    private function visitIn(SessionVisit $session, array $overrides = []): Visit
    {
        $patient = Patient::factory()->create();

        $clinicPatient = ClinicPatient::factory()->create([
            'clinic_id' => $session->clinic_id,
            'patient_id' => $patient->id,
        ]);

        return Visit::factory()->create(array_merge([
            'clinic_id' => $session->clinic_id,
            'session_visit_id' => $session->id,
            'clinic_patient_id' => $clinicPatient->id,
            'status' => 'booked',
            'sort_key' => 1000,
            'queue_number' => 1,
            'booking_channel' => 'advance',
        ], $overrides));
    }

    private function notificationCount(NotificationPurpose $purpose): int
    {
        return Notification::query()->where('purpose', $purpose->value)->count();
    }

    // ---------------------------------------------------------------- S2

    public function test_an_unstarted_session_past_its_planned_start_alerts_staff(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->subMinutes(20)->format('H:i:s'),
        ]);
        $staff = $this->secretaryFor($session);

        $this->artisan('notifications:check-sessions-not-started')->assertSuccessful();

        $alerts = Notification::query()
            ->where('purpose', NotificationPurpose::StaffSessionNotStarted->value)
            ->get();

        $this->assertCount(1, $alerts);
        $this->assertSame($staff->id, $alerts[0]->clinic_staff_id);
    }

    public function test_a_session_before_its_planned_start_alerts_nobody(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addHour()->format('H:i:s'),
        ]);
        $this->secretaryFor($session);

        $this->artisan('notifications:check-sessions-not-started')->assertSuccessful();

        $this->assertSame(0, $this->notificationCount(NotificationPurpose::StaffSessionNotStarted));
    }

    public function test_an_already_started_session_alerts_nobody(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->subHour()->format('H:i:s'),
        ]);
        $session->forceFill(['actual_started_at' => CarbonImmutable::now('UTC')])->save();
        $this->secretaryFor($session);

        $this->artisan('notifications:check-sessions-not-started')->assertSuccessful();

        $this->assertSame(0, $this->notificationCount(NotificationPurpose::StaffSessionNotStarted));
    }

    public function test_a_cancelled_session_alerts_nobody(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->subHour()->format('H:i:s'),
            'status' => 'cancelled',
        ]);
        $this->secretaryFor($session);

        $this->artisan('notifications:check-sessions-not-started')->assertSuccessful();

        $this->assertSame(0, $this->notificationCount(NotificationPurpose::StaffSessionNotStarted));
    }

    /**
     * §2.2 — repeating every 15 minutes means one alert per bucket, not one per
     * tick. Two runs inside the same quarter hour must produce one alert.
     */
    public function test_repeated_runs_inside_one_bucket_alert_once(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->subMinutes(20)->format('H:i:s'),
        ]);
        $this->secretaryFor($session);

        $this->artisan('notifications:check-sessions-not-started')->assertSuccessful();
        $this->artisan('notifications:check-sessions-not-started')->assertSuccessful();

        $this->assertSame(1, $this->notificationCount(NotificationPurpose::StaffSessionNotStarted));
    }

    public function test_crossing_into_the_next_bucket_alerts_again(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->subMinutes(20)->format('H:i:s'),
        ]);
        $this->secretaryFor($session);

        $this->artisan('notifications:check-sessions-not-started')->assertSuccessful();

        Carbon::setTestNow(Carbon::now()->addMinutes(15));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(15));

        $this->artisan('notifications:check-sessions-not-started')->assertSuccessful();

        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        $this->assertSame(2, $this->notificationCount(NotificationPurpose::StaffSessionNotStarted));
    }

    /**
     * The invariant that matters most here: Scheduling Spec §7.6 forbids any
     * scheduled process from starting a session.
     */
    public function test_the_session_check_never_starts_or_mutates_the_session(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->subMinutes(45)->format('H:i:s'),
        ]);
        $this->secretaryFor($session);

        $before = $session->fresh()->toArray();

        $this->artisan('notifications:check-sessions-not-started')->assertSuccessful();

        $after = $session->fresh();

        $this->assertNull($after->actual_started_at);
        $this->assertSame(0, (int) $after->accumulated_delay_seconds);
        $this->assertSame($before, $after->toArray());
    }

    // ---------------------------------------------------------------- S1

    public function test_a_consultation_past_its_duration_alerts_staff(): void
    {
        $session = $this->sessionToday();
        $staff = $this->secretaryFor($session);

        $this->visitIn($session, [
            'status' => 'in_progress',
            // 15-minute consultation started 30 minutes ago.
            'started_at' => CarbonImmutable::now()->subMinutes(30),
        ]);

        $this->artisan('notifications:check-open-consultations')->assertSuccessful();

        $alerts = Notification::query()
            ->where('purpose', NotificationPurpose::StaffConsultationOpen->value)
            ->get();

        $this->assertCount(1, $alerts);
        $this->assertSame($staff->id, $alerts[0]->clinic_staff_id);
    }

    public function test_a_consultation_still_inside_its_duration_alerts_nobody(): void
    {
        $session = $this->sessionToday();
        $this->secretaryFor($session);

        $this->visitIn($session, [
            'status' => 'in_progress',
            'started_at' => CarbonImmutable::now()->subMinutes(5),
        ]);

        $this->artisan('notifications:check-open-consultations')->assertSuccessful();

        $this->assertSame(0, $this->notificationCount(NotificationPurpose::StaffConsultationOpen));
    }

    public function test_a_completed_consultation_alerts_nobody(): void
    {
        $session = $this->sessionToday();
        $this->secretaryFor($session);

        $this->visitIn($session, [
            'status' => 'completed',
            'started_at' => CarbonImmutable::now()->subHour(),
            'ended_at' => CarbonImmutable::now()->subMinutes(30),
        ]);

        $this->artisan('notifications:check-open-consultations')->assertSuccessful();

        $this->assertSame(0, $this->notificationCount(NotificationPurpose::StaffConsultationOpen));
    }

    public function test_the_consultation_check_never_closes_the_visit(): void
    {
        $session = $this->sessionToday();
        $this->secretaryFor($session);

        $visit = $this->visitIn($session, [
            'status' => 'in_progress',
            'started_at' => CarbonImmutable::now()->subMinutes(40),
        ]);

        $before = $visit->fresh()->toArray();

        $this->artisan('notifications:check-open-consultations')->assertSuccessful();

        $after = $visit->fresh();

        $this->assertSame('in_progress', $after->status);
        $this->assertNull($after->ended_at);
        $this->assertSame($before, $after->toArray());
    }

    // ----------------------------------------------------------- P3 / P3a / P4

    public function test_an_appointment_within_two_hours_is_reminded(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addMinutes(30)->format('H:i:s'),
        ]);
        $this->visitIn($session);

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        $this->assertSame(1, $this->notificationCount(NotificationPurpose::Reminder));
    }

    public function test_a_patient_is_reminded_only_once_however_often_the_job_runs(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addMinutes(30)->format('H:i:s'),
        ]);
        $this->visitIn($session);

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();
        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();
        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        $this->assertSame(1, $this->notificationCount(NotificationPurpose::Reminder));
    }

    /**
     * §2.1 P3a — the half-hour notice, which is what replaced calling the
     * patient in (Scheduling Spec §7.6a). Nobody announces their turn, so this
     * is the clinic's only prompt to set off.
     */
    public function test_an_appointment_within_half_an_hour_gets_the_turn_is_near_notice(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addMinutes(10)->format('H:i:s'),
        ]);
        $this->visitIn($session);

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        $this->assertSame(1, $this->notificationCount(NotificationPurpose::Reminder30m));
    }

    public function test_the_turn_is_near_notice_waits_until_half_an_hour_before(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addMinutes(90)->format('H:i:s'),
        ]);
        $this->visitIn($session);

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        // Inside the two-hour window, outside the half-hour one.
        $this->assertSame(1, $this->notificationCount(NotificationPurpose::Reminder));
        $this->assertSame(0, $this->notificationCount(NotificationPurpose::Reminder30m));
    }

    public function test_the_turn_is_near_notice_is_sent_only_once(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addMinutes(10)->format('H:i:s'),
        ]);
        $this->visitIn($session);

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();
        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        $this->assertSame(1, $this->notificationCount(NotificationPurpose::Reminder30m));
    }

    /**
     * Telling someone already in the consultation room that their turn is near
     * would be nonsense, and so would telling a patient standing in the clinic
     * as a late arrival to come to the clinic.
     */
    public function test_a_patient_already_in_the_room_is_not_told_their_turn_is_near(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addMinutes(10)->format('H:i:s'),
        ]);
        $this->visitIn($session, ['status' => 'in_progress', 'started_at' => CarbonImmutable::now()]);

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        $this->assertSame(0, $this->notificationCount(NotificationPurpose::Reminder30m));
    }

    public function test_a_late_patient_is_not_told_their_turn_is_near(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addMinutes(10)->format('H:i:s'),
        ]);
        $this->visitIn($session, ['status' => 'deferred']);

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        $this->assertSame(0, $this->notificationCount(NotificationPurpose::Reminder30m));
    }

    public function test_a_cancelled_appointment_is_never_reminded(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addMinutes(30)->format('H:i:s'),
        ]);
        $this->visitIn($session, ['status' => 'cancelled']);

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        $this->assertSame(0, $this->notificationCount(NotificationPurpose::Reminder));
        $this->assertSame(0, $this->notificationCount(NotificationPurpose::Reminder30m));
        $this->assertSame(0, $this->notificationCount(NotificationPurpose::Confirmation24h));
    }

    /**
     * §2.1 P4 — the day-before reminder is for Advance bookings only.
     */
    public function test_only_an_advance_booking_gets_the_day_before_reminder(): void
    {
        // Frozen, because this window has two edges: tomorrow's session must be
        // more than zero and at most 24 hours away. Deriving the time from the
        // real clock puts it either side of that depending on the hour the
        // suite happens to run.
        Carbon::setTestNow('2026-09-01 12:00:00');
        CarbonImmutable::setTestNow('2026-09-01 12:00:00');

        $session = $this->sessionToday([
            'session_date' => '2026-09-02',
            'start_time' => '06:00:00',
        ]);

        $this->visitIn($session, ['booking_channel' => 'advance', 'sort_key' => 1000]);
        $this->visitIn($session, ['booking_channel' => 'daily', 'sort_key' => 2000, 'queue_number' => 2]);

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        $reminders = Notification::query()
            ->where('purpose', NotificationPurpose::Confirmation24h->value)
            ->get();

        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        $this->assertCount(1, $reminders);
        $this->assertSame('advance', $reminders[0]->visit->booking_channel);
    }

    public function test_the_reminder_job_mutates_no_visit(): void
    {
        $session = $this->sessionToday([
            'start_time' => CarbonImmutable::now('UTC')->addMinutes(30)->format('H:i:s'),
        ]);
        $visit = $this->visitIn($session);

        $before = $visit->fresh()->toArray();
        $sessionBefore = $session->fresh()->toArray();

        $this->artisan('notifications:send-appointment-reminders')->assertSuccessful();

        $this->assertSame($before, $visit->fresh()->toArray());
        $this->assertSame($sessionBefore, $session->fresh()->toArray());
    }

    /**
     * All three are registered on the cadences §3.4 specifies.
     */
    public function test_the_three_commands_are_scheduled(): void
    {
        $scheduled = collect(app(Schedule::class)->events())
            ->map(fn ($event): string => $event->command.' @ '.$event->expression);

        $this->assertTrue($scheduled->contains(fn (string $e): bool => str_contains($e, 'send-appointment-reminders') && str_contains($e, '*/5 * * * *')));
        $this->assertTrue($scheduled->contains(fn (string $e): bool => str_contains($e, 'check-sessions-not-started') && str_contains($e, '*/15 * * * *')));
        $this->assertTrue($scheduled->contains(fn (string $e): bool => str_contains($e, 'check-open-consultations') && str_contains($e, '*/7 * * * *')));
    }
}
