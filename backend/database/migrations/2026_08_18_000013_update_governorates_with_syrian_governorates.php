<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $governorates = [
            ['code' => 'Damascus', 'name_ar' => 'دمشق'],
            ['code' => 'Rif Dimashq', 'name_ar' => 'ريف دمشق'],
            ['code' => 'Quneitra', 'name_ar' => 'القنيطرة'],
            ['code' => 'Daraa', 'name_ar' => 'درعا'],
            ['code' => 'As-Suwayda', 'name_ar' => 'السويداء'],
            ['code' => 'Homs', 'name_ar' => 'حمص'],
            ['code' => 'Tartus', 'name_ar' => 'طرطوس'],
            ['code' => 'Latakia', 'name_ar' => 'اللاذقية'],
            ['code' => 'Hama', 'name_ar' => 'حماة'],
            ['code' => 'Idlib', 'name_ar' => 'إدلب'],
            ['code' => 'Aleppo', 'name_ar' => 'حلب'],
            ['code' => 'Raqqa', 'name_ar' => 'الرقة'],
            ['code' => 'Deir ez-Zor', 'name_ar' => 'دير الزور'],
            ['code' => 'Hasakah', 'name_ar' => 'الحسكة'],
        ];

        Schema::table('governorates', function (Blueprint $table) use ($governorates): void {
            $table->enum('code', array_column($governorates, 'code'))->change();
            $table->enum('name_ar', array_column($governorates, 'name_ar'))->change();
        });

        $now = now();
        DB::table('governorates')->insert(
            array_map(static fn (array $governorate): array => [
                ...$governorate,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ], $governorates)
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $codes = [
            'Damascus',
            'Rif Dimashq',
            'Quneitra',
            'Daraa',
            'As-Suwayda',
            'Homs',
            'Tartus',
            'Latakia',
            'Hama',
            'Idlib',
            'Aleppo',
            'Raqqa',
            'Deir ez-Zor',
            'Hasakah',
        ];

        DB::table('governorates')->whereIn('code', $codes)->delete();

        Schema::table('governorates', function (Blueprint $table): void {
            $table->string('code', 20)->change();
            $table->string('name_ar', 100)->change();
        });
    }
};
