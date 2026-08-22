<?php

namespace Database\Factories;

use App\Models\OtpCode;
use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<OtpCode>
 *
 * `otp_codes` has no `updated_at` and the model disables timestamps; `created_at`
 * comes from the column default, so it is not set here.
 *
 * The plaintext code is never stored — only its hash. Tests that need to submit
 * the code should use {@see self::PLAINTEXT} together with the default state.
 */
class OtpCodeFactory extends Factory
{
    protected $model = OtpCode::class;

    public const PLAINTEXT = '123456';

    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'code_hash' => Hash::make(self::PLAINTEXT),
            'purpose' => 'login',
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'max_attempts' => 5,
            'verified_at' => null,
        ];
    }

    public function forPatient(Patient $patient): self
    {
        return $this->state(fn () => ['patient_id' => $patient->id]);
    }

    public function withCode(string $code): self
    {
        return $this->state(fn () => ['code_hash' => Hash::make($code)]);
    }

    public function expired(): self
    {
        return $this->state(fn () => ['expires_at' => now()->subMinute()]);
    }

    public function verified(): self
    {
        return $this->state(fn () => ['verified_at' => now()]);
    }

    public function attemptsExhausted(): self
    {
        return $this->state(fn (array $attributes) => ['attempts' => $attributes['max_attempts'] ?? 5]);
    }
}
