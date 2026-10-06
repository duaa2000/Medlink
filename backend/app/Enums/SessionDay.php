<?php

namespace App\Enums;

/**
 * How a session's date relates to today in the clinic's own timezone.
 *
 * One answer for every caller that needs it — channel classification (Spec
 * §7.7) and the offered-places rule for the current day (Spec v12, §8.4) — so a
 * clinic east or west of the server never gains or loses a day at the boundary
 * in one place and not the other.
 */
enum SessionDay: string
{
    case Past = 'past';
    case Today = 'today';
    case Future = 'future';
}
