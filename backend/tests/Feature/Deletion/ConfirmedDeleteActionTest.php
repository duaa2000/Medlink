<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Filament\Resources\SpecializationResource\Pages\ListSpecializations;
use App\Filament\Support\DeletionConfirmation;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\Specialization;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The typed confirmation and the deletion-type choice are shared by every delete
 * button in the panel (App\Filament\Actions\ConfirmedDeleteAction). They are
 * exercised here through the specialization list, the simplest host, and are
 * re-asserted for every other button in that button's own test.
 */
class ConfirmedDeleteActionTest extends TestCase
{
    use RefreshDatabase;

    private function deleteAction(Specialization $specialization): TestAction
    {
        return TestAction::make('delete')->table($specialization);
    }

    /**
     * A failed validation leaves the modal open on that component, so every
     * attempt gets a fresh one — as a new page load would.
     */
    private function page(): Testable
    {
        return Livewire::actingAs(User::factory()->create())->test(ListSpecializations::class);
    }

    public function test_only_the_exact_word_is_accepted(): void
    {
        $specialization = Specialization::factory()->create();

        foreach (['', 'delete', 'DELETE', 'Delet', 'Delete!', 'Delete now', 'Del ete', 'Yes'] as $wrong) {
            $this->page()->callAction($this->deleteAction($specialization), data: [
                'deletion_type' => DeletionMode::Soft->value,
                'confirmation' => $wrong,
            ])->assertHasActionErrors(['confirmation']);

            $this->assertNotSoftDeleted($specialization);
        }

        $this->page()->callAction($this->deleteAction($specialization), data: [
            'deletion_type' => DeletionMode::Soft->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $this->assertSoftDeleted($specialization);
    }

    public function test_the_confirmation_cannot_be_omitted(): void
    {
        $specialization = Specialization::factory()->create();

        Livewire::actingAs(User::factory()->create())
            ->test(ListSpecializations::class)
            ->callAction($this->deleteAction($specialization), data: [
                'deletion_type' => DeletionMode::Soft->value,
            ])
            ->assertHasActionErrors(['confirmation' => 'required']);

        $this->assertNotSoftDeleted($specialization);
    }

    public function test_a_forged_or_missing_deletion_type_is_refused(): void
    {
        $specialization = Specialization::factory()->create();

        // `null` is a request that dropped the field: the form's default only
        // fills the modal when it opens, it does not stand in for a value the
        // client withheld.
        foreach (['hard', 'PERMANENT', 'foo', '', null] as $forged) {
            $this->page()->callAction($this->deleteAction($specialization), data: [
                'deletion_type' => $forged,
                'confirmation' => DeletionConfirmation::PHRASE,
            ])->assertHasActionErrors(['deletion_type']);
        }

        $this->assertNotSoftDeleted($specialization);
        $this->assertDatabaseHas('specializations', ['id' => $specialization->id]);
    }

    public function test_the_recoverable_type_is_preselected(): void
    {
        $specialization = Specialization::factory()->create();

        Livewire::actingAs(User::factory()->create())
            ->test(ListSpecializations::class)
            ->mountAction($this->deleteAction($specialization))
            ->assertActionDataSet(['deletion_type' => DeletionMode::Soft->value]);
    }

    public function test_the_recoverable_type_keeps_the_row_and_the_permanent_type_erases_it(): void
    {
        $recoverable = Specialization::factory()->create();
        $permanent = Specialization::factory()->create();

        $page = Livewire::actingAs(User::factory()->create())->test(ListSpecializations::class);

        $page->callAction($this->deleteAction($recoverable), data: [
            'deletion_type' => DeletionMode::Soft->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $page->callAction($this->deleteAction($permanent), data: [
            'deletion_type' => DeletionMode::Permanent->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $this->assertSoftDeleted($recoverable);
        $this->assertDatabaseMissing('specializations', ['id' => $permanent->id]);
    }

    public function test_the_impact_is_shown_before_confirming(): void
    {
        $specialization = Specialization::factory()->create();

        Livewire::actingAs(User::factory()->create())
            ->test(ListSpecializations::class)
            ->mountAction($this->deleteAction($specialization))
            ->assertMountedActionModalSee(['This will remove:', 'Doctors who will have no specialization']);
    }

    public function test_clinic_staff_and_patients_are_denied_the_delete_ability(): void
    {
        $specialization = Specialization::factory()->create();
        $staff = ClinicStaff::factory()->create();
        $patient = Patient::factory()->create();

        $this->assertTrue(Gate::forUser(User::factory()->create())->allows('delete', $specialization));
        $this->assertFalse(Gate::forUser($staff)->allows('delete', $specialization));
        $this->assertFalse(Gate::forUser($patient)->allows('delete', $specialization));
    }
}
