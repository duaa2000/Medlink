<?php

namespace Tests\Feature\Notifications;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPurpose;
use App\Enums\NotificationStatus;
use App\Enums\NotificationType;
use App\Jobs\SendFcmNotification;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Notification;
use App\Models\Patient;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Tests\TestCase;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §3.1–§3.3 — the dispatcher's contract: config
 * decides the channel, the ledger deduplicates, and delivery is always queued.
 */
class NotificationDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function dispatcher(): NotificationDispatcher
    {
        return app(NotificationDispatcher::class);
    }

    private function patientContext(): array
    {
        return ['clinic_id' => Clinic::factory()->create()->id];
    }

    public function test_dispatch_queues_delivery_rather_than_sending_inline(): void
    {
        Queue::fake();

        $patient = Patient::factory()->create();

        $this->dispatcher()->dispatch(
            NotificationType::BookingConfirmation,
            $patient,
            'key-queued',
            ['visit_id' => '1'],
            $this->patientContext(),
        );

        Queue::assertPushed(SendFcmNotification::class, 1);
    }

    public function test_dispatch_records_a_pending_notification_row(): void
    {
        Queue::fake();

        $patient = Patient::factory()->create();
        $context = $this->patientContext();

        $this->dispatcher()->dispatch(
            NotificationType::BookingConfirmation,
            $patient,
            'key-row',
            ['visit_id' => '1'],
            $context,
        );

        $notification = Notification::query()->sole();

        $this->assertSame($patient->id, $notification->patient_id);
        $this->assertNull($notification->clinic_staff_id);
        $this->assertSame(NotificationPurpose::BookingConfirmation, $notification->purpose);
        $this->assertSame(NotificationChannel::Fcm, $notification->channel);
        $this->assertSame(NotificationStatus::Pending, $notification->status);
        $this->assertSame('key-row', $notification->dedupe_key);
    }

    /**
     * The deduplication guarantee: the same key never sends twice, however many
     * times the trigger fires.
     */
    public function test_the_same_dedupe_key_is_only_ever_dispatched_once(): void
    {
        Queue::fake();

        $patient = Patient::factory()->create();
        $context = $this->patientContext();

        foreach (range(1, 4) as $ignored) {
            $this->dispatcher()->dispatch(
                NotificationType::DelayNotice,
                $patient,
                'delay:session=1:bucket=1',
                ['session_id' => '1'],
                $context,
            );
        }

        Queue::assertPushed(SendFcmNotification::class, 1);
        $this->assertSame(1, Notification::query()->count());
    }

    public function test_different_buckets_are_separate_notifications(): void
    {
        Queue::fake();

        $patient = Patient::factory()->create();
        $context = $this->patientContext();

        foreach ([1, 2, 3] as $bucket) {
            $this->dispatcher()->dispatch(
                NotificationType::DelayNotice,
                $patient,
                NotificationDedupeKey::delayNotice($patient, 1, $bucket),
                ['session_id' => '1'],
                $context,
            );
        }

        Queue::assertPushed(SendFcmNotification::class, 3);
    }

    /**
     * §2.1 P7/P8 — a patient's own cancellation and a staff cancellation of the
     * same visit are distinct notices and must not deduplicate into one.
     */
    public function test_cancellation_keys_distinguish_the_actor(): void
    {
        $patient = Patient::factory()->create();

        $this->assertNotSame(
            NotificationDedupeKey::cancellation($patient, 7, 'patient'),
            NotificationDedupeKey::cancellation($patient, 7, 'staff'),
        );
    }

    /**
     * Two recipients of the same staff notice each get their own row — without
     * the recipient in the key, the second secretary would be dropped.
     */
    public function test_two_staff_recipients_each_get_their_own_notification(): void
    {
        Queue::fake();

        $clinic = Clinic::factory()->create();
        $first = ClinicStaff::factory()->create(['clinic_id' => $clinic->id, 'doctor_id' => $clinic->doctor_id, 'role' => 'secretary']);
        $second = ClinicStaff::factory()->create(['clinic_id' => $clinic->id, 'doctor_id' => $clinic->doctor_id, 'role' => 'secretary']);

        foreach ([$first, $second] as $staff) {
            $this->dispatcher()->dispatch(
                NotificationType::StaffCapacityReached,
                $staff,
                NotificationDedupeKey::capacityReached($staff, 3, 20),
                ['session_id' => '3'],
                ['clinic_id' => (int) $clinic->id],
            );
        }

        Queue::assertPushed(SendFcmNotification::class, 2);
        $this->assertSame(2, Notification::query()->count());
    }

    public function test_a_staff_facing_notification_is_filed_against_the_staff_column(): void
    {
        Queue::fake();

        $staff = ClinicStaff::factory()->create();

        $this->dispatcher()->dispatch(
            NotificationType::StaffCapacityReached,
            $staff,
            'staff-key',
            ['session_id' => '1'],
            ['clinic_id' => (int) $staff->clinic_id],
        );

        $notification = Notification::query()->sole();

        $this->assertSame($staff->id, $notification->clinic_staff_id);
        $this->assertNull($notification->patient_id);
    }

    /**
     * A miswired listener must fail loudly rather than file a staff alert
     * against a patient.
     */
    public function test_a_staff_type_refuses_a_patient_recipient(): void
    {
        $this->expectException(LogicException::class);

        app(NotificationLedger::class)->claim(
            NotificationType::StaffCapacityReached,
            Patient::factory()->create(),
            NotificationChannel::Fcm,
            'mismatched',
            ['clinic_id' => (int) Clinic::factory()->create()->id],
        );
    }

    public function test_a_patient_type_refuses_a_staff_recipient(): void
    {
        $this->expectException(LogicException::class);

        app(NotificationLedger::class)->claim(
            NotificationType::BookingConfirmation,
            ClinicStaff::factory()->create(),
            NotificationChannel::Fcm,
            'mismatched-2',
            ['clinic_id' => (int) Clinic::factory()->create()->id],
        );
    }

    /**
     * §7.2 — with no type mapped to SMS, no job for it can ever be queued.
     */
    public function test_no_sms_delivery_is_queued_for_any_type(): void
    {
        Queue::fake();

        $patient = Patient::factory()->create();
        $context = $this->patientContext();
        $key = 0;

        foreach (NotificationType::cases() as $type) {
            if ($type->isStaffFacing()) {
                continue;
            }

            $this->dispatcher()->dispatch($type, $patient, 'k'.$key++, [], $context);
        }

        foreach (Notification::query()->get() as $notification) {
            $this->assertSame(NotificationChannel::Fcm, $notification->channel);
        }
    }
}
