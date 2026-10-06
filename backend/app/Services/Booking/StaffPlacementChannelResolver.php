<?php

namespace App\Services\Booking;

use App\Enums\ChannelRefusal;
use App\Enums\SessionDay;
use App\Exceptions\Booking\BookingRefusedException;
use App\Models\Clinic;
use App\Models\SessionVisit;
use App\Services\Availability\DailyBookingWindow;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Scheduling Spec §7.7 — the staff half of channel classification, shared by
 * booking creation and by the available-slots list.
 *
 * Extracted from `BookingService` so the two cannot disagree: the list the
 * employee chooses from must be built from exactly the facts the booking will
 * later be decided by. Reads only; every figure it uses must be read inside the
 * caller's session lock when a booking is being created.
 */
class StaffPlacementChannelResolver
{
    public function __construct(
        private readonly SessionSchedule $schedule,
        private readonly DailyBookingWindow $window,
        private readonly BookingChannelResolver $channels,
        private readonly CapacityGuard $capacity,
    ) {}

    /**
     * @throws BookingRefusedException When the session's date is already past — for
     *                                 staff as for patients (§7.7, final row).
     */
    public function resolve(SessionVisit $session, ?Clinic $clinic, CarbonImmutable $now): StaffPlacementChannels
    {
        $day = $this->schedule->dayOf((string) $session->session_date, $clinic?->timezone, $now);

        if ($day === SessionDay::Past) {
            throw BookingRefusedException::channel(ChannelRefusal::SessionDateInPast);
        }

        // Staff are gated only by whether the window has opened — never by its
        // later close or by capacity (§7.7, §9).
        $decision = $this->channels->forStaff(
            $day === SessionDay::Future,
            $this->window->hasOpened(
                $clinic,
                (string) $session->session_date,
                (string) $session->start_time,
                Carbon::parse($now->toIso8601String()),
            ),
        );

        if (! $decision->isAllowed()) {
            throw BookingRefusedException::channel($decision->refusal);
        }

        return new StaffPlacementChannels(
            channel: $decision->channel,
            advanceHeld: $this->capacity->advanceHeld($session),
            advanceQuota: $session->advance_booking_quota === null ? null : (int) $session->advance_booking_quota,
            day: $day,
        );
    }
}
