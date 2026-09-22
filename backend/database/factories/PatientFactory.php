<?php

namespace Database\Factories;

use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Patient>
 */
class PatientFactory extends Factory
{
    protected $model = Patient::class;

    public function definition(): array
    {
        return [
            'phone' => $this->faker->unique()->numerify('09########'),
            'full_name' => $this->faker->name(),
            'phone_verified_at' => now(),
        ];
    }
}
