<?php

namespace App\Filament\Support;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The System Admin acting in the panel.
 *
 * Only a `users` record on the panel's guard can reach it. The check is repeated
 * where an action is about to remove data, so the service never runs for any
 * other principal however the action was reached.
 */
final class PanelAdmin
{
    public static function current(): User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
