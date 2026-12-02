<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Filament\Resources\ClinicResource\Pages\EditClinic;
use App\Filament\Resources\ClinicResource\Pages\ListClinics;
use App\Filament\Resources\ClinicResource\Pages\ViewClinic;
use App\Filament\Resources\DoctorResource\Pages\EditDoctor;
use App\Filament\Resources\DoctorResource\Pages\ListDoctors;
use App\Filament\Resources\DoctorResource\Pages\ViewDoctor;
use App\Filament\Support\DeletionConfirmation;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Every place a clinic or a doctor can be deleted from — the list row and the
 * record's own view and edit pages — asks for the same typed confirmation.
 */
class ClinicDoctorDeleteActionsTest extends TestCase
{
    use BuildsClinicWorld;
    use RefreshDatabase;

    private function mount(string $page, array $parameters = []): Testable
    {
        return Livewire::actingAs(User::factory()->create())->test($page, $parameters);
    }

    /**
     * Each host the clinic button lives on, as [page class, parameters, action].
     *
     * @return list<array{0: class-string, 1: array<string, mixed>, 2: string|TestAction}>
     */
    private function clinicHosts(Clinic $clinic): array
    {
        return [
            [ListClinics::class, [], TestAction::make('delete')->table($clinic)],
            [ViewClinic::class, ['record' => $clinic->getKey()], 'delete'],
            [EditClinic::class, ['record' => $clinic->getKey()], 'delete'],
        ];
    }

    private function doctorHosts(Doctor $doctor): array
    {
        return [
            [ListDoctors::class, [], TestAction::make('delete')->table($doctor)],
            [ViewDoctor::class, ['record' => $doctor->getKey()], 'delete'],
            [EditDoctor::class, ['record' => $doctor->getKey()], 'delete'],
        ];
    }

    public function test_every_clinic_button_demands_the_exact_word(): void
    {
        $world = $this->clinicWorld();

        foreach ($this->clinicHosts($world['clinic']) as [$page, $parameters, $action]) {
            foreach (['', 'delete', 'DELETE', 'Delete '] as $wrong) {
                $this->mount($page, $parameters)->callAction($action, data: [
                    'deletion_type' => DeletionMode::Soft->value,
                    'confirmation' => $wrong,
                ])->assertHasActionErrors(['confirmation']);
            }

            $this->assertNotSoftDeleted($world['clinic']);
            $this->assertSame(10, array_sum(array_map(fn ($n) => $n > 0 ? 1 : 0, $this->censusOf($world['clinic'], false))));
        }
    }

    public function test_every_clinic_button_deletes_with_the_word(): void
    {
        foreach ([0, 1, 2] as $host) {
            $world = $this->clinicWorld();
            [$page, $parameters, $action] = $this->clinicHosts($world['clinic'])[$host];

            $this->mount($page, $parameters)->callAction($action, data: [
                'deletion_type' => DeletionMode::Soft->value,
                'confirmation' => DeletionConfirmation::PHRASE,
            ])->assertHasNoActionErrors();

            $this->assertSoftDeleted($world['clinic']);
            $this->assertSame(0, $this->censusOf($world['clinic'], false)['visits']);
        }
    }

    public function test_the_clinic_button_can_delete_permanently(): void
    {
        $world = $this->clinicWorld();

        $this->mount(ViewClinic::class, ['record' => $world['clinic']->getKey()])->callAction('delete', data: [
            'deletion_type' => DeletionMode::Permanent->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $this->assertSame(0, array_sum($this->censusOf($world['clinic'], true)));
    }

    public function test_every_doctor_button_demands_the_exact_word_and_then_deletes(): void
    {
        foreach ([0, 1, 2] as $host) {
            $world = $this->clinicWorld();
            [$page, $parameters, $action] = $this->doctorHosts($world['doctor'])[$host];

            $this->mount($page, $parameters)->callAction($action, data: [
                'deletion_type' => DeletionMode::Soft->value,
                'confirmation' => 'delete',
            ])->assertHasActionErrors(['confirmation']);
            $this->assertNotSoftDeleted($world['doctor']);

            $this->mount($page, $parameters)->callAction($action, data: [
                'deletion_type' => DeletionMode::Permanent->value,
                'confirmation' => DeletionConfirmation::PHRASE,
            ])->assertHasNoActionErrors();

            $this->assertDatabaseMissing('doctors', ['id' => $world['doctor']->id]);
            $this->assertSame(0, array_sum($this->censusOf($world['clinic'], true)));
        }
    }

    public function test_the_modal_lists_what_will_go_and_the_running_session_warning(): void
    {
        $world = $this->clinicWorld();

        $this->mount(ViewClinic::class, ['record' => $world['clinic']->getKey()])
            ->mountAction('delete')
            ->assertMountedActionModalSee([
                'This will remove:',
                'Appointments',
                'Patient records (the patients themselves are kept)',
                '1 session is running right now.',
                'Their patients are not notified.',
            ]);
    }

    public function test_the_doctor_modal_lists_the_clinics(): void
    {
        $world = $this->clinicWorld();

        $this->mount(ViewDoctor::class, ['record' => $world['doctor']->getKey()])
            ->mountAction('delete')
            ->assertMountedActionModalSee(['Clinics', 'Sessions', 'Appointments']);
    }

    public function test_record_text_never_reaches_the_modal(): void
    {
        $world = $this->clinicWorld();
        $world['clinic']->update(['address_text' => '<script>alert("x")</script>', 'patient_notes' => '<img src=x onerror=alert(1)>']);

        $this->mount(ViewClinic::class, ['record' => $world['clinic']->getKey()])
            ->mountAction('delete')
            ->assertMountedActionModalDontSeeHtml(['<script>alert("x")</script>', '<img src=x onerror=alert(1)>']);
    }

    public function test_clinic_staff_of_that_clinic_and_patients_cannot_delete_a_clinic_or_a_doctor(): void
    {
        $world = $this->clinicWorld();
        $staff = $world['staff'][0];
        $patient = Patient::factory()->create();
        $admin = User::factory()->create();

        $this->assertTrue(Gate::forUser($admin)->allows('delete', $world['clinic']));
        $this->assertTrue(Gate::forUser($admin)->allows('delete', $world['doctor']));

        foreach ([$staff, $patient] as $principal) {
            $this->assertFalse(Gate::forUser($principal)->allows('delete', $world['clinic']), 'clinic');
            $this->assertFalse(Gate::forUser($principal)->allows('deleteAny', Clinic::class), 'clinic any');
            $this->assertFalse(Gate::forUser($principal)->allows('delete', $world['doctor']), 'doctor');
        }

        $this->assertInstanceOf(ClinicStaff::class, $staff);
    }
}
