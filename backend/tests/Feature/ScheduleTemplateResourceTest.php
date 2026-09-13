<?php

namespace Tests\Feature;

use App\Filament\Resources\ClinicResource\Pages\EditClinic;
use App\Filament\Resources\ClinicResource\Pages\ViewClinic;
use App\Filament\Resources\ClinicResource\RelationManagers\ScheduleTemplatesRelationManager;
use App\Filament\Resources\ScheduleTemplateResource\Pages\CreateScheduleTemplate;
use App\Filament\Resources\ScheduleTemplateResource\Pages\EditScheduleTemplate;
use App\Filament\Resources\ScheduleTemplateResource\Pages\ListScheduleTemplates;
use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleTemplateResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_working_hours_list_shows_each_clinic_template_with_its_details(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();
        ScheduleTemplate::factory()
            ->forClinic($clinic)
            ->onDay('tuesday')
            ->between('09:00:00', '13:30:00')
            ->withCapacity(24, 10)
            ->create();

        Livewire::actingAs($user)
            ->test(ListScheduleTemplates::class)
            ->assertSee('Tuesday')
            ->assertSee('09:00')
            ->assertSee('13:30')
            // Planned duration, derived for display only.
            ->assertSee('4h 30m')
            ->assertSee('24')
            ->assertSee('10');
    }

    public function test_admin_can_create_working_hours_for_a_clinic(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();

        Livewire::actingAs($user)
            ->test(CreateScheduleTemplate::class)
            ->fillForm([
                'clinic_id' => $clinic->id,
                'day_of_week' => 'monday',
                'start_time' => '08:00',
                'end_time' => '12:00',
                'max_patients' => 30,
                'advance_booking_quota' => 12,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('schedule_templates', [
            'clinic_id' => $clinic->id,
            'day_of_week' => 'monday',
            'start_time' => '08:00:00',
            'end_time' => '12:00:00',
            'max_patients' => 30,
            'advance_booking_quota' => 12,
        ]);
    }

    public function test_admin_can_edit_the_working_hours_of_a_clinic(): void
    {
        $user = User::factory()->create();
        $template = ScheduleTemplate::factory()
            ->onDay('sunday')
            ->between('09:00:00', '13:00:00')
            ->withCapacity(20, 12)
            ->create();

        Livewire::actingAs($user)
            ->test(EditScheduleTemplate::class, ['record' => $template->getKey()])
            ->fillForm([
                'day_of_week' => 'sunday',
                'start_time' => '10:00',
                'end_time' => '15:00',
                'max_patients' => 40,
                'advance_booking_quota' => 20,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('schedule_templates', [
            'id' => $template->id,
            'start_time' => '10:00:00',
            'end_time' => '15:00:00',
            'max_patients' => 40,
            'advance_booking_quota' => 20,
        ]);
    }

    /**
     * The panel must not be able to create a state the Staff API rejects:
     * overlapping windows on one weekday make chronological session selection
     * ambiguous (Booking Policy 8). The check lives in ScheduleTemplateService,
     * which the panel goes through.
     */
    public function test_overlapping_working_hours_are_rejected_and_nothing_is_written(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();
        ScheduleTemplate::factory()
            ->forClinic($clinic)
            ->onDay('wednesday')
            ->between('09:00:00', '13:00:00')
            ->create();

        Livewire::actingAs($user)
            ->test(CreateScheduleTemplate::class)
            ->fillForm([
                'clinic_id' => $clinic->id,
                'day_of_week' => 'wednesday',
                'start_time' => '12:00',
                'end_time' => '16:00',
                'max_patients' => 20,
            ])
            ->call('create')
            ->assertNotified();

        $this->assertSame(1, ScheduleTemplate::query()->where('clinic_id', $clinic->id)->count());
    }

    public function test_adjacent_working_hours_on_the_same_day_are_allowed(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();
        ScheduleTemplate::factory()
            ->forClinic($clinic)
            ->onDay('thursday')
            ->between('09:00:00', '13:00:00')
            ->create();

        Livewire::actingAs($user)
            ->test(CreateScheduleTemplate::class)
            ->fillForm([
                'clinic_id' => $clinic->id,
                'day_of_week' => 'thursday',
                'start_time' => '13:00',
                'end_time' => '17:00',
                'max_patients' => 20,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(2, ScheduleTemplate::query()->where('clinic_id', $clinic->id)->count());
    }

    public function test_advance_quota_may_not_exceed_total_capacity(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();

        Livewire::actingAs($user)
            ->test(CreateScheduleTemplate::class)
            ->fillForm([
                'clinic_id' => $clinic->id,
                'day_of_week' => 'friday',
                'start_time' => '09:00',
                'end_time' => '12:00',
                'max_patients' => 10,
                'advance_booking_quota' => 11,
            ])
            ->call('create')
            ->assertHasFormErrors(['advance_booking_quota']);

        $this->assertDatabaseMissing('schedule_templates', ['clinic_id' => $clinic->id]);
    }

    public function test_end_time_must_be_after_start_time(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();

        Livewire::actingAs($user)
            ->test(CreateScheduleTemplate::class)
            ->fillForm([
                'clinic_id' => $clinic->id,
                'day_of_week' => 'saturday',
                'start_time' => '14:00',
                'end_time' => '10:00',
                'max_patients' => 10,
            ])
            ->call('create')
            ->assertHasFormErrors(['end_time']);

        $this->assertDatabaseMissing('schedule_templates', ['clinic_id' => $clinic->id]);
    }

    public function test_clinic_page_lists_that_clinic_working_hours_only(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();
        $otherClinic = Clinic::factory()->create();

        $mine = ScheduleTemplate::factory()->forClinic($clinic)->onDay('monday')->between('08:00:00', '11:00:00')->create();
        $theirs = ScheduleTemplate::factory()->forClinic($otherClinic)->onDay('monday')->between('14:00:00', '18:00:00')->create();

        Livewire::actingAs($user)
            ->test(ScheduleTemplatesRelationManager::class, [
                'ownerRecord' => $clinic,
                'pageClass' => ViewClinic::class,
            ])
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs]);
    }

    /**
     * The clinic's View page renders the relation manager read-only, which is
     * Filament's own default; editing happens on the Edit page.
     */
    public function test_working_hours_can_be_added_from_the_clinic_edit_page(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();

        Livewire::actingAs($user)
            ->test(ScheduleTemplatesRelationManager::class, [
                'ownerRecord' => $clinic,
                'pageClass' => EditClinic::class,
            ])
            ->callAction(TestAction::make('create')->table(), data: [
                'day_of_week' => 'tuesday',
                'start_time' => '09:00',
                'end_time' => '12:00',
                'max_patients' => 25,
                'advance_booking_quota' => 15,
            ]);

        $this->assertDatabaseHas('schedule_templates', [
            'clinic_id' => $clinic->id,
            'day_of_week' => 'tuesday',
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
            'max_patients' => 25,
        ]);
    }

    /**
     * The clinic page's relation managers must render with the page, not behind
     * a Livewire lazy placeholder.
     *
     * Livewire injects the placeholder's resume call as `x-intersect` rather
     * than `x-intersect.once`, and its lazy hook stops handling `__lazyLoad`
     * after the component reports `lazyLoaded: true`. A second intersection
     * then reaches the component and 500s with
     * `Public method [__lazyLoad] not found`, which is exactly what the tabs on
     * this page provoke by hiding and revealing the placeholder. Asserting the
     * page ships no `__lazyLoad` at all keeps that door shut.
     */
    public function test_clinic_edit_page_renders_relation_managers_without_a_lazy_placeholder(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();
        ScheduleTemplate::factory()
            ->forClinic($clinic)
            ->onDay('monday')
            ->between('09:00:00', '13:00:00')
            ->create();

        $response = $this->actingAs($user)->get("/admin/clinics/{$clinic->id}/edit");

        $response->assertSuccessful();
        $this->assertStringNotContainsString('__lazyLoad', $response->getContent());
        // Rendered eagerly means the rows are in the initial response.
        $response->assertSee('Monday');
        $response->assertSee('Working Hours');
        $response->assertSee('Clinic Staff');
    }

    public function test_working_hours_can_be_edited_from_the_clinic_edit_page(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create();
        $template = ScheduleTemplate::factory()
            ->forClinic($clinic)
            ->onDay('monday')
            ->between('09:00:00', '12:00:00')
            ->withCapacity(20, 10)
            ->create();

        Livewire::actingAs($user)
            ->test(ScheduleTemplatesRelationManager::class, [
                'ownerRecord' => $clinic,
                'pageClass' => EditClinic::class,
            ])
            ->callAction(TestAction::make('edit')->table($template), data: [
                'day_of_week' => 'monday',
                'start_time' => '09:30',
                'end_time' => '14:00',
                'max_patients' => 35,
                'advance_booking_quota' => 20,
            ]);

        $this->assertDatabaseHas('schedule_templates', [
            'id' => $template->id,
            'clinic_id' => $clinic->id,
            'start_time' => '09:30:00',
            'end_time' => '14:00:00',
            'max_patients' => 35,
            'advance_booking_quota' => 20,
        ]);
    }
}
