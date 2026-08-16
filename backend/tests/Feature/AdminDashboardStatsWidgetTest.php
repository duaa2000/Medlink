<?php

namespace Tests\Feature;

use App\Filament\Widgets\AdminOverviewWidget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardStatsWidgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_widget_is_available_for_admin_users(): void
    {
        $this->assertTrue(class_exists(AdminOverviewWidget::class));

        $user = User::factory()->create([
            'email' => 'admin@medlink.test',
        ]);

        $response = $this->actingAs($user)->get('/admin');

        $response->assertOk();
    }
}
