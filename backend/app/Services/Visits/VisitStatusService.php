<?php

namespace App\Services\Visits;

use App\Exceptions\Booking\CancellationNotAllowedException;
use App\Exceptions\Booking\InvalidStatusTransitionException;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Sessions\SessionDelayService;
use App\Services\Sessions\SessionLifecycleService;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Appointment status transitions and cancellation.
 *
 * Two invariants hold across every operation here, and both are load-bearing:
 *
 *  - No transition ever changes a queue number, anyone's or its own
 *    (Scheduling Spec §3 rule 5, §11).
 *  - Nothing is pulled forward. Cancelling or marking a no-show frees clock time
 *    but advances nobody (§11, §13). Completing a consultation may add to the
 *    session's delay, never subtract from it, so this service can only ever push
 *    later times later.
 */
class VisitStatusService
{
    public function __construct(
        private readonly SessionLifecycleService $sessions,
        private readonly SessionSchedule $schedule,
        private readonly SessionDelayService $delay,
        private readonly ExpectedTimeCalculator $expectedTime,
    ) {}

    /**
     * Reachable statuses, keyed by current status.
     *
     * `deferred` means "turn passed, patient present and waiting" (Spec §10) —
     * a late patient keeps their number and is never auto-moved or auto-marked a
     * no-show. It is reachable from called/in_progress and can return to
     * in_progress when staff choose to consult them.
     *
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        'booked' => ['called', 'no_show', 'deferred'],
        'called' => ['in_progress', 'no_show', 'deferred'],
        'in_progress' => ['completed', 'deferred'],
        'deferred' => ['called', 'in_progress', 'no_show'],
        'completed' => [],
        'no_show' => [],
        'cancelled' => [],
    ];

    public function updateStatus(Visit $visit, string $status): Visit
    {
        return DB::transaction(function () use ($visit, $status) {
            $locked = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            $current = $locked->status;

            if (! in_array($status, self::TRANSITIONS[$current] ?? [], true)) {
                throw InvalidStatusTransitionException::between($current, $status);
            }

            $locked->update([
                'status' => $status,
                ...$this->timestampsFor($status, $locked),
            ]);

            // Spec §12.2 — a finished consultation is the primary delay signal,
            // and the only one needed for the ordinary case.
            if ($status === 'completed') {
                $this->accumulateSlip($locked->fresh());
            }

            // A status change is the only thing that can leave a session with
            // nothing left to work, so this is where completion is evaluated.
            // Inside the same transaction, so the appointment write and the
            // session write either both land or neither does.
            $this->sessions->completeIfFinished($locked->sessionVisit);

            return $locked->fresh();
        });
    }

    /**
     * Patient-initiated cancellation. Only an appointment still waiting may be
     * cancelled by the patient; once staff have called them it is a clinic
     * decision.
     */
    public function cancelByPatient(Visit $visit, ?string $reason, Carbon $now): Visit
    {
        return $this->cancel($visit, $reason, $now, allowedFrom: ['booked']);
    }

    /**
     * Staff cancellation. A reason is required by the Form Request so the action
     * is attributable.
     */
    public function cancelByStaff(Visit $visit, ClinicStaff $staff, string $reason, Carbon $now): Visit
    {
        return $this->cancel($visit, $reason, $now, allowedFrom: ['booked', 'called', 'deferred', 'no_show']);
    }

    /**
     * Whether the cancellation happened on the appointment day itself.
     *
     * Booking Policy §13/§14 and Spec §11: cancelling before the day frees
     * Advance capacity; cancelling on the day does not reopen it, leaving an
     * operational gap staff may fill with a patient who is physically present.
     *
     * Capacity is derived from live counts rather than stored, so no write is
     * needed to express either case — but the distinction is surfaced to the
     * client, which is why it is computed here rather than inferred by the caller.
     */
    public function cancelledOnAppointmentDay(Visit $visit, Carbon $now): bool
    {
        $sessionDate = $visit->sessionVisit?->session_date;

        if ($sessionDate === null) {
            return false;
        }

        return substr((string) $sessionDate, 0, 10) === $now->toDateString();
    }

    /**
     * @param  list<string>  $allowedFrom
     */
    private function cancel(Visit $visit, ?string $reason, Carbon $now, array $allowedFrom): Visit
    {
        return DB::transaction(function () use ($visit, $reason, $allowedFrom) {
            $locked = Visit::query()->lockForUpdate()->findOrFail($visit->id);

            if (! in_array($locked->status, $allowedFrom, true)) {
                throw CancellationNotAllowedException::forStatus($locked->status);
            }

            // A status change, never a soft delete. The row keeps its
            // queue_number, so the visible sequence legitimately has a gap and
            // nobody behind is renumbered.
            $locked->update([
                'status' => 'cancelled',
                'cancellation_reason' => $reason,
            ]);

            // Cancelling the last outstanding appointment finishes the session
            // just as completing it would.
            $this->sessions->completeIfFinished($locked->sessionVisit);

            return $locked->fresh();
        });
    }

    /**
     * @return array<string, Carbon>
     */
    /**
     * Spec §12.2/§12.3 — compare a finished consultation against the end time
     * the schedule assumed for it, and add any overrun to the session's `Δ`.
     *
     * Skipped when the appointment has no internal ordering key: without one it
     * has no rank, so there is no assumed end to compare against. That is the
     * state of every appointment until booking creation starts writing
     * `sort_key`; guessing a rank from `queue_number` would make a derived value
     * authoritative for ordering, which §12.7 rule 7 forbids outright.
     */
    private function accumulateSlip(Visit $visit): void
    {
        $session = $visit->sessionVisit;

        if ($session === null || $visit->sort_key === null || $visit->ended_at === null) {
            return;
        }

        $orderedKeys = $session->visits()
            ->whereNotNull('sort_key')
            ->orderBy('sort_key')
            ->pluck('sort_key')
            ->map(static fn ($key): int => (int) $key)
            ->all();

        $rank = $this->expectedTime->rankOf($orderedKeys, (int) $visit->sort_key);

        if ($rank === null) {
            return;
        }

        $assumedEnd = $this->expectedTime->assumedEndFor(
            $this->schedule->plannedStartAt(
                (string) $session->session_date,
                (string) $session->start_time,
                $session->clinic?->timezone,
            ),
            $this->durationFor($session),
            (int) $session->accumulated_delay_seconds,
            $rank,
        );

        $this->sessions->accumulateDelay($session, $this->delay->slipSeconds(
            $assumedEnd,
            CarbonImmutable::parse($visit->ended_at),
        ));
    }

    /**
     * The session's frozen consultation duration (Spec §12.1), falling back to
     * the clinic's current setting for sessions materialized before that
     * snapshot existed.
     */
    private function durationFor(SessionVisit $session): int
    {
        return (int) ($session->consultation_duration_minutes
            ?? $session->clinic?->standard_appointment_duration_minutes
            ?? 15);
    }

    private function timestampsFor(string $status, Visit $visit): array
    {
        return match ($status) {
            'called' => $visit->called_at ? [] : ['called_at' => now()],
            'in_progress' => $visit->started_at ? [] : ['started_at' => now()],
            'completed' => ['ended_at' => now()],
            default => [],
        };
    }
}
