<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ClinicStaffResource;
use App\Filament\Resources\DoctorResource;
use App\Filament\Resources\GovernorateResource;
use App\Filament\Resources\SpecializationResource;
use Filament\Widgets\Widget;

class QuickActionsWidget extends Widget
{
    protected string $view = 'filament.widgets.quick-actions';

    /**
     * Spans the full Dashboard grid width (Dashboard::getColumns() = 2) so
     * the actions row isn't confined to half the page before it even gets
     * to lay out its own columns.
     */
    protected int | string | array $columnSpan = 'full';

    public function getViewData(): array
    {
        return [
            'actions' => [
                [
                    'label' => 'Add Doctor',
                    'icon' => 'heroicon-o-user-plus',
                    'url' => DoctorResource::getUrl('create'),
                ],
                [
                    'label' => 'Manage Doctors & Clinics',
                    'icon' => 'heroicon-o-building-office-2',
                    'url' => DoctorResource::getUrl('index'),
                ],
                [
                    'label' => 'Manage Clinic Staff',
                    'icon' => 'heroicon-o-users',
                    'url' => ClinicStaffResource::getUrl('index'),
                ],
                [
                    'label' => 'Manage Specializations',
                    'icon' => 'heroicon-o-academic-cap',
                    'url' => SpecializationResource::getUrl('index'),
                ],
                [
                    'label' => 'Manage Governorates',
                    'icon' => 'heroicon-o-map',
                    'url' => GovernorateResource::getUrl('index'),
                ],
            ],
        ];
    }
}
