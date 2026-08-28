<?php

namespace App\Listeners\Realtime;

use App\Events\SessionLifecycleChanged;
use App\Services\Realtime\RealtimeChannel;
use App\Services\Realtime\RealtimePublisher;
use Illuminate\Support\Carbon;

/**
 * Publishes SessionLifecycleChanged to the clinic's staff channel only — there
 * is no patient-facing equivalent (STAFF_SSE_DOCS.md §7.2).
 */
class PublishSessionLifecycleChanged
{
    public function __construct(private readonly RealtimePublisher $publisher) {}

    public function handle(SessionLifecycleChanged $event): void
    {
        $session = $event->session;

        $payload = [
            'event' => 'session.lifecycle_changed',
            'transition' => $event->transition,
            'session_id' => $session->id,
            'clinic_id' => $session->clinic_id,
            'occurred_at' => Carbon::now()->toIso8601String(),
        ];

        // Only `started` carries a single timestamp worth publishing; the
        // other transitions have no equivalent (§7.2).
        if ($event->transition === 'started' && $session->actual_started_at !== null) {
            $payload['actual_started_at'] = $session->actual_started_at->toIso8601String();
        }

        $this->publisher->publish(RealtimeChannel::staffClinic((int) $session->clinic_id), $payload);
    }
}
