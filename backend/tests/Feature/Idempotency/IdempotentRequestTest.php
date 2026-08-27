<?php

namespace Tests\Feature\Idempotency;

use App\Models\ClinicStaff;
use App\Models\IdempotencyKey;
use App\Models\SessionVisit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec §17 — the Idempotency-Key contract, exercised through the one
 * write that carries it today: Start Session.
 *
 * Start is additionally idempotent as a transition (§7.6), so these cases are
 * about the *key* mechanism: replaying a stored response, refusing a reused key
 * with a different payload, and scoping.
 */
class IdempotentRequestTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): ClinicStaff
    {
        return ClinicStaff::factory()->create(['role' => 'secretary', 'status' => 'active']);
    }

    private function authenticate(ClinicStaff $staff): void
    {
        Auth::forgetGuards();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'idempotency-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function sessionFor(ClinicStaff $staff): SessionVisit
    {
        $timezone = $staff->clinic->timezone ?: config('app.timezone');

        return SessionVisit::factory()->create([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($timezone)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
        ]);
    }

    private function freezeClinicTimeAt(ClinicStaff $staff, string $time): void
    {
        $timezone = $staff->clinic->timezone ?: config('app.timezone');

        Carbon::setTestNow(Carbon::parse(Carbon::today($timezone)->toDateString().' '.$time, $timezone));
    }

    private function startUrl(SessionVisit $session): string
    {
        return "/api/v1/staff/sessions/{$session->id}/start";
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_successful_request_is_remembered(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:30:00');
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'abc-123')
            ->postJson($this->startUrl($session))
            ->assertOk();

        $this->assertSame(1, IdempotencyKey::query()->count());
        $this->assertSame('abc-123', IdempotencyKey::query()->value('key'));
    }

    public function test_replaying_a_key_returns_the_original_response(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:30:00');
        $this->authenticate($staff);

        $first = $this->withHeader('Idempotency-Key', 'abc-123')
            ->postJson($this->startUrl($session))->assertOk();

        $second = $this->withHeader('Idempotency-Key', 'abc-123')
            ->postJson($this->startUrl($session))->assertOk();

        // assertEquals, not assertSame: MySQL's JSON type normalises object key
        // order when it stores a document, so a replay carries the same content
        // in a different key order. §17 promises the original *result*, and JSON
        // object order is not part of a result - clients read by key.
        $this->assertEquals($first->json(), $second->json());
        $this->assertSame(1, IdempotencyKey::query()->count(), 'A replay must not store a second row.');
    }

    /** §17: same key, different payload is refused; the original is untouched. */
    public function test_reusing_a_key_with_a_different_payload_conflicts(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:30:00');
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'abc-123')
            ->postJson($this->startUrl($session), ['note' => 'first'])
            ->assertOk();

        $this->withHeader('Idempotency-Key', 'abc-123')
            ->postJson($this->startUrl($session), ['note' => 'different'])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'CONFLICT');

        $this->assertSame(1, IdempotencyKey::query()->count());
    }

    /**
     * The header is optional at this layer: requiring it belongs to the
     * endpoint. Start works safely without one because the transition is
     * idempotent in its own right (§7.6).
     */
    public function test_a_request_without_a_key_passes_through_and_stores_nothing(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:30:00');
        $this->authenticate($staff);

        $this->postJson($this->startUrl($session))->assertOk();

        $this->assertSame(0, IdempotencyKey::query()->count());
    }

    /** §17: a key is scoped to the clinic, so the same string elsewhere is a different key. */
    public function test_the_same_key_in_another_clinic_is_a_different_key(): void
    {
        $first = $this->staff();
        $firstSession = $this->sessionFor($first);
        $this->freezeClinicTimeAt($first, '09:30:00');
        $this->authenticate($first);

        $this->withHeader('Idempotency-Key', 'shared')
            ->postJson($this->startUrl($firstSession))->assertOk();

        $second = $this->staff();
        $secondSession = $this->sessionFor($second);
        $this->freezeClinicTimeAt($second, '09:30:00');
        $this->authenticate($second);

        $this->withHeader('Idempotency-Key', 'shared')
            ->postJson($this->startUrl($secondSession))->assertOk();

        $this->assertSame(2, IdempotencyKey::query()->count());
    }

    /**
     * §17: a failed request leaves no row, so the client may retry the same key.
     * Storing failures would strand a client on a transient error forever.
     */
    public function test_a_failed_request_is_not_remembered(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '08:00:00');
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'too-early')
            ->postJson($this->startUrl($session))
            ->assertStatus(422);

        $this->assertSame(0, IdempotencyKey::query()->count());

        // The same key is then free to succeed once the moment is right.
        $this->freezeClinicTimeAt($staff, '09:30:00');
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'too-early')
            ->postJson($this->startUrl($session))->assertOk();
    }

    public function test_expired_keys_are_pruned_and_live_ones_survive(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:30:00');
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'abc-123')
            ->postJson($this->startUrl($session))->assertOk();

        $this->artisan('idempotency:prune-expired')->assertSuccessful();
        $this->assertSame(1, IdempotencyKey::query()->count(), 'A live key must survive pruning.');

        Carbon::setTestNow(Carbon::now()->addHours(25));

        $this->artisan('idempotency:prune-expired')->assertSuccessful();
        $this->assertSame(0, IdempotencyKey::query()->count());
    }
}
