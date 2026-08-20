<?php

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<ClinicStaff>
 */
class ClinicStaffFactory extends Factory
{
    protected $model = ClinicStaff::class;

    public function definition(): array
    {
        /** @var Clinic $clinic */
        $clinic = Clinic::factory()->create();

        return [
            'clinic_id' => $clinic->id,
            'doctor_id' => $clinic->doctor_id,
            'role' => $this->faker->randomElement(['doctor', 'secretary']),
            'full_name' => $this->faker->name(),
            'phone' => $this->faker->unique()->numerify('09########'),
            'password' => Hash::make('password'),
            'status' => 'active',
        ];
    }
}
