<?php

namespace App\Services\Booking;

use App\Enums\BookingChannel;
use App\Enums\SessionDay;

/**
 * The channels a staff booking is judged by, decided once.
 *
 * Three questions share one set of facts and used to be answered in different
 * places: which channel the booking is *classified* as (Spec §7.7), which it is
 * *placed* by when no place is named (§8.4 route (c)), and which the places
 * *offered* to the employee are judged by (v12). Keeping them together is what
 * stops the list shown to the employee from disagreeing with the booking that
 * follows it.
 */
final class StaffPlacementChannels
{
    public function __construct(
        /** The classification stored on the booking — creation time, never the creator (invariant 3). */
        public readonly BookingChannel $channel,
        public readonly int $advanceHeld,
        public readonly ?int $advanceQuota,
        public readonly SessionDay $day,
    ) {}

    /**
     * Spec §7.7, §18.1 — a staff Advance booking when the Advance quota is
     * already used up. It is confirmed first and then stays Advance.
     */
    public function pastAdvanceQuota(): bool
    {
        return $this->channel === BookingChannel::Advance
            && $this->advanceQuota !== null
            && $this->advanceHeld >= $this->advanceQuota;
    }

    /**
     * The channel the automatic search places by (§8.4 route (c)). Past the
     * quota the quota's own positions are by definition used up, so the booking
     * takes any free position, like a Daily one would.
     */
    public function placementChannel(): BookingChannel
    {
        return $this->pastAdvanceQuota() ? BookingChannel::Daily : $this->channel;
    }

    /**
     * The channel the offered places are judged by (v12, §8.4).
     *
     * On a **future day** it is the booking's own channel: an Advance booking is
     * offered only the places an Advance booking may take, which keeps Advance
     * spread across the day (§6.3.2, invariant 11). On the **current day** every
     * remaining place is a Daily place — unused Advance allocation flows to
     * Daily use (§6.1, §8.3 "Available slot") — so all of them are offered,
     * whatever the booking is classified as. Classification itself is never
     * changed by this.
     */
    public function offeredChannel(): BookingChannel
    {
        return $this->pastAdvanceQuota() || $this->day === SessionDay::Today
            ? BookingChannel::Daily
            : $this->channel;
    }
}
