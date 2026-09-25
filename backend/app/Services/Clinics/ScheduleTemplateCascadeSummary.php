<?php

namespace App\Services\Clinics;

final class ScheduleTemplateCascadeSummary
{
    public function __construct(
        public int $sessionsAffected = 0,
        public int $appointmentsAffected = 0,
        public int $appointmentsDelayed = 0,
        public int $appointmentsPostponed = 0,
    ) {}

    /**
     * @return array{sessions_affected: int, appointments_affected: int, appointments_delayed: int, appointments_postponed: int}
     */
    public function toArray(): array
    {
        return [
            'sessions_affected' => $this->sessionsAffected,
            'appointments_affected' => $this->appointmentsAffected,
            'appointments_delayed' => $this->appointmentsDelayed,
            'appointments_postponed' => $this->appointmentsPostponed,
        ];
    }
}
