<?php

namespace Tests\Feature\Console;

use App\Models\Clinic;
use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Scheduling Spec §15 (amended) — `sessions:complete-finished`, the
 * clock-triggered half of session completion, run through the real Artisan
 * entry point rather than by calling the command class directly (that
 * coverage lives in `AutomaticSessionCompletionTest`, alongside the
 * appointment-triggered path it complements).
 */
class CompleteFinishedSessionsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sessionEndingAt(string $endTime): SessionVisit
    {
        $clinic = Clinic::factory()->create(['timezone' => 'Asia/Damascus']);
        $session = SessionVisit::factory()->forClinic($clinic)->create();

        $session->forceFill([
            'session_date' => Carbon::today('Asia/Damascus')->toDateString(),
            'start_time' => '08:00:00',
            'end_time' => $endTime,
        ])->save();

        return $session->fresh();
    }

    public function test_the_command_completes_an_eligible_session(): void
    {
        $session = $this->sessionEndingAt('09:00:00');
        Visit::factory()->forSession($session)->completed()->create();

        Carbon::setTestNow(Carbon::parse(Carbon::today('Asia/Damascus')->toDateString().' 10:00:00', 'Asia/Damascus'));

        $this->artisan('sessions:complete-finished')->assertExitCode(0);

        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_the_command_leaves_a_session_open_before_its_planned_end(): void
    {
        $session = $this->sessionEndingAt('23:59:00');
        Visit::factory()->forSession($session)->completed()->create();

        Carbon::setTestNow(Carbon::parse(Carbon::today('Asia/Damascus')->toDateString().' 10:00:00', 'Asia/Damascus'));

        $this->artisan('sessions:complete-finished')->assertExitCode(0);

        $this->assertSame('open', $session->fresh()->status);
    }

    public function test_the_command_ignores_a_session_with_outstanding_work(): void
    {
        $session = $this->sessionEndingAt('09:00:00');
        Visit::factory()->forSession($session)->create(); // still booked

        Carbon::setTestNow(Carbon::parse(Carbon::today('Asia/Damascus')->toDateString().' 10:00:00', 'Asia/Damascus'));

        $this->artisan('sessions:complete-finished')->assertExitCode(0);

        $this->assertSame('open', $session->fresh()->status);
    }

    public function test_the_command_ignores_an_empty_session(): void
    {
        $session = $this->sessionEndingAt('09:00:00');

        Carbon::setTestNow(Carbon::parse(Carbon::today('Asia/Damascus')->toDateString().' 10:00:00', 'Asia/Damascus'));

        $this->artisan('sessions:complete-finished')->assertExitCode(0);

        $this->assertSame('open', $session->fresh()->status);
    }

    public function test_the_command_ignores_a_paused_session(): void
    {
        $session = $this->sessionEndingAt('09:00:00');
        $session->forceFill(['status' => 'paused'])->save();
        Visit::factory()->forSession($session)->completed()->create();

        Carbon::setTestNow(Carbon::parse(Carbon::today('Asia/Damascus')->toDateString().' 10:00:00', 'Asia/Damascus'));

        $this->artisan('sessions:complete-finished')->assertExitCode(0);

        $this->assertSame('paused', $session->fresh()->status);
    }
}
