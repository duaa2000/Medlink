<?php

namespace Tests\Feature\Deletion;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Source-level guards that keep every admin deletion behind the typed
 * confirmation and inside the deletion services, so a future button or a quick
 * `->delete()` cannot silently bypass either.
 */
class DeletionArchitectureTest extends TestCase
{
    private const CONFIRMED_ACTIONS = [
        'Filament/Actions/ConfirmedDeleteAction.php',
        'Filament/Actions/ConfirmedBulkDeleteAction.php',
    ];

    /**
     * @return list<array{0: string, 1: string}> [relative path, contents]
     */
    private function sources(string $directory): array
    {
        return collect(File::allFiles(app_path($directory)))
            ->filter(fn ($file) => $file->getExtension() === 'php')
            ->map(fn ($file) => [
                str_replace('\\', '/', $file->getRelativePathname()),
                $file->getContents(),
            ])
            ->values()
            ->all();
    }

    public function test_no_stock_delete_action_is_used_anywhere_in_the_admin_panel(): void
    {
        $stock = '/use\s+Filament\\\\Actions\\\\(DeleteAction|DeleteBulkAction|ForceDeleteAction|ForceDeleteBulkAction|RestoreAction)\b/';

        foreach ($this->sources('Filament') as [$path, $contents]) {
            if (in_array('Filament/'.$path, self::CONFIRMED_ACTIONS, true)) {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression($stock, $contents, "{$path} uses a stock Filament delete action; use ConfirmedDeleteAction.");
        }
    }

    public function test_the_admin_panel_never_deletes_a_model_by_itself(): void
    {
        foreach ($this->sources('Filament') as [$path, $contents]) {
            // A model's own `->delete()` (no arguments) or `->forceDelete(...)`. A call
            // such as `$service->delete($record, $mode, $actor)` is the intended path.
            $this->assertDoesNotMatchRegularExpression('/->forceDelete\(|->delete\(\)/', $contents, "{$path} deletes directly; go through App\\Services\\Deletion.");
        }
    }

    public function test_physical_removal_lives_in_one_place_inside_the_deletion_services(): void
    {
        foreach ($this->sources('Services/Deletion') as [$path, $contents]) {
            if ($path !== 'DeletionPass.php') {
                $this->assertStringNotContainsString('forceDelete(', $contents, "{$path} removes rows itself; use DeletionPass.");
            }
        }
    }

    public function test_the_deletion_services_build_no_raw_sql(): void
    {
        foreach ($this->sources('Services/Deletion') as [$path, $contents]) {
            $this->assertDoesNotMatchRegularExpression('/(DB::raw|DB::statement|DB::unprepared|selectRaw|whereRaw|orderByRaw|havingRaw|groupByRaw)\s*\(/', $contents, "{$path} builds raw SQL.");
        }
    }

    public function test_every_filament_resource_with_a_delete_button_points_at_a_deletion_service(): void
    {
        foreach ($this->sources('Filament/Resources') as [$path, $contents]) {
            if (str_contains($contents, 'ConfirmedDeleteAction::make()') || str_contains($contents, 'ConfirmedBulkDeleteAction::make()')) {
                $this->assertStringContainsString('App\\Services\\Deletion\\', $contents, "{$path} has a delete button that does not use a deletion service.");
            }
        }
    }
}
