<?php

namespace App\Services\Clinics;

use App\Enums\BookingChannel;
use App\Enums\NotificationType;
use App\Enums\PlacementRoute;
use App\Enums\VisitStatus;
use App\Events\VisitPostponed;
use App\Models\AdjustmentAffectedVisit;
use App\Models\ClinicStaff;
use App\Models\ScheduleTemplate;
use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Realtime\RealtimeNotifier;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Scheduling\PlacementResult;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacement;
use App\Services\Scheduling\SessionPlacementBuilder;
use App\Services\Sessions\SessionSchedule;
use App\Services\Sessions\StrictFutureSessionGate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Propagates a template edit to its strictly-future generated sessions
 * (Scheduling Spec §6.3.2, 2026-09-24 amendment).
 *
 * When the propagated `start_time` differs from the session's prior value,
 * every non-terminal visit with a `requested_slot_time` (a directed slot
 * claim or gap insertion, Spec §12.2b) has that stored value shifted by the
 * same delta, so the appointment keeps its original intent instead of
 * staying pinned to the stale literal clock time (Spec §12.2b/§6.3.2
 * amendment, 2026-09-25). This is a narrow, single-trigger exception to
 * §12.2b's "requested_slot_time never changes once set" — nowhere else in
 * the codebase may write to an existing visit's `requested_slot_time`.
 */
