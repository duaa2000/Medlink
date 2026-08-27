<?php

namespace App\Services\Booking;

/**
 * Scheduling Spec §4.1 — fuzzy normalization for the duplicate-attendee check.
 *
 * Catches the same name typed with ordinary spelling variation — whitespace,
 * case, Arabic diacritics, and common hamza/alif and word-final ة/ه, ي/ى
 * variants. Deliberately NOT general fuzzy/approximate matching: no
 * edit-distance, no phonetic algorithm. A name that differs beyond these
 * specific normalizations is treated as a different attendee (Spec §4.1,
 * §21.9).
 *
 * The result is written to `visits.attendee_name_normalized` (never left
 * null — Spec §4.1's "NULL attendee_name compares against the account's own
 * registered name" means the caller normalizes whichever name applies before
 * calling this, not that this class treats an empty string specially).
 */
class AttendeeNameNormalizer
{
    /**
     * Arabic diacritics (tashkeel) and related combining marks to strip:
     * U+0610-U+061A (honorific/Quranic marks), U+064B-U+065F (the core
     * tashkeel block: fatha, damma, kasra, shadda, sukun, tanwin, etc.),
     * U+0670 (superscript alef), U+06D6-U+06ED (further Quranic annotation
     * marks). None of these carry a distinct base letter, so removing them
     * cannot merge two genuinely different names.
     */
    private const ARABIC_DIACRITICS_PATTERN = '/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u';

    /**
     * Hamza-bearing alif forms and alif wasla, unified to bare alif. These
     * are the most common source of the same name being spelled two ways
     * (e.g. "أحمد" vs "احمد").
     */
    private const HAMZA_ALIF_VARIANTS = ['أ', 'إ', 'آ', 'ٱ'];

    private const BARE_ALIF = 'ا';

    public function normalize(string $name): string
    {
        $value = trim($name);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace(self::ARABIC_DIACRITICS_PATTERN, '', $value) ?? $value;
        $value = str_replace(self::HAMZA_ALIF_VARIANTS, self::BARE_ALIF, $value);
        $value = $this->unifyWordFinalVariants($value);

        return $value;
    }

    /**
     * Unifies ة/ه and ي/ى, but only at the END of each word — these pairs
     * are visually/phonetically close in Arabic and routinely interchanged
     * in casual typing, but only in word-final position; mid-word they are
     * distinct letters and must not be merged.
     */
    private function unifyWordFinalVariants(string $value): string
    {
        $words = explode(' ', $value);

        foreach ($words as $index => $word) {
            if ($word === '') {
                continue;
            }

            $lastChar = mb_substr($word, -1, 1, 'UTF-8');
            $withoutLast = mb_substr($word, 0, -1, 'UTF-8');

            $words[$index] = match ($lastChar) {
                'ة' => $withoutLast.'ه',
                'ى' => $withoutLast.'ي',
                default => $word,
            };
        }

        return implode(' ', $words);
    }
}
