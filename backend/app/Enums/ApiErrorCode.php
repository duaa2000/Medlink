<?php

namespace App\Enums;

/**
 * Machine-readable error codes for the /api/v1 surface.
 *
 * Clients branch on these values, never on the human-readable message, which is
 * localized and may change. The HTTP status is derived here so a code and its
 * status can never drift apart across controllers.
 */
enum ApiErrorCode: string
{
    case VALIDATION_FAILED = 'VALIDATION_FAILED';
    case UNAUTHENTICATED = 'UNAUTHENTICATED';
    case PHONE_NOT_VERIFIED = 'PHONE_NOT_VERIFIED';
    case FORBIDDEN = 'FORBIDDEN';
    case NOT_FOUND = 'NOT_FOUND';
    case METHOD_NOT_ALLOWED = 'METHOD_NOT_ALLOWED';
    case CONFLICT = 'CONFLICT';
    case SESSION_NOT_ACTIVE = 'SESSION_NOT_ACTIVE';
    case INVALID_STATUS_TRANSITION = 'INVALID_STATUS_TRANSITION';
    case CANCELLATION_NOT_ALLOWED = 'CANCELLATION_NOT_ALLOWED';
    case PATIENT_BANNED = 'PATIENT_BANNED';

    /**
     * Scheduling Spec §18.4 — a staff booking that would exceed capacity, not
     * yet confirmed. Distinct from CONFLICT because it is not a refusal: the
     * booking proceeds once the employee confirms, and the client must show the
     * figures rather than treat it as a dead end.
     */
    case OVER_CAPACITY_CONFIRMATION_REQUIRED = 'OVER_CAPACITY_CONFIRMATION_REQUIRED';

    /**
     * "Examine now" targeted a visit while another one is already the
     * session's current patient. Not a refusal: the response carries both
     * patients' identity, and the same request with `confirm_end_current`
     * completes the current patient and starts the target.
     */
    case CURRENT_PATIENT_EXISTS = 'CURRENT_PATIENT_EXISTS';

    /**
     * "Examine now" targeted a visit in a session that is not running — not
     * started, or paused. Not a refusal: `details.required_action` says whether
     * confirming will `start` or `resume` the session, and the same request
     * with `confirm_session_activation` does that and then examines the
     * patient, in one transaction.
     */
    case SESSION_ACTIVATION_REQUIRED = 'SESSION_ACTIVATION_REQUIRED';

    /**
     * STAFF_API_DOCS.md §7.7 — a postponement described but not yet accepted.
     * Like OVER_CAPACITY_CONFIRMATION_REQUIRED and unlike CONFLICT, it is not
     * a refusal: the response carries what would change, and the same request
     * with `confirm` succeeds.
     */
    case POSTPONE_CONFIRMATION_REQUIRED = 'POSTPONE_CONFIRMATION_REQUIRED';

    /**
     * Scheduling Spec §11a.3 rejection 1 — the requested target is earlier
     * than an affected appointment's already-published Expected Time. Nothing
     * in MedLink moves a patient earlier than the time they were given
     * (§12.6), so this is refused outright rather than clamped.
     */
    case POSTPONE_WOULD_MOVE_EARLIER = 'POSTPONE_WOULD_MOVE_EARLIER';

    /**
     * Scheduling Spec §11a.3 rejection 3 — the appointment has reached a
     * final outcome and there is nothing left to move.
     */
    case VISIT_ALREADY_FINISHED = 'VISIT_ALREADY_FINISHED';

    /**
     * Scheduling Spec §8.4 corollary, extended to gap insertion (§8.5) and
     * beyond-map append (§8.3.1) — an explicit requested time (a manual
     * booking's `requested_time`, or a same-day single postponement's
     * `target_time`) that has already elapsed when the request is made.
     * Refused outright rather than silently redirected to the nearest
     * available slot, so the caller is never told a different outcome than
     * the one they asked for.
     */
    case REQUESTED_TIME_IN_PAST = 'REQUESTED_TIME_IN_PAST';

    /**
     * Same rule as REQUESTED_TIME_IN_PAST, kept as its own code within the
     * postponement error family (alongside POSTPONE_CONFIRMATION_REQUIRED and
     * POSTPONE_WOULD_MOVE_EARLIER) so a client branching on postponement
     * outcomes does not also need to recognise a booking-shaped code.
     */
    case POSTPONE_TIME_IN_PAST = 'POSTPONE_TIME_IN_PAST';

    /**
     * Scheduling Spec §8.4a (v7, proposed) — a staff-directed booking's
     * requested time is itself still in the future, but accumulated schedule
     * drift has moved that position's real slot later than the literal clock
     * value typed. Not a refusal: the response carries the nearest actually
     * available alternative, and the same request with `confirm_schedule_drift`
     * succeeds against it. Distinct from REQUESTED_TIME_IN_PAST, which is for a
     * requested time that is itself already before `now`.
     */
    case SCHEDULE_DRIFT_CONFIRMATION_REQUIRED = 'SCHEDULE_DRIFT_CONFIRMATION_REQUIRED';

