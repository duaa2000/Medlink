<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Component;

/**
 * "Remember me" for System Admin is always on and not user-facing — see
 * config/auth.php's `remember_ttl_days` doc block. The checkbox is kept
 * (hidden) rather than the credentials array touched, so the rest of the
 * vendor `authenticate()` flow, including its rate limiting and timebox
 * behaviour, stays untouched.
 */
class Login extends BaseLogin
{
    protected function getRememberFormComponent(): Component
    {
        return Checkbox::make('remember')
            ->default(true)
            ->dehydrated()
            ->hidden();
    }
}
