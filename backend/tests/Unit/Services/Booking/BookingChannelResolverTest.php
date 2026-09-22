<?php

namespace Tests\Unit\Services\Booking;

use App\Enums\BookingChannel;
use App\Enums\ChannelRefusal;
use App\Enums\DailyWindowState;
use App\Services\Booking\BookingChannelResolver;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec §7.7 — channel determination, and the patient/staff gate.
 *
 * Pure; no database and no clock.
 */
class BookingChannelResolverTest extends TestCase
{
    private BookingChannelResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new BookingChannelResolver;
    }

    // ---------------------------------------------------------------- patient

    public function test_a_patient_booking_a_future_session_is_advance(): void
    {
        $decision = $this->resolver->forPatient(
            isFutureSession: true,
            windowState: DailyWindowState::NotYetOpen,
            hasAdvanceCapacity: true,
            hasDailyCapacity: true,
        );

        $this->assertSame(BookingChannel::Advance, $decision->channel);
    }

    public function test_a_patient_is_refused_a_future_session_with_no_advance_capacity(): void
    {
        $decision = $this->resolver->forPatient(true, DailyWindowState::NotYetOpen, false, true);

        $this->assertFalse($decision->isAllowed());
        $this->assertSame(ChannelRefusal::NoAdvanceCapacityRemaining, $decision->refusal);
    }

    /**
     * Invariant 16, and the single most important assertion in this file. Daily
     * capacity is plentiful and the session is today — and the patient still
     * cannot have it, because the window has not opened. Advance remains open
     * to them until it runs out.
     */
    public function test_a_patient_cannot_reach_daily_capacity_before_the_window_opens(): void
    {
        $withAdvanceLeft = $this->resolver->forPatient(
            isFutureSession: false,
            windowState: DailyWindowState::NotYetOpen,
            hasAdvanceCapacity: true,
            hasDailyCapacity: true,
        );

        $this->assertSame(
            BookingChannel::Advance,
            $withAdvanceLeft->channel,
            'Today, before the window opens, a patient booking is Advance - never Daily.'
        );

        $withAdvanceGone = $this->resolver->forPatient(
            isFutureSession: false,
            windowState: DailyWindowState::NotYetOpen,
            hasAdvanceCapacity: false,
            hasDailyCapacity: true,
        );

        $this->assertFalse(
            $withAdvanceGone->isAllowed(),
            'Daily capacity must not be handed out early just because Advance is exhausted.'
        );
        $this->assertSame(ChannelRefusal::DailyWindowNotYetOpen, $withAdvanceGone->refusal);
    }

    public function test_a_patient_booking_today_with_the_window_open_is_daily(): void
    {
        $decision = $this->resolver->forPatient(false, DailyWindowState::Open, false, true);

        $this->assertSame(BookingChannel::Daily, $decision->channel);
    }

    public function test_a_patient_is_refused_when_daily_capacity_is_exhausted(): void
    {
        $decision = $this->resolver->forPatient(false, DailyWindowState::Open, true, false);

        $this->assertSame(ChannelRefusal::NoDailyCapacityRemaining, $decision->refusal);
    }

    public function test_a_patient_has_no_route_once_the_window_closes(): void
    {
        $decision = $this->resolver->forPatient(false, DailyWindowState::Closed, true, true);

        $this->assertFalse($decision->isAllowed());
        $this->assertSame(ChannelRefusal::DailyWindowClosed, $decision->refusal);
    }

    /** Booking Policy §6: with Daily disabled the whole capacity is Advance. */
    public function test_a_patient_booking_today_at_a_daily_disabled_clinic_is_advance(): void
    {
        $decision = $this->resolver->forPatient(false, DailyWindowState::Disabled, true, false);

        $this->assertSame(BookingChannel::Advance, $decision->channel);
    }

    public function test_a_past_session_is_refused(): void
    {
        $decision = $this->resolver->pastSession();

        $this->assertFalse($decision->isAllowed());
        $this->assertSame(ChannelRefusal::SessionDateInPast, $decision->refusal);
    }

    // ------------------------------------------------------------------ staff

    /**
     * Invariant 3, and the mistake this class exists to prevent. A walk-in
     * entered by the secretary before the window opens is an *Advance* booking.
     */
    public function test_a_staff_booking_is_not_automatically_daily(): void
    {
        $decision = $this->resolver->forStaff(isFutureSession: false, hasOpened: false);

        $this->assertSame(
            BookingChannel::Advance,
            $decision->channel,
            'A staff booking made before the window opens must be Advance.'
        );
    }

    public function test_a_staff_booking_while_the_window_is_open_is_daily(): void
    {
        $decision = $this->resolver->forStaff(false, true);

        $this->assertSame(BookingChannel::Daily, $decision->channel);
    }

    /**
     * §7.7, §9: staff are gated only by whether the window has opened, never
     * by its later close or by capacity. A staff booking made after the
     * window opened stays Daily even once the window has since closed - this
     * is the bug this fix corrects (it previously fell back to Advance).
     */
    public function test_a_staff_booking_after_the_window_has_closed_is_still_daily(): void
    {
        $decision = $this->resolver->forStaff(false, true);

        $this->assertSame(
            BookingChannel::Daily,
            $decision->channel,
            'A staff booking made after the window opened must stay Daily, even past the midpoint close or with capacity exhausted.'
        );
    }

    public function test_a_staff_booking_for_a_future_session_is_advance(): void
    {
        $this->assertSame(
            BookingChannel::Advance,
            $this->resolver->forStaff(true, true)->channel
        );
    }

    /**
     * §7.4 and §9: staff may add a patient at any time. Both opened-states
     * must yield a channel rather than a refusal - staff are never blocked by
     * the gate that applies to patients.
     */
    public function test_staff_are_never_refused_by_the_window(): void
    {
        foreach ([true, false] as $hasOpened) {
            foreach ([true, false] as $future) {
                $this->assertTrue(
                    $this->resolver->forStaff($future, $hasOpened)->isAllowed(),
                    "Staff must not be gated by hasOpened={$hasOpened}."
                );
            }
        }
    }
}
