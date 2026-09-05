<?php

namespace App\Filament\Widgets;

use App\Models\Visit;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

class BookingOriginChart extends ChartWidget
{
    /** MedLink palette: brand teal for staff-booked, brand navy for the rest. */
    private const ORIGIN_COLORS = ['#399391', '#0f2e4a'];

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
                'backgroundColor' => self::ORIGIN_COLORS,
                'hoverBackgroundColor' => ['#256868', '#0b2335'],
                'borderColor' => '#ffffff',
                'borderWidth' => 4,
            ]],
            'labels' => ['Staff-booked', 'Other'],
        ];
    }

    protected function getOptions(): array | RawJs | null
    {
        return [
            // The mockup draws this as a thin ring with the legend beside it.
            'cutout' => '68%',
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                    'labels' => [
                        'color' => '#58696d',
                        'usePointStyle' => true,
                        'boxWidth' => 8,
                    ],
                ],
            ],
        ];
    }
}
