<?php

namespace Tests\Feature\Visits;

use App\Enums\VisitStatus;
use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Scheduling Spec v8 §8.3.2 — a visit that leaves its place gives up its
 * `queue_number`; the `Visit` model is the one place that enforces it, so no
 * path can vacate a place and forget to release its number.
 */
class VisitVacatingTest extends TestCase
{
    use RefreshDatabase;

    private SessionVisit $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->session = SessionVisit::factory()->create();
    }

    private function visit(string $status = 'booked', int $number = 1): Visit
    {
        return Visit::factory()->forSession($this->session)->create([
            'queue_number' => $number,
            'sort_key' => $number * 1000,
            'status' => $status,
        ]);
    }

    public function test_the_vacating_statuses_are_exactly_cancelled_and_no_show(): void
    {
        $this->assertSame(['cancelled', 'no_show'], VisitStatus::vacating());
    }

    public function test_cancelling_releases_the_number_and_keeps_the_key(): void
    {
        $visit = $this->visit();

        $visit->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);

        $visit->refresh();
        $this->assertNull($visit->queue_number);
        $this->assertSame(1000, $visit->sort_key);
    }

    public function test_a_no_show_releases_the_number(): void
    {
        $visit = $this->visit('booked', 2);

        $visit->update(['status' => 'no_show']);

        $this->assertNull($visit->fresh()->queue_number);
        $this->assertSame(2000, $visit->fresh()->sort_key);
    }

    public function test_a_visit_created_already_vacated_holds_no_number(): void
    {
        $this->assertNull($this->visit('cancelled', 3)->fresh()->queue_number);
        $this->assertNull($this->visit('no_show', 4)->fresh()->queue_number);
    }

    public function test_every_other_status_keeps_its_number(): void
    {
        foreach (['booked', 'called', 'in_progress', 'deferred', 'completed'] as $i => $status) {
            $number = $i + 1;
            $visit = $this->visit($status, $number);

            $visit->update(['booking_channel' => 'daily']);

            $this->assertSame($number, $visit->fresh()->queue_number, "{$status} must keep its number.");
        }
    }

    public function test_saving_an_already_vacated_visit_again_changes_nothing(): void
    {
        $visit = $this->visit();
        $visit->update(['status' => 'cancelled', 'cancellation_reason' => 'first']);

        $visit->update(['cancellation_reason' => 'second']);

        $visit->refresh();
        $this->assertNull($visit->queue_number);
        $this->assertSame('cancelled', $visit->status);
    }

    public function test_the_number_is_free_for_the_next_occupant_of_the_place(): void
    {
        $leaving = $this->visit('booked', 2);
        $leaving->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);

        $occupant = $this->visit('booked', 2);

        $this->assertSame(2, $occupant->fresh()->queue_number);
        $this->assertSame(2000, $occupant->fresh()->sort_key, 'Both rows share the one place (v_sv_sk_uq is scoped to live rows).');
    }

    public function test_the_data_migration_releases_numbers_vacated_before_the_rule_existed(): void
    {
        $cancelled = $this->visit('booked', 1);
        $noShow = $this->visit('booked', 2);
        $live = $this->visit('booked', 3);

        // Written around the model, as rows vacated before v8 were.
        DB::table('visits')->where('id', $cancelled->id)->update(['status' => 'cancelled']);
        DB::table('visits')->where('id', $noShow->id)->update(['status' => 'no_show']);
        $this->assertSame(1, DB::table('visits')->where('id', $cancelled->id)->value('queue_number'));

        $migration = require database_path('migrations/2026_10_05_000001_release_queue_numbers_of_vacated_visits.php');
        $migration->up();

        $this->assertNull(DB::table('visits')->where('id', $cancelled->id)->value('queue_number'));
        $this->assertNull(DB::table('visits')->where('id', $noShow->id)->value('queue_number'));
        $this->assertSame(3, DB::table('visits')->where('id', $live->id)->value('queue_number'), 'A live visit is never touched.');
        $this->assertSame(1000, DB::table('visits')->where('id', $cancelled->id)->value('sort_key'));

        // Idempotent.
        $migration->up();
        $this->assertSame(3, DB::table('visits')->where('id', $live->id)->value('queue_number'));
    }
}
