<?php

namespace App\Services\Visits;

use App\Enums\NotificationType;
use App\Exceptions\Booking\DuplicateAttendeeException;
use App\Exceptions\Visits\IdentityCorrectionNotAllowedException;
use App\Exceptions\Visits\IdentityRelinkConfirmationRequiredException;
use App\Exceptions\Visits\IdentityRelinkTargetAlreadyBookedException;
use App\Models\ClinicPatient;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Booking\AttendeeNameNormalizer;
use App\Services\Booking\PatientIdentityResolver;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Staff correcting a mistyped phone number (and optionally the attendee name)
 * on one visit, from the appointments/queue screen — not a general "edit
 * patient" feature.
 *
 * Clinic staff take no OTP step when booking, so a mistyped phone is a known,
 * recurring error, and it produces two distinct situations:
 *
 *  - The wrong phone matched nobody, so booking created a fresh patient purely
 *    from the typo (`PatientIdentityResolver::resolveByPhone()`). Correcting
 *    it is just fixing that one patient's phone field.
 *  - The corrected phone belongs to a different, existing active patient who
 *    already has history. Full patient-history merge is explicitly out of
 *    scope; only this one visit's identity is corrected, by relinking it to
 *    the correct patient's `clinic_patient` row for this clinic. Nothing else
 *    about the visit changes — `queue_number`, `sort_key`, `is_over_capacity`,
 *    Expected Time and every capacity count are placement/ordering concerns
 *    this operation never touches.
 *
 * The second case is never applied silently: it requires an explicit second
 * confirmed call (IdentityRelinkConfirmationRequiredException on the first),
 * and is rejected outright if the correct patient already holds another
 * active visit in this same session, rather than leaving two visits under one
 * identity in one session.
 *
 * A successful relink notifies the patient the visit is taken *away from* —
 * whoever, until now, had a stranger's appointment sitting on their profile —
 * never the patient it is relinked to, who simply gains an appointment
 * exactly as an ordinary booking would. Case A never notifies anyone: the
 * corrected patient record has no other owner to tell.
 *
 * Scoped to visits staff might still act on: refused outright once the
 * visit has a final outcome or is being examined right now
 * (`assertActionable()`), or once the session it belongs to has already
 * closed out — see `IdentityCorrectionNotAllowedException`.
 */
class VisitIdentityCorrectionService
{
    /**
     * The only statuses a correction may act on. Narrower than
     * `VisitStatus::nonTerminal()` — that set also includes `in_progress`,
     * which this feature blocks (correcting a patient's identity mid-
     * consultation has nothing left to serve), so it is kept as this
     * feature's own list rather than borrowed from a general-purpose enum
     * whose own use (automatic session completion) does not draw this line.
     *
     * @var list<string>
     */
    private const ALLOWED_VISIT_STATUSES = ['booked', 'called', 'deferred'];

    /**
     * @var list<string>
     */
    private const CLOSED_SESSION_STATUSES = ['completed', 'cancelled'];

    public function __construct(
        private readonly PatientIdentityResolver $identity,
        private readonly AttendeeNameNormalizer $names,
        private readonly NotificationDispatcher $dispatcher,
    ) {}

    public function correct(Visit $visit, string $phone, ?string $attendeeName, bool $confirmRelink): Visit
    {
        return DB::transaction(function () use ($visit, $phone, $attendeeName, $confirmRelink) {
            // Only the visit is locked: this operation never reads or writes
            // queue_number, sort_key, is_over_capacity or anything placement
            // affects, so it carries none of the session-wide contention
            // booking creation and status transitions must guard against.
            $locked = Visit::query()->lockForUpdate()->findOrFail($visit->id);

            $this->assertActionable($locked);

            $currentClinicPatient = $locked->clinicPatient()->firstOrFail();
            $currentPatient = $currentClinicPatient->patient()->firstOrFail();

            // Unique on (phone, is_active): at most one live patient can own
            // this phone. Soft-deleted patients are already excluded by the
            // model's default scope.
            $matched = Patient::query()->where('phone', $phone)->first();

            $targetClinicPatient = match (true) {
                $matched === null => $this->applyUnmatchedPhone($currentPatient, $currentClinicPatient, $phone),
                $matched->id === $currentPatient->id => $currentClinicPatient,
                default => $this->relinkToExistingPatient($locked, $matched, $confirmRelink),
            };

            $this->applyAttendeeNameIfGiven($locked, $targetClinicPatient, $attendeeName);

            if ($targetClinicPatient->id !== $currentClinicPatient->id) {
                $locked->update(['clinic_patient_id' => $targetClinicPatient->id]);

                // The patient told is whoever the appointment is being taken
                // AWAY from ($currentPatient) — the one who, until now, had a
                // stranger's appointment sitting on their profile — never the
                // patient it is relinked TO, who simply gains an appointment
                // exactly as an ordinary booking would.
                DB::afterCommit(function () use ($locked, $currentPatient) {
                    $this->notifyWronglyLinkedPatient($currentPatient, $locked);
                });
            }

            return $locked->fresh();
        });
    }

