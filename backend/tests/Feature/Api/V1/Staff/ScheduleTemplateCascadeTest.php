<?php

namespace Tests\Feature\Api\V1\Staff;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Notification;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Scheduling\ExpectedTimeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class ScheduleTemplateCascadeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_template_update_cascades_snapshots_to_strictly_future_sessions_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:00:00', 'Asia/Damascus'));

        [$clinic, $staff, $template] = $this->clinicWithThursdayTemplate();
        $past = $this->sessionFor($template, '2026-09-17');
        $today = $this->sessionFor($template, '2026-09-24');
        $future = $this->sessionFor($template, '2026-10-01');

        Visit::factory()->forSession($future)->create();
        Visit::factory()->forSession($future)->create();

        $this->authenticate($staff);

        $response = $this->patchJson("/api/v1/staff/schedule-templates/{$template->id}", [
            'day_of_week' => 'thursday',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'max_patients' => 3,
            'advance_booking_quota' => 1,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.schedule_template_cascade.sessions_affected', 1)
            ->assertJsonPath('data.schedule_template_cascade.appointments_affected', 2)
            ->assertJsonPath('data.schedule_template_cascade.appointments_delayed', 2)
            ->assertJsonPath('data.schedule_template_cascade.appointments_postponed', 0);

        $this->assertSessionSnapshot($future->fresh(), '08:00:00', '12:00:00', 3, 1);
        $this->assertSessionSnapshot($today->fresh(), '09:00:00', '13:00:00', 4, 2);
        $this->assertSessionSnapshot($past->fresh(), '09:00:00', '13:00:00', 4, 2);

        $this->assertSame(2, Notification::query()->where('purpose', 'schedule_template_change')->count());
        $this->assertSame($clinic->id, $future->fresh()->clinic_id);
    }

    public function test_capacity_reduction_postpones_out_of_window_visit_without_recomputing_over_capacity_snapshot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:00:00', 'Asia/Damascus'));

        [, $staff, $template] = $this->clinicWithThursdayTemplate();
        $future = $this->sessionFor($template, '2026-10-01');

        Visit::factory()->forSession($future)->create();
        $source = Visit::factory()
            ->forSession($future)
            ->overCapacity()
            ->create();

        $this->authenticate($staff);

        $response = $this->patchJson("/api/v1/staff/schedule-templates/{$template->id}", [
            'day_of_week' => 'thursday',
            'start_time' => '09:00',
            'end_time' => '13:00',
            'max_patients' => 1,
            'advance_booking_quota' => 1,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.schedule_template_cascade.appointments_postponed', 1);

        $source = $source->fresh();
        $replacement = Visit::query()
            ->where('session_visit_id', $future->id)
            ->where('clinic_patient_id', $source->clinic_patient_id)
            ->where('status', 'booked')
            ->firstOrFail();

        $this->assertSame('cancelled', $source->status);
        $this->assertTrue((bool) $source->is_over_capacity);
        $this->assertTrue((bool) $replacement->is_over_capacity);
        $this->assertNotSame($source->queue_number, $replacement->queue_number);
        $this->assertSame(1, Notification::query()->where('purpose', 'postponement')->count());
    }

    /**
     * Regression test for a reported bug, now fixed by the 2026-09-25
     * amendment (Spec §6.3.2/§12.2b): a visit placed via an explicit
     * requested clock time (directed slot claim / gap insertion) must shift
     * by the same delta as the session's own start_time, not stay pinned to
     * the stale literal time.
     */
    public function test_directed_slot_claim_visit_shifts_by_the_start_time_delta(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:00:00', 'Asia/Damascus'));

        [, $staff, $template] = $this->clinicWithThursdayTemplate();
        $future = $this->sessionFor($template, '2026-10-01');

        // Position 1, booked at the literal clock time 09:00 — the session's
        // own opening slot at booking time — via a directed slot claim.
        $directed = Visit::factory()
            ->forSession($future)
            ->state([
                'sort_key' => 1000,
                'requested_slot_time' => Carbon::parse('2026-10-01 09:00:00', 'Asia/Damascus')->utc(),
            ])
            ->create();

        // Position 2, booked with no requested time (ordinary forward search).
        $forwardSearch = Visit::factory()->forSession($future)->create();

        $this->authenticate($staff);

        $this->patchJson("/api/v1/staff/schedule-templates/{$template->id}", [
            'day_of_week' => 'thursday',
            'start_time' => '09:30',
            'end_time' => '13:30',
            'max_patients' => 4,
            'advance_booking_quota' => 2,
        ])->assertOk();

        $this->assertSame(
            '2026-10-01 09:30:00',
            $directed->fresh()->requested_slot_time->tz('Asia/Damascus')->toDateTimeString(),
            'Stored requested_slot_time must shift by the same +30min delta as the session start_time.',
        );

        $directedExpected = app(ExpectedTimeResolver::class)
            ->forVisit($directed->fresh(['sessionVisit.clinic']));
        $forwardExpected = app(ExpectedTimeResolver::class)
            ->forVisit($forwardSearch->fresh(['sessionVisit.clinic']));

        $this->assertSame(
            '2026-10-01T09:30:00+03:00',
            $directedExpected->tz('Asia/Damascus')->toIso8601String(),
            'Directed-slot-claim visit expected to move with the new session start_time (09:00 + 30min delta).',
        );

        $this->assertSame(
            '2026-10-01T10:00:00+03:00',
            $forwardExpected->tz('Asia/Damascus')->toIso8601String(),
            'Forward-search visit expected to move with the new session start_time (09:30 + 1 x 30min).',
        );
    }

    /**
     * Spec §8.3.2 item 10 — a vacated place's literal time is part of its
     * baseline (§12.2a), so it moves with the template start like every live
     * visit's, in the same pass. The record keeps its key and holds no number.
     */
    public function test_a_vacated_places_literal_time_shifts_with_the_template_start(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:00:00', 'Asia/Damascus'));

        [, $staff, $template] = $this->clinicWithThursdayTemplate();
        $future = $this->sessionFor($template, '2026-10-01');

        $vacated = Visit::factory()
            ->forSession($future)
            ->state([
                'sort_key' => 1000,
                'requested_slot_time' => Carbon::parse('2026-10-01 09:00:00', 'Asia/Damascus')->utc(),
                'status' => 'cancelled',
                'cancellation_reason' => 'test',
            ])
            ->create();

        $this->authenticate($staff);

        $this->patchJson("/api/v1/staff/schedule-templates/{$template->id}", [
            'day_of_week' => 'thursday',
            'start_time' => '09:30',
            'end_time' => '13:30',
            'max_patients' => 4,
            'advance_booking_quota' => 2,
        ])->assertOk();

        $vacated = $vacated->fresh();

        $this->assertSame(
            '2026-10-01 09:30:00',
            $vacated->requested_slot_time->tz('Asia/Damascus')->toDateTimeString(),
        );
        $this->assertSame('cancelled', $vacated->status);
        $this->assertSame(1000, $vacated->sort_key);
        $this->assertNull($vacated->queue_number);
    }

    public function test_requested_slot_time_visit_is_postponed_when_the_shifted_slot_no_longer_fits(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:00:00', 'Asia/Damascus'));

        [, $staff, $template] = $this->clinicWithThursdayTemplate();
        $future = $this->sessionFor($template, '2026-10-01');

        // Booked near the end of the original 09:00-13:00 window.
        $directed = Visit::factory()
            ->forSession($future)
            ->state([
                'sort_key' => 1000,
                'requested_slot_time' => Carbon::parse('2026-10-01 09:45:00', 'Asia/Damascus')->utc(),
            ])
            ->create();

        $this->authenticate($staff);

        // start_time pushed +30min (09:00 -> 09:30) while the session is also
        // drastically shortened (end_time 13:00 -> 10:00). The shifted slot
        // (09:45 + 30min = 10:15) lands at/after the new end_time, so it can
        // no longer fit and must be postponed rather than persisted out of window.
        $response = $this->patchJson("/api/v1/staff/schedule-templates/{$template->id}", [
            'day_of_week' => 'thursday',
            'start_time' => '09:30',
            'end_time' => '10:00',
            'max_patients' => 1,
            'advance_booking_quota' => 1,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.schedule_template_cascade.appointments_postponed', 1);

        $directed = $directed->fresh();
        $replacement = Visit::query()
            ->where('session_visit_id', $future->id)
            ->where('clinic_patient_id', $directed->clinic_patient_id)
            ->where('status', 'booked')
            ->firstOrFail();

        $this->assertSame('cancelled', $directed->status);
        $this->assertNotSame($directed->queue_number, $replacement->queue_number);
        // The postponed-away visit's own historical requested_slot_time is
        // never rewritten — only a "still fits" visit's is shifted.
        $this->assertSame(
            '2026-10-01 09:45:00',
            $directed->requested_slot_time->tz('Asia/Damascus')->toDateTimeString(),
        );
    }

    public function test_requested_slot_time_visit_in_todays_session_is_untouched(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:00:00', 'Asia/Damascus'));

        [, $staff, $template] = $this->clinicWithThursdayTemplate();
        $today = $this->sessionFor($template, '2026-09-24');

        $directed = Visit::factory()
            ->forSession($today)
            ->state([
                'sort_key' => 1000,
                'requested_slot_time' => Carbon::parse('2026-09-24 09:00:00', 'Asia/Damascus')->utc(),
            ])
            ->create();

        $this->authenticate($staff);

        $this->patchJson("/api/v1/staff/schedule-templates/{$template->id}", [
            'day_of_week' => 'thursday',
            'start_time' => '09:30',
            'end_time' => '13:30',
            'max_patients' => 4,
            'advance_booking_quota' => 2,
        ])->assertOk();

        $this->assertSessionSnapshot($today->fresh(), '09:00:00', '13:00:00', 4, 2);
        $this->assertSame(
            '2026-09-24 09:00:00',
            $directed->fresh()->requested_slot_time->tz('Asia/Damascus')->toDateTimeString(),
            "Today's session is entirely excluded from the cascade — its requested_slot_time must not shift.",
        );
    }

    /**
     * The delta shift is the only mechanism that may move a requested_slot_time
     * visit's Expected Time earlier, and only because assertEarlierMovementAllowed()
     * already permits it for a strictly-future session (Spec §12.6's sole
     * cascade exception) — this is not a separate bypass of that guard.
     */
    public function test_delta_shifted_requested_slot_time_visit_may_move_earlier_under_the_existing_future_session_guard(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:00:00', 'Asia/Damascus'));

        [, $staff, $template] = $this->clinicWithThursdayTemplate();
        $future = $this->sessionFor($template, '2026-10-01');

        $directed = Visit::factory()
            ->forSession($future)
            ->state([
                'sort_key' => 1000,
                'requested_slot_time' => Carbon::parse('2026-10-01 09:00:00', 'Asia/Damascus')->utc(),
            ])
            ->create();

        $this->authenticate($staff);

        // start_time moved 30min earlier (09:00 -> 08:30).
        $response = $this->patchJson("/api/v1/staff/schedule-templates/{$template->id}", [
            'day_of_week' => 'thursday',
            'start_time' => '08:30',
            'end_time' => '12:30',
            'max_patients' => 4,
            'advance_booking_quota' => 2,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.schedule_template_cascade.appointments_postponed', 0)
            ->assertJsonPath('data.schedule_template_cascade.appointments_delayed', 1);

        $this->assertSame(
            '2026-10-01 08:30:00',
            $directed->fresh()->requested_slot_time->tz('Asia/Damascus')->toDateTimeString(),
        );

        $directedExpected = app(ExpectedTimeResolver::class)
            ->forVisit($directed->fresh(['sessionVisit.clinic']));

        $this->assertSame('2026-10-01T08:30:00+03:00', $directedExpected->tz('Asia/Damascus')->toIso8601String());
    }

    public function test_cross_clinic_template_update_is_rejected_before_any_cascade(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:00:00', 'Asia/Damascus'));

        [, , $template] = $this->clinicWithThursdayTemplate();
        $otherStaff = ClinicStaff::factory()->create(['role' => 'secretary', 'status' => 'active']);

        $this->authenticate($otherStaff);

        $this->patchJson("/api/v1/staff/schedule-templates/{$template->id}", [
            'day_of_week' => 'thursday',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'max_patients' => 3,
            'advance_booking_quota' => 1,
        ])->assertForbidden();

        $this->assertDatabaseHas('schedule_templates', [
            'id' => $template->id,
            'start_time' => '09:00:00',
            'max_patients' => 4,
        ]);
    }

    /**
     * @return array{Clinic, ClinicStaff, ScheduleTemplate}
     */
    private function clinicWithThursdayTemplate(): array
    {
        $clinic = Clinic::factory()->create([
            'timezone' => 'Asia/Damascus',
            'standard_appointment_duration_minutes' => 30,
        ]);
        $staff = ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'doctor_id' => $clinic->doctor_id,
            'role' => 'secretary',
            'status' => 'active',
        ]);
        $template = ScheduleTemplate::factory()
            ->forClinic($clinic)
            ->onDay('thursday')
            ->between('09:00:00', '13:00:00')
            ->withCapacity(4, 2)
            ->create();

        return [$clinic, $staff, $template];
    }

    private function sessionFor(ScheduleTemplate $template, string $date): SessionVisit
    {
        return SessionVisit::factory()
            ->fromTemplate($template)
            ->onDate($date)
            ->state(['consultation_duration_minutes' => 30])
            ->create();
    }

    private function authenticate(ClinicStaff $staff): void
    {
        Auth::forgetGuards();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'template-cascade-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function assertSessionSnapshot(
        SessionVisit $session,
        string $start,
        string $end,
        int $maxPatients,
        ?int $advanceQuota,
    ): void {
        $this->assertSame($start, (string) $session->start_time);
        $this->assertSame($end, (string) $session->end_time);
        $this->assertSame($maxPatients, (int) $session->max_patients);
        $this->assertSame($advanceQuota, $session->advance_booking_quota === null ? null : (int) $session->advance_booking_quota);
    }
}
