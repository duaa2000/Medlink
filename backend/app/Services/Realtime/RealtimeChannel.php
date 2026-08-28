<?php

namespace App\Services\Realtime;

/**
 * Builds the Redis pub/sub channel name for a given audience.
 *
 * The one place both the publishing listeners (App\Listeners\Realtime) and
 * the SSE stream controllers agree on naming, so the two sides can never
 * drift apart. Channel names are an internal transport detail — they are
 * never exposed to a client, which only ever sees the ticket and the event
 * JSON (PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §6).
 */
final class RealtimeChannel
{
    public static function patient(int $patientId): string
    {
        return "medlink:patient:{$patientId}";
    }

    public static function staffClinic(int $clinicId): string
    {
        return "medlink:clinic:{$clinicId}:staff";
    }
}
