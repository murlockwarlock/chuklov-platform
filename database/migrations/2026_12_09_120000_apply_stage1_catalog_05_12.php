<?php

use App\Modules\Sessions\Application\MedicalStage1BCatalogPreset;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('medical_test_definitions') || ! Schema::hasTable('organizations')) {
            return;
        }

        $definitions = MedicalStage1BCatalogPreset::definitions();
        $now = now();

        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            DB::transaction(function () use ($organizationId, $definitions, $now): void {
                foreach ($definitions as $definition) {
                    $key = (string) $definition['key'];
                    $id = DB::table('medical_test_definitions')
                        ->where('organization_id', $organizationId)
                        ->where('key', $key)
                        ->value('id');
                    $attributes = [
                        'name' => (string) $definition['name'],
                        'section' => (string) $definition['section'],
                        'test_type' => (string) $definition['type'],
                        'catalog_config' => json_encode($definition['configuration'], JSON_THROW_ON_ERROR),
                        'catalog_set' => (string) $definition['set'],
                        'is_active' => true,
                        'default_in_session' => (bool) $definition['is_default'],
                        'sort_order' => (int) $definition['sort_order'],
                        'updated_at' => $now,
                    ];
                    if ($id === null) {
                        $id = DB::table('medical_test_definitions')->insertGetId([
                            'organization_id' => $organizationId,
                            'key' => $key,
                            ...$attributes,
                            'created_at' => $now,
                        ]);
                    } else {
                        DB::table('medical_test_definitions')->where('id', $id)->update($attributes);
                    }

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
                                'created_at' => $now,
                                'updated_at' => $now,
                            ],
                        );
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
        throw new LogicException('Stage 1 catalog history is preserved by a forward-only migration.');
    }
};
