<?php

namespace App\Filament\Widgets;

use App\Models\Visit;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

class BookingChannelChart extends ChartWidget
{
    /** MedLink palette: brand teal for Advance, brand navy for Daily. */
    private const CHANNEL_COLORS = ['#399391', '#0f2e4a'];

    protected ?string $heading = 'Bookings by Channel';

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $advance = Visit::query()->where('booking_channel', 'advance')->count();
        $daily = Visit::query()->where('booking_channel', 'daily')->count();

        return [
            'datasets' => [[
                'label' => 'Bookings',
                'data' => [$advance, $daily],
                'backgroundColor' => self::CHANNEL_COLORS,
                'hoverBackgroundColor' => ['#256868', '#0b2335'],
                'borderWidth' => 0,
                'borderRadius' => 10,
                'maxBarThickness' => 56,
            ]],
            'labels' => ['Advance', 'Daily'],
        ];
    }

    protected function getOptions(): array | RawJs | null
    {
        return [
            'plugins' => [
                'legend' => ['display' => false],
            ],
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                    'grid' => ['color' => '#eef1f2'],
                    'ticks' => ['color' => '#58696d'],
                ],
                'x' => [
                    'grid' => ['display' => false],
                    'ticks' => ['color' => '#58696d'],
                ],
            ],
        ];
    }
}
