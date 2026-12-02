<?php

namespace Tests\Feature\Deletion;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPurpose;
use App\Enums\NotificationStatus;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Notification;
use App\Models\Patient;
use App\Models\Visit;

/**
 * Notification rows have no factory; every deletion test that needs one builds it
 * the same way, with exactly one recipient as the ledger requires.
 */
trait BuildsNotifications
{
    private function notification(Clinic $clinic, ?Patient $patient = null, ?ClinicStaff $staff = null, ?Visit $visit = null): Notification
    {
        return Notification::query()->create([
            'clinic_id' => $clinic->id,
            'patient_id' => $staff === null ? ($patient ?? Patient::factory()->create())->id : null,
            'clinic_staff_id' => $staff?->id,
            'visit_id' => $visit?->id,
            'purpose' => NotificationPurpose::BookingConfirmation,
            'channel' => NotificationChannel::Fcm,
            'status' => NotificationStatus::Sent,
            'dedupe_key' => 'deletion-test-'.uniqid('', true),
            'requested_at' => now(),
        ]);
    }
}
