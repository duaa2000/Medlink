<?php

namespace App\Services\Auth;

use App\Models\ClinicStaff;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Authoritative credential check for clinic-staff login, shared by both the
 * API (mobile) and Web (session) auth controllers.
 *
 * ClinicStaff accounts are created only by the System Admin via Filament;
 * there is no self-registration path here.
 */
class ClinicStaffAuthService
{
    public function attemptLogin(string $phone, string $password): ClinicStaff
    {
        $candidates = ClinicStaff::query()->where('phone', $phone)->get();

        $activeCandidates = $candidates->filter(
            fn (ClinicStaff $candidate): bool => $candidate->is_active && $candidate->status === 'active'
        );

        $matched = $activeCandidates->first(
            fn (ClinicStaff $candidate): bool => Hash::check($password, $candidate->password)
        );

        if (! $matched) {
            // Deliberately the same failure for "phone not found", "inactive/soft-deleted
            // account", and "wrong password" — distinguishing them would let an attacker
            // enumerate valid staff phone numbers or account status.
            throw ValidationException::withMessages([
                'phone' => 'بيانات الدخول غير صحيحة.',
            ]);
        }

        if ($activeCandidates->count() > 1) {
            // clinic_staff.phone is only unique per clinic (unique(clinic_id, phone,
            // is_active)), so two different clinics can legitimately share a phone
            // number. Not a security failure — logged without the password or full
            // row data, purely for operational visibility into the collision.
            Log::warning('Multiple active clinic_staff accounts share a phone number during login.', [
                'phone_last4' => substr($phone, -4),
            ]);
        }

        return $matched;
    }
}
