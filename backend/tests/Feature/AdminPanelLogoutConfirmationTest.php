<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Tests\TestCase;

class AdminPanelLogoutConfirmationTest extends TestCase
{
    public function test_admin_panel_logout_menu_item_requires_confirmation(): void
    {
        $this->actingAs(User::factory()->create());

        $logoutAction = Filament::getPanel('admin')->getUserMenuItems()['logout'];

        $this->assertTrue($logoutAction->isConfirmationRequired());
    }

    public function test_admin_panel_logout_menu_item_still_posts_to_the_unmodified_logout_url(): void
    {
        $this->actingAs(User::factory()->create());

        $logoutAction = Filament::getPanel('admin')->getUserMenuItems()['logout'];

        $this->assertSame(route('filament.admin.auth.logout'), $logoutAction->getUrl());
        $this->assertTrue($logoutAction->shouldPostToUrl());
    }
}
