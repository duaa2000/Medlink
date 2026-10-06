<?php

namespace App\Services\Deletion;

use App\Enums\DeletionMode;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a doctor deletes the doctor's clinics — a clinic cannot exist without
 * its doctor (`clinics.doctor_id` is NOT NULL, ON DELETE CASCADE) — each through
 * the full clinic cascade, and then any staff account still pointing at the
 * doctor. The specialization the doctor belonged to is untouched.
 *
 * Everything happens in one transaction: either the doctor and all of it go, or
 * nothing does.
 */
class DoctorDeletionService
{
    public function __construct(
        private readonly ClinicDeletionService $clinics,
        private readonly StaffAccessRevoker $access,
        private readonly DeletionLog $log,
    ) {}

    public function delete(Doctor $doctor, DeletionMode $mode, User $actor): void
    {
        DB::transaction(function () use ($doctor, $mode, $actor): void {
            $locked = Doctor::query()->lockForUpdate()->find($doctor->id);

            // Already gone: a double click or a replayed call is a no-op.
            if ($locked === null) {
                return;
            }

            $pass = DeletionPass::begin($mode);
            $clinicsRemoved = 0;

            // Trashed clinics included: a permanent deletion must leave none
            // behind, and a recoverable one finds nothing left to stamp.
            $clinicIds = Clinic::query()->withTrashed()->where('doctor_id', $locked->id)->orderBy('id')->pluck('id');

            foreach ($clinicIds as $clinicId) {
                $clinic = Clinic::query()->withTrashed()->lockForUpdate()->find($clinicId);

                if ($clinic !== null) {
                    $this->clinics->cascade($clinic, $pass);
                    $clinicsRemoved++;
                }
            }

            $this->access->revokeAllFor(
                ClinicStaff::query()->withTrashed()->where('doctor_id', $locked->id)->pluck('id')->all(),
                $mode,
            );
            $pass->remove(ClinicStaff::query()->where('doctor_id', $locked->id));

            $pass->remove(Doctor::query()->whereKey($locked->id));

            $this->log->record('doctor', $locked->id, $mode, $actor, ['clinics' => $clinicsRemoved]);
        }, 3);
    }

    public function impactOf(Doctor $doctor): DeletionImpact
    {
        $clinics = Clinic::query()->where('doctor_id', $doctor->id)->get(['id']);

        $sum = DeletionImpact::sum(
            $clinics->map(fn (Clinic $clinic): DeletionImpact => $this->clinics->impactOf($clinic))->all(),
        );

        return new DeletionImpact(['Clinics' => $clinics->count(), ...$sum->counts], $sum->warnings);
    }
}
