<?php

namespace Tests\Feature\Sessions;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Services\Sessions\SessionProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `SessionProvisioner::ensureSessionFor()` runs on every
 * `GET /sessions/by-date/{date}` (STAFF_API_DOCS.md §7.1) — the staff queue
 * screen's initial load, its periodic poll, and every SSE-triggered refresh —
 * yet the overwhelming majority of calls find the session already
 * materialized. These tests pin the double-checked-locking restructuring
 * that stopped that common case from contending with the row lock every
 * booking/cancel/status/postpone/lifecycle write also takes on the same
 * session row.
 */
class SessionProvisionerLockingTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Damascus';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array{0: Clinic, 1: ScheduleTemplate, 2: Carbon}
     */
    private function clinicTemplateAndDate(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-08-24 08:00:00', self::TZ));
        $date = Carbon::parse('2026-08-24 08:00:00', self::TZ)->addWeek()->startOfDay();

        $clinic = Clinic::factory()->create([
            'timezone' => self::TZ,
            'standard_appointment_duration_minutes' => 15,
        ]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($date->englishDayOfWeek))
            ->between('09:00:00', '13:00:00')
            ->withCapacity(20, 12)
            ->create();

        return [$clinic, $template, $date];
    }

    /**
     * The common case: nothing here may take the row lock, since this path
     * runs on every poll of a page that is open all day.
     */
    public function test_an_already_materialized_session_is_read_without_a_lock(): void
    {
        [$clinic, $template, $date] = $this->clinicTemplateAndDate();

        $provisioner = app(SessionProvisioner::class);
        $created = $provisioner->ensureSessionFor($clinic, $template, $date);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $found = $provisioner->ensureSessionFor($clinic, $template, $date);

        $this->assertSame($created->id, $found->id);
        $this->assertSame(1, SessionVisit::query()->count());
        $this->assertNotEmpty($queries, 'The test setup itself is broken if no query ran at all.');

        foreach ($queries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase(
                'for update',
                $sql,
                'The already-materialized case must never take the row lock.'
            );
        }
    }

    /**
     * The reverse: a genuine first-time creation still takes the lock —
     * this restructuring narrows *when* the lock is taken, it does not
     * remove it from the write it actually protects.
     */
    public function test_a_first_time_creation_still_locks(): void
    {
        [$clinic, $template, $date] = $this->clinicTemplateAndDate();

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        app(SessionProvisioner::class)->ensureSessionFor($clinic, $template, $date);

        $tookLock = collect($queries)->contains(
            fn (string $sql) => str_contains(strtolower($sql), 'for update')
        );

        $this->assertTrue($tookLock, 'A genuine first-time creation must still lock the row it creates against.');
    }

    /**
     * A row created between this call's own unlocked read and its locked
     * re-check — the gap two genuinely concurrent requests would race
     * across — must still converge on exactly one row, returned correctly,
     * never a duplicate.
     *
     * Simulated on one connection (PHPUnit has no threads, matching this
     * project's existing convention — see SessionMaterializationTest's own
     * docblock): a DB::listen hook detects the provisioner's own unlocked
     * findExisting() query and inserts the competing row immediately after
     * it returns, so the provisioner's *own* locked re-check — not a mocked
     * shortcut — is what has to find it.
     */
    public function test_a_row_created_between_the_unlocked_read_and_the_lock_is_still_returned_once(): void
    {
        [$clinic, $template, $date] = $this->clinicTemplateAndDate();

        $this->assertSame(0, SessionVisit::query()->count());

        $injected = false;

        DB::listen(function ($query) use (&$injected, $template, $date): void {
            if ($injected) {
                return;
            }

            $sql = strtolower($query->sql);

            if (! str_contains($sql, 'session_visits') || str_contains($sql, 'for update')) {
                return;
            }

            $injected = true;

            SessionVisit::factory()
                ->fromTemplate($template)
                ->onDate($date->toDateString())
                ->create();
        });

        $result = app(SessionProvisioner::class)->ensureSessionFor($clinic, $template, $date);

        $this->assertTrue($injected, 'The race was never actually exercised — this test would pass vacuously.');
        $this->assertSame(1, SessionVisit::query()->count(), 'Two requests racing on one date must converge on one row.');
        $this->assertSame(SessionVisit::query()->sole()->id, $result->id);
    }

    /**
     * The same race, one step later: the competing row lands after this
     * call's own locked re-check has already found nothing, so the create()
     * call itself hits the unique index and must recover rather than throw.
     */
    public function test_a_row_created_after_the_locked_recheck_is_still_recovered_via_the_unique_index(): void
    {
        [$clinic, $template, $date] = $this->clinicTemplateAndDate();

        $this->assertSame(0, SessionVisit::query()->count());

        $injected = false;

        DB::listen(function ($query) use (&$injected, $template, $date): void {
            if ($injected) {
                return;
            }

            $sql = strtolower($query->sql);

            if (! str_contains($sql, 'session_visits') || ! str_contains($sql, 'for update')) {
                return;
            }

            $injected = true;

            SessionVisit::factory()
                ->fromTemplate($template)
                ->onDate($date->toDateString())
                ->create();
        });

        $result = app(SessionProvisioner::class)->ensureSessionFor($clinic, $template, $date);

        $this->assertTrue($injected, 'The race was never actually exercised — this test would pass vacuously.');
        $this->assertSame(1, SessionVisit::query()->count(), 'The unique index must still prevent a duplicate row.');
        $this->assertSame(SessionVisit::query()->sole()->id, $result->id);
    }
}
