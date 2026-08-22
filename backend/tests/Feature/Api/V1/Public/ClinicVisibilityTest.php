<?php

namespace Tests\Feature\Api\V1\Public;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\ScheduleTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the public doctor profile may and may not expose.
 */
class ClinicVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function profileFor(array $clinicAttributes, array $templateAttributes = []): array
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create([...$clinicAttributes, 'doctor_id' => $doctor->id]);

        ScheduleTemplate::factory()->forClinic($clinic)->create($templateAttributes);

        return $this->getJson('/api/v1/doctors/'.$doctor->id)
            ->assertOk()
            ->json('data.clinics.0');
    }

    public function test_phone_is_published_when_the_clinic_allows_it(): void
    {
        $clinic = $this->profileFor([
            'show_phone_to_patients' => true,
            'contact_phone' => '+963112345678',
        ]);

        $this->assertSame('+963112345678', $clinic['phone_number']);
    }

    public function test_phone_key_is_present_but_null_when_hidden(): void
    {
        $clinic = $this->profileFor([
            'show_phone_to_patients' => false,
            'contact_phone' => '+963112345678',
        ]);

        // Present-and-null, not absent: the client must be able to tell "hidden"
        // from "missing", and typed models break on a disappearing key.
        $this->assertArrayHasKey('phone_number', $clinic);
        $this->assertNull($clinic['phone_number']);
    }

    public function test_the_toggle_itself_is_never_exposed(): void
    {
        $clinic = $this->profileFor(['show_phone_to_patients' => false]);

        $this->assertArrayNotHasKey('show_phone_to_patients', $clinic);
    }

    public function test_internal_booking_configuration_is_withheld(): void
    {
        $clinic = $this->profileFor([
            'standard_appointment_duration_minutes' => 20,
            'advance_booking_window_days' => 10,
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 90,
            'daily_booking_closes_minutes_before' => 30,
            'allow_patient_time_selection' => true,
        ]);

        foreach ([
            'standard_appointment_duration_minutes',
            'advance_booking_window_days',
            'daily_booking_enabled',
            'daily_booking_opens_minutes_before',
            'daily_booking_closes_minutes_before',
            'allow_patient_time_selection',
            'status',
            'max_patients',
            'advance_booking_quota',
        ] as $field) {
            $this->assertArrayNotHasKey($field, $clinic, "[{$field}] must not be public.");
        }
    }

    public function test_working_hours_omit_capacity(): void
    {
        $clinic = $this->profileFor([], ['max_patients' => 20, 'advance_booking_quota' => 12]);

        $this->assertArrayNotHasKey('max_patients', $clinic['working_hours'][0]);
        $this->assertArrayNotHasKey('advance_booking_quota', $clinic['working_hours'][0]);
    }

    public function test_daily_booking_opening_time_is_derived_from_the_session_start(): void
    {
        $clinic = $this->profileFor(
            ['daily_booking_enabled' => true, 'daily_booking_opens_minutes_before' => 90],
            ['start_time' => '09:00:00', 'end_time' => '13:00:00'],
        );

        $this->assertSame('07:30', $clinic['working_hours'][0]['daily_booking_opening_time']);
    }

    public function test_opening_time_is_computed_per_entry_not_per_clinic(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create([
            'doctor_id' => $doctor->id,
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 60,
        ]);

        ScheduleTemplate::factory()->forClinic($clinic)->onDay('sunday')
            ->between('09:00:00', '13:00:00')->create();
        ScheduleTemplate::factory()->forClinic($clinic)->onDay('tuesday')
            ->between('16:00:00', '20:00:00')->create();

        $hours = $this->getJson('/api/v1/doctors/'.$doctor->id)->json('data.clinics.0.working_hours');

        $this->assertSame('08:00', $hours[0]['daily_booking_opening_time']);
        $this->assertSame('15:00', $hours[1]['daily_booking_opening_time']);
    }

    public function test_opening_time_is_null_when_daily_booking_is_disabled(): void
    {
        $clinic = $this->profileFor([
            'daily_booking_enabled' => false,
            'daily_booking_opens_minutes_before' => 90,
        ]);

        $this->assertNull($clinic['working_hours'][0]['daily_booking_opening_time']);
    }

    public function test_opening_time_is_null_when_no_offset_is_configured(): void
    {
        $clinic = $this->profileFor([
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => null,
        ]);

        $this->assertNull($clinic['working_hours'][0]['daily_booking_opening_time']);
    }

    public function test_is_available_reflects_the_subscription_not_the_hours(): void
    {
        // An active subscription reads true even outside working hours and even
        // when the day is fully booked: it is a subscription flag, nothing else.
        $active = $this->profileFor(['status' => 'active']);
        $this->assertTrue($active['is_available']);

        $doctor = Doctor::factory()->create();
        Clinic::factory()->create(['doctor_id' => $doctor->id, 'status' => 'inactive']);

        // An unsubscribed clinic is filtered out of the profile entirely.
        $this->getJson('/api/v1/doctors/'.$doctor->id)->assertNotFound();
    }
}
