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
 * Scheduling Spec §7.1 — the Daily window's opening moment, in both shapes.
 *
 * A clinic states when the window opens either as a fixed wall-clock time
 * (`daily_booking_opens_at` + `daily_booking_opens_days_before`) or as an
 * offset from the session's planned start
 * (`daily_booking_opens_minutes_before`). The difference only shows on a day
 * whose session starts at an unusual hour, which is exactly what the clock
 * shape exists for — and why most of these cases use two sessions with
 * different start times.
 *
 * Unit, like DailyBookingWindowStateTest: opensAt() is a pure function of the
 * configuration, the planned times, and the clock.
 */
class DailyBookingWindowOpeningTimeTest extends TestCase
{
    private DailyBookingWindow $window;

    protected function setUp(): void
    {
        parent::setUp();
        $this->window = new DailyBookingWindow(new SessionSchedule);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function clinic(array $attributes = []): Clinic
    {
        return new Clinic(array_merge([
            'timezone' => 'Asia/Damascus',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => null,
            'daily_booking_opens_at' => null,
            'daily_booking_opens_days_before' => 0,
        ], $attributes));
    }

    private function session(Clinic $clinic, string $startTime = '09:00:00'): SessionVisit
    {
        $session = new SessionVisit([
            'session_date' => '2026-08-25',
            'start_time' => $startTime,
            'end_time' => '13:00:00',
        ]);

        return $session->setRelation('clinic', $clinic);
    }

    private function at(string $dateTime): Carbon
    {
        return Carbon::parse($dateTime, 'Asia/Damascus');
    }

    private function stateAt(Clinic $clinic, SessionVisit $session, string $dateTime): DailyWindowState
    {
        return $this->window->state($clinic, $session, $this->at($dateTime), true);
    }

    // ------------------------------------------------- the clock-time shape

    public function test_a_clock_time_opens_the_window_that_morning(): void
    {
        $clinic = $this->clinic(['daily_booking_opens_at' => '08:00:00']);
        $session = $this->session($clinic);

        $this->assertSame(
            DailyWindowState::NotYetOpen,
            $this->stateAt($clinic, $session, '2026-08-25 07:59:00'),
        );

        $this->assertSame(
            DailyWindowState::Open,
            $this->stateAt($clinic, $session, '2026-08-25 08:00:00'),
        );
    }

    public function test_a_clock_time_can_open_the_window_the_evening_before(): void
    {
        $clinic = $this->clinic([
            'daily_booking_opens_at' => '20:00:00',
            'daily_booking_opens_days_before' => 1,
        ]);
        $session = $this->session($clinic);

        $this->assertSame(
            DailyWindowState::NotYetOpen,
            $this->stateAt($clinic, $session, '2026-08-24 19:59:00'),
        );

        $this->assertSame(
            DailyWindowState::Open,
            $this->stateAt($clinic, $session, '2026-08-24 20:00:00'),
        );
    }

    /**
     * The reason this shape exists. One stored offset lands at a different
     * clock time on a day that starts later; one stored clock time does not.
     */
    public function test_a_clock_time_is_identical_whatever_time_the_session_starts(): void
    {
        $clinic = $this->clinic(['daily_booking_opens_at' => '08:00:00']);

        $morning = $this->session($clinic, '09:00:00');
        $afternoon = $this->session($clinic, '16:00:00');

        foreach ([$morning, $afternoon] as $session) {
            $this->assertSame(
                DailyWindowState::NotYetOpen,
                $this->stateAt($clinic, $session, '2026-08-25 07:59:00'),
            );
            $this->assertSame(
                DailyWindowState::Open,
                $this->stateAt($clinic, $session, '2026-08-25 08:00:00'),
            );
        }
    }

    public function test_an_offset_lands_at_a_different_hour_when_the_session_starts_later(): void
    {
        $clinic = $this->clinic(['daily_booking_opens_minutes_before' => 60]);

        // 09:00 session opens at 08:00; 16:00 session opens at 15:00.
        $this->assertSame(
            DailyWindowState::Open,
            $this->stateAt($clinic, $this->session($clinic, '09:00:00'), '2026-08-25 08:00:00'),
        );
        $this->assertSame(
            DailyWindowState::NotYetOpen,
            $this->stateAt($clinic, $this->session($clinic, '16:00:00'), '2026-08-25 08:00:00'),
        );
    }

    // ------------------------------------------------------------- precedence

    public function test_the_clock_time_wins_when_both_are_configured(): void
    {
        $clinic = $this->clinic([
            'daily_booking_opens_at' => '08:00:00',
            // Would open at 06:00 for a 09:00 session; must be ignored.
            'daily_booking_opens_minutes_before' => 180,
        ]);
        $session = $this->session($clinic);

        $this->assertSame(
            DailyWindowState::NotYetOpen,
            $this->stateAt($clinic, $session, '2026-08-25 07:00:00'),
        );
        $this->assertSame(
            DailyWindowState::Open,
            $this->stateAt($clinic, $session, '2026-08-25 08:00:00'),
        );
    }

    /**
     * The compatibility guarantee: a clinic that has never set a clock time
     * behaves exactly as it did before the column existed.
     */
    public function test_without_a_clock_time_the_offset_still_governs(): void
    {
        $clinic = $this->clinic(['daily_booking_opens_minutes_before' => 120]);
        $session = $this->session($clinic);

        $this->assertSame(
            DailyWindowState::NotYetOpen,
            $this->stateAt($clinic, $session, '2026-08-25 06:59:00'),
        );
        $this->assertSame(
            DailyWindowState::Open,
            $this->stateAt($clinic, $session, '2026-08-25 07:00:00'),
        );
    }

    public function test_with_neither_configured_the_window_never_opens(): void
    {
        $clinic = $this->clinic();
        $session = $this->session($clinic);

        // The conservative reading: a patient is refused Daily rather than
        // handed capacity the clinic never opened.
        $this->assertSame(
            DailyWindowState::NotYetOpen,
            $this->stateAt($clinic, $session, '2026-08-25 10:00:00'),
        );
    }

    public function test_a_disabled_window_ignores_the_clock_time_entirely(): void
    {
        $clinic = $this->clinic([
            'daily_booking_enabled' => false,
            'daily_booking_opens_at' => '08:00:00',
        ]);
        $session = $this->session($clinic);

        $this->assertSame(
            DailyWindowState::Disabled,
            $this->stateAt($clinic, $session, '2026-08-25 10:00:00'),
        );
    }

    // ----------------------------------------------------- the advance boundary

    /**
     * Spec §2: an Advance booking is one created before the window opens. The
     * boundary has to move with whichever shape is configured, or a clinic
     * switching to a clock time would silently keep the old cut-off.
     */
    public function test_the_advance_boundary_follows_the_clock_time(): void
    {
        $clinic = $this->clinic(['daily_booking_opens_at' => '08:00:00']);

        $this->assertTrue(
            $this->window->advanceStillOpen($clinic, '2026-08-25', '09:00:00', $this->at('2026-08-25 07:59:00')),
        );
        $this->assertFalse(
            $this->window->advanceStillOpen($clinic, '2026-08-25', '09:00:00', $this->at('2026-08-25 08:00:00')),
        );
    }

    /**
     * The availability payload publishes `opens_at` to patients, so it has to
     * report the same instant the booking rules enforce.
     */
    public function test_the_published_opening_time_matches_the_clock_time(): void
    {
        $clinic = $this->clinic([
            'daily_booking_opens_at' => '20:00:00',
            'daily_booking_opens_days_before' => 1,
        ]);

        $described = $this->window->describe(
            $clinic,
            '2026-08-25',
            '09:00:00',
            '13:00:00',
            $this->at('2026-08-24 18:00:00'),
            true,
        );

        $this->assertSame('2026-08-24T20:00:00+03:00', $described['opens_at']);
        $this->assertFalse($described['has_opened']);
        $this->assertFalse($described['is_open_now']);
    }
}
