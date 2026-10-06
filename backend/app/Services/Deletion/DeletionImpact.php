<?php

namespace App\Services\Deletion;

/**
 * What an admin deletion will remove, shown in the delete modal before the
 * admin types the confirmation.
 *
 * Counts only, plus fixed sentences: no record text (a clinic address, a note,
 * a patient name) ever reaches the modal through this object, so there is
 * nothing in it that could carry markup.
 */
final readonly class DeletionImpact
{
    /**
     * @param  array<string, int>  $counts  label => number of rows removed
     * @param  list<string>  $warnings  sentences the admin must not miss
     */
    public function __construct(
        public array $counts,
        public array $warnings = [],
    ) {}

    /**
     * @param  list<self>  $impacts
     */
    public static function sum(array $impacts): self
    {
        $counts = [];
        $warnings = [];

        foreach ($impacts as $impact) {
            foreach ($impact->counts as $label => $count) {
                $counts[$label] = ($counts[$label] ?? 0) + $count;
            }

            $warnings = [...$warnings, ...$impact->warnings];
        }

        return new self($counts, array_values(array_unique($warnings)));
    }
}
