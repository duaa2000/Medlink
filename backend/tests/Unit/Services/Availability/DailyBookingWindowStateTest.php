<?php

namespace Tests\Unit\Services\Availability;

use App\Enums\DailyWindowState;
use App\Models\Clinic;
use App\Models\SessionVisit;
use App\Services\Availability\DailyBookingWindow;
use App\Services\Sessions\SessionSchedule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec §7.1–§7.2 — the Daily window's state and its closing moment.
 *
 * Unit, not feature: `state()` and `closesAt()` are pure functions of the
 * clinic's configuration, the session's planned times, and the clock. Models
 * are built in memory and never saved, so the rules can be pinned without a
 * database and without an ambient clock.
 *
 * Every case uses a session planned 09:00–13:00, so the planned midpoint —
 * the only close trigger that can currently fire — is 11:00.
 */
class DailyBookingWindowStateTest extends TestCase
{
    private DailyBookingWindow $window;

    protected function setUp(): void
    {
        parent::setUp();
        $this->window = new DailyBookingWindow(new SessionSchedule);
    }

    private function clinic(bool $enabled = true, ?int $opensMinutesBefore = 120): Clinic
    {
        return new Clinic([
            'timezone' => 'Asia/Damascus',
            'daily_booking_enabled' => $enabled,
            'daily_booking_opens_minutes_before' => $opensMinutesBefore,
        ]);
    }

    private function session(Clinic $clinic): SessionVisit
    {
        $session = new SessionVisit([
            'session_date' => '2026-08-25',
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
        ]);

        return $session->setRelation('clinic', $clinic);
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse("2026-08-25 {$time}:00", 'Asia/Damascus');
    }

    // ------------------------------------------------------ closesAt (§7.2.1)

    public function test_the_window_closes_at_the_midpoint_of_the_planned_duration(): void
    {
        $clinic = $this->clinic();

        $this->assertSame(
            '2026-08-25T11:00:00+03:00',
            $this->window->closesAt($this->session($clinic))->toIso8601String(),
        );
    }

    /**
     * §7.2: planned throughout. A session that started late — or has not started
     * at all — does not move the closing moment, which is the whole point of
     * anchoring it on the plan rather than on `actual_started_at`.
     */
    public function test_a_late_or_unstarted_session_does_not_move_the_closing_moment(): void
    {
        $clinic = $this->clinic();
        $session = $this->session($clinic);

        // Raw rather than assigned: writing a cast datetime would reach for a
        // database connection this unit test deliberately does not have.
        $session->setRawAttributes(
            ['actual_started_at' => '2026-08-25 10:30:00'] + $session->getAttributes(),
        );

        $this->assertSame(
            '2026-08-25T11:00:00+03:00',
            $this->window->closesAt($session)->toIso8601String(),
        );
    }

    // --------------------------------------------------------- state (§7.1–2)

    public function test_a_clinic_that_does_not_accept_daily_bookings_has_no_window(): void
    {
        $clinic = $this->clinic(enabled: false);

        $this->assertSame(
            DailyWindowState::Disabled,
            $this->window->state($clinic, $this->session($clinic), $this->at('10:00'), true),
        );
    }

    public function test_the_window_is_not_yet_open_before_its_opening_moment(): void
    {
        $clinic = $this->clinic();

        // Opens 120 minutes before the 09:00 planned start, so 07:00.
        $this->assertSame(
            DailyWindowState::NotYetOpen,
            $this->window->state($clinic, $this->session($clinic), $this->at('06:59'), true),
        );
    }

    public function test_the_window_is_open_from_its_opening_moment(): void
    {
        $clinic = $this->clinic();

        $this->assertSame(
            DailyWindowState::Open,
            $this->window->state($clinic, $this->session($clinic), $this->at('07:00'), true),
        );
    }

    /**
     * An enabled window with no configured offset has no opening moment. Read
     * as not-yet-open rather than open: a patient is refused Daily rather than
     * handed capacity the clinic never opened (invariant 16).
     */
    public function test_an_enabled_window_with_no_configured_offset_is_treated_as_not_yet_open(): void
    {
        $clinic = $this->clinic(opensMinutesBefore: null);

        $this->assertSame(
            DailyWindowState::NotYetOpen,
            $this->window->state($clinic, $this->session($clinic), $this->at('12:00'), true),
        );
    }

    public function test_the_window_closes_once_the_midpoint_has_passed(): void
    {
        $clinic = $this->clinic();

        $this->assertSame(
            DailyWindowState::Open,
            $this->window->state($clinic, $this->session($clinic), $this->at('10:59'), true),
        );

        $this->assertSame(
            DailyWindowState::Closed,
            $this->window->state($clinic, $this->session($clinic), $this->at('11:00'), true),
        );
    }

    /**
     * §7.2's third trigger. With the placement map, "Daily Capacity reached" is
     * simply "no unclaimed position remains" — the caller counts under the
     * session lock and passes the answer in.
     */
    public function test_the_window_closes_when_no_capacity_remains_even_before_the_midpoint(): void
    {
        $clinic = $this->clinic();

        $this->assertSame(
            DailyWindowState::Closed,
            $this->window->state($clinic, $this->session($clinic), $this->at('09:30'), false),
        );
    }

    /**
     * Exhausted capacity does not retroactively open a window that has not
     * opened yet: the opening check comes first, so the state stays
     * NotYetOpen rather than jumping to Closed.
     */
    public function test_capacity_does_not_close_a_window_that_has_not_opened(): void
    {
        $clinic = $this->clinic();

        $this->assertSame(
            DailyWindowState::NotYetOpen,
            $this->window->state($clinic, $this->session($clinic), $this->at('06:00'), false),
        );
    }

    // ----------------------------------------------------------- hasOpened

    public function test_has_opened_is_false_before_the_opening_moment(): void
    {
        $clinic = $this->clinic();

        $this->assertFalse(
            $this->window->hasOpened($clinic, '2026-08-25', '09:00:00', $this->at('06:59')),
        );
    }

    /**
     * §7.7, §9: unlike state(), hasOpened() stays true past the midpoint
     * close and regardless of capacity - staff are gated only by the
     * opening moment, never by the window's later close.
     */
    public function test_has_opened_stays_true_after_the_midpoint_close(): void
    {
        $clinic = $this->clinic();

        $this->assertTrue(
            $this->window->hasOpened($clinic, '2026-08-25', '09:00:00', $this->at('11:00')),
        );

        $this->assertTrue(
            $this->window->hasOpened($clinic, '2026-08-25', '09:00:00', $this->at('12:00')),
        );
    }

    public function test_has_opened_is_false_with_no_configured_opening_offset(): void
    {
        $clinic = $this->clinic(opensMinutesBefore: null);

        $this->assertFalse(
            $this->window->hasOpened($clinic, '2026-08-25', '09:00:00', $this->at('12:00')),
        );
    }
}
