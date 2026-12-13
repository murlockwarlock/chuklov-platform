<?php

use App\Modules\Sessions\Application\MedicalStage1BCatalogPreset;
use App\Modules\Sessions\Domain\Models\MedicalCauseDefinition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organizations')
            || ! Schema::hasTable('medical_test_definitions')
            || ! Schema::hasTable('medical_problem_tags')
            || ! Schema::hasTable('medical_cause_definitions')
            || ! Schema::hasTable('medical_test_cause_links')) {
            return;
        }

        $definitions = collect(MedicalStage1BCatalogPreset::definitions())
            ->keyBy('key')
            ->only(['medical_test_033', 'medical_test_034', 'medical_test_035', 'medical_test_038']);
        $now = now();

        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            DB::transaction(function () use ($organizationId, $definitions, $now): void {
                $definitionIds = [];
                foreach ($definitions as $definition) {
                    $key = (string) $definition['key'];
                    $id = DB::table('medical_test_definitions')
                        ->where('organization_id', $organizationId)
                        ->where('key', $key)
                        ->value('id');
                    if ($id === null) {
                        $id = DB::table('medical_test_definitions')->insertGetId([
                            'organization_id' => $organizationId,
                            'key' => $key,
                            'name' => $definition['name'],
                            'section' => $definition['section'],
                            'test_type' => $definition['type'],
                            'catalog_config' => json_encode($definition['configuration'], JSON_THROW_ON_ERROR),
                            'catalog_set' => $definition['set'],
                            'default_in_session' => (bool) $definition['is_default'],
                            'is_active' => true,
                            'sort_order' => (int) $definition['sort_order'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                    $definitionIds[$key] = (int) $id;

                    foreach ($definition['values'] as $value) {
                        DB::table('medical_test_values')->updateOrInsert(
                            [
                                'organization_id' => $organizationId,
                                'medical_test_definition_id' => $id,
                                'key' => $value['key'],
                            ],
                            [
                                'label' => $value['label'],
                                'is_abnormal' => (bool) $value['is_abnormal'],
                                'is_active' => true,
                                'sort_order' => (int) $value['sort_order'],
                                'updated_at' => $now,
                                'created_at' => $now,
                            ],
                        );
                    }
                }

                $causeIds = [];
                foreach (MedicalStage1BCatalogPreset::c1CauseDirectory() as $cause) {
                    $id = DB::table('medical_cause_definitions')
                        ->where('organization_id', $organizationId)
                        ->where('name', $cause['name'])
                        ->value('id');
                    if ($id === null) {
                        $id = DB::table('medical_cause_definitions')->insertGetId([
                            'organization_id' => $organizationId,
                            'name' => $cause['name'],
                            'group_name' => $cause['group_name'],
                            'synonyms' => null,
                            'tooltip' => null,
                            'is_active' => true,
                            'moderation_status' => MedicalCauseDefinition::MODERATION_ACTIVE,
                            'merged_into_id' => null,
                            'sort_order' => $cause['sort_order'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                    $causeIds[] = (int) $id;
                }

                foreach (MedicalStage1BCatalogPreset::c1ProblemTagDirectory() as $tag) {
                    $exists = DB::table('medical_problem_tags')
                        ->where('organization_id', $organizationId)
                        ->where('name', $tag['name'])
                        ->exists();
                    if (! $exists) {
                        DB::table('medical_problem_tags')->insert([
                            'organization_id' => $organizationId,
                            'name' => $tag['name'],
                            'group_name' => $tag['group_name'],
                            'is_active' => true,
                            'sort_order' => $tag['sort_order'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }

                $testId = $definitionIds['medical_test_033'] ?? null;
                if ($testId !== null) {
                    foreach ($causeIds as $causeId) {
                        $link = DB::table('medical_test_cause_links')
                            ->where('organization_id', $organizationId)
                            ->where('medical_test_definition_id', $testId)
                            ->where('medical_cause_definition_id', $causeId)
                            ->whereNull('scope_key')
                            ->first();
                        if ($link === null) {
                            DB::table('medical_test_cause_links')->insert([
                                'organization_id' => $organizationId,
                                'medical_test_definition_id' => $testId,
                                'medical_cause_definition_id' => $causeId,
                                'scope_key' => null,
                                'is_active' => true,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                }

                DB::table('medical_test_definitions')
                    ->where('organization_id', $organizationId)
                    ->where('key', 'medical_test_032')
                    ->update([
                        'is_active' => false,
                        'default_in_session' => false,
                        'updated_at' => $now,
                    ]);
            });
        }
    }

    public function down(): void
    {
        throw new LogicException('C-1 catalog history is preserved by a forward-only migration.');
    }
};
