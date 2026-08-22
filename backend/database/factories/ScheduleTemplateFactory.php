<?php

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduleTemplate>
 *
 * Defaults are deliberately fixed rather than random: these values feed capacity
 * and availability assertions, and a randomised max_patients makes those tests
 * unreadable.
 */
class ScheduleTemplateFactory extends Factory
{
    protected $model = ScheduleTemplate::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'day_of_week' => 'sunday',
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'max_patients' => 20,
            'advance_booking_quota' => 12,
        ];
    }

    public function forClinic(Clinic $clinic): self
    {
        return $this->state(fn () => ['clinic_id' => $clinic->id]);
    }

    public function onDay(string $dayOfWeek): self
    {
        return $this->state(fn () => ['day_of_week' => $dayOfWeek]);
    }

    public function between(string $startTime, string $endTime): self
    {
        return $this->state(fn () => ['start_time' => $startTime, 'end_time' => $endTime]);
    }

    /**
     * @param  int|null  $advanceQuota  Booking Policy §6: a ceiling on advance
     *                                  bookings, never greater than $maxPatients.
     */
    public function withCapacity(?int $maxPatients, ?int $advanceQuota = null): self
    {
        return $this->state(fn () => [
            'max_patients' => $maxPatients,
            'advance_booking_quota' => $advanceQuota,
        ]);
    }

    /**
     * No capacity limit — exercises the `remaining_capacity === null` paths.
     */
    public function unlimited(): self
    {
        return $this->withCapacity(null, null);
    }
}
