<?php

namespace App\Services\Realtime;

use App\Exceptions\Realtime\InvalidTicketException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Issues and consumes the single-use tickets that authenticate an SSE stream
 * connection, since browser EventSource cannot send an Authorization header
 * (PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §4).
 *
 * A ticket is opaque, random, and never persisted — it lives only in cache
 * with a short TTL (config('realtime.ticket_ttl_seconds')) and is deleted the
 * instant it is read (Cache::pull()), so it can open exactly one connection.
 */
class SseTicketService
{
    private const CACHE_KEY_PREFIX = 'sse-ticket:';

    /**
     * @return array{ticket: string, expires_in: int}
     */
    public function issueForPatient(int $patientId): array
    {
        return $this->issue(['role' => 'patient', 'id' => $patientId]);
    }

    /**
     * @return array{ticket: string, expires_in: int}
     */
    public function issueForStaff(int $staffId, int $clinicId): array
    {
        // clinic_id is read from the authenticated ClinicStaff at mint time
        // and baked into the ticket — never accepted from the client — so the
        // stream endpoint cannot be pointed at another clinic (§4, §6).
        return $this->issue(['role' => 'staff', 'id' => $staffId, 'clinic_id' => $clinicId]);
    }

    /**
     * Validates and consumes a ticket in one step. Throws for every failure
     * case — missing, unknown, expired, already used — so the stream
     * controller never needs to distinguish which (§5.2).
     *
     * @return array{role: 'patient'|'staff', id: int, clinic_id?: int}
     */
    public function consume(?string $ticket): array
    {
        if ($ticket === null || $ticket === '') {
            throw InvalidTicketException::make();
        }

        $payload = Cache::pull(self::CACHE_KEY_PREFIX.$ticket);

        if (! is_array($payload) || ! isset($payload['role'], $payload['id'])) {
            throw InvalidTicketException::make();
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ticket: string, expires_in: int}
     */
    private function issue(array $payload): array
    {
        $ttl = (int) config('realtime.ticket_ttl_seconds');
        $ticket = Str::random(64);

        Cache::put(self::CACHE_KEY_PREFIX.$ticket, $payload, $ttl);

        return ['ticket' => $ticket, 'expires_in' => $ttl];
    }
}
