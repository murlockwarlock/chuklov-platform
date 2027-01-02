<?php

namespace App\Modules\Sessions\Application;

use App\Modules\Sessions\Domain\Models\MedicalCauseDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestValue;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use Illuminate\Database\Eloquent\Collection;

final class MedicalClinicalCatalog
{
    /** @var array<string, Collection<int, MedicalTestDefinition>> */
    private array $testProtocolRowsCache = [];

    /** @var array<string, MedicalTestDefinition|null> */
    private array $testDefinitionCache = [];

    /** @var array<string, MedicalTestDefinition|null> */
    private array $testSummaryDefinitionCache = [];

    /** @var array<string, mixed> */
    private array $optionsCache = [];

    /** @var array<string, string> */
    private const array TestTypeLabels = [
        'T1' => 'Индекс и тонус',
        'T2' => 'Метод-компьютер',
        'T3' => 'Пальпация',
        'T4' => 'Формула и последовательность',
        'T5' => 'Да/нет и отметки',
        'T6' => 'Болевые точки',
        'T7' => 'Мышечный тест',
        'T8' => 'Вытяжение',
        'T9' => 'Подвижность и угол',
        'T10' => 'Визуальная карта',
        'T11' => 'Признаки и находки',
        'T12' => 'Энергетические структуры',
        'T13' => 'Замер и ортопедические пробы',
    ];

    /** @var array<string, string> */
    private const array ValueTypeLabels = [
        'normal' => 'Обычный вариант',
        'choice' => 'Вариант выбора',
        'boolean' => 'Да или нет',
        'integer' => 'Целое число',
        'decimal' => 'Число',
        'text' => 'Текст',
    ];

    /** @return array<string, string> */
    public function testTypeOptions(): array
    {
        return self::TestTypeLabels;
    }

    /** @return array<string, string> */
    public function catalogSetOptions(): array
    {
        return [
            'main' => 'Основные тесты',
            'specialized' => 'Специализированные тесты',
        ];
    }

    /** @return array<string, string> */
    public function valueTypeOptions(): array
    {
        return self::ValueTypeLabels;
    }

    /**
     * @return Collection<int, MedicalTestDefinition>
     */
    public function catalogRows(int $organizationId): Collection
    {
        return MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->with(['values', 'causeLinks'])
            ->orderByRaw("case when catalog_set = 'main' then 0 when catalog_set = 'specialized' then 1 else 2 end")
            ->orderByRaw("case when catalog_set = 'main' and key = 'medical_test_035' then 0 else 1 end")
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, MedicalTestDefinition>
     */
    public function configurationRows(int $organizationId): Collection
    {
        return $this->catalogRows($organizationId);
    }

    /** @return array<int, string> */
    public function specializedTestOptions(int $organizationId, string $search = ''): array
    {
        $search = trim($search);

        return MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('catalog_set', 'specialized')
            ->where('is_active', true)
            ->when($search !== '', static fn ($query) => $query->where(static fn ($query) => $query
                ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orWhereRaw('LOWER(key) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orWhereRaw('LOWER(COALESCE(section, \'\')) LIKE ?', ['%'.mb_strtolower($search).'%'])))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'key', 'display_code', 'name'])
            ->mapWithKeys(fn (MedicalTestDefinition $test): array => [
                (int) $test->getKey() => $this->testLabel($test),
            ])
            ->all();
    }

    /** @return array<int, string> */
    public function defaultSessionSelection(int $organizationId): array
    {
        $tests = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->where('default_in_session', true)
            ->orderByRaw("case when key = 'medical_test_035' then 0 else 1 end")
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['key', 'catalog_config']);

        if ($tests->isEmpty()) {
            return collect(MedicalStage1BCatalogPreset::defaultSelection())
                ->map(fn (string $key): string => $this->testNumber($key))
                ->all();
        }

        $selection = [];
        foreach ($tests as $test) {
            $number = $this->testNumber((string) $test->key);
            $configuration = $test->catalogConfiguration();
            $subtests = $configuration['default_subtests'] ?? [];
            if (! is_array($subtests) || $subtests === []) {
                $selection[] = $number;

                continue;
            }

            foreach ($subtests as $subtest) {
                $subtest = trim((string) $subtest);
                if ($subtest === '') {
                    continue;
                }
                $selection[] = str_starts_with($subtest, $number.'.') ? $subtest : $number.'.'.$subtest;
            }
        }

        return $selection;
    }

