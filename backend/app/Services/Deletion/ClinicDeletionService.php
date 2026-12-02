<?php

namespace App\Services\Deletion;

use App\Enums\DeletionMode;
use App\Enums\VisitStatus;
use App\Models\AdjustmentAffectedVisit;
use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\IdempotencyKey;
use App\Models\Notification;
use App\Models\ScheduleTemplate;
use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a clinic deletes everything that belongs to it: its sessions and
 * appointments, working hours, staff accounts, patient records and settings.
 *
 * Filament's stock delete would soft-delete the clinic row alone — a soft delete
 * fires none of the foreign-key cascades — leaving orphaned sessions, live staff
 * logins and appointments that still count everywhere. So the cascade is written
 * out here, leaf first, one set-based statement per table, whatever the amount of
 * data. The schema's own `ON DELETE` rules are only the safety net: the order
 * never relies on them (the appointment → patient-record link is RESTRICT, so
 * appointments must go before patient records).
 *
 * Patients are never deleted. A patient is global and may belong to other
 * clinics; only their link to this clinic goes.
 *
 * Locks: the clinic row, then every session of the clinic in ascending id. The
 * booking, status, postponement and lifecycle writes lock a session first and
 * never the clinic, so there is no lock cycle with them: one that began first
 * finishes first, and one that begins afterwards finds the session gone.
 */
class ClinicDeletionService
{
    public function __construct(
        private readonly StaffAccessRevoker $access,
        private readonly DeletionLog $log,
    ) {}

    public function delete(Clinic $clinic, DeletionMode $mode, User $actor): void
    {
        DB::transaction(function () use ($clinic, $mode, $actor): void {
            $locked = Clinic::query()->lockForUpdate()->find($clinic->id);

            // Already gone: a double click or a replayed call is a no-op and
            // never rewrites the timestamp of the first deletion.
            if ($locked === null) {
                return;
            }

            $tally = $this->tally($locked->id);

            $this->cascade($locked, DeletionPass::begin($mode));

            $this->log->record('clinic', $locked->id, $mode, $actor, $tally);
        }, 3);
    }

    /**
     * The cascade itself, for a caller that already holds the clinic's row lock
     * inside its own transaction (the doctor deletion removes several clinics in
     * one).
     */
    public function cascade(Clinic $lockedClinic, DeletionPass $pass): void
    {
        $clinicId = $lockedClinic->id;

        // Waits for any booking or status change already running on a session of
        // this clinic. Ascending id, so two deletions cannot deadlock each other.
        SessionVisit::query()->withTrashed()
            ->where('clinic_id', $clinicId)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        $sessionIds = SessionVisit::query()->withTrashed()->where('clinic_id', $clinicId)->select('id');
        $visitIds = Visit::query()->withTrashed()->where('clinic_id', $clinicId)->select('id');

        $pass->remove(AdjustmentAffectedVisit::query()->where(
            fn ($query) => $query
                ->whereIn('visit_id', $visitIds)
                ->orWhereIn('session_adjustment_id', SessionAdjustment::query()->withTrashed()->whereIn('session_visit_id', $sessionIds)->select('id')),
        ));
        $pass->remove(SessionAdjustment::query()->whereIn('session_visit_id', $sessionIds));
        $pass->remove(Notification::query()->where('clinic_id', $clinicId));
        $pass->remove(Visit::query()->where('clinic_id', $clinicId));
        $pass->remove(SessionVisit::query()->where('clinic_id', $clinicId));
        $pass->remove(ScheduleTemplate::query()->where('clinic_id', $clinicId));
        $pass->remove(ClinicPatient::query()->where('clinic_id', $clinicId));

        // Ephemeral replay protection with no soft delete: removed in both modes.
        IdempotencyKey::query()->where('clinic_id', $clinicId)->delete();

        $this->access->revokeAllFor(
            ClinicStaff::query()->withTrashed()->where('clinic_id', $clinicId)->pluck('id')->all(),
            $pass->mode,
        );
        $pass->remove(ClinicStaff::query()->where('clinic_id', $clinicId));

        $pass->remove(Clinic::query()->whereKey($clinicId));
    }

    public function impactOf(Clinic $clinic): DeletionImpact
    {
        $tally = $this->tally($clinic->id);

        $warnings = [];

        if ($tally['running_sessions'] > 0) {
            $warnings[] = sprintf('%d %s running right now.', $tally['running_sessions'], $tally['running_sessions'] === 1 ? 'session is' : 'sessions are');
        }

        if ($tally['patients_in_the_room'] > 0) {
            $warnings[] = sprintf('%d %s in the room right now.', $tally['patients_in_the_room'], $tally['patients_in_the_room'] === 1 ? 'patient is' : 'patients are');
        }

        if ($tally['active_appointments'] > 0) {
            $warnings[] = sprintf(
                '%d active %s will disappear. Their patients are not notified.',
                $tally['active_appointments'],
                $tally['active_appointments'] === 1 ? 'appointment' : 'appointments',
            );
        }

        return new DeletionImpact([
            'Sessions' => $tally['sessions'],
            'Appointments' => $tally['appointments'],
            'Working-hours entries' => $tally['working_hours'],
            'Staff accounts' => $tally['staff_accounts'],
            'Patient records (the patients themselves are kept)' => $tally['patient_records'],
        ], $warnings);
    }

    /**
     * Snake-case numbers, for both the modal (impactOf) and the log line.
     *
     * @return array<string, int>
     */
    private function tally(int $clinicId): array
    {
        $running = SessionVisit::query()
            ->where('clinic_id', $clinicId)
            ->whereIn('status', ['open', 'paused'])
            ->whereNotNull('actual_started_at')
            ->count();

        return [
            'sessions' => SessionVisit::query()->where('clinic_id', $clinicId)->count(),
            'running_sessions' => $running,
            'appointments' => Visit::query()->where('clinic_id', $clinicId)->count(),
            'active_appointments' => Visit::query()->where('clinic_id', $clinicId)->whereIn('status', VisitStatus::nonTerminal())->count(),
            'patients_in_the_room' => Visit::query()->where('clinic_id', $clinicId)->where('status', VisitStatus::InProgress->value)->count(),
            'working_hours' => ScheduleTemplate::query()->where('clinic_id', $clinicId)->count(),
            'staff_accounts' => ClinicStaff::query()->where('clinic_id', $clinicId)->count(),
            'patient_records' => ClinicPatient::query()->where('clinic_id', $clinicId)->count(),
        ];
    }
}
