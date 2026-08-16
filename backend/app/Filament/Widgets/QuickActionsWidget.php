<?php

namespace App\Filament\Widgets;

use Filament\Widgets\Widget;

class QuickActionsWidget extends Widget
{
    protected string $view = 'filament.widgets.quick-actions';

    public function getViewData(): array
    {
        return [
            'actions' => [
                [
                    'label' => 'Dashboard Overview',
                    'icon' => 'heroicon-o-home',
                    'url' => '/admin',
                ],
                [
                    'label' => 'Today\'s Sessions',
                    'icon' => 'heroicon-o-calendar-days',
                    'url' => '/admin',
                ],
                [
                    'label' => 'Recent Bookings',
                    'icon' => 'heroicon-o-clipboard-document-list',
                    'url' => '/admin',
                ],
                [
                    'label' => 'Needs Attention',
                    'icon' => 'heroicon-o-exclamation-triangle',
                    'url' => '/admin',
                ],
            ],
        ];
    }
}
