<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Specialization;
use Database\Factories\GovernorateFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_page_loads(): void
    {
        $this->get('/')->assertOk();
    }

    public function test_active_doctor_with_active_clinic_is_listed_with_name_specialization_and_location(): void
    {
        $doctor = $this->makeListedDoctor(
            fullName: 'Dr Amina Haddad',
            specializationName: 'Cardiology',
            addressText: 'Al Nour Clinic',
            governorateCode: 'Damascus',
        );

        $response = $this->get('/');

        $response->assertOk()
            ->assertSee($doctor->full_name)
            ->assertSee('Cardiology')
            ->assertSee('Al Nour Clinic — دمشق', escape: false);
    }

    public function test_inactive_doctor_is_not_listed(): void
    {
        $doctor = $this->makeListedDoctor(fullName: 'Dr Hidden Inactive');
        $doctor->update(['status' => 'inactive']);

        $this->get('/')->assertOk()->assertDontSee('Dr Hidden Inactive');
    }

    public function test_soft_deleted_doctor_is_not_listed(): void
    {
        $doctor = $this->makeListedDoctor(fullName: 'Dr Hidden Deleted');
        $doctor->delete();

        $this->get('/')->assertOk()->assertDontSee('Dr Hidden Deleted');
    }

    public function test_doctor_whose_only_clinic_is_inactive_is_not_listed(): void
    {
        $doctor = $this->makeListedDoctor(fullName: 'Dr Hidden NoClinic');
        $doctor->clinics()->update(['status' => 'inactive']);

        $this->get('/')->assertOk()->assertDontSee('Dr Hidden NoClinic');
    }

    public function test_sensitive_doctor_fields_are_never_rendered(): void
    {
        $doctor = $this->makeListedDoctor(fullName: 'Dr Private Fields');
        $doctor->update([
            'phone' => '+963900111222',
            'email' => 'private.doctor@example.test',
            'photo_path' => 'doctors/private-photo.jpg',
        ]);
        $doctor->clinics()->update([
            'contact_phone' => '+963900333444',
            'examination_fee' => 12345.00,
            'patient_notes' => 'Confidential clinic note',
        ]);

        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('Dr Private Fields')
            ->assertDontSee('+963900111222')
            ->assertDontSee('private.doctor@example.test')
            ->assertDontSee('private-photo.jpg')
            ->assertDontSee('+963900333444')
            ->assertDontSee('12345')
            ->assertDontSee('Confidential clinic note');
    }

    public function test_all_active_clinic_locations_are_listed_for_a_multi_clinic_doctor(): void
    {
        $doctor = $this->makeListedDoctor(
            fullName: 'Dr Many Clinics',
            addressText: 'First Clinic',
            governorateCode: 'Aleppo',
        );

        Clinic::factory()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Second Clinic',
            'status' => 'active',
        ]);

        // An inactive clinic of a listed doctor must not contribute a location.
        Clinic::factory()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Closed Clinic',
            'status' => 'inactive',
        ]);

        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('First Clinic — حلب', escape: false)
            ->assertSee('Second Clinic')
            ->assertDontSee('Closed Clinic');
    }

    public function test_empty_state_is_rendered_when_no_doctor_qualifies(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('قائمة الأطباء قيد التحديث', escape: false)
            ->assertDontSee('data-ml-doctors-next', escape: false);
    }

    public function test_pager_is_absent_for_six_or_fewer_doctors(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->makeListedDoctor(fullName: "Dr Listed {$i}");
        }

        $this->get('/')
            ->assertOk()
            ->assertDontSee('data-ml-doctors-next', escape: false);
    }

    public function test_pager_is_rendered_and_every_doctor_is_present_beyond_six(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->makeListedDoctor(fullName: "Dr Listed {$i}");
        }

        $response = $this->get('/');

        $response->assertOk()->assertSee('data-ml-doctors-next', escape: false);

        // The seventh doctor lives on the second group, which is rendered but
        // hidden — never dropped.
        for ($i = 1; $i <= 7; $i++) {
            $response->assertSee("Dr Listed {$i}");
        }
    }

    private function makeListedDoctor(
        string $fullName,
        ?string $specializationName = null,
        ?string $addressText = 'Some Clinic',
        ?string $governorateCode = null,
    ): Doctor {
        $doctor = Doctor::factory()->create([
            'full_name' => $fullName,
            'status' => 'active',
            'specialization_id' => $specializationName === null
                ? null
                : Specialization::factory()->create(['name' => $specializationName])->id,
        ]);

        Clinic::factory()->create([
            'doctor_id' => $doctor->id,
            'address_text' => $addressText,
            // The 14 governorates are seeded by migration and their columns are
            // ENUMs, so they are fetched rather than created.
            'governorate_id' => $governorateCode === null
                ? null
                : GovernorateFactory::ensure($governorateCode)->id,
            'status' => 'active',
        ]);

        return $doctor;
    }
}
