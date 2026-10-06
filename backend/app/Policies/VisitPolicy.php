<?php

namespace App\Policies;

use App\Models\Clinic;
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
     * to in_progress / completed / no_show / deferred, or (legacy rows only) called.
     */
    public function updateStatus(Authenticatable $user, Visit $visit): bool
    {
        return $this->staffBelongsToClinic($user, $visit->clinic_id);
    }

    /**
     * Making a visit the session's current patient. Same clinic-scope rule as
     * updateStatus(); kept as its own ability because it is reached through a
     * different endpoint with its own session-wide invariant.
     */
    public function examineNow(Authenticatable $user, Visit $visit): bool
    {
        return $this->staffBelongsToClinic($user, $visit->clinic_id);
    }

    /**
     * Booking creation.
     *
     * Both actors may create a booking; what differs is the rules applied to it,
     * not the permission to try. A patient books for themselves at a clinic they
     * can see, and staff book for anyone at their own clinic.
     *
     * Clinic scope for staff is checked here. A patient carries no clinic, so
     * their reachability is settled by the clinic's own visibility and by the
     * session they name — `BookingService` resolves both under the session lock.
     */
    public function create(Authenticatable $user, ?Clinic $clinic = null): bool
    {
        if ($user instanceof Patient) {
            return true;
        }

        return $clinic !== null && $this->staffBelongsToClinic($user, $clinic->id);
    }

    /**
     * Correcting a mistyped phone/name on a visit, from the appointments
     * screen. Staff-only, same clinic-scope rule as updateStatus() — a patient
     * must never correct their own identity through this endpoint, since it
     * can relink a visit to a different patient's history.
     */
    public function correctIdentity(Authenticatable $user, Visit $visit): bool
    {
        return $this->staffBelongsToClinic($user, $visit->clinic_id);
    }

    /**
     * Deleting an appointment is a System Admin operation, done only from the
     * Filament panel (Scheduling Spec §11b). Admins never reach this method —
     * before() allows them — so what it states is the refusal of everyone else:
     * a patient or a clinic employee cancels, never deletes.
     *
     * It must exist. Laravel does not consult before() for an ability the policy
     * does not define, so without it an admin would be refused too.
     */
    public function delete(Authenticatable $user, Visit $visit): bool
    {
        return false;
    }

    public function deleteAny(Authenticatable $user): bool
    {
        return false;
    }

    private function patientOwns(Patient $patient, Visit $visit): bool
    {
        return $visit->clinicPatient?->patient_id === $patient->id;
    }
}
