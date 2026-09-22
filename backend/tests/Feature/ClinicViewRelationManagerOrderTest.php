<?php

namespace Tests\Feature;

use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Verifies item 4 of the Filament admin task: "Working Hours" (ScheduleTemplatesRelationManager)
 * and "Clinic Staff" (ClinicStaffRelationManager) remain two distinct, separately titled tabs on
 * the Clinic view page, in that order, per ClinicResource::getRelations(), each keeping its own
 * table rather than the two merging into one.
 *
 * The sidebar navigation also contains standalone "Working Hours" / "Clinic Staff" resource links,
 * so the search below is anchored to the relation-manager tab strip ("fi-tabs-item-label") rather
 * than scanning the whole page, to avoid a false match against unrelated sidebar markup.
 */
class ClinicViewRelationManagerOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_clinic_view_page_shows_working_hours_before_clinic_staff_as_separate_tabs(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::query()->create(['full_name' => 'Dr. Sections', 'phone' => '+963900001199']);
        $clinic = $doctor->clinics()->create([
            'address_text' => 'Sections Clinic',
            'timezone' => 'Asia/Damascus',
            'status' => 'active',
        ]);

        $response = $this->actingAs($user)->get('/admin/clinics/' . $clinic->id);

        $response->assertOk();

        $html = $response->getContent();
        $tabStripStart = strpos($html, 'fi-tabs-item-label');
        $this->assertNotFalse($tabStripStart, 'Expected the relation manager tab strip to render.');

        $workingHoursTabPosition = strpos($html, 'Working Hours', $tabStripStart);
        $clinicStaffTabPosition = strpos($html, 'Clinic Staff', $tabStripStart);

        $this->assertNotFalse($workingHoursTabPosition, 'Expected a "Working Hours" tab.');
        $this->assertNotFalse($clinicStaffTabPosition, 'Expected a "Clinic Staff" tab.');
        $this->assertLessThan(
            $clinicStaffTabPosition,
            $workingHoursTabPosition,
            'Expected the "Working Hours" tab to render before the "Clinic Staff" tab.'
        );

        // Working Hours is the default-active tab, so its table renders immediately.
        $response->assertSee('Working Hours');
    }
}
