<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Models\Specialization;
use App\Services\Deletion\DeletionImpact;
use App\Services\Deletion\DeletionPass;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeletionPassTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_recoverable_pass_stamps_every_row_with_the_same_timestamp(): void
    {
        $at = CarbonImmutable::parse('2026-10-06 12:00:00');
        $first = Specialization::factory()->create();
        $second = Specialization::factory()->create();

        $removed = (new DeletionPass(DeletionMode::Soft, $at))->remove(Specialization::query());

        $this->assertSame(2, $removed);
        $this->assertTrue($at->equalTo(Specialization::withTrashed()->find($first->id)->deleted_at));
        $this->assertTrue($at->equalTo(Specialization::withTrashed()->find($second->id)->deleted_at));
    }

    public function test_a_recoverable_pass_leaves_an_earlier_deletion_untouched(): void
    {
        $earlier = Specialization::factory()->create();
        $earlier->delete();
        $stamp = Specialization::withTrashed()->find($earlier->id)->deleted_at;
        Specialization::factory()->create();

        (new DeletionPass(DeletionMode::Soft, CarbonImmutable::now()->addDay()))->remove(Specialization::query());

        $this->assertTrue($stamp->equalTo(Specialization::withTrashed()->find($earlier->id)->deleted_at));
    }

    public function test_a_permanent_pass_erases_live_and_trashed_rows(): void
    {
        Specialization::factory()->create();
        Specialization::factory()->create()->delete();

        $removed = DeletionPass::begin(DeletionMode::Permanent)->remove(Specialization::query());

        $this->assertSame(2, $removed);
        $this->assertSame(0, Specialization::withTrashed()->count());
    }

    public function test_it_only_touches_what_the_query_matches(): void
    {
        $keep = Specialization::factory()->create();
        $drop = Specialization::factory()->create();

        DeletionPass::begin(DeletionMode::Permanent)->remove(Specialization::query()->whereKey($drop->id));

        $this->assertNotNull(Specialization::query()->find($keep->id));
        $this->assertSame(1, Specialization::withTrashed()->count());
    }

    public function test_impacts_are_summed_with_distinct_warnings(): void
    {
        $sum = DeletionImpact::sum([
            new DeletionImpact(['Sessions' => 2, 'Staff' => 1], ['Running']),
            new DeletionImpact(['Sessions' => 3], ['Running', 'Other']),
        ]);

        $this->assertSame(['Sessions' => 5, 'Staff' => 1], $sum->counts);
        $this->assertSame(['Running', 'Other'], $sum->warnings);
    }
}
