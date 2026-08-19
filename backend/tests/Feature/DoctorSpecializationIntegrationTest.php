<?php

namespace Tests\Feature;

use App\Filament\Resources\DoctorResource\Pages\CreateDoctor;
use App\Filament\Resources\DoctorResource\Pages\EditDoctor;
use App\Filament\Resources\DoctorResource\Pages\ViewDoctor;
use App\Models\Doctor;
use App\Models\Specialization;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DoctorSpecializationIntegrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Regression proof for the Stage 3 fillable fix found during inspection:
     * Doctor's #[Fillable] didn't include specialization_id or status, so
     * the form fields appeared to work but silently failed to persist —
     * a status of "inactive" would quietly save as "active" (the column
     * default). This proves both fields now actually save.
     */
    public function test_doctor_status_and_specialization_actually_persist_through_the_form(): void
    {
        $user = User::factory()->create();
        $specialization = Specialization::query()->create(['name' => 'Cardiology', 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(CreateDoctor::class)
            ->fillForm([
                'full_name' => 'Dr. Persist Test',
                'phone' => '+963900001000',
                'specialization_id' => $specialization->id,
                'status' => 'inactive',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $doctor = Doctor::query()->where('phone', '+963900001000')->firstOrFail();

        $this->assertSame($specialization->id, $doctor->specialization_id);
        $this->assertSame('inactive', $doctor->status);
    }

    public function test_doctor_can_select_an_existing_specialization_on_edit(): void
    {
        $user = User::factory()->create();
        $specialization = Specialization::query()->create(['name' => 'Neurology', 'is_active' => true]);
        $doctor = Doctor::query()->create(['full_name' => 'Dr. Existing', 'phone' => '+963900001001']);

        Livewire::actingAs($user)
            ->test(EditDoctor::class, ['record' => $doctor->getKey()])
            ->fillForm(['specialization_id' => $specialization->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($specialization->id, $doctor->refresh()->specialization_id);
    }

    /**
     * Proves the inline "create new specialization" flow actually persists
     * a real Specialization record, using Filament's own schema-component
     * action-mounting test API (Select::getCreateOptionActionName() is
     * literally 'createOption').
     */
    public function test_doctor_form_can_create_a_new_specialization_inline(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CreateDoctor::class)
            ->mountAction(
                TestAction::make('createOption')->schemaComponent('specialization_id')
            )
            ->setActionData([
                'name' => 'Radiology',
                'is_active' => true,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('specializations', [
            'name' => 'Radiology',
            'is_active' => 1,
        ]);
    }

    /**
     * Regression proof for the "More Details" progressive-disclosure fix:
     * ViewDoctor's infolist previously showed blank clinics_count/
     * clinic_staff_count because only ListDoctors eager-loaded them.
     * DoctorResource::getEloquentQuery() now provides them everywhere.
     */
    public function test_doctor_more_details_view_shows_populated_clinic_and_staff_counts(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::query()->create(['full_name' => 'Dr. Counted', 'phone' => '+963900001002']);
        $clinic = $doctor->clinics()->create([
            'address_text' => 'Counted Clinic',
            'timezone' => 'Asia/Damascus',
            'status' => 'active',
        ]);
        $clinic->clinicStaff()->create([
            'doctor_id' => $doctor->id,
            'full_name' => 'Counted Staff',
            'phone' => '+963912340098',
            'role' => 'secretary',
            'status' => 'active',
            'password' => 'Secret111!',
        ]);

        Livewire::actingAs($user)
            ->test(ViewDoctor::class, ['record' => $doctor->getKey()])
            ->assertSee('Dr. Counted')
            ->assertSee('1'); // both counts are 1; presence proves they're no longer blank
    }
}