    /** @return list<int> */
    public function defaultSessionTestIds(int $organizationId): array
    {
        $tests = [];
        foreach (MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->where('default_in_session', true)
            ->orderByRaw("case when key = 'medical_test_035' then 0 else 1 end")
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('id') as $id) {
            $tests[] = (int) $id;
        }

        if ($tests !== []) {
            return $tests;
        }

        $keys = MedicalStage1BCatalogPreset::defaultSelection();

        $fallback = [];
        foreach (MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('key', $keys)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('id') as $id) {
            $fallback[] = (int) $id;
        }

        return $fallback;
    }

    /** @return array<int, string> */
    public function allCauseOptions(int $organizationId): array
    {
        return MedicalCauseDefinition::query()
            ->where('organization_id', $organizationId)
            ->whereNull('merged_into_id')
            ->orderBy('is_active', 'desc')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'group_name', 'moderation_status', 'is_active'])
            ->mapWithKeys(static function (MedicalCauseDefinition $cause): array {
                $label = filled($cause->group_name)
                    ? $cause->group_name.': '.self::causeDisplayName((string) $cause->name)
                    : self::causeDisplayName((string) $cause->name);
                $label .= match ($cause->moderation_status) {
                    MedicalCauseDefinition::MODERATION_PENDING => ' (на модерации)',
                    MedicalCauseDefinition::MODERATION_HIDDEN => ' (скрыта)',
                    default => $cause->is_active ? '' : ' (неактивна)',
                };

                return [$cause->getKey() => $label];
            })
            ->all();
    }

    /** @param list<string> $names
     * @param list<int> $ids
     * @return array<int,string>
     */
    public function problemTagIdOptions(int $organizationId, array $names = [], array $ids = []): array
    {
        $names = array_values(array_unique(array_filter(array_map(static fn (mixed $name): string => trim((string) $name), $names))));
        $ids = $this->positiveIds($ids);
        sort($names);
        sort($ids);
        $cacheKey = $this->cacheKey('problem-tag-id-options', $organizationId, $names, $ids);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->when($ids !== [], fn ($query) => $query->whereIn('id', $ids))
            ->when($ids === [] && $names !== [], fn ($query) => $query->whereIn('name', $names))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->mapWithKeys(static fn (MedicalProblemTag $tag): array => [(int) $tag->getKey() => (string) $tag->name])
            ->all();
    }

    /** @return array<int, string> */
    public function problemTagDirectoryOptions(int $organizationId, array $selectedIds = []): array
    {
        $selectedIds = $this->positiveIds($selectedIds);
        sort($selectedIds);
        $cacheKey = $this->cacheKey('problem-tag-directory-options', $organizationId, $selectedIds);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->where(function ($query) use ($selectedIds): void {
                $query->where('is_active', true);
                if ($selectedIds !== []) {
                    $query->orWhereIn('id', $selectedIds);
                }
            })
            ->orderByDesc('is_active')
            ->orderBy('is_global', 'desc')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'group_name', 'is_active', 'is_global', 'direction_key'])
            ->mapWithKeys(fn (MedicalProblemTag $tag): array => [
                (int) $tag->getKey() => $this->problemTagLabel($tag),
            ])
            ->all();
    }

    /** @return array<int, string> */
    public function problemTagOptionsForTest(
        int $organizationId,
        array $configuredIds = [],
        array $configuredNames = [],
        array $selectedIds = [],
    ): array {
        $configuredIds = $this->positiveIds($configuredIds);
        $selectedIds = $this->positiveIds($selectedIds);
        $configuredNames = array_values(array_filter(array_map(static fn (mixed $name): string => trim((string) $name), $configuredNames)));
        sort($configuredIds);
        sort($selectedIds);
        sort($configuredNames);

        if ($configuredIds === [] && $configuredNames === []) {
            return [];
        }
        $cacheKey = $this->cacheKey('problem-tag-options-for-test', $organizationId, $configuredIds, $configuredNames, $selectedIds);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->where('is_global', false)
            ->where(function ($query) use ($configuredIds, $configuredNames, $selectedIds): void {
                if ($configuredIds !== []) {
                    $query->whereIn('id', $configuredIds);
                }
                if ($configuredNames !== []) {
                    $query->orWhereIn('name', $configuredNames);
                }
                if ($selectedIds !== []) {
                    $query->orWhereIn('id', $selectedIds);
                }
            })
            ->where(function ($query) use ($selectedIds): void {
                $query->where('is_active', true);
                if ($selectedIds !== []) {
                    $query->orWhereIn('id', $selectedIds);
                }
            })
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'group_name', 'is_active', 'is_global', 'direction_key'])
            ->mapWithKeys(fn (MedicalProblemTag $tag): array => [
                (int) $tag->getKey() => $this->problemTagLabel($tag),
            ])
            ->all();
    }

    /** @return array<int, string> */
    public function globalProblemTagOptions(int $organizationId, array $selectedIds = []): array
    {
        $selectedIds = $this->positiveIds($selectedIds);
        sort($selectedIds);
        $cacheKey = $this->cacheKey('global-problem-tag-options', $organizationId, $selectedIds);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->where('is_global', true)
            ->where(function ($query) use ($selectedIds): void {
                $query->where('is_active', true);
                if ($selectedIds !== []) {
                    $query->orWhereIn('id', $selectedIds);
                }
            })
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'group_name', 'is_active', 'is_global', 'direction_key'])
            ->mapWithKeys(fn (MedicalProblemTag $tag): array => [
                (int) $tag->getKey() => $this->problemTagLabel($tag),
            ])
            ->all();
    }

    /** @return array<int, string> */
    public function problemTagSearchOptions(int $organizationId, string $search, array $selectedIds = []): array
    {
        $selectedIds = $this->positiveIds($selectedIds);
        $search = trim($search);
        sort($selectedIds);
        $cacheKey = $this->cacheKey('problem-tag-search-options', $organizationId, $search, $selectedIds);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->where(function ($query) use ($selectedIds): void {
                $query->where('is_active', true);
                if ($selectedIds !== []) {
                    $query->orWhereIn('id', $selectedIds);
                }
            })
            ->when($search !== '', static function ($query) use ($search): void {
                $query->where(static function ($query) use ($search): void {
                    $query
                        ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                        ->orWhereRaw('LOWER(COALESCE(group_name, \'\')) LIKE ?', ['%'.mb_strtolower($search).'%']);
                });
            })
            ->orderByDesc('is_global')
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'group_name', 'is_active', 'is_global', 'direction_key'])
            ->mapWithKeys(fn (MedicalProblemTag $tag): array => [
                (int) $tag->getKey() => $this->problemTagLabel($tag),
            ])
            ->all();
    }

    /** @return array<int, string> */
    public function problemTagOptionsForIds(int $organizationId, array $ids): array
    {
        $ids = $this->positiveIds($ids);
        if ($ids === []) {
            return [];
        }
        sort($ids);
        $cacheKey = $this->cacheKey('problem-tag-options-for-ids', $organizationId, $ids);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'group_name', 'is_active', 'is_global', 'direction_key'])
            ->mapWithKeys(fn (MedicalProblemTag $tag): array => [
                (int) $tag->getKey() => $this->problemTagLabel($tag),
            ])
            ->all();
    }

    /** @return array<int, array{id:int,name:string,is_global:bool,is_active:bool,direction_key:?string}> */
    public function problemTagMetadata(int $organizationId, array $ids): array
    {
        $ids = $this->positiveIds($ids);
        sort($ids);
        $cacheKey = $this->cacheKey('problem-tag-metadata', $organizationId, $ids);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'is_global', 'is_active', 'direction_key'])
            ->mapWithKeys(static fn (MedicalProblemTag $tag): array => [(int) $tag->getKey() => [
                'id' => (int) $tag->getKey(),
                'name' => (string) $tag->name,
                'is_global' => (bool) $tag->is_global,
                'is_active' => (bool) $tag->is_active,
                'direction_key' => $tag->direction_key === null ? null : (string) $tag->direction_key,
            ]])
            ->all();
    }

    /** @return list<int> */
    public function problemTagIdsByNames(int $organizationId, array $names): array
    {
        $names = array_values(array_filter(array_map(static fn (mixed $name): string => trim((string) $name), $names)));
        if ($names === []) {
            return [];
        }
        $names = array_values(array_unique($names));
        sort($names);
        $cacheKey = $this->cacheKey('problem-tag-ids-by-names', $organizationId, $names);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->whereIn('name', $names)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /** @return array<int, string> */
    public function testOptions(int $organizationId): array
    {
        return $this->testProtocolRows($organizationId)
            ->mapWithKeys(fn (MedicalTestDefinition $test): array => [
                $test->getKey() => $this->testLabel($test),
            ])
            ->all();
    }

    public function hasActiveTests(int $organizationId): bool
    {
        return MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->exists();
    }

    /** @return array<string, string> */
    public function testKeyOptions(int $organizationId): array
    {
        return $this->testProtocolRows($organizationId)
            ->mapWithKeys(fn (MedicalTestDefinition $test): array => [
                (string) $test->key => $this->testLabel($test),
            ])
            ->all();
    }

    /** @param array<int, int> $selectedTestIds
     * @return Collection<int, MedicalTestDefinition>
     */
    public function testProtocolRows(int $organizationId, array $selectedTestIds = []): Collection
    {
        $selectedTestIds = $this->positiveIds($selectedTestIds);
        sort($selectedTestIds);
        $cacheKey = $this->cacheKey('test-protocol-rows', $organizationId, $selectedTestIds);
        if (array_key_exists($cacheKey, $this->testProtocolRowsCache)) {
            return $this->testProtocolRowsCache[$cacheKey];
        }

        $rows = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->when($selectedTestIds === [], fn ($query) => $query->where('is_active', true))
            ->when($selectedTestIds !== [], fn ($query) => $query->whereIn('id', $selectedTestIds))
            ->orderByRaw("case when catalog_set = 'main' and key = 'medical_test_035' then 0 else 1 end")
            ->orderBy('section')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->with(['values', 'causeLinks'])
            ->get([
                'id',
                'key',
                'display_code',
                'name',
                'section',
                'test_type',
                'catalog_config',
                'catalog_set',
                'default_in_session',
                'is_active',
            ]);

        foreach ($rows as $row) {
            $this->testDefinitionCache[$this->cacheKey('test-definition', $organizationId, (int) $row->getKey())] = $row;
            $this->testSummaryDefinitionCache[$this->cacheKey('test-summary-definition', $organizationId, (int) $row->getKey())] = $row;
        }

        return $this->testProtocolRowsCache[$cacheKey] = $rows;
    }

    /**
     * @param  array<int, int>  $historicalTestIds
     * @return Collection<int, MedicalTestDefinition>
     */
    public function sessionMapRows(int $organizationId, array $historicalTestIds = []): Collection
    {
        $historicalTestIds = $this->positiveIds($historicalTestIds);
        sort($historicalTestIds);

        return MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where(static function ($query) use ($historicalTestIds): void {
                $query->where('is_active', true);
                if ($historicalTestIds !== []) {
                    $query->orWhereIn('id', $historicalTestIds);
                }
            })
            ->orderByRaw("case when catalog_set = 'main' and key = 'medical_test_035' then 0 else 1 end")
            ->orderByRaw("case when catalog_set = 'main' then 0 when catalog_set = 'specialized' then 1 else 2 end")
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'id',
                'key',
                'display_code',
                'name',
                'section',
                'catalog_set',
                'is_active',
            ]);
    }

    /**
     * @param  array<int, int>  $selectedTestIds
     * @return Collection<int, MedicalTestDefinition>
     */
    public function testSummaryRows(int $organizationId, array $selectedTestIds): Collection
    {
        $selectedTestIds = $this->positiveIds($selectedTestIds);
        if ($selectedTestIds === []) {
            return new Collection;
        }

        return MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $selectedTestIds)
            ->orderByRaw("case when catalog_set = 'main' and key = 'medical_test_035' then 0 else 1 end")
            ->orderBy('section')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get([
                'id',
                'key',
                'display_code',
                'name',
                'section',
                'test_type',
                'catalog_config',
                'catalog_set',
                'default_in_session',
                'is_active',
            ])
            ->keyBy('id');
    }

    public function testSummaryDefinition(int $organizationId, int $testId): ?MedicalTestDefinition
    {
        if ($testId < 1) {
            return null;
        }

        $cacheKey = $this->cacheKey('test-summary-definition', $organizationId, $testId);
        if (array_key_exists($cacheKey, $this->testSummaryDefinitionCache)) {
            return $this->testSummaryDefinitionCache[$cacheKey];
        }

        return $this->testSummaryDefinitionCache[$cacheKey] = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->whereKey($testId)
            ->first([
                'id',
                'key',
                'display_code',
                'name',
                'section',
                'test_type',
                'catalog_config',
                'catalog_set',
                'default_in_session',
                'is_active',
            ]);
    }

    public function testDefinition(int $organizationId, int $testId): ?MedicalTestDefinition
    {
        if ($testId < 1) {
            return null;
        }

        $cacheKey = $this->cacheKey('test-definition', $organizationId, $testId);
        if (array_key_exists($cacheKey, $this->testDefinitionCache)) {
            return $this->testDefinitionCache[$cacheKey];
        }

        return $this->testDefinitionCache[$cacheKey] = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->whereKey($testId)
            ->with(['values', 'causeLinks'])
            ->first();
    }

    public function clearRuntimeCache(): void
    {
        $this->testProtocolRowsCache = [];
        $this->testDefinitionCache = [];
        $this->testSummaryDefinitionCache = [];
        $this->optionsCache = [];
    }

    /** @param array<int, mixed> $results
     * @return array{before:int,after:int,resolved:int,new:int,unique_causes:int,stabilized:int,complex:int}
     */
    public function sessionCounters(int $organizationId, array $results): array
    {
        $ids = collect($results)
            ->filter(static fn (mixed $result): bool => is_array($result))
            ->map(static fn (array $result): int => (int) ($result['test_id'] ?? 0))
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
        $definitions = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->when($ids !== [], static fn ($query) => $query->whereIn('id', $ids))
            ->get()
            ->keyBy('id');
        $engine = app(MedicalClinicalTypeEngine::class);
        $counts = ['before' => 0, 'after' => 0, 'resolved' => 0, 'new' => 0, 'unique_causes' => 0, 'stabilized' => 0, 'complex' => 0];
        $causeIds = [];

        foreach ($results as $result) {
            if (! is_array($result)) {
                continue;
            }
            $summary = is_array($result['summary'] ?? null) ? $result['summary'] : null;
            if ($summary !== null) {
                $counts['before'] += (int) ($summary['before'] ?? 0);
                $counts['after'] += (int) ($summary['after'] ?? 0);
                $counts['resolved'] += (int) ($summary['resolved'] ?? 0);
                $counts['new'] += (int) ($summary['new'] ?? 0);
                $counts['stabilized'] += (int) (($summary['stabilized'] ?? false) === true);
                $counts['complex'] += (int) (($summary['complex'] ?? false) === true);
                foreach (is_array($summary['cause_ids'] ?? null) ? $summary['cause_ids'] : [] as $causeId) {
                    if ((int) $causeId > 0) {
                        $causeIds[(int) $causeId] = true;
                    }
                }

                continue;
            }
            $testId = (int) ($result['test_id'] ?? 0);
            $definition = $definitions->get($testId);
            if (! $definition instanceof MedicalTestDefinition) {
                continue;
            }
            $type = $definition->type();
            if ($type !== null) {
                $structured = is_array($result['structured'] ?? null)
                    ? $result['structured']
                    : (is_array($result['structured_payload'] ?? null) ? $result['structured_payload'] : []);
                $before = is_array($structured['before'] ?? null) ? $structured['before'] : null;
                $after = is_array($structured['after'] ?? null) ? $structured['after'] : null;
                $generalIndexes = is_array($structured['general_index'] ?? null) ? $structured['general_index'] : null;
                $evaluation = $engine->evaluate($type, $definition->catalogConfiguration(), $before, $after, $generalIndexes);
                $counts['before'] += $evaluation->beforeCount;
                $counts['after'] += $evaluation->afterCount;
                $counts['resolved'] += $evaluation->resolvedCount;
                $counts['new'] += $evaluation->newCount;
                $counts['stabilized'] += (int) (($structured['stabilization']['is_stabilized'] ?? false) === true);
                $counts['complex'] += (int) (($structured['complex_case'] ?? false) === true);
                foreach ($evaluation->causeIds as $causeId) {
                    $causeIds[(int) $causeId] = true;
                }
                foreach (is_array($structured['cause_ids'] ?? null) ? $structured['cause_ids'] : [] as $causeId) {
                    if ((int) $causeId > 0) {
                        $causeIds[(int) $causeId] = true;
                    }
                }

                continue;
            }

            $beforeValue = $definition->values()->whereKey((int) ($result['before_value_id'] ?? 0))->first();
            $afterValue = $definition->values()->whereKey((int) ($result['after_value_id'] ?? 0))->first();
            $beforeViolation = $beforeValue?->is_abnormal === true;
            $afterViolation = $afterValue?->is_abnormal === true;
            $counts['before'] += (int) $beforeViolation;
            $counts['after'] += (int) $afterViolation;
            $counts['resolved'] += (int) ($beforeViolation && ! $afterViolation);
            $counts['new'] += (int) (! $beforeViolation && $afterViolation);
            $counts['stabilized'] += (int) (($result['stabilized'] ?? false) === true);
            $counts['complex'] += (int) (($result['complex_case'] ?? false) === true);
            foreach (is_array($result['cause_ids'] ?? null) ? $result['cause_ids'] : [] as $causeId) {
                if ((int) $causeId > 0) {
                    $causeIds[(int) $causeId] = true;
                }
            }
        }

        $counts['unique_causes'] = count($causeIds);

        return $counts;
    }

    /** @param array<int, mixed> $results
     * @return array{before:int,after:int}
     */
    public function abnormalCounts(int $organizationId, array $results): array
    {
        $counts = $this->sessionCounters($organizationId, $results);

        return ['before' => $counts['before'], 'after' => $counts['after']];
    }

    /** @return array<int, string> */
    public function testOptionsForSelection(int $organizationId, ?int $selectedTestId): array
    {
        $options = $this->testOptions($organizationId);
        if ($selectedTestId === null || $selectedTestId < 1 || array_key_exists($selectedTestId, $options)) {
            return $options;
        }

        $test = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->whereKey($selectedTestId)
            ->where('is_active', false)
            ->first(['id', 'display_code', 'name', 'section']);
        if ($test !== null) {
            $label = filled($test->section)
                ? $test->section.': '.$test->name.' ('.__('неактивен').')'
                : $test->name.' ('.__('неактивен').')';
            $code = trim((string) ($test->display_code ?? ''));
            $options[(int) $test->getKey()] = $code === '' ? $label : $code.' · '.$label;
        }

        return $options;
    }

    /** @return array<int, string> */
    public function valueOptions(int $organizationId, int $testId): array
    {
        $cacheKey = $this->cacheKey('value-options', $organizationId, $testId);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalTestValue::query()
            ->where('organization_id', $organizationId)
            ->where('medical_test_definition_id', $testId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get(['id', 'label', 'is_abnormal'])
            ->mapWithKeys(static fn (MedicalTestValue $value): array => [
                $value->getKey() => $value->label.($value->is_abnormal ? ' · нарушение' : ''),
            ])
            ->all();
    }

    /** @param array<int, mixed> $selectedValueIds
     * @return array<int, string>
     */
    public function valueOptionsForSelection(int $organizationId, int $testId, array $selectedValueIds): array
    {
        $ids = array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $selectedValueIds)));
        sort($ids);
        $cacheKey = $this->cacheKey('value-options-for-selection', $organizationId, $testId, $ids);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        $options = $this->valueOptions($organizationId, $testId);
        if ($testId < 1 || $ids === []) {
            return $this->optionsCache[$cacheKey] = $options;
        }

        MedicalTestValue::query()
            ->where('organization_id', $organizationId)
            ->where('medical_test_definition_id', $testId)
            ->whereIn('id', $ids)
            ->where('is_active', false)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'label', 'is_abnormal'])
            ->each(function (MedicalTestValue $value) use (&$options): void {
                $options[(int) $value->getKey()] = $value->label.($value->is_abnormal ? ' · '.__('нарушение') : '').' ('.__('неактивно').')';
            });

        return $this->optionsCache[$cacheKey] = $options;
    }

    /** @return array<int, string> */
    public function causeOptions(int $organizationId): array
    {
        $cacheKey = $this->cacheKey('cause-options', $organizationId);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        return $this->optionsCache[$cacheKey] = MedicalCauseDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->where('moderation_status', MedicalCauseDefinition::MODERATION_ACTIVE)
            ->whereNull('merged_into_id')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'group_name'])
            ->mapWithKeys(static fn (MedicalCauseDefinition $cause): array => [
                $cause->getKey() => filled($cause->group_name)
                    ? $cause->group_name.': '.self::causeDisplayName((string) $cause->name)
                    : self::causeDisplayName((string) $cause->name),
            ])
            ->all();
    }

    /** @param array<int, mixed> $selectedCauseIds
     * @return array<int, string>
     */
    public function causeOptionsForSelection(int $organizationId, array $selectedCauseIds): array
    {
        $ids = array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $selectedCauseIds)));
        sort($ids);
        $cacheKey = $this->cacheKey('cause-options-for-selection', $organizationId, $ids);
        if (array_key_exists($cacheKey, $this->optionsCache)) {
            return $this->optionsCache[$cacheKey];
        }

        $options = $this->causeOptions($organizationId);
        if ($ids === []) {
            return $this->optionsCache[$cacheKey] = $options;
        }

        MedicalCauseDefinition::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $ids)
            ->where(static fn ($query): mixed => $query
                ->where('is_active', false)
                ->orWhere('moderation_status', '!=', MedicalCauseDefinition::MODERATION_ACTIVE)
                ->orWhereNotNull('merged_into_id'))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'group_name', 'moderation_status', 'is_active'])
            ->each(function (MedicalCauseDefinition $cause) use (&$options): void {
                $label = filled($cause->group_name)
                    ? $cause->group_name.': '.self::causeDisplayName((string) $cause->name)
                    : self::causeDisplayName((string) $cause->name);
                $status = match ($cause->moderation_status) {
                    MedicalCauseDefinition::MODERATION_PENDING => __('на модерации'),
                    MedicalCauseDefinition::MODERATION_HIDDEN => __('скрыта'),
                    default => $cause->is_active ? __('недоступна') : __('неактивна'),
                };
                $options[(int) $cause->getKey()] = $label.' ('.$status.')';
            });

        return $this->optionsCache[$cacheKey] = $options;
    }

    private function testLabel(MedicalTestDefinition $test): string
    {
        $code = trim((string) ($test->display_code ?? ''));
        $label = self::testOptionLabel($test);

        return $code === '' ? $label : $code.' · '.$label;
    }

    private static function testOptionLabel(MedicalTestDefinition $test): string
    {
        return filled($test->section) ? $test->section.': '.$test->name : (string) $test->name;
    }

    private function testNumber(string $key): string
    {
        if (preg_match('/_(\d+)$/', $key, $matches) !== 1) {
            return '';
        }

        return (string) ((int) $matches[1]);
    }

    public static function causeDisplayName(string $name): string
    {
        return mb_strtolower(trim($name)) === 'ии' ? 'ИИ (искусственный интеллект)' : $name;
    }

    private function problemTagLabel(MedicalProblemTag $tag): string
    {
        $label = filled($tag->group_name) ? $tag->group_name.': '.$tag->name : (string) $tag->name;
        $direction = MedicalStage1BCatalogPreset::violationDirections()[(string) $tag->direction_key] ?? null;
        if ($direction !== null) {
            $label .= ' · '.$direction;
        }
        if (! $tag->is_active) {
            $label .= ' ('.__('неактивен').')';
        }

        return $label;
    }

    /** @return list<int> */
    private function positiveIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $value),
            static fn (int $id): bool => $id > 0,
        )));
    }

    private function cacheKey(string $prefix, mixed ...$parts): string
    {
        return $prefix.':'.serialize($parts);
    }
}
