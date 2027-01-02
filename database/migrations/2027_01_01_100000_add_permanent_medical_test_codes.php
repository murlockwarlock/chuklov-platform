<?php

use App\Modules\Sessions\Application\MedicalClinicalTestCodeCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('medical_test_definitions', function (Blueprint $table): void {
            $table->string('display_code', 32)->nullable()->after('key');
            $table->unique(['organization_id', 'display_code'], 'medical_test_definitions_display_code_unique');
        });

        Schema::create('medical_test_code_reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('code', 32);
            $table->string('test_key', 120);
            $table->string('scope_key', 160)->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'code'], 'medical_test_code_reservations_code_unique');
            $table->index(['organization_id', 'test_key', 'scope_key'], 'medical_test_code_reservations_owner_index');
        });

        if (! Schema::hasTable('organizations') || ! Schema::hasTable('medical_test_definitions')) {
            return;
        }

        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            DB::transaction(function () use ($organizationId): void {
                $definitions = DB::table('medical_test_definitions')
                    ->where('organization_id', $organizationId)
                    ->lockForUpdate()
                    ->get(['id', 'key', 'display_code', 'catalog_config']);

                foreach ($definitions as $definition) {
                    $displayCode = is_string($definition->display_code) ? trim($definition->display_code) : '';
                    if ($displayCode !== '') {
                        $this->reserveCode((int) $organizationId, $displayCode, (string) $definition->key, null);
                    }

                    $configuration = $this->configuration($definition->catalog_config);
                    foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
                        if (! is_array($subtest)) {
                            continue;
                        }
                        $subtestCode = is_string($subtest['display_code'] ?? null) ? trim($subtest['display_code']) : '';
                        $subtestKey = trim((string) ($subtest['key'] ?? ''));
                        if ($subtestCode !== '' && $subtestKey !== '') {
                            $this->reserveCode((int) $organizationId, $subtestCode, (string) $definition->key, $subtestKey);
                        }
                    }
                }

                foreach ($definitions as $definition) {
                    $testKey = (string) $definition->key;
                    $fixedCode = MedicalClinicalTestCodeCatalog::parentCode($testKey);
                    $updates = [];
                    $displayCode = is_string($definition->display_code) ? trim($definition->display_code) : '';
                    if ($fixedCode !== null && $displayCode === '') {
                        $updates['display_code'] = $fixedCode;
                        $displayCode = $fixedCode;
                        $this->reserveCode((int) $organizationId, $fixedCode, $testKey, null);
                    }

                    $configuration = $this->configuration($definition->catalog_config);
                    $configurationChanged = false;
                    foreach ($configuration['subtests'] ?? [] as $index => $subtest) {
                        if (! is_array($subtest)) {
                            continue;
                        }
                        $subtestKey = trim((string) ($subtest['key'] ?? ''));
                        $fixedSubtestCode = MedicalClinicalTestCodeCatalog::subtestCode($testKey, $subtestKey);
                        if ($fixedSubtestCode === null || filled($subtest['display_code'] ?? null)) {
                            continue;
                        }
                        $configuration['subtests'][$index]['display_code'] = $fixedSubtestCode;
                        $configurationChanged = true;
                        $this->reserveCode((int) $organizationId, $fixedSubtestCode, $testKey, $subtestKey);
                    }

                    if ($configurationChanged) {
                        $updates['catalog_config'] = json_encode($configuration, JSON_THROW_ON_ERROR);
                    }
                    if ($updates !== []) {
                        DB::table('medical_test_definitions')
                            ->where('organization_id', $organizationId)
                            ->where('id', $definition->id)
                            ->update([...$updates, 'updated_at' => now()]);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        throw new LogicException('Permanent medical test codes are part of catalog history.');
    }

    /** @return array<string, mixed> */
    private function configuration(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function reserveCode(int $organizationId, string $code, string $testKey, ?string $scopeKey): void
    {
        $existing = DB::table('medical_test_code_reservations')
            ->where('organization_id', $organizationId)
            ->where('code', $code)
            ->first(['test_key', 'scope_key']);
        if ($existing !== null
            && ((string) $existing->test_key !== $testKey || ($existing->scope_key ?? null) !== $scopeKey)) {
            throw new LogicException('Duplicate permanent medical test code: '.$code);
        }
        if ($existing !== null) {
            return;
        }

        DB::table('medical_test_code_reservations')->insert([
            'organization_id' => $organizationId,
            'code' => $code,
            'test_key' => $testKey,
            'scope_key' => $scopeKey,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
