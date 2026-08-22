<?php

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClinicPatient>
 *
 * A patient's record *at one clinic*. The ban in `status` is per-clinic: the same
 * patient may be active elsewhere.
 */
class ClinicPatientFactory extends Factory
{
    protected $model = ClinicPatient::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'patient_id' => Patient::factory(),
            'no_show_score' => 0,
            'first_visit_at' => now(),
            'status' => 'active',
        ];
    }

    public function forClinic(Clinic $clinic): self
    {
        return $this->state(fn () => ['clinic_id' => $clinic->id]);
    }

    public function forPatient(Patient $patient): self
    {
        return $this->state(fn () => ['patient_id' => $patient->id]);
    }

    public function banned(): self
    {
        return $this->state(fn () => ['status' => 'banned']);
    }

    public function withNoShowScore(float $score): self
    {
        return $this->state(fn () => ['no_show_score' => $score]);
    }
}
