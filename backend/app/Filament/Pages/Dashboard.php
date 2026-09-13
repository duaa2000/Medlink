<?php

namespace App\Filament\Pages;

use BackedEnum;
use App\Filament\Widgets\AdminOverviewWidget;
use App\Filament\Widgets\BookingChannelChart;
use App\Filament\Widgets\BookingOriginChart;
use App\Filament\Widgets\NeedsAttentionWidget;
use App\Filament\Widgets\QuickActionsWidget;
use App\Filament\Widgets\RecentBookingsTableWidget;
use App\Filament\Widgets\TodayOverviewWidget;
use App\Filament\Widgets\TodaySessionsTableWidget;
use App\Filament\Widgets\WeeklyWorkingHoursTableWidget;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends BaseDashboard
{
    public static function getNavigationIcon(): string | BackedEnum | Htmlable | null
    {
        return 'heroicon-o-home';
    }

    public function getColumns(): int
    {
        return 2;
    }

    public function getWidgets(): array
    {
        return [
            QuickActionsWidget::class,
            AdminOverviewWidget::class,
            TodayOverviewWidget::class,
            BookingChannelChart::class,
            BookingOriginChart::class,
            TodaySessionsTableWidget::class,
            WeeklyWorkingHoursTableWidget::class,
            RecentBookingsTableWidget::class,
            NeedsAttentionWidget::class,
        ];
    }
}
