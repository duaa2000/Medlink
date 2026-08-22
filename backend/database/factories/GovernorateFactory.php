<?php

namespace Database\Factories;

use App\Models\Governorate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Governorate>
 *
 * IMPORTANT: `governorates.code` and `name_ar` are MySQL ENUM columns restricted
 * to exactly these 14 pairs, and `code` is UNIQUE. All 14 rows are already
 * inserted by the migration
 * 2026_08_18_000013_update_governorates_with_syrian_governorates.php, so under
 * RefreshDatabase they exist before any test runs.
 *
 * That makes `Governorate::factory()->create()` a unique-constraint violation in
 * almost every case. Use {@see self::ensure()} instead — it returns the existing
 * seeded row. The `definition()` below exists only so the factory is well-formed
 * for the rare test that truncates the table first.
 */
class GovernorateFactory extends Factory
{
    protected $model = Governorate::class;

    /**
     * The only value pairs the ENUM columns accept.
     *
     * @var array<string, string>
     */
    public const PAIRS = [
        'Damascus' => 'دمشق',
        'Rif Dimashq' => 'ريف دمشق',
        'Quneitra' => 'القنيطرة',
        'Daraa' => 'درعا',
        'As-Suwayda' => 'السويداء',
        'Homs' => 'حمص',
        'Tartus' => 'طرطوس',
        'Latakia' => 'اللاذقية',
        'Hama' => 'حماة',
        'Idlib' => 'إدلب',
        'Aleppo' => 'حلب',
        'Raqqa' => 'الرقة',
        'Deir ez-Zor' => 'دير الزور',
        'Hasakah' => 'الحسكة',
    ];

    /**
     * Fetch the seeded governorate for a code, creating it only if absent.
     * This is the collision-safe way to get a governorate in a test.
     */
    public static function ensure(string $code = 'Damascus'): Governorate
    {
        if (! array_key_exists($code, self::PAIRS)) {
            throw new \InvalidArgumentException(
                "'{$code}' is not one of the 14 governorate codes the ENUM column accepts."
            );
        }

        return Governorate::query()->firstOrCreate(
            ['code' => $code],
            ['name_ar' => self::PAIRS[$code], 'is_active' => true],
        );
    }

    public function definition(): array
    {
        $code = $this->faker->unique()->randomElement(array_keys(self::PAIRS));

        return [
            'code' => $code,
            'name_ar' => self::PAIRS[$code],
            'is_active' => true,
        ];
    }

    public function withCode(string $code): self
    {
        return $this->state(fn () => [
            'code' => $code,
            'name_ar' => self::PAIRS[$code] ?? throw new \InvalidArgumentException("Unknown governorate code '{$code}'."),
        ]);
    }

    public function inactive(): self
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