    /**
     * Same situation as SCHEDULE_DRIFT_CONFIRMATION_REQUIRED, kept as its own
     * code within the postponement error family — alongside
     * POSTPONE_CONFIRMATION_REQUIRED and POSTPONE_TIME_IN_PAST — so a client
     * branching on postponement outcomes does not also need to recognise a
     * booking-shaped code.
     */
    case POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED = 'POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED';

    /**
     * Scheduling Spec §7.7, §18.1 — a staff booking that would exceed the
     * Advance quota. Not a refusal: the response carries the quota figures and
     * the effect on Daily Capacity, and the same request with
     * `confirm_advance_quota` succeeds. Patients are refused instead.
     */
    case ADVANCE_QUOTA_CONFIRMATION_REQUIRED = 'ADVANCE_QUOTA_CONFIRMATION_REQUIRED';

    /**
     * Scheduling Spec §8.4, §8.5 — an explicit requested time that falls before
     * the duty effectively starts: the planned start while the duty has not
     * started, `actual_started_at` once it has. Refused outright, never
     * redirected.
     */
    case REQUESTED_TIME_BEFORE_SESSION_START = 'REQUESTED_TIME_BEFORE_SESSION_START';

    /**
     * Scheduling Spec v12 §8.4 — a staff booking named a place (`slot_key`)
     * from the available-slots list that a booking can no longer take: it was
     * taken meanwhile, its time has passed, or it does not belong to the
     * session. Nothing was created. A normal outcome of a snapshot list, not a
     * dead end: the client re-fetches the list and the employee chooses again.
     */
    case SLOT_NO_LONGER_AVAILABLE = 'SLOT_NO_LONGER_AVAILABLE';

    /**
     * A staff-submitted phone correction resolved to a different, existing
     * active patient with prior history. Not a refusal: the response carries
     * that patient's identity so staff can decide, and the same request with
     * `confirm_relink` completes the relink.
     */
    case IDENTITY_RELINK_CONFIRMATION_REQUIRED = 'IDENTITY_RELINK_CONFIRMATION_REQUIRED';

    /**
     * The patient a phone correction would relink to already holds another
     * active visit in this same session. Rejected outright rather than
     * silently leaving two visits under one identity in one session; staff
     * must resolve the conflict manually first.
     */
    case IDENTITY_RELINK_TARGET_ALREADY_BOOKED = 'IDENTITY_RELINK_TARGET_ALREADY_BOOKED';

    /**
     * A phone/name correction was attempted on a visit no longer eligible
     * for one — it has a final outcome, is actively being examined right
     * now, or its session has already closed out. Distinct from
     * VISIT_ALREADY_FINISHED (postponement's own rejection, which never
     * blocks `in_progress` and speaks of postponing, not correcting).
     */
    case IDENTITY_CORRECTION_NOT_ALLOWED = 'IDENTITY_CORRECTION_NOT_ALLOWED';

    case RATE_LIMITED = 'RATE_LIMITED';
    case SCHEDULING_RULE_NOT_SPECIFIED = 'SCHEDULING_RULE_NOT_SPECIFIED';
    case SERVER_ERROR = 'SERVER_ERROR';

    /**
     * PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §5.2 — the SSE stream ticket
     * (query string) is missing, unknown, expired, or was already used. One
     * code covers all four cases; the client's only correct response is to
     * mint a new ticket, never to distinguish why the old one failed.
     */
    case INVALID_TICKET = 'INVALID_TICKET';

    public function httpStatus(): int
    {
        return match ($this) {
            self::VALIDATION_FAILED => 422,
            self::UNAUTHENTICATED,
            self::INVALID_TICKET => 401,
            self::PHONE_NOT_VERIFIED,
            self::FORBIDDEN => 403,
            self::NOT_FOUND => 404,
            self::METHOD_NOT_ALLOWED => 405,
            self::CONFLICT,
            self::SESSION_NOT_ACTIVE,
            self::INVALID_STATUS_TRANSITION,
            self::CANCELLATION_NOT_ALLOWED,
            self::PATIENT_BANNED,
            self::OVER_CAPACITY_CONFIRMATION_REQUIRED,
            self::CURRENT_PATIENT_EXISTS,
            self::SESSION_ACTIVATION_REQUIRED,
            self::POSTPONE_CONFIRMATION_REQUIRED,
            self::POSTPONE_WOULD_MOVE_EARLIER,
            self::VISIT_ALREADY_FINISHED,
            self::SCHEDULE_DRIFT_CONFIRMATION_REQUIRED,
            self::ADVANCE_QUOTA_CONFIRMATION_REQUIRED,
            self::POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED,
            self::POSTPONE_TIME_IN_PAST,
            self::IDENTITY_RELINK_CONFIRMATION_REQUIRED,
            self::IDENTITY_RELINK_TARGET_ALREADY_BOOKED,
            self::IDENTITY_CORRECTION_NOT_ALLOWED,
            self::SLOT_NO_LONGER_AVAILABLE => 409,
            self::REQUESTED_TIME_IN_PAST,
            self::REQUESTED_TIME_BEFORE_SESSION_START => 422,
            self::RATE_LIMITED => 429,
            self::SCHEDULING_RULE_NOT_SPECIFIED => 501,
            self::SERVER_ERROR => 500,
        };
    }
}
