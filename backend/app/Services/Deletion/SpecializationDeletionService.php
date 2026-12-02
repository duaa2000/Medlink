<?php

namespace App\Services\Deletion;

use App\Enums\DeletionMode;
use App\Models\Doctor;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a specialization never deletes its doctors: they stay and simply have
 * no specialization any more — what the schema's `ON DELETE SET NULL` expresses.
 *
 * Soft deletion does not fire that foreign-key action, so the detach is explicit.
 * It also covers doctors that are themselves trashed, otherwise restoring one of
 * them would point at a specialization that no longer exists.
 */
class SpecializationDeletionService
{
    public function __construct(private readonly DeletionLog $log) {}

    public function delete(Specialization $specialization, DeletionMode $mode, User $actor): void
    {
        DB::transaction(function () use ($specialization, $mode, $actor): void {
            $locked = Specialization::query()->lockForUpdate()->find($specialization->id);

            // Already gone: a double click or a replayed call is a no-op.
            if ($locked === null) {
                return;
            }

            $pass = DeletionPass::begin($mode);

            $detached = Doctor::query()
                ->withTrashed()
                ->where('specialization_id', $locked->id)
                ->update(['specialization_id' => null]);

            $pass->remove(Specialization::query()->whereKey($locked->id));

            $this->log->record('specialization', $locked->id, $mode, $actor, ['doctors_detached' => $detached]);
        }, 3);
    }

    public function impactOf(Specialization $specialization): DeletionImpact
    {
        return new DeletionImpact([
            'Doctors who will have no specialization' => Doctor::query()
                ->where('specialization_id', $specialization->id)
                ->count(),
        ]);
    }
}
