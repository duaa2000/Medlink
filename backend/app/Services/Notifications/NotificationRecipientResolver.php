<?php

namespace App\Services\Notifications;

use App\Models\ClinicStaff;
use Illuminate\Support\Collection;

/**
 * Decides which staff members receive a staff-facing notification
 * (NOTIFICATION_SYSTEM_PLAN.md §2.2, S1–S4).
 *
 * The rule lives here once rather than in each of the four listeners and jobs
 * that need it: secretaries are the operational audience for every staff-facing
 * notice in the catalogue, and the doctor is the fallback for a clinic that has
 * none — a single-handed clinic must still be told its session has not started.
 *
 * Both roles are ordinary `clinic_staff` rows, so neither branch needs any
 * special modelling; the fallback is a different `role` value, not a different
 * kind of recipient.
 */
class NotificationRecipientResolver
{
    /**
     * Staff to notify for something that happened at $clinicId.
     *
     * Returns every active secretary, or every active doctor when the clinic has
     * no active secretary. An empty collection is a legitimate answer — a clinic
     * with no active staff at all has nobody to tell — and callers treat it as
     * "nothing to send", never as an error.
     *
     * @return Collection<int, ClinicStaff>
     */
    public function staffForClinic(int $clinicId): Collection
    {
        $secretaries = $this->activeStaffWithRole($clinicId, 'secretary');

        return $secretaries->isNotEmpty()
            ? $secretaries
            : $this->activeStaffWithRole($clinicId, 'doctor');
    }

    /**
     * @return Collection<int, ClinicStaff>
     */
    private function activeStaffWithRole(int $clinicId, string $role): Collection
    {
        // `status` and soft-deletion are independent facts: a suspended
        // employee's row is not deleted, and a deleted one keeps its last
        // status. Both must exclude a recipient, so both are checked — the
        // SoftDeletes global scope covers the second.
        return ClinicStaff::query()
            ->where('clinic_id', $clinicId)
            ->where('role', $role)
            ->where('status', 'active')
            ->get();
    }
}
