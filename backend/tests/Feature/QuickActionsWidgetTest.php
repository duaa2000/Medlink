<?php

namespace Tests\Feature;

use App\Filament\Resources\ClinicStaffResource;
use App\Filament\Resources\DoctorResource;
use App\Filament\Resources\GovernorateResource;
use App\Filament\Resources\SpecializationResource;
use App\Filament\Widgets\QuickActionsWidget;
use Tests\TestCase;

class QuickActionsWidgetTest extends TestCase
{
    /**
     * As of Stage 3, SpecializationResource and GovernorateResource are real,
     * registered Resources — Quick Actions now links to all 5 destinations
     * directly via getUrl(), with no class_exists() guard needed.
     */
    public function test_quick_actions_link_to_all_five_real_routes(): void
    {
        $actions = (new QuickActionsWidget())->getViewData()['actions'];
        $urls = array_column($actions, 'url');

        $this->assertContains(DoctorResource::getUrl('create'), $urls);
        $this->assertContains(DoctorResource::getUrl('index'), $urls);
        $this->assertContains(ClinicStaffResource::getUrl('index'), $urls);
        $this->assertContains(SpecializationResource::getUrl('index'), $urls);
        $this->assertContains(GovernorateResource::getUrl('index'), $urls);

        $this->assertCount(5, $actions);

        foreach ($urls as $url) {
            $this->assertNotSame('/admin', $url);
        }
    }

    public function test_quick_actions_labels_match_the_approved_set(): void
    {
        $actions = (new QuickActionsWidget())->getViewData()['actions'];
        $labels = array_column($actions, 'label');

        $this->assertSame([
            'Add Doctor',
            'Manage Doctors & Clinics',
            'Manage Clinic Staff',
            'Manage Specializations',
            'Manage Governorates',
        ], $labels);
    }
}
