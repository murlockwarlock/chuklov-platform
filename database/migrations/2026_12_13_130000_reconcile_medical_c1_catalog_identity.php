<?php

use App\Modules\Sessions\Application\MedicalStage1BCatalogPreset;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organizations')
            || ! Schema::hasTable('medical_test_definitions')
            || ! Schema::hasTable('medical_problem_tags')) {
            return;
        }

        $preset = collect(MedicalStage1BCatalogPreset::definitions())->keyBy('key');
        $now = now();

        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            DB::transaction(function () use ($organizationId, $preset, $now): void {
                $test35 = DB::table('medical_test_definitions')
                    ->where('organization_id', $organizationId)
                    ->where('key', 'medical_test_035')
                    ->lockForUpdate()
                    ->first();

                if ($test35 !== null && (bool) $test35->is_active) {
                    DB::table('medical_test_definitions')
                        ->where('id', $test35->id)
                        ->update([
                            'catalog_set' => 'main',
                            'default_in_session' => true,
                            'updated_at' => $now,
                        ]);

                    $mainTests = DB::table('medical_test_definitions')
                        ->where('organization_id', $organizationId)
                        ->where('catalog_set', 'main')
                        ->where('is_active', true)
                        ->orderBy('sort_order')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    $ordered = $mainTests
                        ->sortBy(static fn (object $test): array => [
                            (int) $test->sort_order,
                            (int) $test->id,
                        ])
                        ->reject(static fn (object $test): bool => $test->key === 'medical_test_035')
                        ->prepend($test35)
                        ->values();

                    foreach ($ordered as $index => $test) {
                        DB::table('medical_test_definitions')
                            ->where('id', $test->id)
                            ->update(['sort_order' => 1000000 + $index, 'updated_at' => $now]);
                    }
                    foreach ($ordered as $index => $test) {
                        DB::table('medical_test_definitions')
                            ->where('id', $test->id)
                            ->update(['sort_order' => $index, 'updated_at' => $now]);
                    }
                }

                $test34 = DB::table('medical_test_definitions')
                    ->where('organization_id', $organizationId)
                    ->where('key', 'medical_test_034')
                    ->lockForUpdate()
                    ->first();
                if ($test34 === null) {
                    return;
                }

                $configuration = is_string($test34->catalog_config)
                    ? json_decode($test34->catalog_config, true)
                    : $test34->catalog_config;
                $configuration = is_array($configuration) ? $configuration : [];
                $tagIds = collect(is_array($configuration['tag_ids'] ?? null) ? $configuration['tag_ids'] : [])
                    ->filter(static fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
                if ($tagIds === []) {
                    $tagNames = is_array($configuration['tag_names'] ?? null)
                        ? array_values(array_filter(array_map('strval', $configuration['tag_names'])))
                        : array_values($preset->get('medical_test_034')['configuration']['tag_names'] ?? []);
                    $tagIds = DB::table('medical_problem_tags')
                        ->where('organization_id', $organizationId)
                        ->whereIn('name', $tagNames)
                        ->orderBy('id')
                        ->pluck('id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->all();
                }
                if ($tagIds === []) {
                    return;
                }

                $tagNamesById = DB::table('medical_problem_tags')
                    ->where('organization_id', $organizationId)
                    ->whereIn('id', $tagIds)
                    ->get(['id', 'name'])
                    ->keyBy('id');
                $configuration['tag_ids'] = $tagIds;
                if ($tagNamesById->count() === count($tagIds)) {
                    $configuration['tag_names'] = array_map(
                        static fn (int $tagId): string => (string) $tagNamesById->get($tagId)->name,
                        $tagIds,
                    );
                }

                DB::table('medical_test_definitions')
                    ->where('id', $test34->id)
                    ->update([
                        'catalog_config' => json_encode($configuration, JSON_THROW_ON_ERROR),
                        'updated_at' => $now,
                    ]);
            });
        }
    }

    public function down(): void
    {
        throw new LogicException('C-1 catalog identity is preserved by a forward-only migration.');
    }
};
