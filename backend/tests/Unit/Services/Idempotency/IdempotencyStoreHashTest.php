<?php

namespace Tests\Unit\Services\Idempotency;

use App\Services\Idempotency\IdempotencyStore;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec §17 — the request fingerprint that tells a retry apart from a
 * different request reusing the same key.
 *
 * Pure; no database.
 */
class IdempotencyStoreHashTest extends TestCase
{
    private IdempotencyStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new IdempotencyStore;
    }

    public function test_the_same_payload_always_hashes_the_same(): void
    {
        $payload = ['session_visit_id' => 812, 'attendee_name' => 'أحمد'];

        $this->assertSame($this->store->hash($payload), $this->store->hash($payload));
    }

    /**
     * JSON object order carries no meaning, so a client that serialises the same
     * booking with its fields in a different order is retrying, not sending
     * something new. Treating that as a conflict would reject honest retries.
     */
    public function test_key_order_does_not_change_the_hash(): void
    {
        $this->assertSame(
            $this->store->hash(['a' => 1, 'b' => 2, 'c' => 3]),
            $this->store->hash(['c' => 3, 'a' => 1, 'b' => 2]),
        );
    }

    public function test_nested_key_order_does_not_change_the_hash_either(): void
    {
        $this->assertSame(
            $this->store->hash(['outer' => ['x' => 1, 'y' => 2], 'z' => 3]),
            $this->store->hash(['z' => 3, 'outer' => ['y' => 2, 'x' => 1]]),
        );
    }

    public function test_a_different_value_changes_the_hash(): void
    {
        $this->assertNotSame(
            $this->store->hash(['session_visit_id' => 812]),
            $this->store->hash(['session_visit_id' => 813]),
        );
    }

    /**
     * Adding or dropping a field is a different request, even when every shared
     * value matches — otherwise a retry could quietly omit something.
     */
    public function test_an_added_field_changes_the_hash(): void
    {
        $this->assertNotSame(
            $this->store->hash(['session_visit_id' => 812]),
            $this->store->hash(['session_visit_id' => 812, 'attendee_name' => 'أحمد']),
        );
    }

    public function test_an_empty_payload_hashes_stably(): void
    {
        $this->assertSame($this->store->hash([]), $this->store->hash([]));
    }
}
