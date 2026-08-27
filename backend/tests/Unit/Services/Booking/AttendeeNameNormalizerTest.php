<?php

namespace Tests\Unit\Services\Booking;

use App\Services\Booking\AttendeeNameNormalizer;
use Tests\TestCase;

/**
 * Scheduling Spec §4.1 / §21.9 — the fuzzy normalization used by the
 * duplicate-attendee check. Every case here asserts either "these must
 * normalize to the same value" (so the duplicate check catches them) or
 * "these must remain distinct" (so the check never merges two different
 * people).
 */
class AttendeeNameNormalizerTest extends TestCase
{
    private AttendeeNameNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->normalizer = new AttendeeNameNormalizer();
    }

    public function test_leading_trailing_and_repeated_internal_whitespace_is_collapsed(): void
    {
        $this->assertSame(
            'ahmad ali',
            $this->normalizer->normalize('  ahmad    ali  ')
        );
    }

    public function test_latin_case_is_folded(): void
    {
        $this->assertSame(
            'ahmad ali',
            $this->normalizer->normalize('Ahmad ALI')
        );
    }

    public function test_arabic_diacritics_are_stripped(): void
    {
        $this->assertSame(
            $this->normalizer->normalize('احمد'),
            $this->normalizer->normalize('أَحْمَد') // fatha, sukun diacritics
        );
    }

    /**
     * The example from the specification discussion: "أ مقابل أـ" —
     * a name spelled with vs. without the hamza on alif must match.
     */
    public function test_hamza_alif_variants_unify_to_bare_alif(): void
    {
        $bare = $this->normalizer->normalize('احمد');

        $this->assertSame($bare, $this->normalizer->normalize('أحمد')); // hamza above
        $this->assertSame($bare, $this->normalizer->normalize('إحمد')); // hamza below (illustrative variant)
        $this->assertSame($bare, $this->normalizer->normalize('آحمد')); // madda
    }

    public function test_word_final_ta_marbuta_and_ha_unify(): void
    {
        $this->assertSame(
            $this->normalizer->normalize('فاطمه'),
            $this->normalizer->normalize('فاطمة')
        );
    }

    public function test_word_final_ya_and_alif_maqsura_unify(): void
    {
        $this->assertSame(
            $this->normalizer->normalize('ليلي'),
            $this->normalizer->normalize('ليلى')
        );
    }

    public function test_the_final_position_rule_does_not_apply_mid_word(): void
    {
        // "ة" and "ي" mid-word are distinct letters from "ه"/"ى" and must
        // not be merged just because the final-position rule exists.
        $this->assertNotSame(
            $this->normalizer->normalize('ةحمد'), // contrived, but must not silently become 'هحمد'
            'هحمد'
        );
    }

    public function test_genuinely_different_names_remain_distinct(): void
    {
        $this->assertNotSame(
            $this->normalizer->normalize('ahmad'),
            $this->normalizer->normalize('sara')
        );

        $this->assertNotSame(
            $this->normalizer->normalize('أحمد علي'),
            $this->normalizer->normalize('أحمد حسن')
        );
    }

    public function test_combined_variation_across_whitespace_case_diacritics_and_letter_forms(): void
    {
        $this->assertSame(
            $this->normalizer->normalize('احمد فاطمه'),
            $this->normalizer->normalize('  أَحْمَد    فاطمة  ')
        );
    }

    public function test_normalization_is_idempotent(): void
    {
        $once = $this->normalizer->normalize('  أَحْمَد   علي  ');
        $twice = $this->normalizer->normalize($once);

        $this->assertSame($once, $twice);
    }
}
