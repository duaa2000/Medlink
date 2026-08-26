<?php

namespace Database\Factories;

use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Scheduling\SessionPlacement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Visit>
 *
 * Two schema facts drive this factory's shape:
 *
 *  1. `visits` has composite foreign keys — (clinic_id, session_visit_id) and
 *     (clinic_id, clinic_patient_id) — so the session and the clinic-patient must
 *     belong to the SAME clinic. Creating them independently fails on every row.
 *     Every dependent attribute is therefore a closure resolved from the already
 *     resolved `clinic_id`, which also means overriding the session via
 *     {@see self::forSession()} automatically re-points the clinic-patient.
 *
 *  2. UNIQUE(session_visit_id, queue_number, is_active) means a fixed default
 *     queue_number collides the moment a test creates two visits in one session.
 *     `queue_number` is computed per row instead, so a loop yields 1, 2, 3.
 *
 * `sort_key` is generated alongside it as `position × 1000`, matching what
 * BookingService actually writes (Scheduling Spec §8.2). Without it a factory
 * row would have no internal ordering key, and since that key is the queue's
 * sort authority and the basis of Expected Time, such a row would model a state
 * real bookings cannot be in — every fixture would silently sit outside the
 * queue.
 */
class VisitFactory extends Factory
{
    protected $model = Visit::class;

    public function definition(): array
    {
        return [
            'session_visit_id' => SessionVisit::factory(),
            'clinic_id' => fn (array $attributes) => SessionVisit::query()
                ->whereKey($attributes['session_visit_id'])
                ->value('clinic_id'),
            'clinic_patient_id' => fn (array $attributes) => ClinicPatient::factory()
                ->create(['clinic_id' => $attributes['clinic_id']])
                ->id,
            'queue_number' => fn (array $attributes) => $this->nextQueueNumber((int) $attributes['session_visit_id']),
            'sort_key' => fn (array $attributes) => $this->nextSortKey((int) $attributes['session_visit_id']),
            'status' => 'booked',
            'booked_at' => now(),
            'booking_channel' => 'advance',
            'is_over_capacity' => false,
            'attendee_name' => null,
            'booked_by_staff_id' => null,
        ];
    }

    /**
     * Place the visit in an existing session. The clinic-patient and queue number
     * re-resolve against this session automatically.
     */
    public function forSession(SessionVisit $session): self
    {
        return $this->state(fn () => [
            'session_visit_id' => $session->id,
            'clinic_id' => $session->clinic_id,
        ]);
    }

    /**
     * Book a specific patient, reusing their clinic-patient record if one exists
     * (UNIQUE(clinic_id, patient_id, is_active) permits only one live row).
     */
    public function forPatient(Patient $patient): self
    {
        return $this->state(fn () => [
            'clinic_patient_id' => fn (array $attributes) => ClinicPatient::query()->firstOrCreate(
                ['clinic_id' => $attributes['clinic_id'], 'patient_id' => $patient->id],
                ['no_show_score' => 0, 'first_visit_at' => now(), 'status' => 'active'],
            )->id,
        ]);
    }

    public function forClinicPatient(ClinicPatient $clinicPatient): self
    {
        return $this->state(fn () => [
            'clinic_id' => $clinicPatient->clinic_id,
            'clinic_patient_id' => $clinicPatient->id,
        ]);
    }

    public function withQueueNumber(int $queueNumber): self
    {
        return $this->state(fn () => ['queue_number' => $queueNumber]);
    }

    public function called(): self
    {
        return $this->state(fn () => ['status' => 'called', 'called_at' => now()]);
    }

    public function inProgress(): self
    {
        return $this->state(fn () => [
            'status' => 'in_progress',
            'called_at' => now()->subMinutes(2),
            'started_at' => now(),
        ]);
    }

    public function completed(): self
    {
        return $this->state(fn () => [
            'status' => 'completed',
            'called_at' => now()->subMinutes(20),
            'started_at' => now()->subMinutes(18),
            'ended_at' => now(),
        ]);
    }

    public function noShow(): self
    {
        return $this->state(fn () => ['status' => 'no_show']);
    }

    public function deferred(): self
    {
        return $this->state(fn () => ['status' => 'deferred']);
    }

    /**
     * Cancellation is a status change, never a soft delete: the row keeps its
     * queue_number so no one else is renumbered (Booking Policy §11).
     */
    public function cancelled(string $reason = 'اعتذر المريض'): self
    {
        return $this->state(fn () => ['status' => 'cancelled', 'cancellation_reason' => $reason]);
    }

    public function dailyChannel(): self
    {
        return $this->state(fn () => ['booking_channel' => 'daily']);
    }

    /**
     * Booking Policy §16: historical, immutable after creation.
     */
    public function overCapacity(): self
    {
        return $this->state(fn () => ['is_over_capacity' => true]);
    }

    /**
     * Staff-entered booking. `booked_by_staff_id` is the booking *origin*, which
     * Booking Policy §2 keeps independent of `booking_channel`.
     */
    public function bookedByStaff(ClinicStaff $staff): self
    {
        return $this->state(fn () => ['booked_by_staff_id' => $staff->id]);
    }

    /**
     * Soft-deleted rows are excluded, matching the UNIQUE index — which keys on
     * the generated `is_active` column (1 when live, NULL when trashed).
     */
    private function nextQueueNumber(int $sessionVisitId): int
    {
        return ((int) Visit::query()
            ->where('session_visit_id', $sessionVisitId)
            ->max('queue_number')) + 1;
    }

    /**
     * The next canonical position key, in steps of 1000 (Spec §8.2). Derived
     * from the highest key rather than from a count, so a gap insertion added
     * by a test at 1500 does not push the next ordinary row on top of 2000.
     */
    private function nextSortKey(int $sessionVisitId): int
    {
        $highest = (int) Visit::query()
            ->where('session_visit_id', $sessionVisitId)
            ->max('sort_key');

        return (intdiv($highest, SessionPlacement::KEY_STEP) + 1) * SessionPlacement::KEY_STEP;
    }
}
