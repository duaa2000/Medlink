<?php

namespace Tests\Feature\Booking;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec v7 §8.3 (proposed) — a no-time-specified booking (route (c))
 * may claim a position vacated by a `cancelled`, `no_show`, or same-day
 * postponed-away visit, at the identical internal ordering key.
 */
class VacatedSlotReuseTest extends TestCase
{
    use RefreshDatabase;

    private ClinicStaff $staff;

    private function staffAt(): ClinicStaff
    {
        $clinic = Clinic::factory()->create([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 15,
        ]);

        $this->staff = ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        return $this->staff;
    }

    private function authenticate(ClinicStaff $staff): void
    {
        Auth::forgetGuards();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'vacated-slot-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function openSession(ClinicStaff $staff): SessionVisit
    {
        $timezone = $staff->clinic->timezone ?: config('app.timezone');

        return SessionVisit::factory()->create([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($timezone)->addDay()->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 3,
            'advance_booking_quota' => 3,
            'consultation_duration_minutes' => 15,
        ]);
    }

    private function url(SessionVisit $session): string
    {
        return "/api/v1/staff/sessions/{$session->id}/visits";
    }

    public function test_a_no_time_booking_claims_a_cancelled_positions_key_with_a_fresh_number(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        // Fill all three positions explicitly: 09:00, 09:15, 09:30.
        foreach ([['0911111111', '09:00'], ['0922222222', '09:15'], ['0933333333', '09:30']] as $i => [$phone, $time]) {
            $this->withHeader('Idempotency-Key', "fill-{$i}")
                ->postJson($this->url($session), [
                    'phone' => $phone,
                    'attendee_name' => "مريض {$i}",
                    'requested_time' => $time,
                ])->assertCreated();
        }

        $vacated = Visit::query()->where('sort_key', 2000)->firstOrFail();
        $this->assertSame(2, $vacated->queue_number);

        $vacated->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);

        // No time specified: route (c) forward search should find the vacated
        // position 2 (09:15) before ever considering appending past the map.
        $this->withHeader('Idempotency-Key', 'reuse-1')
            ->postJson($this->url($session), [
                'phone' => '0944444444',
                'attendee_name' => 'مريض جديد',
            ])->assertCreated();

        $replacement = Visit::query()->where('status', 'booked')->where('sort_key', 2000)->firstOrFail();

        // Same key as the vacated position — the identical-key reuse this
        // amendment specifies (Option B, v_sv_sk_uq rescoped to is_live).
        $this->assertSame(2000, $replacement->sort_key);

        // A genuinely fresh number, never the vacated visit's own (2) — that
        // stays permanently reserved (v_sv_qn_uq, still scoped to is_active).
        $this->assertSame(4, $replacement->queue_number);

        // The vacated row itself is completely untouched.
        $vacated->refresh();
        $this->assertSame('cancelled', $vacated->status);
        $this->assertSame(2000, $vacated->sort_key);
        $this->assertSame(2, $vacated->queue_number);
    }

    /**
     * Route (b) — a staff-directed time landing exactly on a vacated
     * position's clock time — is unaffected by this amendment: it still sees
     * the position as claimed and gap-inserts after it, exactly as before v7.
     */
    public function test_a_directed_time_at_a_vacated_position_still_gap_inserts(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        foreach ([['0911111111', '09:00'], ['0922222222', '09:15'], ['0933333333', '09:30']] as $i => [$phone, $time]) {
            $this->withHeader('Idempotency-Key', "fill-{$i}")
                ->postJson($this->url($session), [
                    'phone' => $phone,
                    'attendee_name' => "مريض {$i}",
                    'requested_time' => $time,
                ])->assertCreated();
        }

        $vacated = Visit::query()->where('sort_key', 2000)->firstOrFail();
        $vacated->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);

        $this->withHeader('Idempotency-Key', 'directed-1')
            ->postJson($this->url($session), [
                'phone' => '0955555555',
                'attendee_name' => 'مريض موجّه',
                'requested_time' => '09:15',
            ])->assertCreated();

        $inserted = Visit::query()->orderByDesc('id')->firstOrFail();

        $this->assertNotSame(2000, $inserted->sort_key, 'Route (b) must not reuse the vacated key.');
        $this->assertNull($inserted->queue_number, 'A gap insertion has no number at creation.');
    }
}