class ScheduleTemplateCascadeService
{
    public function __construct(
        private readonly StrictFutureSessionGate $futureGate,
        private readonly RealtimeNotifier $realtime,
        private readonly SessionPlacementBuilder $placements,
        private readonly PositionClaimService $claim,
        private readonly ExpectedTimeCalculator $calculator,
        private readonly SessionSchedule $schedule,
        private readonly NotificationDispatcher $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $newSnapshot
     */
    public function propagate(
        ScheduleTemplate $template,
        array $newSnapshot,
        ClinicStaff $staff,
        ?CarbonImmutable $now = null,
    ): ScheduleTemplateCascadeSummary {
        $now ??= CarbonImmutable::now($template->clinic?->timezone ?: config('app.timezone'));
        $summary = new ScheduleTemplateCascadeSummary;
        $postCommit = [];

        $sessions = $this->matchingFutureSessions($template, $now);

        foreach ($sessions as $session) {
            $before = $this->realtime->snapshotExpectedTimes((int) $session->id);
            $sessionOldSnapshot = $this->snapshotForSession($session);

            $session->forceFill([
                'start_time' => $newSnapshot['start_time'],
                'end_time' => $newSnapshot['end_time'],
                'max_patients' => $newSnapshot['max_patients'],
                'advance_booking_quota' => $newSnapshot['advance_booking_quota'],
                'consultation_duration_minutes' => $newSnapshot['consultation_duration_minutes'],
            ])->save();

            $summary->sessionsAffected++;

            $session = $session->fresh(['clinic']);
            $postponed = $this->postponeVisitsWhoseOriginalSlotDisappeared(
                $session,
                $sessionOldSnapshot,
                $staff,
                $now,
                $summary,
                $postCommit,
            );

            $after = $this->activeExpectedTimesFor($session);
            $delayedChanges = $this->changedExistingAppointments($session, $before, $after, $postponed, $now);

            if ($delayedChanges !== []) {
                $summary->appointmentsDelayed += count($delayedChanges);
                $summary->appointmentsAffected += count($delayedChanges);
            }

            $postCommit[] = function () use ($session, $before, $delayedChanges): void {
                $this->realtime->queueMayHaveShifted($session, $before);
                $this->notifyScheduleChanges($delayedChanges);
            };
        }

        DB::afterCommit(static function () use ($postCommit): void {
            foreach ($postCommit as $callback) {
                $callback();
            }
        });

        return $summary;
    }

    /**
     * @return list<SessionVisit>
     */
    private function matchingFutureSessions(ScheduleTemplate $template, CarbonImmutable $now): array
    {
        return SessionVisit::query()
            ->where('clinic_id', $template->clinic_id)
            ->where('schedule_template_id', $template->id)
            ->orderBy('session_date')
            ->orderBy('start_time')
            ->lockForUpdate()
            ->with('clinic')
            ->get()
            ->filter(fn (SessionVisit $session): bool => $this->futureGate->allows($session, $now))
            ->filter(fn (SessionVisit $session): bool => $this->sessionWeekdayMatchesTemplate($session, $template))
            ->values()
            ->all();
    }

    private function sessionWeekdayMatchesTemplate(SessionVisit $session, ScheduleTemplate $template): bool
    {
        $timezone = $session->clinic?->timezone ?: config('app.timezone');
        $date = CarbonImmutable::parse(substr((string) $session->session_date, 0, 10), $timezone);

        return strtolower($date->englishDayOfWeek) === $template->day_of_week;
    }

    /**
     * @return array{start_time: string, end_time: string, max_patients: int, advance_booking_quota: int|null, consultation_duration_minutes: int}
     */
    private function snapshotForSession(SessionVisit $session): array
    {
        return [
            'start_time' => (string) $session->start_time,
            'end_time' => (string) $session->end_time,
            'max_patients' => (int) $session->max_patients,
            'advance_booking_quota' => $session->advance_booking_quota === null ? null : (int) $session->advance_booking_quota,
            'consultation_duration_minutes' => $session->consultationDurationMinutes(),
        ];
    }

    /**
     * @param  array<string, mixed>  $oldSnapshot
     * @param  list<callable(): void>  $postCommit
     * @return array<int, true> Source visit ids postponed away.
     */
    private function postponeVisitsWhoseOriginalSlotDisappeared(
        SessionVisit $session,
        array $oldSnapshot,
        ClinicStaff $staff,
        CarbonImmutable $now,
        ScheduleTemplateCascadeSummary $summary,
        array &$postCommit,
    ): array {
        $postponed = [];
        $startTimeDeltaSeconds = $this->startTimeDeltaSeconds($session, $oldSnapshot);

        $this->shiftVacatedBaselines($session, $startTimeDeltaSeconds);

        $visits = Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereIn('status', VisitStatus::nonTerminal())
            ->whereNotNull('sort_key')
            ->with(['clinicPatient.patient', 'sessionVisit.clinic', 'clinic.doctor'])
            ->orderBy('sort_key')
            ->get();

        foreach ($visits as $visit) {
            if ($visit->requested_slot_time !== null) {
                // Spec §6.3.2 amendment (2026-09-25) / §12.2b — the one narrow
                // trigger permitted to move an existing requested_slot_time: it
                // shifts by the same delta as the session's own start_time, so a
                // directed/gap-inserted appointment keeps its original intent
                // (e.g. "the session's opening slot") instead of staying pinned
                // to the stale literal clock time. No shift, no persisted
                // change: an unchanged start_time leaves this visit exactly as
                // originalSlotStillExists() would too.
                if ($startTimeDeltaSeconds === 0) {
                    continue;
                }

                $shifted = CarbonImmutable::parse($visit->requested_slot_time)->addSeconds($startTimeDeltaSeconds);

                if ($this->shiftedRequestedSlotStillFits($shifted, $session)) {
                    $visit->forceFill(['requested_slot_time' => $shifted->utc()])->save();

                    continue;
                }
            } elseif ($this->originalSlotStillExists($visit, $oldSnapshot, $session)) {
                continue;
            }

            $created = $this->postponeWithinSameFutureSession($visit, $session, $staff, $now);
            $expectedTime = $this->freshResolver()->forVisit($created->fresh(['sessionVisit.clinic']))?->toIso8601String();
            $postponed[(int) $visit->id] = true;
            $summary->appointmentsPostponed++;
            $summary->appointmentsAffected++;

            $postCommit[] = static function () use ($visit, $created, $expectedTime): void {
                event(new VisitPostponed($visit->fresh(['clinicPatient.patient']), $created->fresh(['clinicPatient.patient', 'clinic.doctor']), false, $expectedTime));
            };
        }

        return $postponed;
    }

    /**
     * Spec §6.3.2 amendment (2026-09-25), §8.3.2 — the same delta, for the same
     * reason, on the places cancelled or no-show visits left behind. A hole's
     * literal time is part of its baseline (§12.2a), so left alone it would keep
     * a place pinned to the old start after the template moved it.
     */
    private function shiftVacatedBaselines(SessionVisit $session, int $startTimeDeltaSeconds): void
    {
        if ($startTimeDeltaSeconds === 0) {
            return;
        }

        Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereIn('status', VisitStatus::vacating())
            ->whereNotNull('requested_slot_time')
            ->get()
            ->each(function (Visit $visit) use ($startTimeDeltaSeconds): void {
                $visit->forceFill([
                    'requested_slot_time' => CarbonImmutable::parse($visit->requested_slot_time)
                        ->addSeconds($startTimeDeltaSeconds)
                        ->utc(),
                ])->save();
            });
    }

    /**
     * @param  array<string, mixed>  $oldSnapshot
     */
    private function startTimeDeltaSeconds(SessionVisit $updatedSession, array $oldSnapshot): int
    {
        $timezone = $updatedSession->clinic?->timezone ?: config('app.timezone');
        $date = substr((string) $updatedSession->session_date, 0, 10);

        $oldStart = CarbonImmutable::parse($date.' '.$oldSnapshot['start_time'], $timezone);
        $newStart = CarbonImmutable::parse($date.' '.$updatedSession->start_time, $timezone);

        return $newStart->getTimestamp() - $oldStart->getTimestamp();
    }

    /**
     * Spec §6.3.2 amendment (2026-09-25) — the window test for a shifted
     * `requested_slot_time`, deliberately separate from originalSlotStillExists()'s
     * position-based arithmetic: a directed/gap-inserted appointment has no
     * forward-search nominal slot to re-derive from position, only its own
     * literal (now shifted) clock time to compare against the new end.
     */
    private function shiftedRequestedSlotStillFits(CarbonImmutable $shifted, SessionVisit $updatedSession): bool
    {
        $timezone = $updatedSession->clinic?->timezone ?: config('app.timezone');
        $date = substr((string) $updatedSession->session_date, 0, 10);
        $newEnd = CarbonImmutable::parse($date.' '.$updatedSession->end_time, $timezone);

        return $shifted->lessThan($newEnd);
    }

    /**
     * @param  array<string, mixed>  $oldSnapshot
     */
    private function originalSlotStillExists(Visit $visit, array $oldSnapshot, SessionVisit $updatedSession): bool
    {
        $position = $this->positionOf($visit);

        if ($position === null) {
            return true;
        }

        if ($position > (int) $updatedSession->max_patients) {
            return false;
        }

        $timezone = $updatedSession->clinic?->timezone ?: config('app.timezone');
        $date = substr((string) $updatedSession->session_date, 0, 10);
        $oldStart = CarbonImmutable::parse($date.' '.$oldSnapshot['start_time'], $timezone);
        $oldSlot = $oldStart->addMinutes(($position - 1) * (int) $oldSnapshot['consultation_duration_minutes']);
        $newEnd = CarbonImmutable::parse($date.' '.$updatedSession->end_time, $timezone);

        return $oldSlot->lessThan($newEnd);
    }

    private function postponeWithinSameFutureSession(
        Visit $visit,
        SessionVisit $session,
        ClinicStaff $staff,
        CarbonImmutable $now,
    ): Visit {
        $visit->update([
            'status' => VisitStatus::Cancelled->value,
            'cancellation_reason' => 'postponed',
        ]);

        $placement = $this->claim->claim(
            $this->placements->forSession($session->fresh()),
            $now,
            requestedTime: null,
            mayExtendBeyondMap: true,
            channel: BookingChannel::from((string) $visit->booking_channel),
        );

        if (! $placement->isPlaced()) {
            throw new RuntimeException('Unable to postpone a template-cascade appointment into the same future session.');
        }

        $created = Visit::query()->create([
            'clinic_id' => $visit->clinic_id,
            'session_visit_id' => $session->id,
            'clinic_patient_id' => $visit->clinic_patient_id,
            'queue_number' => $placement->queueNumber,
            'sort_key' => $placement->sortKey,
            'status' => VisitStatus::Booked->value,
            'booked_at' => $now,
            'requested_slot_time' => $this->requestedSlotTimeFor($session, $placement),
            'booked_by_staff_id' => $staff->id,
            'attendee_name' => $visit->attendee_name,
            'attendee_name_normalized' => $visit->attendee_name_normalized,
            'booking_channel' => $visit->booking_channel,
            'is_over_capacity' => $visit->is_over_capacity,
        ]);

        $adjustment = SessionAdjustment::query()->create([
            'session_visit_id' => $session->id,
            'action' => 'postpone_selected',
            'new_date' => substr((string) $session->session_date, 0, 10),
            'new_time' => null,
            'reason' => 'schedule_template_cascade',
            'occurred_at' => $now,
        ]);

        AdjustmentAffectedVisit::query()->create([
            'session_adjustment_id' => $adjustment->id,
            'visit_id' => $visit->id,
            'new_queue_number' => $created->queue_number,
            'new_session_visit_id' => $session->id,
        ]);

        return $created;
    }

    private function requestedSlotTimeFor(SessionVisit $session, PlacementResult $placement): ?CarbonImmutable
    {
        if ($placement->route !== PlacementRoute::DirectedSlotClaim || $placement->position === null) {
            return null;
        }

        return $this->placements->forSession($session)->nominalTimeFor((int) $placement->position)->utc();
    }

    /**
     * @param  array<int, array{patient_id: int, expected_time: ?string}>  $before
     * @param  array<int, array{patient_id: int, expected_time: ?string, session_id: int, clinic_id: int}>  $after
     * @param  array<int, true>  $postponed
     * @return list<array{visit_id: int, patient_id: int, session_id: int, clinic_id: int, expected_time: string}>
     */
    private function changedExistingAppointments(
        SessionVisit $session,
        array $before,
        array $after,
        array $postponed,
        CarbonImmutable $now,
    ): array {
        $changes = [];

        foreach ($after as $visitId => $state) {
            if (isset($postponed[$visitId])) {
                continue;
            }

            $previous = $before[$visitId]['expected_time'] ?? null;
            $current = $state['expected_time'];

            if ($current === null || $previous === $current) {
                continue;
            }

            $this->assertEarlierMovementAllowed($session, $previous, $current, $now);

            $changes[] = [
                'visit_id' => $visitId,
                'patient_id' => $state['patient_id'],
                'session_id' => $state['session_id'],
                'clinic_id' => $state['clinic_id'],
                'expected_time' => $current,
            ];
        }

        return $changes;
    }

    private function assertEarlierMovementAllowed(
        SessionVisit $session,
        ?string $previous,
        string $current,
        CarbonImmutable $now,
    ): void {
        if ($previous === null || CarbonImmutable::parse($current)->greaterThanOrEqualTo(CarbonImmutable::parse($previous))) {
            return;
        }

        if ($this->futureGate->allows($session, $now)) {
            return;
        }

        throw new RuntimeException('Template cascade attempted to move Expected Time earlier outside the strict future-session boundary.');
    }

    /**
     * @return array<int, array{patient_id: int, expected_time: ?string, session_id: int, clinic_id: int}>
     */
    private function activeExpectedTimesFor(SessionVisit $session): array
    {
        $resolver = $this->freshResolver();

        return Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereIn('status', VisitStatus::nonTerminal())
            ->with(['sessionVisit.clinic', 'clinicPatient'])
            ->get()
            ->filter(fn (Visit $visit): bool => $visit->clinicPatient !== null)
            ->mapWithKeys(fn (Visit $visit): array => [
                (int) $visit->id => [
                    'patient_id' => (int) $visit->clinicPatient->patient_id,
                    'expected_time' => $resolver->forVisit($visit)?->toIso8601String(),
                    'session_id' => (int) $session->id,
                    'clinic_id' => (int) $session->clinic_id,
                ],
            ])
            ->all();
    }

    /**
     * @param  list<array{visit_id: int, patient_id: int, session_id: int, clinic_id: int, expected_time: string}>  $changes
     */
    private function notifyScheduleChanges(array $changes): void
    {
        foreach ($changes as $change) {
            $visit = Visit::query()
                ->with('clinicPatient.patient')
                ->find($change['visit_id']);
            $patient = $visit?->clinicPatient?->patient;

            if ($patient === null) {
                continue;
            }

            $this->notifications->dispatch(
                NotificationType::ScheduleTemplateChange,
                $patient,
                NotificationDedupeKey::scheduleTemplateChange($patient, $change['visit_id'], $change['expected_time']),
                [
                    'visit_id' => (string) $change['visit_id'],
                    'session_id' => (string) $change['session_id'],
                    'clinic_id' => (string) $change['clinic_id'],
                    'expected_time' => $change['expected_time'],
                ],
                ['clinic_id' => $change['clinic_id'], 'visit_id' => $change['visit_id']],
            );
        }
    }

    private function positionOf(Visit $visit): ?int
    {
        $key = $visit->sort_key;

        if ($key === null || (int) $key % SessionPlacement::KEY_STEP !== 0) {
            return null;
        }

        return intdiv((int) $key, SessionPlacement::KEY_STEP);
    }

    private function freshResolver(): ExpectedTimeResolver
    {
        return new ExpectedTimeResolver($this->calculator, $this->schedule);
    }
}
