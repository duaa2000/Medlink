<?php

namespace App\Filament\Actions;

use App\Enums\DeletionMode;
use App\Exceptions\Deletion\DeletionRefusedException;
use App\Filament\Support\DeletionConfirmation;
use App\Filament\Support\PanelAdmin;
use App\Models\User;
use App\Services\Deletion\DeletionImpact;
use Closure;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;

/**
 * The bulk counterpart of ConfirmedDeleteAction.
 *
 * Filament's own bulk delete reports a *partial* success without saying why a row
 * was skipped. This one hands the whole selection to a deletion service and shows
 * exactly what that service reports — what was deleted and what was kept, with the
 * reason — so nothing is ever skipped silently.
 *
 * It works on the selected **keys**, never on loaded records: with "select all" a
 * table can select far more rows than any deletion accepts, and loading them all
 * only to refuse them would be the expensive part. At most the limit plus one key
 * is read — enough for the service to see the selection is too large.
 */
class ConfirmedBulkDeleteAction extends BulkAction
{
    /** @var (Closure(list<int|string>, DeletionMode, User, array<string, mixed>): string)|null */
    private ?Closure $deleter = null;

    /** @var (Closure(list<int|string>): DeletionImpact)|null */
    private ?Closure $impactResolver = null;

    /** @var list<Component> */
    private array $extraFields = [];

    private int $selectionLimit = 200;

    public static function getDefaultName(): ?string
    {
        return 'delete';
    }

    /**
     * @param  Closure(list<int|string> $keys, DeletionMode $mode, User $actor, array $data): string  $deleter  returns the summary shown to the admin
     */
    public function deletesUsing(Closure $deleter): static
    {
        $this->deleter = $deleter;

        return $this;
    }

    /**
     * @param  Closure(list<int|string> $keys): DeletionImpact  $resolver
     */
    public function describesImpactUsing(Closure $resolver): static
    {
        $this->impactResolver = $resolver;

        return $this;
    }

    /**
     * Fields the host asks for in addition to the type and the confirmation.
     *
     * @param  list<Component>  $fields
     */
    public function withFields(array $fields): static
    {
        $this->extraFields = $fields;

        return $this;
    }

    /**
     * The largest selection the deletion accepts. Keys beyond it are not read.
     */
    public function selectionLimit(int $limit): static
    {
        $this->selectionLimit = $limit;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Delete selected');
        $this->icon(Heroicon::OutlinedTrash);
        $this->color('danger');
        $this->authorize('deleteAny');
        $this->modalWidth(Width::Large);
        $this->modalSubmitActionLabel('Delete');
        $this->deselectRecordsAfterCompletion();
        $this->successNotification(null);

        $this->schema(fn (): array => [...$this->extraFields, ...DeletionConfirmation::fields()]);
        $this->modalContent(fn (): View => view('filament.deletion.impact', [
            'impact' => ($this->impactResolver ?? static fn (): DeletionImpact => new DeletionImpact([]))($this->selectedKeys()),
        ]));

        $this->action(function (array $data): void {
            $this->perform($data);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function perform(array $data): void
    {
        try {
            $summary = ($this->deleter ?? throw new \LogicException('ConfirmedBulkDeleteAction needs deletesUsing().'))(
                $this->selectedKeys(),
                DeletionMode::from($data[DeletionConfirmation::MODE_FIELD]),
                PanelAdmin::current(),
                $data,
            );
        } catch (DeletionRefusedException $refusal) {
            $this->failureNotificationTitle('Nothing was deleted');
            $this->failureNotificationBody($refusal->getMessage());
            $this->failure();

            return;
        }

        Notification::make()->success()->title($summary)->send();
        $this->success();
    }

    /**
     * @return list<int|string>
     */
    private function selectedKeys(): array
    {
        $query = $this->getSelectedRecordsQuery();

        return $query
            ->limit($this->selectionLimit + 1)
            ->pluck($query->getModel()->getQualifiedKeyName())
            ->all();
    }
}
