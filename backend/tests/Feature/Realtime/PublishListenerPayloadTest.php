<?php

namespace Tests\Feature\Realtime;

use App\Events\SessionLifecycleChanged;
use App\Events\SessionQueueRecalculated;
use App\Events\VisitChanged;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Realtime\RealtimeChannel;
use App\Services\Realtime\RealtimePublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the listeners actually publish, in shape and in channel — the two
 * things a client-facing contract cares about most (PATIENT_SSE_DOCS.md §7,
 * STAFF_SSE_DOCS.md §7).
 *
 * RealtimePublisher is swapped for an in-memory capture in the container, so
 * this exercises the real registered listeners (App\Providers\AppServiceProvider)
 * without a live Redis connection.
 */
class PublishListenerPayloadTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<array{0: string, 1: array<string, mixed>}>
     */
    private array $published = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->published = [];
        $captured = &$this->published;

        $this->app->bind(RealtimePublisher::class, function () use (&$captured) {
            return new class($captured) extends RealtimePublisher
            {
                private array $sink;

                public function __construct(array &$sink)
                {
                    $this->sink = &$sink;
                }

                public function publish(string $channel, array $payload): void
                {
                    $this->sink[] = [$channel, $payload];
                }
            };
        });
    }

    public function test_visit_changed_publishes_patient_and_staff_shapes_with_the_documented_status_mapping(): void
    {
        $session = SessionVisit::factory()->today()->create();
        $visit = Visit::factory()->forSession($session)->deferred()->create();
        $visit->load(['clinicPatient', 'sessionVisit']);

        event(new VisitChanged($visit, 'status_changed', ['type' => 'staff', 'id' => 9], null));

        $this->assertCount(2, $this->published);

        [$patientChannel, $patientPayload] = $this->published[0];
        [$staffChannel, $staffPayload] = $this->published[1];

        // PATIENT_SSE_DOCS.md §7.1 — the internal `deferred` status is always
        // remapped to `late`, exactly as VisitResource on the REST endpoint.
        $this->assertSame(RealtimeChannel::patient((int) $visit->clinicPatient->patient_id), $patientChannel);
        $this->assertSame('late', $patientPayload['status']);

        // STAFF_SSE_DOCS.md §7.1 — staff see the raw internal status.
        $this->assertSame(RealtimeChannel::staffClinic((int) $visit->clinic_id), $staffChannel);
        $this->assertSame('deferred', $staffPayload['status']);

        foreach ([$patientPayload, $staffPayload] as $payload) {
            $this->assertSame('visit.changed', $payload['event']);
            $this->assertSame('status_changed', $payload['change_type']);
            $this->assertSame($visit->id, $payload['visit_id']);
            $this->assertSame(['type' => 'staff', 'id' => 9], $payload['actor']);
        }
    }

    public function test_session_lifecycle_changed_publishes_only_to_the_staff_channel(): void
    {
        $session = SessionVisit::factory()->today()->create();

        event(new SessionLifecycleChanged($session, 'paused'));

        $this->assertCount(1, $this->published);
        [$channel, $payload] = $this->published[0];

        $this->assertSame(RealtimeChannel::staffClinic((int) $session->clinic_id), $channel);
        $this->assertSame('session.lifecycle_changed', $payload['event']);
        $this->assertSame('paused', $payload['transition']);
        $this->assertArrayNotHasKey('actual_started_at', $payload);
    }

    public function test_session_lifecycle_started_carries_actual_started_at(): void
    {
        $session = SessionVisit::factory()->today()->create();
        $session->actual_started_at = now();
        $session->save();

        event(new SessionLifecycleChanged($session->fresh(), 'started'));

        [, $payload] = $this->published[0];

        $this->assertArrayHasKey('actual_started_at', $payload);
    }

    public function test_session_queue_recalculated_publishes_the_full_diff_to_staff_and_one_line_per_patient(): void
    {
        $session = SessionVisit::factory()->today()->create();

        $changes = [
            ['visit_id' => 101, 'patient_id' => 501, 'expected_time' => '2026-08-26T10:00:00+03:00'],
            ['visit_id' => 102, 'patient_id' => 502, 'expected_time' => '2026-08-26T10:15:00+03:00'],
        ];

        event(new SessionQueueRecalculated($session, $changes));

        $this->assertCount(3, $this->published);

        [$staffChannel, $staffPayload] = $this->published[0];
        $this->assertSame(RealtimeChannel::staffClinic((int) $session->clinic_id), $staffChannel);
        $this->assertCount(2, $staffPayload['changes']);

        [$patientAChannel, $patientAPayload] = $this->published[1];
        $this->assertSame(RealtimeChannel::patient(501), $patientAChannel);
        $this->assertCount(1, $patientAPayload['changes']);
        $this->assertSame(101, $patientAPayload['changes'][0]['visit_id']);

        [$patientBChannel, $patientBPayload] = $this->published[2];
        $this->assertSame(RealtimeChannel::patient(502), $patientBChannel);
        $this->assertSame(102, $patientBPayload['changes'][0]['visit_id']);
    }
}
