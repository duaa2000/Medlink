<?php

namespace Tests\Feature;

use App\Filament\Resources\VisitResource\Pages\EditVisit;
use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class VisitResourceImmutableFieldsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * fillForm() sets the Livewire component's underlying state directly,
     * bypassing the disabled UI control entirely — the same class of bypass
     * the Filament vendor source warns disabled() alone cannot stop. This
     * proves the server-side guarantee, not just the UI cosmetics.
     */
    public function test_queue_number_booking_channel_and_over_capacity_cannot_be_changed_through_the_edit_form(): void
    {
        $admin = User::factory()->create();
        $visit = $this->makeVisit();

        Livewire::actingAs($admin)
            ->test(EditVisit::class, ['record' => $visit->getKey()])
            ->assertFormFieldDisabled('queue_number')
            ->assertFormFieldDisabled('booking_channel')
            ->assertFormFieldDisabled('is_over_capacity')
            ->fillForm([
                'queue_number' => 999,
                'booking_channel' => 'daily',
                'is_over_capacity' => true,
                'status' => 'called',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $visit->refresh();

        $this->assertSame(1, $visit->queue_number);
        $this->assertSame('advance', $visit->booking_channel);
        $this->assertFalse($visit->is_over_capacity);
        // A legitimate, non-locked field still saves normally.
        $this->assertSame('called', $visit->status);
    }

    private function makeVisit(): Visit
    {
        $doctor = Doctor::query()->create([
            'full_name' => 'Dr. Visit',
            'phone' => '+963900000700',
        ]);

        $clinic = Clinic::query()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Visit Test Clinic',
            'status' => 'active',
        ]);

        $sessionVisit = SessionVisit::query()->create([
            'clinic_id' => $clinic->id,
            'session_date' => today(),
            'start_time' => '09:00',
            'end_time' => '13:00',
            'max_patients' => 20,
            'status' => 'open',
        ]);

        $patient = Patient::factory()->create();

        $clinicPatient = ClinicPatient::query()->create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
        ]);

        return Visit::query()->create([
            'clinic_id' => $clinic->id,
            'session_visit_id' => $sessionVisit->id,
            'clinic_patient_id' => $clinicPatient->id,
            'queue_number' => 1,
            'status' => 'booked',
            'booked_at' => now(),
            'booking_channel' => 'advance',
            'is_over_capacity' => false,
        ]);
    }
}
