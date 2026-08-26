<?php

namespace App\Services\Booking;

use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\Patient;

/**
 * Booking Policy §24 — the phone number is the patient's identity.
 *
 * A live patient record exists at most once per phone number, enforced by the
 * unique index on `(phone, is_active)`. So a phone resolves to exactly one
 * patient or to none, and "create a new patient record" can only ever mean
 * "create one for a previously unknown phone number".
 *
 * **An existing patient is reused, never duplicated, and never renamed.** The
 * name a clinic employee types belongs to the booking (`visits.attendee_name`),
 * not to the account: a clinic must not be able to rename someone's patient
 * record by booking for them. Because identity is the phone number, an
 * appointment created this way is already attached to whoever owns that number,
 * so it is waiting for them the moment they log in — no linking step exists or
 * is needed.
 */
class PatientIdentityResolver
{
    /**
     * The patient owning `$phone`, creating an unverified record if none does.
     *
     * The created patient has no `phone_verified_at`: nobody has proved they
     * hold the number, and only the OTP flow can establish that. They are a real
     * patient for booking purposes and become verified on their first login.
     */
    public function resolveByPhone(string $phone, string $name): Patient
    {
        $existing = Patient::query()->where('phone', $phone)->first();

        if ($existing !== null) {
            return $existing;
        }

        return Patient::query()->create([
            'phone' => $phone,
            'full_name' => $name,
            'phone_verified_at' => null,
        ]);
    }

    /**
     * The patient's record *at this clinic*, creating it on first contact.
     *
     * A booking hangs off `clinic_patient`, not off the patient directly, so
     * each clinic keeps its own history of someone without seeing anyone else's.
     */
    public function clinicRecordFor(Clinic $clinic, Patient $patient): ClinicPatient
    {
        $existing = ClinicPatient::query()
            ->where('clinic_id', $clinic->id)
            ->where('patient_id', $patient->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return ClinicPatient::query()->create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'first_visit_at' => now(),
            'status' => 'active',
        ]);
    }
}
