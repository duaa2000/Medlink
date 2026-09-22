<?php

namespace App\Providers\Filament;

use Filament\Actions\Action;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->brandName('MedLink')
            ->brandLogo(asset('images/brands/MedLink.png'))
            ->brandLogoHeight('2.5rem')
            ->favicon(asset('images/brands/MedLink.png'))
            ->font('Tajawal', provider: LocalFontProvider::class)
            ->colors([
                'primary' => Color::hex('#399391'),
            ])
            ->viteTheme('resources/css/filament/admin/theme.css')
            // Shell proportions from the redesign: a 262px navigation rail that
            // the user can collapse, and content that fills the remaining width
            // instead of being centred in a 7xl column.
            ->sidebarWidth('16.375rem')
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth(Width::Full)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
                \App\Filament\Widgets\AdminOverviewWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->userMenuItems([
                // Same label, icon, and postToUrl() behaviour as Filament's
                // default logout item — only a confirmation step is added in
                // front of the existing, unmodified logout mechanism.
                'logout' => Action::make('logout')
                    ->label(__('filament-panels::layout.actions.logout.label'))
                    ->icon(Heroicon::ArrowLeftEndOnRectangle)
                    // Resolved lazily: at panel registration time (when this
                    // array literal is built) no panel is yet the registered
                    // default, so Filament::getLogoutUrl() would throw.
                    ->url(fn (): string => Filament::getLogoutUrl())
                    ->postToUrl()
                    ->requiresConfirmation()
                    ->modalHeading('Log out')
                    ->modalDescription('Are you sure you want to log out?'),
            ]);
    }
}
