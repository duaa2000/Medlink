<?php

namespace Database\Factories;

use App\Models\Specialization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Specialization>
 */
class SpecializationFactory extends Factory
{
    protected $model = Specialization::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->randomElement([
                'أطفال', 'باطنة', 'جراحة عامة', 'جلدية', 'عيون',
                'أنف وأذن وحنجرة', 'عظمية', 'قلبية', 'نسائية', 'أسنان',
            ]),
            'is_active' => true,
        ];
    }

    public function inactive(): self
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
