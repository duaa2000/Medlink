<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Filament\Resources\ClinicResource\Pages\ViewClinic;
use App\Filament\Resources\ClinicResource\RelationManagers\ScheduleTemplatesRelationManager;
use App\Filament\Resources\ScheduleTemplateResource\Pages\EditScheduleTemplate;
use App\Filament\Support\DeletionConfirmation;
use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\User;
use App\Services\Deletion\ScheduleTemplateDeletionService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleTemplateDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function service(): ScheduleTemplateDeletionService
    {
        return app(ScheduleTemplateDeletionService::class);
    }

    public function test_a_recoverable_deletion_keeps_the_sessions_generated_from_the_entry(): void
    {
        $template = ScheduleTemplate::factory()->withCapacity(7, 3)->create();
        $session = SessionVisit::factory()->fromTemplate($template)->create();

        $this->service()->delete($template, DeletionMode::Soft, User::factory()->create());

        $this->assertSoftDeleted($template);
        $session->refresh();
        $this->assertSame($template->id, $session->schedule_template_id);
        $this->assertSame(7, (int) $session->max_patients);
        $this->assertNull($session->deleted_at);
    }

    public function test_a_permanent_deletion_clears_the_sessions_reference_and_keeps_the_sessions(): void
    {
        $template = ScheduleTemplate::factory()->create();
        $session = SessionVisit::factory()->fromTemplate($template)->create();

        $this->service()->delete($template, DeletionMode::Permanent, User::factory()->create());

        $this->assertDatabaseMissing('schedule_templates', ['id' => $template->id]);
        $this->assertNull($session->fresh()->schedule_template_id);
        $this->assertNotNull($session->fresh());
    }

    public function test_other_entries_of_the_clinic_are_untouched(): void
    {
        $clinic = Clinic::factory()->create();
        $gone = ScheduleTemplate::factory()->forClinic($clinic)->onDay('sunday')->create();
        $stays = ScheduleTemplate::factory()->forClinic($clinic)->onDay('monday')->create();

        $this->service()->delete($gone, DeletionMode::Permanent, User::factory()->create());

        $this->assertNotNull($stays->fresh());
    }

    public function test_the_clinic_tab_button_demands_the_typed_confirmation(): void
    {
        $template = ScheduleTemplate::factory()->create();
        $mount = fn () => Livewire::actingAs(User::factory()->create())->test(ScheduleTemplatesRelationManager::class, [
            'ownerRecord' => $template->clinic,
            'pageClass' => ViewClinic::class,
        ]);

        foreach (['', 'delete', 'DELETE'] as $wrong) {
            $mount()->callAction(TestAction::make('delete')->table($template), data: [
                'deletion_type' => DeletionMode::Soft->value,
                'confirmation' => $wrong,
            ])->assertHasActionErrors(['confirmation']);
        }

        $this->assertNotSoftDeleted($template);

        $mount()->callAction(TestAction::make('delete')->table($template), data: [
            'deletion_type' => DeletionMode::Soft->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $this->assertSoftDeleted($template);
    }

    public function test_the_edit_page_button_demands_the_typed_confirmation(): void
    {
        $template = ScheduleTemplate::factory()->create();
        $mount = fn () => Livewire::actingAs(User::factory()->create())
            ->test(EditScheduleTemplate::class, ['record' => $template->getKey()]);

        $mount()->callAction('delete', data: [
            'deletion_type' => DeletionMode::Soft->value,
            'confirmation' => 'delete',
        ])->assertHasActionErrors(['confirmation']);

        $this->assertNotSoftDeleted($template);

        $mount()->callAction('delete', data: [
            'deletion_type' => DeletionMode::Permanent->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $this->assertDatabaseMissing('schedule_templates', ['id' => $template->id]);
    }
}
