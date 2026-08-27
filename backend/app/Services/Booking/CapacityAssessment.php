<?php

namespace App\Services\Booking;

/**
 * What a pending booking would do to a session's capacity (Spec §18).
 *
 * Carries both the current and the resulting figures because a clinic employee
 * deciding whether to exceed capacity needs both, and computing the difference
 * in the interface would put a domain rule in the presentation layer.
 */
final class CapacityAssessment
{
    public function __construct(
        public readonly int $maxPatients,
        public readonly int $currentActive,
        public readonly int $currentOverCapacity,
        public readonly int $resultingActive,
        public readonly int $resultingOverCapacity,
    ) {}

    /**
     * Whether this booking would take the session past its planned capacity.
     *
     * Note the strict comparison behind it: a booking landing *exactly* at
     * capacity is not over capacity (§18.3).
     */
    public function wouldExceed(): bool
    {
        return $this->resultingOverCapacity > 0;
    }

    /**
     * @return array{max_patients: int, current: array<string, int>, resulting: array<string, int>}
     */
    public function toArray(): array
    {
        return [
            'max_patients' => $this->maxPatients,
            'current' => [
                'active_booked_visits' => $this->currentActive,
                'over_capacity_count' => $this->currentOverCapacity,
            ],
            'resulting' => [
                'active_booked_visits' => $this->resultingActive,
                'over_capacity_count' => $this->resultingOverCapacity,
            ],
        ];
    }
}
