<?php

namespace Tests\Unit\Models;

use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the alignment between the schema and what each model declares
 * mass-assignable or casts.
 *
 * These are pure model-introspection assertions: no database connection is
 * required, so they run anywhere the rest of the suite does not.
 */
class ModelSchemaAlignmentTest extends TestCase
{
    /**
     * Columns declared `storedAs(...)` in the migrations, keyed by model.
     *
     * MySQL rejects any write to a generated column, so a model listing one as
     * fillable turns a guaranteed database error into something that reads like
     * a supported operation. Every one of these is the
     * `IF(deleted_at IS NULL, 1, NULL)` column backing a soft-delete-aware
     * unique index.
     *
     * `Governorate` and `Specialization` also have an `is_active` and are
     * deliberately absent: theirs are ordinary boolean columns that genuinely
     * are writable.
     *
     * @return array<string, array{class-string, string}>
     */
    public static function generatedColumns(): array
    {
        return [
            'doctors.is_active' => [Doctor::class, 'is_active'],
            'clinic_staff.is_active' => [ClinicStaff::class, 'is_active'],
            'patients.is_active' => [Patient::class, 'is_active'],
            'session_visits.is_active' => [SessionVisit::class, 'is_active'],
            'clinic_patient.is_active' => [ClinicPatient::class, 'is_active'],
            'visits.is_active' => [Visit::class, 'is_active'],
        ];
    }

    #[DataProvider('generatedColumns')]
    public function test_a_generated_column_is_never_mass_assignable(string $model, string $column): void
    {
        $fillable = (new $model)->getFillable();

        $this->assertNotContains(
            $column,
            $fillable,
            "{$model} lists the generated column '{$column}' as fillable. "
            .'MySQL rejects writes to generated columns, so this can only ever fail at runtime.'
        );
    }

    /**
     * Scheduling Spec §8.2 — the internal ordering key. The column was added by
     * migration `2026_08_22_000002`; until it is fillable, every write to it is
     * silently discarded by mass assignment rather than failing loudly.
     */
    public function test_visit_can_mass_assign_the_internal_ordering_key(): void
    {
        $this->assertContains('sort_key', (new Visit)->getFillable());
    }

    /**
     * Scheduling Spec §4.1 — the duplicate-attendee check compares this column,
     * and the unique index `v_sv_cp_an_uq` includes it. The migration notes that
     * the application must always populate it, because MySQL permits multiple
     * NULLs in a unique index and would otherwise let the constraint be
     * defeated entirely for self-bookings.
     */
    public function test_visit_can_mass_assign_the_normalized_attendee_name(): void
    {
        $this->assertContains('attendee_name_normalized', (new Visit)->getFillable());
    }

    /**
     * `sort_key` is a bigint and is compared and subdivided arithmetically when
     * placing a gap insertion between two neighbours. A string would compare
     * lexicographically — '10000' sorts before '9000' — so the cast is load
     * bearing, not cosmetic.
     */
    public function test_visit_casts_the_internal_ordering_key_to_an_integer(): void
    {
        $this->assertSame('integer', (new Visit)->getCasts()['sort_key'] ?? null);
    }

    /**
     * Scheduling Spec §20.2 forbids these, so none may appear as a real
     * attribute. Asserting on the fillable list keeps the prohibition checkable
     * without a database.
     *
     * @return array<string, array{class-string, string}>
     */
    public static function forbiddenColumns(): array
    {
        return [
            'F1 visits.over_capacity_count' => [Visit::class, 'over_capacity_count'],
            'F1 session_visits.over_capacity_count' => [SessionVisit::class, 'over_capacity_count'],
            'F3 session_visits.started_by_staff_id' => [SessionVisit::class, 'started_by_staff_id'],
            'F4 session_visits.daily_window_released_at' => [SessionVisit::class, 'daily_window_released_at'],
            'F5 visits.published_expected_time' => [Visit::class, 'published_expected_time'],
        ];
    }

    #[DataProvider('forbiddenColumns')]
    public function test_a_forbidden_column_is_never_introduced(string $model, string $column): void
    {
        $this->assertNotContains(
            $column,
            (new $model)->getFillable(),
            "{$model} declares '{$column}', which Scheduling Spec §20.2 forbids."
        );
    }
}
