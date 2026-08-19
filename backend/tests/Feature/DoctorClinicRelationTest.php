<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DoctorClinicRelationTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_can_have_a_basic_clinic_record_assigned_in_context(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::query()->create([
            'full_name' => 'Dr. Salim',
            'phone' => '+963900000000',
            'email' => 'salim@medlink.test',
            'status' => 'active',
            'is_active' => true,
        ]);

        $clinic = $doctor->clinics()->create([
            'address_text' => 'Al-Mazraa',
            'contact_phone' => '+963911111111',
            'timezone' => 'Asia/Damascus',
            'status' => 'active',
        ]);

        $this->assertEquals($doctor->id, $clinic->doctor_id);
        $this->assertTrue($doctor->clinics()->whereKey($clinic->id)->exists());

        $response = $this->actingAs($user)->get('/admin/doctors/' . $doctor->id . '/edit');
        $response->assertOk();
    }
}
