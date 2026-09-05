<?php

namespace App\Filament\Support;

/**
 * Presentation-only mapping from a stored status value to a Filament colour
 * name, so the admin panel's status pills read the same wherever they appear.
 *
 * This carries no domain meaning: nothing here decides, validates or derives
 * a status, and adding or removing a case changes only how an existing value
 * is painted. Unknown values fall back to `gray` rather than throwing, so a
 * future enum value can never break a list page.
 */
final class StatusBadgeColor
{
    /** @var array<string, string> */
    private const VISIT = [
        'booked' => 'primary',
        'called' => 'info',
        'in_progress' => 'info',
        'completed' => 'gray',
        'deferred' => 'warning',
        'no_show' => 'warning',
        'cancelled' => 'danger',
    ];

    /** @var array<string, string> */
    private const SESSION = [
        'open' => 'primary',
        'paused' => 'warning',
        'completed' => 'gray',
        'cancelled' => 'danger',
    ];

    public static function forVisit(?string $status): string
    {
        return self::VISIT[$status] ?? 'gray';
    }

    public static function forSession(?string $status): string
    {
        return self::SESSION[$status] ?? 'gray';
    }
}
