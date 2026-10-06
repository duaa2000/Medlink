<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Enums\VisitDeletionScope;
use App\Filament\Resources\VisitResource\Pages\ListVisits;
use App\Filament\Support\DeletionConfirmation;
use App\Models\SessionVisit;
use App\Models\User;
use App\Models\Visit;
use App\Services\Deletion\VisitDeletionService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class VisitDeleteActionsTest extends TestCase
{
    use RefreshDatabase;

    private function page(): Testable
    {
        return Livewire::actingAs(User::factory()->create())->test(ListVisits::class);
    }

    private function finishedVisit(): Visit
    {
        return Visit::factory()->forSession(SessionVisit::factory()->completed()->create())->completed()->create();
    }

    private function liveVisit(): Visit
    {
        return Visit::factory()->forSession(SessionVisit::factory()->create())->create();
    }

    public function test_the_row_button_demands_the_typed_confirmation(): void
    {
        $visit = $this->finishedVisit();

        foreach (['', 'delete', 'DELETE', 'Delete.'] as $wrong) {
            $this->page()->callAction(TestAction::make('delete')->table($visit), data: [
                'deletion_type' => DeletionMode::Soft->value,
                'confirmation' => $wrong,
            ])->assertHasActionErrors(['confirmation']);

            $this->assertNotSoftDeleted($visit);
        }

        $this->page()->callAction(TestAction::make('delete')->table($visit), data: [
            'deletion_type' => DeletionMode::Soft->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $this->assertSoftDeleted($visit);
    }

    public function test_the_row_button_deletes_a_live_appointment_permanently_on_request(): void
    {
        $visit = $this->liveVisit();

        $this->page()->callAction(TestAction::make('delete')->table($visit), data: [
            'deletion_type' => DeletionMode::Permanent->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertHasNoActionErrors();

        $this->assertDatabaseMissing('visits', ['id' => $visit->id]);
    }

    public function test_the_row_button_refuses_the_patient_in_the_room_with_a_message(): void
    {
        $visit = Visit::factory()->forSession(SessionVisit::factory()->create())->inProgress()->create();

        $this->page()->callAction(TestAction::make('delete')->table($visit), data: [
            'deletion_type' => DeletionMode::Soft->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ])->assertNotified('Nothing was deleted');

        $this->assertNotSoftDeleted($visit);
    }

    public function test_the_modal_shows_the_live_queue_warning_before_confirming(): void
    {
        $visit = $this->liveVisit();

        $this->page()
            ->mountAction(TestAction::make('delete')->table($visit))
            ->assertMountedActionModalSee(['patients behind it may be shown earlier times']);
    }

    public function test_the_bulk_button_defaults_to_finished_sessions_only_and_keeps_the_rest(): void
    {
        $finished = $this->finishedVisit();
        $live = $this->liveVisit();

        $this->page()
            ->selectTableRecords([$finished->id, $live->id])
            ->callAction(TestAction::make('delete')->table()->bulk(), data: [
                'scope' => VisitDeletionScope::FinishedSessionsOnly->value,
                'deletion_type' => DeletionMode::Soft->value,
                'confirmation' => DeletionConfirmation::PHRASE,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Deleted 1 appointment. Kept 1: their session is still open.');

        $this->assertSoftDeleted($finished);
        $this->assertNotSoftDeleted($live);
    }

    public function test_the_bulk_button_can_include_the_live_queue_when_asked_to(): void
    {
        $finished = $this->finishedVisit();
        $live = $this->liveVisit();

        $this->page()
            ->selectTableRecords([$finished->id, $live->id])
            ->callAction(TestAction::make('delete')->table()->bulk(), data: [
                'scope' => VisitDeletionScope::All->value,
                'deletion_type' => DeletionMode::Soft->value,
                'confirmation' => DeletionConfirmation::PHRASE,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Deleted 2 appointments (1 in live sessions).');

        $this->assertSoftDeleted($finished);
        $this->assertSoftDeleted($live);
    }

    public function test_the_bulk_button_validates_the_scope_the_confirmation_and_the_type(): void
    {
        $visit = $this->finishedVisit();
        $valid = [
            'scope' => VisitDeletionScope::All->value,
            'deletion_type' => DeletionMode::Soft->value,
            'confirmation' => DeletionConfirmation::PHRASE,
        ];

        foreach ([
            ['scope', ['scope' => 'everything']],
            ['scope', ['scope' => null]],
            ['confirmation', ['confirmation' => 'delete']],
            ['deletion_type', ['deletion_type' => 'hard']],
        ] as [$field, $override]) {
            $this->page()
                ->selectTableRecords([$visit->id])
                ->callAction(TestAction::make('delete')->table()->bulk(), data: [...$valid, ...$override])
                ->assertHasActionErrors([$field]);

            $this->assertNotSoftDeleted($visit);
        }
    }

    public function test_an_oversized_selection_is_refused_and_nothing_is_deleted(): void
    {
        $session = SessionVisit::factory()->completed()->create();
        $visits = Visit::factory()
            ->count(VisitDeletionService::MAX_BULK + 1)
            ->forSession($session)
            ->completed()
            ->sequence(fn ($sequence) => ['queue_number' => $sequence->index + 1, 'sort_key' => ($sequence->index + 1) * 1000])
            ->create();

        $this->page()
            ->selectTableRecords($visits->modelKeys())
            ->callAction(TestAction::make('delete')->table()->bulk(), data: [
                'scope' => VisitDeletionScope::All->value,
                'deletion_type' => DeletionMode::Soft->value,
                'confirmation' => DeletionConfirmation::PHRASE,
            ])
            ->assertNotified('Nothing was deleted');

        $this->assertSame(VisitDeletionService::MAX_BULK + 1, Visit::query()->where('session_visit_id', $session->id)->count());
    }

    public function test_the_bulk_modal_describes_the_split_before_confirming(): void
    {
        $finished = $this->finishedVisit();
        $live = $this->liveVisit();

        $this->page()
            ->selectTableRecords([$finished->id, $live->id])
            ->mountAction(TestAction::make('delete')->table()->bulk())
            ->assertMountedActionModalSee(['Appointments in finished sessions', 'Appointments in live sessions']);
    }
}