    /**
     * A plain, unlocked read: this is a status check on the *owning*
     * session, never a placement/capacity decision, so it carries none of
     * the row-lock contention a genuine session mutation would (see
     * SessionProvisioner::ensureSessionFor()'s own docblock for the same
     * reasoning applied to a different read path).
     */
    private function assertActionable(Visit $visit): void
    {
        if (! in_array($visit->status, self::ALLOWED_VISIT_STATUSES, true)) {
            throw IdentityCorrectionNotAllowedException::forVisitStatus((int) $visit->id, $visit->status);
        }

        $sessionStatus = SessionVisit::query()
            ->whereKey($visit->session_visit_id)
            ->value('status');

        if (in_array($sessionStatus, self::CLOSED_SESSION_STATUSES, true)) {
            throw IdentityCorrectionNotAllowedException::forSessionStatus((int) $visit->id, (string) $sessionStatus);
        }
    }

    /**
     * Case A — the phone belongs to nobody else. The current patient record
     * is corrected directly; it is never renamed or replaced by this branch,
     * and the visit keeps pointing at the same `clinic_patient` row it always
     * did — only the patient's own phone value changes.
     */
    private function applyUnmatchedPhone(Patient $currentPatient, ClinicPatient $currentClinicPatient, string $phone): ClinicPatient
    {
        if ($currentPatient->phone !== $phone) {
            $currentPatient->update(['phone' => $phone]);
        }

        return $currentClinicPatient;
    }

    /**
     * Case B — the phone belongs to a different, existing active patient.
     * Patient-history merge is out of scope: only this visit is relinked, via
     * the same get-or-create used at booking time, so the target keeps its
     * own clinic-scoped record.
     */
    private function relinkToExistingPatient(Visit $visit, Patient $existingPatient, bool $confirmRelink): ClinicPatient
    {
        if (! $confirmRelink) {
            throw IdentityRelinkConfirmationRequiredException::for($existingPatient);
        }

        $alreadyBooked = Visit::query()
            ->where('session_visit_id', $visit->session_visit_id)
            ->where('id', '!=', $visit->id)
            ->where('status', '!=', 'cancelled')
            ->whereHas('clinicPatient', fn ($query) => $query->where('patient_id', $existingPatient->id))
            ->exists();

        if ($alreadyBooked) {
            throw IdentityRelinkTargetAlreadyBookedException::for($existingPatient);
        }

        return $this->identity->clinicRecordFor($visit->clinic, $existingPatient);
    }

    /**
     * The name corrected here is always the booking's own display name
     * (`visits.attendee_name`), never the patient account's — same rule
     * BookingService applies. Checked against the *target* clinic_patient, so
     * a same-request relink-plus-rename is validated against where the visit
     * is actually ending up.
     */
    private function applyAttendeeNameIfGiven(Visit $visit, ClinicPatient $targetClinicPatient, ?string $attendeeName): void
    {
        if ($attendeeName === null) {
            return;
        }

        $normalized = $this->names->normalize($attendeeName);

        $duplicate = Visit::query()
            ->where('session_visit_id', $visit->session_visit_id)
            ->where('id', '!=', $visit->id)
            ->where('clinic_patient_id', $targetClinicPatient->id)
            ->where('attendee_name_normalized', $normalized)
            ->where('status', '!=', 'cancelled')
            ->exists();

        if ($duplicate) {
            throw DuplicateAttendeeException::forAttendee($attendeeName);
        }

        $visit->update([
            'attendee_name' => $attendeeName,
            'attendee_name_normalized' => $normalized,
        ]);
    }

    /**
     * NOTIFICATION_SYSTEM_PLAN.md convention — queued, data-only, no PHI. A
     * missing device token is not a failure here: SendFcmNotification already
     * records `no_token` and returns without throwing, so a relink for a
     * patient who has never registered a device still succeeds silently.
     *
     * Case A never reaches here: there is no other patient to tell.
     */
    private function notifyWronglyLinkedPatient(Patient $wronglyLinkedPatient, Visit $visit): void
    {
        $this->dispatcher->dispatch(
            NotificationType::IdentityCorrection,
            $wronglyLinkedPatient,
            NotificationDedupeKey::identityCorrection($wronglyLinkedPatient, (int) $visit->id),
            [],
            ['clinic_id' => (int) $visit->clinic_id, 'visit_id' => (int) $visit->id],
        );
    }
}
