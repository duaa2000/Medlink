<?php

namespace App\Services\Deletion;

use App\Enums\DeletionMode;
use App\Models\ClinicStaff;
use App\Models\Notification;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Deleting one clinic-staff account. Appointments the member booked are kept —
 * only their link to the member goes — so the clinic's queue is untouched.
 */
class ClinicStaffDeletionService
{
    public function __construct(
        private readonly StaffAccessRevoker $access,
        private readonly DeletionLog $log,
    ) {}

    public function delete(ClinicStaff $staff, DeletionMode $mode, User $actor): void
    {
        DB::transaction(function () use ($staff, $mode, $actor): void {
            $locked = ClinicStaff::query()->lockForUpdate()->find($staff->id);

            // Already gone: a double click or a replayed call is a no-op.
            if ($locked === null) {
                return;
            }

            $pass = DeletionPass::begin($mode);

            $this->access->revokeAllFor([$locked->id], $mode);

            if ($mode->isPermanent()) {
                $this->detachFromRecords($locked->id, $pass);
            }

            $pass->remove(ClinicStaff::query()->whereKey($locked->id));

            $this->log->record('clinic_staff', $locked->id, $mode, $actor, []);
        }, 3);
    }

    public function impactOf(ClinicStaff $staff): DeletionImpact
    {
        return new DeletionImpact([
            'Staff account' => 1,
            'Signed-in devices' => PersonalAccessToken::query()
                ->where('tokenable_type', $staff->getMorphClass())
                ->where('tokenable_id', $staff->id)
                ->count(),
        ]);
    }

    /**
     * The schema would null these on a physical delete; done explicitly so the
     * outcome never depends on a foreign-key action. A notification addressed to
     * the member is removed rather than nulled: with no recipient left it would
     * be a row that breaks the "exactly one recipient" rule of the ledger.
     */
    private function detachFromRecords(int $staffId, DeletionPass $pass): void
    {
        Visit::query()->withTrashed()
            ->where('booked_by_staff_id', $staffId)
            ->update(['booked_by_staff_id' => null]);

        $pass->remove(Notification::query()->where('clinic_staff_id', $staffId));
    }
}
