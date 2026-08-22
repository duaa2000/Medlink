<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\Visit;
use App\Policies\Concerns\ScopesToClinic;
use Illuminate\Contracts\Auth\Authenticatable;

class VisitPolicy
{
    use ScopesToClinic;

    public function view(Authenticatable $user, Visit $visit): bool
    {
        if ($user instanceof Patient) {
            return $this->patientOwns($user, $visit);
        }

        return $this->staffBelongsToClinic($user, $visit->clinic_id);
    }

    /**
     * Whether cancelling is permitted at all.
     *
     * Only the current status is decided here. What a cancellation *frees* —
     * Advance capacity before the appointment day, an operational gap on the day
     * itself (Scheduling Spec §11) — is a domain rule and lives in the service.
     */
    public function cancel(Authenticatable $user, Visit $visit): bool
    {
        if ($user instanceof Patient) {
            return $this->patientOwns($user, $visit);
        }

        return $this->staffBelongsToClinic($user, $visit->clinic_id);
    }

    /**
     * Driving the queue is staff work. A patient may never move an appointment
     * to called / in_progress / completed / no_show / deferred.
     */
    public function updateStatus(Authenticatable $user, Visit $visit): bool
    {
        return $this->staffBelongsToClinic($user, $visit->clinic_id);
    }

    /**
     * Booking creation.
     *
     * Denied unconditionally. Creating a booking requires the unassigned
     * `queue_number` state (Scheduling Spec §5) and an internal ordering key
     * (§8.2), both of which need schema work that the specification explicitly
     * excludes (§19), plus the idempotency-key contract that is still UNRESOLVED
     * (§20 item 3). No route exposes this; the ability is present and denied so
     * the deferral is explicit rather than an omission.
     */
    public function create(Authenticatable $user): bool
    {
        return false;
    }

    private function patientOwns(Patient $patient, Visit $visit): bool
    {
        return $visit->clinicPatient?->patient_id === $patient->id;
    }
}
