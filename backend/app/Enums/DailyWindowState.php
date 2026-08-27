<?php

namespace App\Enums;

/**
 * Scheduling Spec §7.1–§7.2 — where a session sits relative to its Daily
 * booking window.
 *
 * The window opens at a clinic-configured offset before the planned start and
 * closes at the earliest of the planned-duration midpoint, staff stopping
 * intake, or Daily Capacity being reached.
 *
 * These three states are not interchangeable with "before/after the planned
 * start": a late doctor does not hold the window open, and the midpoint can
 * pass before a single patient has been seen (§7.2).
 */
enum DailyWindowState: string
{
    /** Daily booking is configured but its opening moment has not arrived. */
    case NotYetOpen = 'not_yet_open';

    case Open = 'open';

    case Closed = 'closed';

    /** The clinic does not accept Daily bookings at all; capacity is entirely Advance. */
    case Disabled = 'disabled';
}
