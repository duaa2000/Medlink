<?php

namespace Database\Factories;

use App\Enums\DevicePlatform;
use App\Models\DeviceToken;
use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @extends Factory<DeviceToken>
 */
class DeviceTokenFactory extends Factory
{
    protected $model = DeviceToken::class;

    public function definition(): array
    {
        return [
            'owner_type' => (new Patient)->getMorphClass(),
            'owner_id' => Patient::factory(),
            'token' => Str::random(163),
            'platform' => $this->faker->randomElement(DevicePlatform::cases()),
            'last_seen_at' => now(),
        ];
    }

    public function ownedBy(Model $owner): self
    {
        return $this->state(fn (): array => [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
        ]);
    }

    public function lastSeenAt(\DateTimeInterface $at): self
    {
        return $this->state(fn (): array => ['last_seen_at' => $at]);
    }
}
