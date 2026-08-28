<?php

namespace App\Listeners\Realtime;

use App\Events\SessionQueueRecalculated;
use App\Services\Realtime\RealtimeChannel;
use App\Services\Realtime\RealtimePublisher;
use Illuminate\Support\Carbon;

/**
 * Publishes SessionQueueRecalculated twice over: once to the clinic's staff
 * channel with the full diff, and once per affected patient with only their
 * own line (PATIENT_SSE_DOCS.md §7.2, STAFF_SSE_DOCS.md §7.3).
 */
class PublishSessionQueueRecalculated
{
    public function __construct(private readonly RealtimePublisher $publisher) {}

    public function handle(SessionQueueRecalculated $event): void
    {
        $session = $event->session;
        $occurredAt = Carbon::now()->toIso8601String();

        $this->publisher->publish(RealtimeChannel::staffClinic((int) $session->clinic_id), [
            'event' => 'session.queue_recalculated',
            'session_id' => $session->id,
            'clinic_id' => $session->clinic_id,
            'changes' => $event->changes,
            'occurred_at' => $occurredAt,
        ]);

        foreach ($event->changes as $change) {
            $this->publisher->publish(RealtimeChannel::patient((int) $change['patient_id']), [
                'event' => 'session.queue_recalculated',
                'session_id' => $session->id,
                'clinic_id' => $session->clinic_id,
                'changes' => [$change],
                'occurred_at' => $occurredAt,
            ]);
        }
    }
}
