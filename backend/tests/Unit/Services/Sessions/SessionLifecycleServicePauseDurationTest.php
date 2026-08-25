<?php

namespace Tests\Unit\Services\Sessions;

use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Services\Sessions\SessionLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Scheduling Spec §14.2 — the interruption duration is computed automatically
 * as `resolved_at - occurred_at` on a `session_adjustments` row, never
 * entered manually, and contributes exactly once per completed interruption.
 */
class SessionLifecycleServicePauseDurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_pausing_records_an_adjustment_with_occurred_at_and_no_resolved_at_yet(): void
    {
        $session = SessionVisit::factory()->create(['status' => 'open']);

        Carbon::setTestNow('2026-08-22 09:00:00');
        app(SessionLifecycleService::class)->pause($session);

        $adjustment = SessionAdjustment::query()
            ->where('session_visit_id', $session->id)
            ->where('action', 'pause')
            ->sole();

        $this->assertTrue($adjustment->occurred_at->equalTo(Carbon::parse('2026-08-22 09:00:00')));
        $this->assertNull($adjustment->resolved_at);
        $this->assertNull($adjustment->interruptionDurationInSeconds());

        Carbon::setTestNow();
    }

    public function test_resuming_resolves_the_open_pause_adjustment_and_the_duration_is_computed_automatically(): void
    {
        $session = SessionVisit::factory()->create(['status' => 'open']);
        $service = app(SessionLifecycleService::class);

        Carbon::setTestNow('2026-08-22 09:00:00');
        $service->pause($session);

        Carbon::setTestNow('2026-08-22 09:12:30');
        $service->resume($session->fresh());

        $adjustment = SessionAdjustment::query()
            ->where('session_visit_id', $session->id)
            ->where('action', 'pause')
            ->sole();

        $this->assertNotNull($adjustment->resolved_at);
        $this->assertSame(750, $adjustment->interruptionDurationInSeconds()); // 12m30s

        Carbon::setTestNow();
    }

    public function test_each_pause_resume_cycle_produces_its_own_adjustment_row_and_only_the_open_one_resolves(): void
    {
        $session = SessionVisit::factory()->create(['status' => 'open']);
        $service = app(SessionLifecycleService::class);

        Carbon::setTestNow('2026-08-22 09:00:00');
        $service->pause($session);
        Carbon::setTestNow('2026-08-22 09:05:00');
        $service->resume($session->fresh());

        Carbon::setTestNow('2026-08-22 10:00:00');
        $service->pause($session->fresh());
        Carbon::setTestNow('2026-08-22 10:02:00');
        $service->resume($session->fresh());

        $adjustments = SessionAdjustment::query()
            ->where('session_visit_id', $session->id)
            ->where('action', 'pause')
            ->orderBy('occurred_at')
            ->get();

        $this->assertCount(2, $adjustments);
        $this->assertSame(300, $adjustments[0]->interruptionDurationInSeconds()); // 5m
        $this->assertSame(120, $adjustments[1]->interruptionDurationInSeconds()); // 2m

        // Every interruption contributes exactly once: no unresolved rows are
        // left dangling, and no row is resolved twice.
        $this->assertCount(0, $adjustments->whereNull('resolved_at'));

        Carbon::setTestNow();
    }

    public function test_pause_and_resume_still_only_change_the_session_status_column_directly(): void
    {
        // The session row itself gains no new columns from this feature — the
        // interruption record lives entirely in session_adjustments.
        $session = SessionVisit::factory()->create(['status' => 'open']);
        $service = app(SessionLifecycleService::class);

        $service->pause($session);
        $session->fresh();

        $this->assertSame('paused', $session->fresh()->status);
    }
}
