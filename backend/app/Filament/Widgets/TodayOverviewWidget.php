<?php

namespace App\Filament\Widgets;

use App\Models\Visit;
use Filament\Support\Enums\IconPosition;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TodayOverviewWidget extends StatsOverviewWidget
{
    /**
     * Visit statuses that do not count as an "Active Appointment" per the
     * approved Booking Policy (docs/MedLink_Booking_Policy.docx, §2):
     * "an appointment that is not cancelled or deleted". Soft-deleted visits
     * are already excluded automatically by the model's SoftDeletes scope.
     */
    private const INACTIVE_VISIT_STATUSES = ['cancelled'];

    protected function getStats(): array
    {
        $bookedToday = Visit::query()
            ->whereNotNull('booked_at')
            ->whereDate('booked_at', today())
            ->whereNotIn('status', self::INACTIVE_VISIT_STATUSES)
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
                ->description('Bookings created today, excluding cancelled')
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
