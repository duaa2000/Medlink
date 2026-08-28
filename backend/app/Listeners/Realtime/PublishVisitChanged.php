<?php

namespace App\Listeners\Realtime;

use App\Events\VisitChanged;
use App\Http\Resources\Api\V1\VisitResource;
use App\Services\Realtime\RealtimeChannel;
use App\Services\Realtime\RealtimePublisher;
use Illuminate\Support\Carbon;

/**
 * Publishes VisitChanged to both the patient's own channel and the clinic's
 * staff channel, with the one difference the two contracts require: the
 * patient payload's `status` is remapped exactly as VisitResource remaps it
 * on the REST endpoint (`deferred` → `late`); the staff payload's `status` is
 * the raw internal value (PATIENT_SSE_DOCS.md §7.1, STAFF_SSE_DOCS.md §7.1).
 */
class PublishVisitChanged
{
    public function __construct(private readonly RealtimePublisher $publisher) {}

    public function handle(VisitChanged $event): void
    {
        $visit = $event->visit;
        $patientId = $visit->clinicPatient?->patient_id;

        // No clinic-patient record to notify — nothing to publish. This is
        // defensive only; every real Visit has one by the time it can change.
        if ($patientId === null) {
            return;
        }

        $base = [
            'event' => 'visit.changed',
            'change_type' => $event->changeType,
            'visit_id' => $visit->id,
            'clinic_id' => $visit->clinic_id,
            'patient_id' => (int) $patientId,
            'session_id' => $visit->session_visit_id,
            'queue_number' => $visit->queue_number,
            'expected_time' => $event->expectedTime,
            'actor' => $event->actor,
            'occurred_at' => Carbon::now()->toIso8601String(),
        ];

        $this->publisher->publish(RealtimeChannel::patient((int) $patientId), [
            ...$base,
            'status' => VisitResource::patientFacingStatus($visit->status),
        ]);

        $this->publisher->publish(RealtimeChannel::staffClinic((int) $visit->clinic_id), [
            ...$base,
            'status' => $visit->status,
        ]);
    }
}
