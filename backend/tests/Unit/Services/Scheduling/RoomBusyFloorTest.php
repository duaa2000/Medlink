<?php

namespace Tests\Unit\Services\Scheduling;

use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\OutOfQueueConsultation;
use App\Services\Scheduling\RankState;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec v11 §12.2a — a patient examined out of turn occupies the room
 * without occupying a place.
 *
 * Pure; no database and no ambient clock. Every case uses a session planned
 * 09:00 with 15-minute consultations, so position `p` owns nominal time
 * `09:00 + (p-1) * 15min`, and the consultation under test starts 09:20 and
 * therefore holds the doctor until 09:35.
 */
class RoomBusyFloorTest extends TestCase
{
    private ExpectedTimeCalculator $calculator;

    private CarbonImmutable $plannedStart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new ExpectedTimeCalculator;
        $this->plannedStart = CarbonImmutable::parse('2026-10-05 09:00:00');
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-10-05 {$time}");
    }

    private function waiting(int $position): RankState
    {
        return new RankState(slotPosition: $position, isCompleted: false, endedAt: null, isInProgress: false, hasOpenOccupant: true);
    }

    private function hole(int $position): RankState
    {
        return new RankState(slotPosition: $position, isCompleted: false, endedAt: null, isInProgress: false);
    }

    private function completed(int $position, string $endedAt): RankState
    {
        return new RankState(
            slotPosition: $position,
            isCompleted: true,
            endedAt: $this->at($endedAt),
            isInProgress: false,
            hasOpenOccupant: false,
        );
    }

    private function inRoom(string $startedAt): OutOfQueueConsultation
    {
        return new OutOfQueueConsultation($this->at($startedAt), null, true);
    }

    private function finished(string $startedAt, string $endedAt): OutOfQueueConsultation
    {
        return new OutOfQueueConsultation($this->at($startedAt), $this->at($endedAt), false);
    }

    /**
     * @param  list<RankState>  $ranks
     * @return list<string>
     */
    private function starts(array $ranks, ?CarbonImmutable $busyUntil, string $now = '09:20:00'): array
    {
        $timeline = $this->calculator->cascadingTimeline(
            $this->plannedStart,
            15,
            0,
            $ranks,
            $this->at($now),
            null,
            $busyUntil,
        );

        return array_map(static fn (CarbonImmutable $start): string => $start->format('H:i'), $timeline['starts']);
    }

    // ------------------------------------------------------- roomBusyUntil()

    public function test_nothing_out_of_the_queue_means_the_room_is_never_held(): void
    {
        $this->assertNull($this->calculator->roomBusyUntil([], 15, $this->at('09:20:00')));
    }

    public function test_a_consultation_in_the_room_holds_it_for_one_duration(): void
    {
        $until = $this->calculator->roomBusyUntil([$this->inRoom('09:20:00')], 15, $this->at('09:25:00'));

        $this->assertSame('09:35', $until->format('H:i'));
    }

    public function test_a_consultation_that_overruns_holds_the_room_until_now(): void
    {
        $until = $this->calculator->roomBusyUntil([$this->inRoom('09:20:00')], 15, $this->at('09:41:00'));

        $this->assertSame('09:41', $until->format('H:i'));
    }

    public function test_a_quick_consultation_still_holds_the_room_for_a_full_duration(): void
    {
        // Ended after 7 minutes. Letting the floor fall back to 09:27 would show
        // patients who were told 09:35 an earlier time (Spec §12.6).
        $until = $this->calculator->roomBusyUntil([$this->finished('09:20:00', '09:27:00')], 15, $this->at('09:50:00'));

        $this->assertSame('09:35', $until->format('H:i'));
    }

    public function test_a_long_consultation_that_has_ended_holds_the_room_until_it_ended(): void
    {
        $until = $this->calculator->roomBusyUntil([$this->finished('09:20:00', '09:48:00')], 15, $this->at('10:00:00'));

        $this->assertSame('09:48', $until->format('H:i'));
    }

    public function test_the_latest_of_several_consultations_wins(): void
    {
        $until = $this->calculator->roomBusyUntil(
            [$this->finished('09:20:00', '09:30:00'), $this->inRoom('09:40:00')],
            15,
            $this->at('09:45:00'),
        );

        $this->assertSame('09:55', $until->format('H:i'));
    }

    // -------------------------------------------- the cascade with the floor

    /**
     * The approved reference case: p1 done, p2 did not attend, p3 and p4 wait,
     * p5 is examined at 09:20 (the room is busy until 09:35), p6 was never
     * booked, p7 and p8 wait.
     *
     * @return list<RankState>
     */
    private function referenceQueue(): array
    {
        return [
            $this->completed(1, '09:12:00'),
            $this->hole(2),
            $this->waiting(3),
            $this->waiting(4),
            $this->hole(5), // the place p5 released
            $this->waiting(7),
            $this->waiting(8),
        ];
    }

    public function test_waiting_patients_whose_slot_overlaps_the_consultation_are_pushed(): void
    {
        $starts = $this->starts($this->referenceQueue(), $this->at('09:35:00'));

        $this->assertSame('09:35', $starts[2], 'p3 (09:30) overlaps the consultation');
        $this->assertSame('09:50', $starts[3], 'p4 follows p3 straight on');
    }

    public function test_the_released_place_passes_the_lateness_on_and_keeps_a_duration(): void
    {
        $starts = $this->starts($this->referenceQueue(), $this->at('09:35:00'));

        $this->assertSame('10:05', $starts[4]);
    }

    public function test_an_unclaimed_position_absorbs_the_lateness_and_stops_the_cascade(): void
    {
        $starts = $this->starts($this->referenceQueue(), $this->at('09:35:00'));

        $this->assertSame('10:30', $starts[5], 'p7 sits after the empty p6 and keeps its time');
        $this->assertSame('10:45', $starts[6], 'nothing behind it moves');
    }

    public function test_without_a_gap_the_lateness_runs_to_the_end_of_the_chain(): void
    {
        $packed = [
            $this->completed(1, '09:12:00'),
            $this->hole(2),
            $this->waiting(3),
            $this->waiting(4),
            $this->hole(5),
            $this->waiting(6),
            $this->waiting(7),
            $this->waiting(8),
        ];

        $this->assertSame(
            ['09:00', '09:15', '09:35', '09:50', '10:05', '10:20', '10:35', '10:50'],
            $this->starts($packed, $this->at('09:35:00')),
        );
    }

    public function test_a_patient_whose_slot_is_after_the_consultation_is_not_moved(): void
    {
        // Examined 09:20, busy until 09:35: p5's slot (10:00) is long after.
        $starts = $this->starts([$this->waiting(5), $this->waiting(6)], $this->at('09:35:00'));

        $this->assertSame(['10:00', '10:15'], $starts);
    }

    public function test_a_hole_is_not_held_back_by_the_room_being_busy(): void
    {
        // p2 did not attend. The doctor being busy until 09:35 cannot make an
        // empty place start at 09:35 and hold a duration after it — that would
        // push p3 to 09:50 although it could be seen at 09:35.
        $starts = $this->starts([$this->hole(2), $this->waiting(3)], $this->at('09:35:00'));

        $this->assertSame('09:15', $starts[0]);
        $this->assertSame('09:35', $starts[1]);
    }

    public function test_the_patient_in_the_room_after_the_consultation_is_not_started_earlier(): void
    {
        $inProgress = new RankState(slotPosition: 3, isCompleted: false, endedAt: null, isInProgress: true, hasOpenOccupant: true);

        $this->assertSame(['09:35'], $this->starts([$inProgress], $this->at('09:35:00'), '09:36:00'));
    }

    public function test_a_completed_rank_is_not_floored_and_its_end_restarts_the_chain(): void
    {
        $starts = $this->starts([$this->completed(1, '09:12:00'), $this->waiting(2)], $this->at('09:35:00'));

        $this->assertSame('09:35', $starts[1]);
    }

    public function test_no_consultation_outside_the_queue_changes_nothing(): void
    {
        $ranks = $this->referenceQueue();

        $this->assertSame($this->starts($ranks, null), $this->starts($ranks, null));
        $this->assertSame(
            ['09:00', '09:15', '09:30', '09:45', '10:00', '10:30', '10:45'],
            $this->starts($ranks, null),
        );
    }

    public function test_a_time_never_moves_earlier_as_the_consultation_goes_on(): void
    {
        $queue = $this->referenceQueue();
        $consultation = [$this->inRoom('09:20:00')];

        $previous = null;

        foreach (['09:20:00', '09:30:00', '09:36:00', '09:50:00', '10:10:00'] as $now) {
            $busyUntil = $this->calculator->roomBusyUntil($consultation, 15, $this->at($now));
            $timeline = $this->calculator->cascadingTimeline(
                $this->plannedStart,
                15,
                0,
                $queue,
                $this->at($now),
                null,
                $busyUntil,
            )['starts'];

            if ($previous !== null) {
                foreach ($timeline as $index => $start) {
                    $this->assertFalse(
                        $start->lessThan($previous[$index]),
                        "rank {$index} moved earlier at {$now}",
                    );
                }
            }

            $previous = $timeline;
        }
    }

    public function test_a_rank_with_no_open_occupant_defaults_to_not_being_held(): void
    {
        $rank = new RankState(slotPosition: 1, isCompleted: false, endedAt: null, isInProgress: false);

        $this->assertFalse($rank->hasOpenOccupant);
    }
}
