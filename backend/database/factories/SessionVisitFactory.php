<?php

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<SessionVisit>
 *
 * `clinic_id` is derived from the template rather than created independently.
 * `visits` carries composite foreign keys — (clinic_id, session_visit_id) and
 * (clinic_id, clinic_patient_id) — so a session whose clinic_id disagrees with
 * its template's produces FK failures downstream that are hard to read.
 *
 * Capacity is snapshotted from the template at creation, mirroring production
 * behaviour: editing a template must never retroactively change a session that
 * has already been materialized.
 */
class SessionVisitFactory extends Factory
{
    protected $model = SessionVisit::class;

    /**
     * @var array<string, int>
     */
    private const WEEKDAYS = [
        'sunday' => Carbon::SUNDAY,
        'monday' => Carbon::MONDAY,
        'tuesday' => Carbon::TUESDAY,
        'wednesday' => Carbon::WEDNESDAY,
        'thursday' => Carbon::THURSDAY,
        'friday' => Carbon::FRIDAY,
        'saturday' => Carbon::SATURDAY,
    ];

    public function definition(): array
    {
        /** @var ScheduleTemplate $template */
        $template = ScheduleTemplate::factory()->create();

        return $this->attributesFromTemplate($template);
    }

    public function fromTemplate(ScheduleTemplate $template): self
    {
        return $this->state(fn () => $this->attributesFromTemplate($template));
    }

    public function forClinic(Clinic $clinic): self
    {
        return $this->state(function () use ($clinic) {
            /** @var ScheduleTemplate $template */
            $template = ScheduleTemplate::factory()->forClinic($clinic)->create();

            return $this->attributesFromTemplate($template);
        });
    }

    public function onDate(string $date): self
    {
        return $this->state(fn () => ['session_date' => $date]);
    }

    public function today(): self
    {
        return $this->onDate(Carbon::today()->toDateString());
    }

    public function paused(): self
    {
        return $this->state(fn () => ['status' => 'paused']);
    }

    public function completed(): self
    {
        return $this->state(fn () => ['status' => 'completed']);
    }

    public function cancelled(): self
    {
        return $this->state(fn () => ['status' => 'cancelled']);
    }

    public function withCapacity(?int $maxPatients, ?int $advanceQuota = null): self
    {
        return $this->state(fn () => [
            'max_patients' => $maxPatients,
            'advance_booking_quota' => $advanceQuota,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributesFromTemplate(ScheduleTemplate $template): array
    {
        return [
            'clinic_id' => $template->clinic_id,
            'schedule_template_id' => $template->id,
            'session_date' => $this->nextDateFor($template->day_of_week),
            'start_time' => $template->start_time,
            'end_time' => $template->end_time,
            'max_patients' => $template->max_patients,
            'advance_booking_quota' => $template->advance_booking_quota,
            'is_over_capacity' => false,
            'status' => 'open',
        ];
    }

    /**
     * The next occurrence of the template's weekday, so a fixture session date is
     * always consistent with the schedule it came from (Booking Policy §8).
     */
    private function nextDateFor(string $dayOfWeek): string
    {
        return Carbon::today()
            ->next(self::WEEKDAYS[$dayOfWeek] ?? Carbon::SUNDAY)
            ->toDateString();
    }
}
