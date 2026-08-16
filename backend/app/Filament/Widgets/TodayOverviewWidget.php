<?php

namespace App\Filament\Widgets;

use App\Models\Visit;
use Filament\Support\Enums\IconPosition;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TodayOverviewWidget extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $bookedToday = Visit::query()
            ->whereNotNull('booked_at')
            ->whereDate('booked_at', today())
            ->count();

        $advanceToday = Visit::query()
            ->whereDate('booked_at', today())
            ->where('booking_channel', 'advance')
            ->count();

        $dailyToday = Visit::query()
            ->whereDate('booked_at', today())
            ->where('booking_channel', 'daily')
            ->count();

        $overCapacity = Visit::query()
            ->where('is_over_capacity', true)
            ->count();

        return [
            Stat::make('Active Appointments Today', $bookedToday)
                ->description('Bookings created today')
                ->descriptionIcon('heroicon-o-calendar-days', IconPosition::Before)
                ->color('primary'),
            Stat::make('Advance Bookings Today', $advanceToday)
                ->description('Advance bookings created today')
                ->descriptionIcon('heroicon-o-arrow-up-right', IconPosition::Before)
                ->color('success'),
            Stat::make('Daily Bookings Today', $dailyToday)
                ->description('Daily bookings created today')
                ->descriptionIcon('heroicon-o-clock', IconPosition::Before)
                ->color('warning'),
            Stat::make('Over-capacity Bookings', $overCapacity)
                ->description('Stored over-capacity bookings')
                ->descriptionIcon('heroicon-o-exclamation-triangle', IconPosition::Before)
                ->color('danger'),
        ];
    }
}
