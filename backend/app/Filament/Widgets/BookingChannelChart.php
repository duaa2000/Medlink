<?php

namespace App\Filament\Widgets;

use App\Models\Visit;
use Filament\Widgets\ChartWidget;

class BookingChannelChart extends ChartWidget
{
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
                'backgroundColor' => ['#399391', '#0F2E4A'],
            ]],
            'labels' => ['Advance', 'Daily'],
        ];
    }
}
