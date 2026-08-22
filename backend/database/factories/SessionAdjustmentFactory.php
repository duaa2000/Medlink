<?php

namespace Database\Factories;

use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SessionAdjustment>
 *
 * Only `cancel_day` is reachable through the API today. The `postpone_selected`
 * and `postpone_day` states exist for schema-level tests: those actions need the
 * delay-propagation (§15) and mid-queue insertion (§16.1) rules, which the
 * Scheduling Algorithm specification has not yet defined.
 */
class SessionAdjustmentFactory extends Factory
{
    protected $model = SessionAdjustment::class;

    public function definition(): array
    {
        return [
            'session_visit_id' => SessionVisit::factory(),
            'action' => 'cancel_day',
            'new_date' => null,
            'new_time' => null,
            'reason' => 'ظرف طارئ للطبيب',
            'occurred_at' => now(),
            'resolved_at' => null,
        ];
    }

    public function forSession(SessionVisit $session): self
    {
        return $this->state(fn () => ['session_visit_id' => $session->id]);
    }

    public function cancelDay(string $reason = 'ظرف طارئ للطبيب'): self
    {
        return $this->state(fn () => ['action' => 'cancel_day', 'reason' => $reason]);
    }

    public function postponeDay(string $newDate, ?string $newTime = null): self
    {
        return $this->state(fn () => [
            'action' => 'postpone_day',
            'new_date' => $newDate,
            'new_time' => $newTime,
        ]);
    }

    public function postponeSelected(string $newDate, ?string $newTime = null): self
    {
        return $this->state(fn () => [
            'action' => 'postpone_selected',
            'new_date' => $newDate,
            'new_time' => $newTime,
        ]);
    }

    public function resolved(): self
    {
        return $this->state(fn () => ['resolved_at' => now()]);
    }
}
