<?php

namespace App\Filament\Actions;

use App\Enums\DeletionMode;
use App\Exceptions\Deletion\DeletionRefusedException;
use App\Filament\Support\DeletionConfirmation;
use App\Filament\Support\PanelAdmin;
use App\Models\User;
use App\Services\Deletion\DeletionImpact;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

/**
 * The only delete button the admin panel may use.
 *
 * It asks for the deletion type and for the confirmation word as validated form
 * fields (DeletionConfirmation), shows what the deletion will remove, and then
 * hands the record to a deletion service. The action itself never touches the
 * database: the cascade lives in App\Services\Deletion so that the panel and any
 * future caller delete in exactly the same way.
 *
 * Replaces Filament's stock DeleteAction everywhere in app/Filament, which would
 * soft-delete a single row and cascade nothing — an architecture test forbids
 * the stock one.
 */
class ConfirmedDeleteAction extends DeleteAction
{
    /** @var (Closure(Model, DeletionMode, User): void)|null */
    private ?Closure $deleter = null;

    /** @var (Closure(Model): DeletionImpact)|null */
    private ?Closure $impactResolver = null;

    /**
     * @param  Closure(Model $record, DeletionMode $mode, User $actor): void  $deleter
     */
    public function deletesUsing(Closure $deleter): static
    {
        $this->deleter = $deleter;

        return $this;
    }

    /**
     * @param  Closure(Model $record): DeletionImpact  $resolver
     */
    public function describesImpactUsing(Closure $resolver): static
    {
        $this->impactResolver = $resolver;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Explicit rather than inferred from the action's name, so the check
        // stays in force on every page type the button is mounted on.
        $this->authorize('delete');

        $this->modalWidth(Width::Large);
        $this->modalSubmitActionLabel('Delete');
        $this->schema(DeletionConfirmation::fields());
        $this->modalContent(fn (Model $record): View => view('filament.deletion.impact', [
            'impact' => $this->impactOf($record),
        ]));

        $this->action(function (array $data, Model $record): void {
            $this->perform($record, DeletionMode::from($data[DeletionConfirmation::MODE_FIELD]));
        });
    }

    private function perform(Model $record, DeletionMode $mode): void
    {
        try {
            ($this->deleter ?? throw new \LogicException('ConfirmedDeleteAction needs deletesUsing().'))(
                $record,
                $mode,
                PanelAdmin::current(),
            );
        } catch (DeletionRefusedException $refusal) {
            $this->failureNotificationTitle('Nothing was deleted');
            $this->failureNotificationBody($refusal->getMessage());
            $this->failure();

            return;
        }

        $this->success();
    }

    private function impactOf(Model $record): DeletionImpact
    {
        return ($this->impactResolver ?? static fn (): DeletionImpact => new DeletionImpact([]))($record);
    }
}
