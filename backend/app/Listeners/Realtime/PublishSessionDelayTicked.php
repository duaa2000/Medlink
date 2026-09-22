<?php

namespace App\Listeners\Realtime;

use App\Events\SessionDelayTicked;
use App\Services\Realtime\RealtimeChannel;
use App\Services\Realtime\RealtimePublisher;
use Illuminate\Support\Carbon;

/**
 * Publishes SessionDelayTicked to the clinic's staff channel only — there is
 * no patient-facing equivalent, exactly as PublishSessionLifecycleChanged
 * (STAFF_SSE_DOCS.md §7.4).
 */
class PublishSessionDelayTicked
{
    public function __construct(private readonly RealtimePublisher $publisher) {}

    public function handle(SessionDelayTicked $event): void
    {
        $session = $event->session;

        $this->publisher->publish(RealtimeChannel::staffClinic((int) $session->clinic_id), [
            'event' => 'session.delay_ticked',
            'session_id' => $session->id,
            'clinic_id' => $session->clinic_id,
            'delay_minutes' => $event->delayMinutes,
            'occurred_at' => Carbon::now()->toIso8601String(),
        ]);
    }
}
