<?php

namespace App\Services\Deletion;

use App\Enums\DeletionMode;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Deleting one weekly working-hours entry from the admin panel.
 *
 * Sessions already generated from it keep their own snapshotted capacity, so a
 * booked or running day is never disturbed — the same rule the staff-facing
 * ScheduleTemplateService::delete() applies. Only a permanent deletion has
 * anything else to do: it clears the sessions' reference to the entry.
 */
class ScheduleTemplateDeletionService
{
    public function __construct(private readonly DeletionLog $log) {}

    public function delete(ScheduleTemplate $template, DeletionMode $mode, User $actor): void
    {
        DB::transaction(function () use ($template, $mode, $actor): void {
            $locked = ScheduleTemplate::query()->lockForUpdate()->find($template->id);

            // Already gone: a double click or a replayed call is a no-op.
            if ($locked === null) {
                return;
            }

            $pass = DeletionPass::begin($mode);

            if ($mode->isPermanent()) {
                // The schema nulls this on a physical delete; explicit so the
                // outcome never depends on a foreign-key action.
                SessionVisit::query()->withTrashed()
                    ->where('schedule_template_id', $locked->id)
                    ->update(['schedule_template_id' => null]);
            }

            $pass->remove(ScheduleTemplate::query()->whereKey($locked->id));

            $this->log->record('schedule_template', $locked->id, $mode, $actor, []);
        }, 3);
    }

    public function impactOf(ScheduleTemplate $template): DeletionImpact
    {
        return new DeletionImpact(['Working-hours entry' => 1]);
    }
}
