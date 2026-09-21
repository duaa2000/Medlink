<?php

namespace Tests\Feature;

use App\Filament\Resources\ClinicStaffResource\Pages\CreateClinicStaff;
use App\Filament\Resources\ClinicStaffResource\Pages\ListClinicStaff;
use App\Filament\Resources\ClinicStaffResource\Pages\ViewClinicStaff;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ClinicStaffManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_system_admin_can_access_clinic_staff_management(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/admin/clinic-staff');

        $response->assertOk();
    }

    public function test_unauthenticated_user_cannot_access_clinic_staff_management(): void
    {
        $response = $this->from('/admin/login')->get('/admin/clinic-staff');

        $response->assertRedirect('/admin/login');
    }

    /**
     * The standalone create page now legitimately shows a searchable clinic
     * selector (clinic_id) so it can assign the required foreign key —
     * doctor_id is still never a client-editable input; it is derived
     * server-side from whichever clinic is selected.
     */
    public function test_create_form_exposes_a_clinic_selector_but_never_a_raw_doctor_field(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CreateClinicStaff::class)
            ->assertFormFieldExists('clinic_id')
            ->assertFormFieldDoesNotExist('doctor_id');
    }

    public function test_standalone_create_assigns_clinic_and_derives_doctor_server_side(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::query()->create([
            'full_name' => 'Dr. Rana',
            'phone' => '+963900000010',
        ]);
        $clinic = Clinic::query()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Mazzeh',
            'status' => 'active',
        ]);

        Livewire::actingAs($user)
            ->test(CreateClinicStaff::class)
            ->fillForm([
                'clinic_id' => $clinic->id,
                'role' => 'secretary',
                'full_name' => 'Layla Secretary',
                'phone' => '+963912340000',
                'password' => 'Secret789!',
                'password_confirmation' => 'Secret789!',
                'status' => 'active',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $staff = ClinicStaff::query()->where('phone', '+963912340000')->firstOrFail();

        $this->assertSame($clinic->id, $staff->clinic_id);
        $this->assertSame($doctor->id, $staff->doctor_id);
        $this->assertTrue(password_verify('Secret789!', $staff->password));
    }

    public function test_standalone_create_rejects_a_tampered_nonexistent_clinic_id(): void
    {
        $user = User::factory()->create();
        $bogusClinicId = 999999;

        $this->assertDatabaseMissing('clinics', ['id' => $bogusClinicId]);

        Livewire::actingAs($user)
            ->test(CreateClinicStaff::class)
            ->fillForm([
                'clinic_id' => $bogusClinicId,
                'role' => 'secretary',
                'full_name' => 'Ghost Secretary',
                'phone' => '+963912349999',
                'password' => 'Secret000!',
                'password_confirmation' => 'Secret000!',
                'status' => 'active',
            ])
            ->call('create')
            ->assertHasFormErrors(['clinic_id']);

        $this->assertDatabaseMissing('clinic_staff', ['phone' => '+963912349999']);
    }

    public function test_clinic_staff_account_can_be_created_from_selected_clinic_context(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::query()->create([
            'full_name' => 'Dr. Salim',
            'phone' => '+963900000000',
            'email' => 'salim@medlink.test',
            'status' => 'active',
            'is_active' => true,
        ]);
        $clinic = Clinic::query()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Al-Mazraa',
            'contact_phone' => '+963911111111',
            'timezone' => 'Asia/Damascus',
            'status' => 'active',
        ]);

        $staff = $clinic->clinicStaff()->create([
            'doctor_id' => $doctor->id,
            'full_name' => 'Amina Secretary',
            'phone' => '+963912345678',
            'role' => 'secretary',
            'status' => 'active',
            'password' => 'Secret123!',
        ]);

        $this->assertSame($clinic->id, $staff->clinic_id);
        $this->assertSame($doctor->id, $staff->doctor_id);
        $this->assertNotSame('Secret123!', $staff->password);
        $this->assertTrue(password_verify('Secret123!', $staff->password));
    }

    public function test_password_is_not_returned_in_the_staff_table_view(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::query()->create([
            'full_name' => 'Dr. Amina',
            'phone' => '+963900000001',
            'email' => 'amina@medlink.test',
            'status' => 'active',
            'is_active' => true,
        ]);
        $clinic = Clinic::query()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Kafar Souseh',
            'contact_phone' => '+963911111112',
            'timezone' => 'Asia/Damascus',
            'status' => 'active',
        ]);

        ClinicStaff::query()->create([
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctor->id,
            'full_name' => 'John Clerk',
            'phone' => '+963912345679',
            'role' => 'secretary',
            'status' => 'active',
            'password' => 'Secret456!',
        ]);

        $response = $this->actingAs($user)->get('/admin/clinic-staff');

        $response->assertOk();
        $response->assertDontSee('Secret456!');
    }

    public function test_clinic_staff_list_exposes_an_add_clinic_staff_action(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ListClinicStaff::class)
            ->assertSee('Add Clinic Staff');
    }

    public function test_clinic_staff_more_details_view_page_shows_clinic_context(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::query()->create(['full_name' => 'Dr. Context View', 'phone' => '+963900001200']);
        $clinic = Clinic::query()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Context View Clinic',
            'status' => 'active',
        ]);
        $staff = $clinic->clinicStaff()->create([
            'doctor_id' => $doctor->id,
            'full_name' => 'Viewable Staff',
            'phone' => '+963912340099',
            'role' => 'secretary',
            'status' => 'active',
            'password' => 'Secret999!',
        ]);

        Livewire::actingAs($user)
            ->test(ViewClinicStaff::class, ['record' => $staff->getKey()])
            ->assertSee('Viewable Staff')
            ->assertSee('Context View Clinic')
            ->assertDontSee('Secret999!');
    }

    public function test_reset_password_action_sets_a_new_hashed_password(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::query()->create(['full_name' => 'Dr. Resettable', 'phone' => '+963900001201']);
        $clinic = Clinic::query()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Resettable Clinic',
            'status' => 'active',
        ]);
        $staff = $clinic->clinicStaff()->create([
            'doctor_id' => $doctor->id,
            'full_name' => 'Resettable Staff',
            'phone' => '+963912340098',
            'role' => 'secretary',
            'status' => 'active',
            'password' => 'OldSecret111!',
        ]);

        Livewire::actingAs($user)
            ->test(ViewClinicStaff::class, ['record' => $staff->getKey()])
            ->assertActionExists('resetPassword')
            ->callAction('resetPassword', data: [
                'password' => 'NewSecret222!',
                'password_confirmation' => 'NewSecret222!',
            ])
            ->assertHasNoActionErrors();

        $staff->refresh();

        $this->assertFalse(password_verify('OldSecret111!', $staff->password));
        $this->assertTrue(password_verify('NewSecret222!', $staff->password));
    }

    public function test_reset_password_action_requires_matching_confirmation(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::query()->create(['full_name' => 'Dr. Mismatch', 'phone' => '+963900001202']);
        $clinic = Clinic::query()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Mismatch Clinic',
            'status' => 'active',
        ]);
        $staff = $clinic->clinicStaff()->create([
            'doctor_id' => $doctor->id,
            'full_name' => 'Mismatch Staff',
            'phone' => '+963912340097',
            'role' => 'secretary',
            'status' => 'active',
            'password' => 'OldSecret111!',
        ]);

        Livewire::actingAs($user)
            ->test(ViewClinicStaff::class, ['record' => $staff->getKey()])
            ->callAction('resetPassword', data: [
                'password' => 'NewSecret222!',
                'password_confirmation' => 'DoesNotMatch!',
            ])
            ->assertHasActionErrors(['password']);

        $staff->refresh();

        $this->assertTrue(password_verify('OldSecret111!', $staff->password));
    }
}
