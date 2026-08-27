<?php

namespace App\Http\Controllers\Api\V1\Patient;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Clinic;
use App\Services\Availability\AvailabilityWindowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Patient-facing availability.
 *
 * Capacity and Daily-window state only — no slot times, positions, queue
 * numbers, or expected times. Those belong to an appointment, and an
 * appointment does not exist until a booking is created (Scheduling Spec §4);
 * they are returned by the booking response and by §7.5, not here.
 */
class AvailabilityController extends Controller
{
    public function __construct(private readonly AvailabilityWindowService $availability) {}

    /**
     * The nearest bookable days at this clinic.
     *
     * No window parameter is accepted: Booking Policy §7 makes the range
     * server-computed and recalculated per request, so letting a client widen it
     * would invent a rule. Never cached for the same reason.
     */
    public function index(Clinic $clinic): JsonResponse
    {
        $this->authorize('view', $clinic);

        // One timestamp for the whole request. Deriving it per session would let
        // the scan straddle a Daily-window opening and report two sessions of the
        // same clinic against different notions of "now".
        $now = $this->clinicNow($clinic);
        $today = $now->copy()->startOfDay();

        $window = $this->availability->availableDays($clinic, $today, $now);

        return ApiResponse::success([
            'clinic_id' => $clinic->id,
            'timezone' => $clinic->timezone,
            // Every capacity number below is Advance-booking capacity. Stated in
            // the payload so a client cannot mistake it for total capacity.
            'capacity_basis' => 'advance',
            ...$window,
        ]);
    }

    /**
     * One specific date, after the patient has picked a day.
     */
    public function show(Clinic $clinic, string $date): JsonResponse
    {
        $this->authorize('view', $clinic);

        $now = $this->clinicNow($clinic);
        $today = $now->copy()->startOfDay();
        $target = $this->parseDate($date, $today, $this->clinicTimezone($clinic));

        $result = $this->availability->sessionsForDate($clinic, $target, $now);

        return ApiResponse::success([
            'clinic_id' => $clinic->id,
            ...$result,
            'timezone' => $clinic->timezone,
            'capacity_basis' => 'advance',
            // Capability flag only: whether a time-preference UI should be shown
            // at all. It deliberately carries no slot list — a patient booking
            // is a route (c) claim on the first free position at-or-after now
            // (Spec §8.4), so there is no menu of times to choose from.
            'allow_patient_time_selection' => (bool) $clinic->allow_patient_time_selection,
            'is_within_booking_window' => $this->availability->isWithinBookingWindow($clinic, $today, $target, $now),
        ]);
    }

    /**
     * Now in the clinic's own timezone, so a clinic in a different zone from
     * the server does not lose or gain a day at the boundary.
     */
    private function clinicNow(Clinic $clinic): Carbon
    {
        return Carbon::now($this->clinicTimezone($clinic));
    }

    private function clinicTimezone(Clinic $clinic): string
    {
        return $clinic->timezone ?: (string) config('app.timezone');
    }

    /**
     * A malformed, past, or beyond-cap date is a 422 rather than an empty
     * result, so the client can explain why the day is unavailable.
     *
     * The requested date is parsed in the CLINIC's timezone and compared as a
     * calendar date, never as an instant. Comparing instants across zones means
     * that near midnight a UTC-parsed "today" and a clinic-local "today" are
     * hours apart, and a perfectly valid request for today gets rejected as
     * being in the past.
     */
    private function parseDate(string $date, Carbon $today, string $timezone): Carbon
    {
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $date, $timezone)->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['date' => ['The date must be in YYYY-MM-DD format.']]);
        }

        // Guards against '2026-13-45' being silently rolled over into a real date.
        if ($parsed->toDateString() !== $date) {
            throw ValidationException::withMessages(['date' => ['The date must be in YYYY-MM-DD format.']]);
        }

        if ($parsed->toDateString() < $today->toDateString()) {
            throw ValidationException::withMessages(['date' => ['The date must be today or later.']]);
        }

        $cap = $today->copy()->addDays(AvailabilityWindowService::CALENDAR_CAP_DAYS);

        if ($parsed->toDateString() > $cap->toDateString()) {
            throw ValidationException::withMessages([
                'date' => ['The date is beyond the '.AvailabilityWindowService::CALENDAR_CAP_DAYS.'-day booking horizon.'],
            ]);
        }

        return $parsed;
    }
}
