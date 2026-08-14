<?php

namespace App\Services\Auth;

use App\Models\Patient;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PatientOtpAuthService
{
    public function __construct(private readonly OtpService $otpService) {}

    /**
     * @return array{patient: Patient, code: string}
     */
    public function requestOtp(string $phone, ?string $fullName): array
    {
        return DB::transaction(function () use ($phone, $fullName) {
            $patient = Patient::query()->where('phone', $phone)->first();

            if ($patient && $patient->isVerified()) {
                // Verified patients keep the existing record and ignore a new full_name.
            } elseif ($patient && ! $patient->isVerified()) {
                if (filled($fullName)) {
                    $patient->update(['full_name' => $fullName]);
                }
            } else {
                $patient = Patient::query()->create([
                    'phone' => $phone,
                    'full_name' => $fullName ?? '',
                    'phone_verified_at' => null,
                ]);
            }

            $code = $this->otpService->generate($patient);

            return [
                'patient' => $patient,
                'code' => $code,
            ];
        });
    }

    public function verifyOtp(string $phone, string $code): Patient
    {
        return DB::transaction(function () use ($phone, $code) {
            $patient = Patient::query()->where('phone', $phone)->first();

            if (! $patient) {
                throw ValidationException::withMessages([
                    'phone' => 'لا يوجد طلب فعّال لهذا الرقم. الرجاء البدء من جديد.',
                ]);
            }

            $this->otpService->verify($patient, $code);

            if (! $patient->isVerified()) {
                $patient->update(['phone_verified_at' => now()]);
            }

            return $patient->fresh();
        });
    }
}
