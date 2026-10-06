<?php

namespace App\Services\Scheduling;

/**
 * Scheduling Spec §8.3 (v10) — where a staff-typed clock time falls among the
 * appointments as they are *published*, rather than on the planned grid.
 *
 * Every rank (live or vacated) holds a window from its published start to the
 * moment the next rank can begin. A time is either inside one of those windows
 * or in the free time between two of them, and the neighbours it has there are
 * what decide where a booking goes.
 */
final readonly class TypedTimeLocation
{
    private function __construct(
        /** The rank whose window contains the time, or null when it is free time. */
        public ?int $containingKey,
        public bool $containingIsLive,
        /** The rank just before the time (or before the containing window). */
        public ?int $before,
        /** The rank just after the time (or after the containing window). */
        public ?int $after,
    ) {}

    public static function inside(int $key, bool $isLive, ?int $before, ?int $after): self
    {
        return new self($key, $isLive, $before, $after);
    }

    public static function freeBetween(?int $before, ?int $after): self
    {
        return new self(null, false, $before, $after);
    }

    public function isInsideVacatedPlace(): bool
    {
        return $this->containingKey !== null && ! $this->containingIsLive;
    }

    /**
     * The rank a new appointment is placed right after: the one whose window
     * holds the time, otherwise the one just before it. Never in front of an
     * appointment that is already there (§8.3 — nobody is pushed by a request
     * they did not make).
     */
    public function placeAfter(): ?int
    {
        return $this->containingKey ?? $this->before;
    }
}
