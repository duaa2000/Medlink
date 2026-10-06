<?php

namespace Tests\Feature\Web;

use App\Models\Clinic;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The booking page is one date picker: the day tiles and the same-day
 * booking note are filled in by booking.js from the availability API, so
 * only the page skeleton is asserted here.
 */
class PatientBookingPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_booking_page_offers_a_single_date_picker_with_a_same_day_note(): void
    {
        $clinic = Clinic::factory()->create(['status' => 'active']);
        $patient = Patient::factory()->create(['phone_verified_at' => now()]);

        $this->actingAs($patient, 'patient_web')
            ->get(route('patient.book', $clinic))
            ->assertOk()
            ->assertSee('اختر التاريخ')
            ->assertSee('id="ml-daily-note"', false)
            ->assertSee('id="ml-days-grid"', false)
            ->assertDontSee('ml-mode-today', false)
            ->assertDontSee('ml-mode-advance', false);
    }
}
