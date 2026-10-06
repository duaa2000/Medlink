<?php

namespace Tests\Feature\Notifications;

use App\Enums\NotificationPurpose;
use App\Events\SessionLifecycleChanged;
use App\Events\VisitPostponed;
use App\Jobs\SendFcmNotification;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Notification;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Booking\BookingRequest;
use App\Services\Booking\BookingService;
use App\Services\Sessions\PostponementRequest;
use App\Services\Sessions\PostponementService;
use App\Services\Sessions\SessionLifecycleService;
use App\Services\Visits\VisitStatusService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §2 / §3.3 — that real domain actions, driven
 * through the same Services production traffic uses, raise the notifications
 * the catalogue promises.
 *
 * Listeners run for real; only the queue is faked, so these assert the whole
 * path from a committed domain outcome to a claimed `notifications` row.
 */
class NotificationTriggerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function openSessionTomorrow(array $overrides = []): SessionVisit
    {
        $clinic = Clinic::factory()->create(['status' => 'active']);

        return SessionVisit::factory()->create(array_merge([
            'clinic_id' => $clinic->id,
            'session_date' => Carbon::today($clinic->timezone)->addDay()->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 8,
            'advance_booking_quota' => 8,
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

    private function book(SessionVisit $session, ?Patient $patient = null, ?ClinicStaff $staff = null): Visit
    {
        return app(BookingService::class)->create(new BookingRequest(
            sessionVisitId: (int) $session->id,
            patient: $patient ?? Patient::factory()->create(),
            attendeeName: null,
            bookedByStaff: $staff,
        ));
    }

    /**
     * @return array<int, Notification>
     */
    private function notificationsOf(NotificationPurpose $purpose): array
    {
        return Notification::query()->where('purpose', $purpose->value)->get()->all();
    }

    /** P2 */
    public function test_a_booking_confirms_to_the_patient(): void
    {
        $session = $this->openSessionTomorrow();
        $patient = Patient::factory()->create();

        $visit = $this->book($session, $patient);

        $confirmations = $this->notificationsOf(NotificationPurpose::BookingConfirmation);

        $this->assertCount(1, $confirmations);
        $this->assertSame($patient->id, $confirmations[0]->patient_id);
        $this->assertSame($visit->id, $confirmations[0]->visit_id);
        Queue::assertPushed(SendFcmNotification::class);
    }

    /**
     * P2 — same rationale as the cancellation notice: the doctor's name and
     * the visit's own attendee let the patient tell which appointment this
     * confirmation is for.
     */
    public function test_a_booking_confirmation_names_the_doctor_and_the_attendee(): void
    {
        $session = $this->openSessionTomorrow();
        $patient = Patient::factory()->create();
        $visit = app(BookingService::class)->create(new BookingRequest(
            sessionVisitId: (int) $session->id,
            patient: $patient,
            attendeeName: 'سارة أحمد',
            bookedByStaff: null,
        ));

        Queue::assertPushed(SendFcmNotification::class, function (SendFcmNotification $job) use ($visit, $session) {
            return $job->data['type'] === 'booking_confirmation'
                && $job->data['visit_id'] === (string) $visit->id
                && $job->data['doctor_name'] === $session->clinic->doctor->full_name
                && $job->data['attendee_name'] === 'سارة أحمد';
        });
    }

    /**
     * P2 — the confirmation belongs to whoever the appointment is for, not to
     * whoever typed it in.
     */
    public function test_a_staff_entered_booking_still_confirms_to_the_patient(): void
    {
        $session = $this->openSessionTomorrow();
        $staff = $this->secretaryFor($session);
        $patient = Patient::factory()->create();

        $this->book($session, $patient, $staff);

        $confirmations = $this->notificationsOf(NotificationPurpose::BookingConfirmation);

        $this->assertCount(1, $confirmations);
        $this->assertSame($patient->id, $confirmations[0]->patient_id);
    }

    /** P7 + S3 */
    public function test_a_patient_cancellation_notifies_both_the_patient_and_the_clinic(): void
    {
        $session = $this->openSessionTomorrow();
        $staff = $this->secretaryFor($session);
        $patient = Patient::factory()->create();
        $visit = $this->book($session, $patient);

        app(VisitStatusService::class)->cancelByPatient($visit, 'changed my mind', Carbon::now());

        $toPatient = $this->notificationsOf(NotificationPurpose::Cancellation);
        $toStaff = $this->notificationsOf(NotificationPurpose::StaffPatientCancelled);

        $this->assertCount(1, $toPatient);
        $this->assertSame($patient->id, $toPatient[0]->patient_id);

        $this->assertCount(1, $toStaff);
        $this->assertSame($staff->id, $toStaff[0]->clinic_staff_id);
        $this->assertNull($toStaff[0]->patient_id);
    }

    /**
     * P7/P8 — the FCM payload must let the patient tell which appointment was
     * cancelled: the doctor's name (public clinic-directory information, same
     * policy as the postponement notice) and the visit's own attendee, which
     * is not necessarily the account holder (family bookings).
     */
    public function test_a_cancellation_notice_names_the_doctor_and_the_attendee(): void
    {
        $session = $this->openSessionTomorrow();
        $patient = Patient::factory()->create();
        $visit = app(BookingService::class)->create(new BookingRequest(
            sessionVisitId: (int) $session->id,
            patient: $patient,
            attendeeName: 'سارة أحمد',
            bookedByStaff: null,
        ));

        app(VisitStatusService::class)->cancelByPatient($visit, null, Carbon::now());

        Queue::assertPushed(SendFcmNotification::class, function (SendFcmNotification $job) use ($visit, $session) {
            return $job->data['type'] === 'cancellation'
                && $job->data['visit_id'] === (string) $visit->id
                && $job->data['doctor_name'] === $session->clinic->doctor->full_name
                && $job->data['attendee_name'] === 'سارة أحمد';
        });
    }

    /** P8 — a staff cancellation tells the patient, and does not alert the clinic to itself. */
    public function test_a_staff_cancellation_notifies_the_patient_only(): void
    {
        $session = $this->openSessionTomorrow();
        $staff = $this->secretaryFor($session);
        $patient = Patient::factory()->create();
        $visit = $this->book($session, $patient);

        app(VisitStatusService::class)->cancelByStaff($visit, $staff, 'doctor unavailable', Carbon::now());

        $this->assertCount(1, $this->notificationsOf(NotificationPurpose::Cancellation));
        $this->assertCount(0, $this->notificationsOf(NotificationPurpose::StaffPatientCancelled));
    }

    /** The reason is optional: a staff cancellation without one still tells the patient. */
    public function test_a_staff_cancellation_without_a_reason_still_notifies_the_patient(): void
    {
        $session = $this->openSessionTomorrow();
        $staff = $this->secretaryFor($session);
        $visit = $this->book($session, Patient::factory()->create());

        $cancelled = app(VisitStatusService::class)->cancelByStaff($visit, $staff, null, Carbon::now());

        $this->assertSame('cancelled', $cancelled->status);
        $this->assertNull($cancelled->cancellation_reason);
        $this->assertCount(1, $this->notificationsOf(NotificationPurpose::Cancellation));
        $this->assertCount(0, $this->notificationsOf(NotificationPurpose::StaffPatientCancelled));
    }

    /**
     * S3 — every secretary gets their own copy, so a clinic with two does not
     * have one silently deduplicated away.
     */
    public function test_each_secretary_receives_their_own_copy(): void
    {
        $session = $this->openSessionTomorrow();
        $first = $this->secretaryFor($session);
        $second = $this->secretaryFor($session);
        $visit = $this->book($session);

        app(VisitStatusService::class)->cancelByPatient($visit, null, Carbon::now());

        $recipients = collect($this->notificationsOf(NotificationPurpose::StaffPatientCancelled))
            ->pluck('clinic_staff_id')
            ->all();

        $this->assertEqualsCanonicalizing([$first->id, $second->id], $recipients);
    }

    /**
     * S1–S4 fall back to the doctor when a clinic has no secretary, so a
     * single-handed clinic is still told.
     */
    public function test_a_clinic_with_no_secretary_alerts_the_doctor(): void
    {
        $session = $this->openSessionTomorrow();
        $doctor = ClinicStaff::factory()->create([
            'clinic_id' => $session->clinic_id,
            'doctor_id' => $session->clinic->doctor_id,
            'role' => 'doctor',
        ]);
        $visit = $this->book($session);

        app(VisitStatusService::class)->cancelByPatient($visit, null, Carbon::now());

        $toStaff = $this->notificationsOf(NotificationPurpose::StaffPatientCancelled);

        $this->assertCount(1, $toStaff);
        $this->assertSame($doctor->id, $toStaff[0]->clinic_staff_id);
    }

    /** S4 — the clinic is told once the session fills up. */
    public function test_reaching_capacity_alerts_the_clinic(): void
    {
        $session = $this->openSessionTomorrow(['max_patients' => 2, 'advance_booking_quota' => 2]);
        $staff = $this->secretaryFor($session);

        $this->book($session);
        $this->assertCount(0, $this->notificationsOf(NotificationPurpose::StaffCapacityReached));

        $this->book($session);

        $alerts = $this->notificationsOf(NotificationPurpose::StaffCapacityReached);

        $this->assertCount(1, $alerts);
        $this->assertSame($staff->id, $alerts[0]->clinic_staff_id);
    }

    /**
     * P6 — cancelling the day reaches exactly the patients who were still
     * waiting, which is only knowable because the event carries them (§2.3).
     */
    public function test_cancelling_the_day_sends_an_urgent_notice_to_stranded_patients(): void
    {
        $session = $this->openSessionTomorrow();
        $staff = $this->secretaryFor($session);

        $waiting = Patient::factory()->create();
        $alsoWaiting = Patient::factory()->create();
        $this->book($session, $waiting);
        $this->book($session, $alsoWaiting);

        app(SessionLifecycleService::class)->cancelDay($session->fresh(), $staff, 'doctor ill');

        $notices = $this->notificationsOf(NotificationPurpose::EmergencyNotice);

        $this->assertEqualsCanonicalizing(
            [$waiting->id, $alsoWaiting->id],
            collect($notices)->pluck('patient_id')->all(),
        );
    }

    /**
     * The precision §2.3 exists for: somebody who had already cancelled is not
     * told the clinic cancelled their appointment.
     */
    public function test_a_patient_who_already_cancelled_gets_no_urgent_notice(): void
    {
        $session = $this->openSessionTomorrow();
        $staff = $this->secretaryFor($session);

        $gone = Patient::factory()->create();
        $waiting = Patient::factory()->create();
        $goneVisit = $this->book($session, $gone);
        $this->book($session, $waiting);

        app(VisitStatusService::class)->cancelByPatient($goneVisit, null, Carbon::now());
        app(SessionLifecycleService::class)->cancelDay($session->fresh(), $staff, 'doctor ill');

        $notified = collect($this->notificationsOf(NotificationPurpose::EmergencyNotice))
            ->pluck('patient_id')
            ->all();

        $this->assertSame([$waiting->id], $notified);
    }

    /**
     * Puts real delay on a real session and announces it through the real
     * event, which is what SessionLifecycleService does on resume.
     *
     * The delay is set directly rather than accrued by starting a late session:
     * that would need a same-day session, and booking into one drags in the
     * clinic's Daily-window configuration, which has nothing to do with what
     * these two tests are about.
     */
    private function announceDelay(SessionVisit $session, int $minutes): void
    {
        $session->forceFill(['accumulated_delay_seconds' => $minutes * 60])->save();

        event(new SessionLifecycleChanged($session->fresh(), 'resumed'));
    }

    /**
     * P5 — 40 minutes of delay is one completed 30-minute step, so every
     * patient still waiting is told exactly once.
     */
    public function test_accumulated_delay_notifies_each_waiting_patient(): void
    {
        $session = $this->openSessionTomorrow();

        $first = Patient::factory()->create();
        $second = Patient::factory()->create();
        $this->book($session, $first);
        $this->book($session, $second);

        $this->announceDelay($session, 40);

        $notices = $this->notificationsOf(NotificationPurpose::QueueUpdate);

        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            collect($notices)->pluck('patient_id')->all(),
        );
    }

    /**
     * P5 — below a full 30-minute step there is nothing worth announcing.
     */
    public function test_a_small_delay_notifies_nobody(): void
    {
        $session = $this->openSessionTomorrow();
        $this->book($session);

        $this->announceDelay($session, 10);

        $this->assertCount(0, $this->notificationsOf(NotificationPurpose::QueueUpdate));
    }

    /**
     * P5's bucket rule: re-announcing the same delay adds nothing, while
     * crossing into the next 30-minute step notifies again.
     */
    public function test_a_patient_is_told_once_per_thirty_minute_step(): void
    {
        $session = $this->openSessionTomorrow();
        $this->book($session);

        $this->announceDelay($session, 35);
        $this->announceDelay($session, 45);
        $this->assertCount(1, $this->notificationsOf(NotificationPurpose::QueueUpdate));

        $this->announceDelay($session, 65);
        $this->assertCount(2, $this->notificationsOf(NotificationPurpose::QueueUpdate));
    }

    /**
     * Every notification raised by a domain action is queued, never sent
     * inline — the booking request must not wait on Firebase.
     */
    public function test_no_notification_is_delivered_inside_the_request(): void
    {
        $session = $this->openSessionTomorrow();
        $this->secretaryFor($session);

        $this->book($session);

        Queue::assertPushed(SendFcmNotification::class);

        foreach (Notification::query()->get() as $notification) {
            $this->assertNull($notification->sent_at);
        }
    }

    /**
     * A booking that is rolled back must leave no notification behind — the
     * listeners run after commit, so there is nothing to compensate for.
     */
    public function test_a_failed_booking_raises_nothing(): void
    {
        $session = $this->openSessionTomorrow(['status' => 'cancelled']);

        try {
            $this->book($session);
        } catch (\Throwable) {
            // The refusal itself is covered by the booking tests.
        }

        $this->assertSame(0, Notification::query()->count());
        Queue::assertNothingPushed();
    }

    /**
     * P9 / S5 — a same-day postponement notifies both the postponed patient
     * and the clinic, and the payload carries the doctor's name (public
     * clinic-directory information) but never the patient's own name.
     */
    public function test_a_same_day_postponement_notifies_the_patient_and_the_clinic(): void
    {
        $session = $this->openSessionTomorrow();
        $staff = $this->secretaryFor($session);
        $patient = Patient::factory()->create();
        $visit = $this->book($session, $patient);

        app(PostponementService::class)->postpone(new PostponementRequest(
            sourceSessionId: (int) $session->id,
            mode: PostponementRequest::MODE_SINGLE,
            staff: $staff,
            visitId: (int) $visit->id,
            targetTime: '11:00',
            confirm: true,
            // 11:00 is past the last position of this duty, so the placement
            // differs from the request and must be confirmed (Spec §8.4a).
            confirmScheduleDrift: true,
        ), CarbonImmutable::now());

        $toPatient = $this->notificationsOf(NotificationPurpose::Postponement);
        $toStaff = $this->notificationsOf(NotificationPurpose::StaffPostponement);

        $this->assertCount(1, $toPatient);
        $this->assertSame($patient->id, $toPatient[0]->patient_id);

        $this->assertCount(1, $toStaff);
        $this->assertSame($staff->id, $toStaff[0]->clinic_staff_id);

        Queue::assertPushed(SendFcmNotification::class, function (SendFcmNotification $job) use ($session): bool {
            if ($job->data['type'] !== 'postponement') {
                return true;
            }

            $this->assertSame('0', $job->data['is_different_day']);
            $this->assertSame($session->clinic->doctor->full_name, $job->data['doctor_name']);
            $this->assertArrayNotHasKey('patient_name', $job->data);
            $this->assertArrayNotHasKey('attendee_name', $job->data);

            return true;
        });
    }

    /**
     * P9 / S5 — a different-day postponement is the same notice, with
     * `is_different_day` telling a client the two apart, not a separate type.
     */
    public function test_a_different_day_postponement_notifies_the_patient_and_the_clinic(): void
    {
        $session = $this->openSessionTomorrow();
        $laterSession = SessionVisit::factory()->create([
            'clinic_id' => $session->clinic_id,
            'session_date' => Carbon::today($session->clinic->timezone)->addDays(3)->toDateString(),
            'start_time' => $session->start_time,
            'end_time' => $session->end_time,
            'status' => 'open',
            'max_patients' => 8,
            'advance_booking_quota' => 8,
            'consultation_duration_minutes' => 15,
        ]);
        $staff = $this->secretaryFor($session);
        $patient = Patient::factory()->create();
        $visit = $this->book($session, $patient);

        app(PostponementService::class)->postpone(new PostponementRequest(
            sourceSessionId: (int) $session->id,
            mode: PostponementRequest::MODE_SINGLE,
            staff: $staff,
            visitId: (int) $visit->id,
            targetSessionId: (int) $laterSession->id,
            confirm: true,
        ), CarbonImmutable::now());

        $this->assertCount(1, $this->notificationsOf(NotificationPurpose::Postponement));
        $this->assertCount(1, $this->notificationsOf(NotificationPurpose::StaffPostponement));

        Queue::assertPushed(SendFcmNotification::class, function (SendFcmNotification $job): bool {
            if ($job->data['type'] !== 'postponement') {
                return true;
            }

            $this->assertSame('1', $job->data['is_different_day']);

            return true;
        });
    }

    /**
     * A same-day postponement's replacement visit still fires the ordinary P2
     * booking confirmation (VisitChanged('booked', ...) does not distinguish a
     * postponement's replacement from an ordinary new booking) — confirmed as
     * the intended behaviour rather than something to suppress. This pins that
     * decision down as a regression test.
     */
    public function test_a_same_day_postponement_still_confirms_the_replacement_booking(): void
    {
        $session = $this->openSessionTomorrow();
        $staff = $this->secretaryFor($session);
        $visit = $this->book($session);

        app(PostponementService::class)->postpone(new PostponementRequest(
            sourceSessionId: (int) $session->id,
            mode: PostponementRequest::MODE_SINGLE,
            staff: $staff,
            visitId: (int) $visit->id,
            targetTime: '11:00',
            confirm: true,
            // 11:00 is past the last position of this duty, so the placement
            // differs from the request and must be confirmed (Spec §8.4a).
            confirmScheduleDrift: true,
        ), CarbonImmutable::now());

        $this->assertCount(2, $this->notificationsOf(NotificationPurpose::BookingConfirmation));
        $this->assertCount(1, $this->notificationsOf(NotificationPurpose::Postponement));
    }

    /**
     * P9/S5 dedupe — the same VisitPostponed fact raised twice (a retried
     * listener, an overlapping queue tick) must not double-notify either
     * recipient, matching every other type's dedupe-by-insert discipline.
     */
    public function test_a_postponement_notice_is_not_duplicated_on_a_repeated_event(): void
    {
        $session = $this->openSessionTomorrow();
        $this->secretaryFor($session);
        $patient = Patient::factory()->create();
        $visit = $this->book($session, $patient);

        $source = $visit->fresh(['clinicPatient']);
        $newVisit = Visit::factory()->forSession($session)->create();
        $newVisit->clinicPatient()->associate($visit->clinicPatient)->save();
        $newVisit = $newVisit->fresh(['clinicPatient.patient', 'clinic.doctor']);

        event(new VisitPostponed($source, $newVisit, false, null));
        event(new VisitPostponed($source, $newVisit, false, null));

        $this->assertCount(1, $this->notificationsOf(NotificationPurpose::Postponement));
        $this->assertCount(1, $this->notificationsOf(NotificationPurpose::StaffPostponement));
    }
}
