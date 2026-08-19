<?php

namespace App\Services\Auth;

use App\Models\OtpCode;
use App\Models\Patient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OtpService
{
    private const EXPIRY_MINUTES = 5;
    private const MAX_ATTEMPTS = 5;
    private const RESEND_THROTTLE_MINUTES = 2;
    private const PURPOSE_LOGIN = 'login';

    public function generate(Patient $patient): string
    {
        return DB::transaction(function () use ($patient) {
            $this->assertNotThrottled($patient);

            OtpCode::where('patient_id', $patient->id)
                ->whereNull('verified_at')
                ->update(['expires_at' => now()]);

            $code = (string) random_int(100000, 999999);

            OtpCode::create([
                'patient_id' => $patient->id,
                'code_hash' => Hash::make($code),
                'purpose' => self::PURPOSE_LOGIN,
                'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
                'attempts' => 0,
                'max_attempts' => self::MAX_ATTEMPTS,
            ]);

            $this->deliverTemporarily($patient->phone, $code);

            return $code;
        });
    }

    public function verify(Patient $patient, string $code): void
    {
        DB::transaction(function () use ($patient, $code) {
            $otp = OtpCode::where('patient_id', $patient->id)
                ->whereNull('verified_at')
                ->latest('id')
                ->first();

            if (! $otp) {
                throw ValidationException::withMessages([
                    'code' => 'لا يوجد رمز تحقق فعال. الرجاء طلب رمز جديد.',
                ]);
            }

            if ($otp->expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'code' => 'انتهت صلاحية الرمز. الرجاء طلب رمز جديد.',
                ]);
            }

            if ($otp->attempts >= $otp->max_attempts) {
                throw ValidationException::withMessages([
                    'code' => 'تم تجاوز عدد المحاولات المسموحة. الرجاء طلب رمز جديد.',
                ]);
            }

            if (! Hash::check($code, $otp->code_hash)) {
                $otp->increment('attempts');
                throw ValidationException::withMessages([
                    'code' => 'الرمز غير صحيح.',
                ]);
            }

            $otp->update(['verified_at' => now()]);
        });
    }

    private function assertNotThrottled(Patient $patient): void
    {
        $lastOtp = OtpCode::where('patient_id', $patient->id)->latest('id')->first();

        if (! $lastOtp) {
            return;
        }

        $throttleUntil = $lastOtp->created_at->addMinutes(self::RESEND_THROTTLE_MINUTES);

        if ($throttleUntil->isFuture()) {
            $waitSeconds = now()->diffInSeconds($throttleUntil);

            throw ValidationException::withMessages([
                'phone' => "الرجاء الانتظار قبل طلب رمز جديد ({$waitSeconds} ثانية).",
            ]);
        }
    }

    /**
     * Temporary debug-only behavior while SMS is not yet integrated.
     * This is intentionally not production-safe and should be removed/replaced
     * as soon as a real SMS provider or queued delivery flow is enabled.
     */
    private function deliverTemporarily(string $phone, string $code): void
    {
        Log::channel('single')->info("OTP for {$phone}: {$code}");
    }
}
