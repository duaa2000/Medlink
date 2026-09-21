<?php

namespace Database\Factories;

use App\Models\Doctor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Doctor>
 */
class DoctorFactory extends Factory
{
    protected $model = Doctor::class;

    public function definition(): array
    {
        return [
            'phone' => $this->faker->unique()->numerify('09########'),
            'full_name' => $this->faker->name(),
            'status' => 'active',
        ];
    }
}
