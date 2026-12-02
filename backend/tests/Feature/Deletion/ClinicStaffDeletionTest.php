<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Filament\Resources\ClinicResource\Pages\ViewClinic;
use App\Filament\Resources\ClinicResource\RelationManagers\ClinicStaffRelationManager;
use App\Filament\Support\DeletionConfirmation;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\User;
use App\Models\Visit;
use App\Services\Auth\ClinicStaffAuthService;
use App\Services\Deletion\ClinicStaffDeletionService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class ClinicStaffDeletionTest extends TestCase
{
    use BuildsNotifications;
    use RefreshDatabase;

    private function service(): ClinicStaffDeletionService
    {
        return app(ClinicStaffDeletionService::class);
    }

    private function visitBookedBy(ClinicStaff $staff): Visit
    {
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        return Visit::factory()->forSession($session)->bookedByStaff($staff)->create();
    }

    private function page(Clinic $clinic): Testable
    {
        return Livewire::actingAs(User::factory()->create())->test(ClinicStaffRelationManager::class, [
            'ownerRecord' => $clinic,
            'pageClass' => ViewClinic::class,
        ]);
    }

    public function test_a_recoverable_deletion_ends_the_login_and_the_tokens_but_keeps_the_appointments(): void
    {
        $staff = ClinicStaff::factory()->create(['phone' => '+963911111111', 'password' => 'Secret-123']);
        $bearer = $staff->createToken('t')->plainTextToken;
        $visit = $this->visitBookedBy($staff);

        $this->withToken($bearer)->getJson('/api/v1/staff/me')->assertOk();

        $this->service()->delete($staff, DeletionMode::Soft, User::factory()->create());

        $this->assertSoftDeleted($staff);
        $this->assertSame($staff->id, $visit->fresh()->booked_by_staff_id);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $staff->id]);

        $this->app['auth']->forgetGuards();
        $this->withToken($bearer)->getJson('/api/v1/staff/me')->assertUnauthorized();

        $this->expectException(ValidationException::class);
        app(ClinicStaffAuthService::class)->attemptLogin('+963911111111', 'Secret-123');
    }

    public function test_a_permanent_deletion_erases_the_account_and_clears_what_pointed_at_it(): void
    {
        $staff = ClinicStaff::factory()->create();
        $other = ClinicStaff::factory()->create();
        $visit = $this->visitBookedBy($staff);
        $addressedToStaff = $this->notification($staff->clinic, staff: $staff);
        $addressedToOther = $this->notification($other->clinic, staff: $other);

        $this->service()->delete($staff, DeletionMode::Permanent, User::factory()->create());

        $this->assertDatabaseMissing('clinic_staff', ['id' => $staff->id]);
        $this->assertNull($visit->fresh()->booked_by_staff_id);
        $this->assertDatabaseMissing('notifications', ['id' => $addressedToStaff->id]);
        $this->assertDatabaseHas('notifications', ['id' => $addressedToOther->id]);
        $this->assertNotNull($other->fresh());
    }

    public function test_a_second_call_is_a_no_op(): void
    {
        $staff = ClinicStaff::factory()->create();
        $admin = User::factory()->create();

        $this->service()->delete($staff, DeletionMode::Soft, $admin);
        $stamp = ClinicStaff::withTrashed()->find($staff->id)->deleted_at;

        $this->travel(5)->minutes();
        $this->service()->delete($staff, DeletionMode::Soft, $admin);

        $this->assertTrue($stamp->equalTo(ClinicStaff::withTrashed()->find($staff->id)->deleted_at));
    }

    public function test_the_relation_manager_button_demands_the_typed_confirmation(): void
    {
        $staff = ClinicStaff::factory()->create();
        $clinic = $staff->clinic;

        foreach (['', 'delete', 'DELETE', 'Delete?'] as $wrong) {
            $this->page($clinic)->callAction(TestAction::make('delete')->table($staff), data: [
                'deletion_type' => DeletionMode::Soft->value,
                'confirmation' => $wrong,
            ])->assertHasActionErrors(['confirmation']);

            $this->assertNotSoftDeleted($staff);
        }

        $this->page($clinic)->callAction(TestAction::make('delete')->table($staff), data: [
            'deletion_type' => DeletionMode::Soft->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $this->assertSoftDeleted($staff);
    }

    public function test_the_relation_manager_button_can_delete_permanently(): void
    {
        $staff = ClinicStaff::factory()->create();

        $this->page($staff->clinic)->callAction(TestAction::make('delete')->table($staff), data: [
            'deletion_type' => DeletionMode::Permanent->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $this->assertDatabaseMissing('clinic_staff', ['id' => $staff->id]);
    }
}
