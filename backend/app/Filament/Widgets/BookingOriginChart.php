<?php

namespace App\Filament\Widgets;

use App\Models\Visit;
use Filament\Widgets\ChartWidget;

class BookingOriginChart extends ChartWidget
{
    protected ?string $heading = 'Bookings by Origin';

    protected function getType(): string
    {
        return 'doughnut';
    }

    protected function getData(): array
    {
        $bookedByStaff = Visit::query()->whereNotNull('booked_by_staff_id')->count();
        $other = Visit::query()->whereNull('booked_by_staff_id')->count();

        return [
            'datasets' => [[
                'label' => 'Bookings by Origin',
                'data' => [$bookedByStaff, $other],
                'backgroundColor' => ['#399391', '#E5F5F4'],
            ]],
            'labels' => ['Staff-booked', 'Other'],
        ];
    }
}
