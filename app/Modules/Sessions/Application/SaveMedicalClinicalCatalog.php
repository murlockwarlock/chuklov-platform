<?php

namespace App\Modules\Sessions\Application;

use App\Models\User;
use App\Modules\MedicalProfiles\Domain\Models\MedicalComplaintDefinition;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Security\Application\RecordAuditEvent;
use App\Modules\Sessions\Domain\Enums\MedicalTestType;
use App\Modules\Sessions\Domain\Models\MedicalCauseDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestCauseLink;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestValue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class SaveMedicalClinicalCatalog
{
    public function __construct(
        private OrganizationContext $context,
        private OrganizationAuthorizer $authorizer,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<int, mixed>  $tests
     * @param  array<int, mixed>  $causes
     * @param  array<int, mixed>|null  $problemTags
     * @param  array<int, mixed>|null  $complaints
     */
    public function handle(User $actor, array $tests, array $causes, ?array $problemTags = null, ?array $complaints = null): void
    {
        $organization = $this->context->organization();
        if (! $this->authorizer->allows($actor, $organization, OrganizationPermission::ManageSettings)) {
            throw ValidationException::withMessages(['catalog' => 'Недостаточно прав для изменения справочника.']);
        }

        $normalizedTests = $this->normalizeTests($tests);
        $normalizedTests = $this->normalizeFirstMainTestOrder($normalizedTests);
        $normalizedCauses = $this->normalizeCauses($causes);
        $normalizedProblemTags = $problemTags === null ? null : $this->normalizeProblemTags($problemTags);
        $normalizedComplaints = $complaints === null ? null : $this->normalizeComplaints($complaints);
        $organizationId = (int) $organization->getKey();

        DB::transaction(function () use ($organizationId, $normalizedTests, $normalizedCauses, $normalizedProblemTags, $normalizedComplaints, $organization, $actor): void {
            $normalizedTests = $this->allocateTestCodes($organizationId, $normalizedTests);
            /** @var Collection<int, MedicalCauseDefinition> $lockedCauses */
            $lockedCauses = MedicalCauseDefinition::query()
                ->where('organization_id', $organizationId)
                ->whereNull('merged_into_id')
                ->lockForUpdate()
                ->get();
            $causeNames = [];
            $causeIdentities = [];
            foreach ($normalizedCauses as $causeIndex => $cause) {
                $owner = $cause['id'] === null ? 'new:'.$causeIndex : (string) $cause['id'];
                foreach ($cause['identities'] as $identity) {
                    if (isset($causeIdentities[$identity]) && $causeIdentities[$identity] !== $owner) {
                        throw ValidationException::withMessages(['causes' => 'Названия причин и синонимы должны быть уникальны.']);
                    }
                    $causeIdentities[$identity] = $owner;
                }

                $modelQuery = MedicalCauseDefinition::query()->where('organization_id', $organizationId);
                if ($cause['id'] !== null) {
                    $modelQuery->whereKey($cause['id']);
                } else {
                    $modelQuery->where('name', $cause['name']);
                }
                $model = $modelQuery->lockForUpdate()->first();
                if ($cause['id'] !== null && $model === null) {
                    throw ValidationException::withMessages(['causes' => 'Выбранная причина не найдена в этой организации.']);
                }
                $model ??= new MedicalCauseDefinition;
                if ($model->merged_into_id !== null) {
                    throw ValidationException::withMessages(['causes' => 'Объединённую причину нельзя редактировать.']);
                }
                $duplicate = $lockedCauses->first(function (MedicalCauseDefinition $existing) use ($cause, $model): bool {
                    if ($model->exists && (int) $existing->getKey() === (int) $model->getKey()) {
                        return false;
                    }

                    $synonyms = is_array($existing->synonyms) ? $existing->synonyms : [];
                    $existingValues = [
                        MedicalCauseDirectory::normalizeIdentityValue((string) $existing->name),
                        ...array_map(
                            static fn (string $synonym): string => MedicalCauseDirectory::normalizeIdentityValue($synonym),
                            $synonyms,
                        ),
                    ];

                    return array_intersect($existingValues, $cause['identities']) !== [];
                });
                if ($duplicate instanceof MedicalCauseDefinition) {
                    throw ValidationException::withMessages(['causes' => 'Такая причина или её синоним уже есть в справочнике.']);
                }
                $model->forceFill([
                    'organization_id' => $organizationId,
                    'name' => $cause['name'],
                    'group_name' => $cause['group_name'],
                    'synonyms' => $cause['synonyms'],
                    'tooltip' => $cause['tooltip'],
                    'moderation_status' => $cause['moderation_status'],
                    'is_active' => $cause['is_active'],
                    'sort_order' => $cause['sort_order'],
                ]);
                $model->save();
                $causeNames[] = $cause['name'];
            }
            MedicalCauseDefinition::query()
                ->where('organization_id', $organizationId)
                ->whereNull('merged_into_id')
                ->when($causeNames !== [], fn ($query) => $query->whereNotIn('name', $causeNames))
                ->update(['is_active' => false]);

            $this->validateSpecializedTestSuggestions(
                organizationId: $organizationId,
                tests: $normalizedTests,
                problemTags: $normalizedProblemTags,
            );
            $this->validateC1Contracts(
                organizationId: $organizationId,
                tests: $normalizedTests,
                problemTags: $normalizedProblemTags,
            );
            $this->validateCauseLinks($organizationId, $normalizedTests);
            $testKeys = [];
            $stage1bTestCount = 0;
            $causeLinkCount = 0;
            foreach ($normalizedTests as $test) {
                $definition = MedicalTestDefinition::query()->where('organization_id', $organizationId)->where('key', $test['key'])->lockForUpdate()->first() ?? new MedicalTestDefinition;
                $existingType = $definition->type()?->value;
                $definition->forceFill([
                    'organization_id' => $organizationId,
                    'key' => $test['key'],
                    'display_code' => $test['display_code'],
                    'name' => $test['name'],
                    'section' => $test['section'],
                    'is_active' => $test['is_active'],
                    'sort_order' => $test['sort_order'],
                ]);
                if ($test['stage_configured']) {
                    $configuration = $test['catalog_config'];
                    if ($existingType === $test['test_type']) {
                        $configuration = $this->mergeConfiguration($definition->catalogConfiguration(), $configuration);
                    }
                    $definition->forceFill([
                        'test_type' => $test['test_type'],
                        'catalog_config' => $configuration,
                        'catalog_set' => $test['catalog_set'],
                        'default_in_session' => $test['default_in_session'],
                    ]);
                    $stage1bTestCount++;
                }
                $definition->save();
                $testKeys[] = $test['key'];
                $valueKeys = [];
                foreach ($test['values'] as $value) {
                    $model = MedicalTestValue::query()
                        ->where('organization_id', $organizationId)
                        ->where('medical_test_definition_id', $definition->getKey())
                        ->where('key', $value['key'])
                        ->lockForUpdate()
                        ->first() ?? new MedicalTestValue;
                    $model->forceFill([
                        'organization_id' => $organizationId,
                        'medical_test_definition_id' => $definition->getKey(),
                        'key' => $value['key'],
                        'label' => $value['label'],
                        'is_abnormal' => $value['is_abnormal'],
                        'is_active' => $value['is_active'],
                        'sort_order' => $value['sort_order'],
                    ]);
                    if ($test['stage_configured'] && $value['has_value_type']) {
                        $model->forceFill(['value_type' => $value['value_type']]);
                    }
                    $model->save();
                    $valueKeys[] = $value['key'];
                }
                MedicalTestValue::query()
                    ->where('organization_id', $organizationId)
                    ->where('medical_test_definition_id', $definition->getKey())
                    ->when($valueKeys !== [], fn ($query) => $query->whereNotIn('key', $valueKeys))
                    ->update(['is_active' => false]);

                if ($test['stage_configured']) {
                    $this->syncCauseLinks($organizationId, (int) $definition->getKey(), $test['cause_links']);
                    $causeLinkCount += count($test['cause_links']);
                }
            }
            MedicalTestDefinition::query()->where('organization_id', $organizationId)->when($testKeys !== [], fn ($query) => $query->whereNotIn('key', $testKeys))->update(['is_active' => false]);
            $this->enforcePersistedFirstMainTestOrder($organizationId);

            if ($normalizedProblemTags !== null) {
                $tagNames = [];
                foreach ($normalizedProblemTags as $tag) {
                    $tagQuery = MedicalProblemTag::query()
                        ->where('organization_id', $organizationId);
                    if ($tag['id'] !== null) {
                        $tagQuery->whereKey($tag['id']);
                    } else {
                        $tagQuery->where('name', $tag['name']);
                    }
                    $model = $tagQuery->lockForUpdate()->first();
                    if ($tag['id'] !== null && $model === null) {
                        throw ValidationException::withMessages(['problem_tags' => 'Выбранная категория проблем не найдена в этой организации.']);
                    }
                    $model ??= new MedicalProblemTag;
                    $model->forceFill([
                        'organization_id' => $organizationId,
                        'name' => $tag['name'],
                        'group_name' => $tag['group_name'],
                        'is_global' => $tag['is_global'],
                        'direction_key' => $tag['direction_key'],
                        'is_active' => $tag['is_active'],
                        'sort_order' => $tag['sort_order'],
                    ]);
                    $model->save();
                    $tagNames[] = $tag['name'];
                }
                $inactiveTags = MedicalProblemTag::query()
                    ->where('organization_id', $organizationId)
                    ->when($tagNames !== [], fn ($query) => $query->whereNotIn('name', $tagNames))
                    ->lockForUpdate()
                    ->get();
                foreach ($inactiveTags as $inactiveTag) {
                    $inactiveTag->forceFill(['is_active' => false])->save();
                }

                $this->synchronizeFirstCervicalTagIdentity($organizationId, $normalizedTests);
            }

            if ($normalizedComplaints !== null) {
                $complaintIds = [];
                foreach ($normalizedComplaints as $complaint) {
                    $query = MedicalComplaintDefinition::query()->where('organization_id', $organizationId);
                    if ($complaint['id'] !== null) {
                        $query->whereKey($complaint['id']);
                    } else {
                        $query->where('name', $complaint['name']);
                    }
                    $model = $query->lockForUpdate()->first() ?? new MedicalComplaintDefinition;
                    $model->forceFill([
                        'organization_id' => $organizationId,
                        'name' => $complaint['name'],
                        'group_name' => $complaint['group_name'],
                        'synonyms' => $complaint['synonyms'],
                        'is_active' => $complaint['is_active'],
                        'sort_order' => $complaint['sort_order'],
                    ])->save();
                    $complaintIds[] = $model->getKey();
                }
                MedicalComplaintDefinition::query()
                    ->where('organization_id', $organizationId)
                    ->when($complaintIds !== [], fn ($query) => $query->whereNotIn('id', $complaintIds))
                    ->update(['is_active' => false]);
            }

            $this->audit->handle(
                organization: $organization,
                actor: $actor,
                action: 'medical.catalog.updated',
                targetType: MedicalTestDefinition::class,
                targetId: 'medical-clinical-catalog',
                metadata: [
                    'test_count' => count($normalizedTests),
                    'cause_count' => count($normalizedCauses),
                    'stage1b_test_count' => $stage1bTestCount,
                    'stage1b_cause_link_count' => $causeLinkCount,
                    'problem_tag_count' => $normalizedProblemTags === null ? null : count($normalizedProblemTags),
                    'complaint_count' => $normalizedComplaints === null ? null : count($normalizedComplaints),
                ],
            );
        });
        app(MedicalClinicalCatalog::class)->clearRuntimeCache();
    }

    /**
     * @param  list<array{tag_id:int,test_id:int,scope_key:?string}>  $bindings
     */
    public function applyProblemTagBindings(User $actor, array $bindings): void
    {
        $organization = $this->context->organization();
        if (! $this->authorizer->allows($actor, $organization, OrganizationPermission::ManageSettings)) {
            throw ValidationException::withMessages(['catalog' => 'Недостаточно прав для изменения справочника.']);
        }

        if ($bindings === []) {
            return;
        }

        $organizationId = (int) $organization->getKey();
        DB::transaction(function () use ($organizationId, $organization, $actor, $bindings): void {
            $tagIds = array_values(array_unique(array_map(static fn (array $binding): int => (int) $binding['tag_id'], $bindings)));
            $tags = MedicalProblemTag::query()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $tagIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            if ($tags->count() !== count($tagIds)) {
                throw ValidationException::withMessages(['problem_tags' => 'Привязка содержит категорию из другой организации.']);
            }

            $byTest = [];
            foreach ($bindings as $binding) {
                $testId = (int) ($binding['test_id'] ?? 0);
                $tagId = (int) ($binding['tag_id'] ?? 0);
                $scopeKey = $binding['scope_key'] ?? null;
                if ($testId < 1 || $tagId < 1 || ($scopeKey !== null && trim((string) $scopeKey) === '')) {
                    throw ValidationException::withMessages(['problem_tags' => 'Привязка категории заполнена неверно.']);
                }
                $byTest[$testId][] = [
                    'tag_id' => $tagId,
                    'scope_key' => $scopeKey === null ? null : trim((string) $scopeKey),
                ];
            }

            $updatedTests = 0;
            foreach ($byTest as $testId => $testBindings) {
                $test = MedicalTestDefinition::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($testId)
                    ->lockForUpdate()
                    ->first();
                if (! $test instanceof MedicalTestDefinition) {
                    throw ValidationException::withMessages(['problem_tags' => 'Привязка содержит тест из другой организации.']);
                }

                $configuration = $test->catalogConfiguration();
                $existingBindings = $this->normalizeTagBindings($configuration['tag_bindings'] ?? []);
                $mergedBindings = $existingBindings;
                foreach ($testBindings as $testBinding) {
                    $exists = collect($mergedBindings)->contains(static fn (array $existing): bool => (
                        (int) $existing['tag_id'] === (int) $testBinding['tag_id']
                        && ($existing['scope_key'] ?? null) === ($testBinding['scope_key'] ?? null)
                    ));
                    if (! $exists) {
                        $mergedBindings[] = $testBinding;
                    }
                }

                $configuredTagIds = $this->catalogOptionIds($configuration['tag_ids'] ?? []);
                $configuredTagIds = array_values(array_unique([
                    ...$configuredTagIds,
                    ...array_map(static fn (array $binding): int => (int) $binding['tag_id'], $mergedBindings),
                ]));
                $configuredTags = MedicalProblemTag::query()
                    ->where('organization_id', $organizationId)
                    ->whereIn('id', $configuredTagIds)
                    ->get(['id', 'name'])
                    ->keyBy('id');
                $configuration['tag_bindings'] = $mergedBindings;
                $configuration['tag_ids'] = $configuredTagIds;
                $configuration['tag_names'] = array_map(
                    fn (int $tagId): string => (string) ($configuredTags->get($tagId)?->name ?? ''),
                    $configuredTagIds,
                );
                $test->forceFill(['catalog_config' => $this->normalizeConfigValue($configuration)])->save();
                $updatedTests++;
            }

            $this->audit->handle(
                organization: $organization,
                actor: $actor,
                action: 'medical.catalog.problem-tag-bindings-updated',
                targetType: MedicalTestDefinition::class,
                targetId: 'medical-clinical-catalog',
                metadata: ['test_count' => $updatedTests, 'binding_count' => count($bindings)],
            );
        });
        app(MedicalClinicalCatalog::class)->clearRuntimeCache();
    }

    /**
     * @param  array<int, mixed>  $tests
     * @return list<array<string, mixed>>
     */
    private function normalizeTests(array $tests): array
    {
        $normalized = [];
        $keys = [];
        foreach (array_values($tests) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['tests' => 'Проверьте каталог тестов.']);
            }
            $key = trim((string) ($raw['key'] ?? ''));
            if (! Str::isUuid($key) && ! preg_match('/^[a-z0-9][a-z0-9._-]{1,119}$/', $key)) {
                $key = 'test_'.Str::lower(Str::random(12));
            }
            if (isset($keys[$key])) {
                throw ValidationException::withMessages(['tests' => 'Ключи тестов должны быть уникальны.']);
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255) {
                throw ValidationException::withMessages(['tests' => 'Укажите название теста.']);
            }

            $stage = $this->normalizeStageConfiguration($raw);
            $displayCode = $this->normalizeParentCode($raw['display_code'] ?? null);
            $rawValues = $raw['values'] ?? [];
            if (! is_array($rawValues)) {
                throw ValidationException::withMessages(['tests' => 'Проверьте значения теста.']);
            }
            if ($rawValues === [] && $stage['configured']) {
                $rawValues = [
                    ['key' => 'normal', 'label' => 'Норма', 'value_type' => 'normal', 'is_abnormal' => false, 'is_active' => true, 'sort_order' => 0],
                    ['key' => 'violation', 'label' => 'Нарушение', 'value_type' => 'choice', 'is_abnormal' => true, 'is_active' => true, 'sort_order' => 1],
                ];
            }

            $values = [];
            $valueKeys = [];
            foreach (array_values($rawValues) as $valueIndex => $valueRaw) {
                if (! is_array($valueRaw)) {
                    throw ValidationException::withMessages(['tests' => 'Проверьте значения теста.']);
                }
                $valueKey = trim((string) ($valueRaw['key'] ?? ''));
                if (! Str::isUuid($valueKey) && ! preg_match('/^[a-z0-9][a-z0-9._-]{1,119}$/', $valueKey)) {
                    $valueKey = 'value_'.Str::lower(Str::random(12));
                }
                $label = trim((string) ($valueRaw['label'] ?? ''));
                if ($label === '' || isset($valueKeys[$valueKey])) {
                    throw ValidationException::withMessages(['tests' => 'Названия значений теста должны быть заполнены и уникальны.']);
                }
                $valueKeys[$valueKey] = true;
                $hasValueType = array_key_exists('value_type', $valueRaw);
                $values[] = [
                    'key' => $valueKey,
                    'label' => $label,
                    'value_type' => $hasValueType ? $this->normalizeValueType($valueRaw['value_type']) : null,
                    'has_value_type' => $hasValueType,
                    'is_abnormal' => $this->normalizeBoolean($valueRaw['is_abnormal'] ?? false, true),
                    'is_active' => $this->normalizeBoolean($valueRaw['is_active'] ?? true, true),
                    'sort_order' => $this->normalizeInteger($valueRaw['sort_order'] ?? $valueIndex, $valueIndex),
                ];
            }
            if ($values === []) {
                throw ValidationException::withMessages(['tests' => 'Добавьте хотя бы одно значение для каждого теста.']);
            }
            $keys[$key] = true;
            $normalized[] = [
                'key' => $key,
                'display_code' => $displayCode,
                'name' => $name,
                'section' => filled($raw['section'] ?? null) ? trim((string) $raw['section']) : null,
                'is_active' => $this->normalizeBoolean($raw['is_active'] ?? true, true),
                'sort_order' => $this->normalizeInteger($raw['sort_order'] ?? $index, $index),
                'values' => $values,
                'stage_configured' => $stage['configured'],
                'test_type' => $stage['type']?->value,
                'catalog_set' => $stage['catalog_set'],
                'default_in_session' => $stage['default_in_session'],
                'catalog_config' => $stage['configuration'],
                'cause_links' => $stage['cause_links'],
            ];
        }

        return $normalized;
    }

    /** @param list<array<string, mixed>> $tests
     *  @return list<array<string, mixed>>
     */
    private function allocateTestCodes(int $organizationId, array $tests): array
    {
        $reservations = [];
        $reservationRows = DB::table('medical_test_code_reservations')
            ->where('organization_id', $organizationId)
            ->lockForUpdate()
            ->orderBy('created_at')
            ->get(['code', 'test_key', 'scope_key', 'created_at']);
        $ownerCodes = [];
        foreach ($reservationRows as $row) {
            $code = (string) $row->code;
            $reservations[$code][] = $row;
            $owner = $this->codeOwner((string) $row->test_key, $row->scope_key === null ? null : (string) $row->scope_key);
            $ownerCodes[$owner][] = $code;
        }

        $usedCodes = MedicalClinicalTestCodeCatalog::fixedCodes();
        foreach ($reservations as $code => $rows) {
            $usedCodes[(string) $code] = true;
        }

        foreach ($tests as $index => $test) {
            if (($test['stage_configured'] ?? false) !== true) {
                continue;
            }
            $testKey = (string) $test['key'];
            $prefix = MedicalClinicalTestCodeCatalog::prefixForSet($test['catalog_set'] ?? null);
            if ($prefix === null) {
                continue;
            }

            $owner = $this->codeOwner($testKey, null);
            $code = $this->normalizeParentCode($test['display_code'] ?? null);
            $code ??= $this->latestOwnerCode($owner, $ownerCodes);
            $code ??= MedicalClinicalTestCodeCatalog::parentCode($testKey);
            $code ??= $this->nextParentCode($prefix, $usedCodes);
            $this->validateCodeForOwner($code, $prefix, $testKey, null, $usedCodes);
            $this->reserveAllocatedCode($organizationId, $code, $testKey, null, $reservations, $usedCodes);
            $tests[$index]['display_code'] = $code;

            $configuration = is_array($test['catalog_config'] ?? null) ? $test['catalog_config'] : [];
            $subtests = is_array($configuration['subtests'] ?? null) ? array_values($configuration['subtests']) : [];
            foreach ($subtests as $subtestIndex => $subtest) {
                if (! is_array($subtest)) {
                    continue;
                }
                $subtestKey = trim((string) ($subtest['key'] ?? ''));
                if ($subtestKey === '') {
                    continue;
                }
                $subtestOwner = $this->codeOwner($testKey, $subtestKey);
                $subtestCode = $this->normalizeSubtestCode($subtest['display_code'] ?? null);
                $subtestCode ??= $this->latestOwnerCode($subtestOwner, $ownerCodes);
                $subtestCode ??= MedicalClinicalTestCodeCatalog::subtestCode($testKey, $subtestKey);
                $subtestCode ??= $this->nextSubtestCode($code, $usedCodes);
                $this->validateCodeForOwner($subtestCode, $prefix, $testKey, $subtestKey, $usedCodes);
                $this->reserveAllocatedCode($organizationId, $subtestCode, $testKey, $subtestKey, $reservations, $usedCodes);
                $subtests[$subtestIndex]['display_code'] = $subtestCode;
            }
            $configuration['subtests'] = $subtests;
            $tests[$index]['catalog_config'] = $configuration;
        }

        return array_values($tests);
    }

    /** @param array<string, list<string>> $ownerCodes */
    private function latestOwnerCode(string $owner, array $ownerCodes): ?string
    {
        $codes = $ownerCodes[$owner] ?? [];

        return $codes === [] ? null : (string) end($codes);
    }

    /** @param array<string, true> $usedCodes */
    private function nextParentCode(string $prefix, array $usedCodes): string
    {
        $number = 1;
        foreach (array_keys($usedCodes) as $code) {
            if (preg_match('/^'.preg_quote($prefix, '/').'([1-9][0-9]*)$/u', (string) $code, $matches) === 1) {
                $number = max($number, (int) $matches[1] + 1);
            }
        }

        do {
            $candidate = $prefix.$number;
            $number++;
        } while (isset($usedCodes[$candidate]));

        return $candidate;
    }

    /** @param array<string, true> $usedCodes */
    private function nextSubtestCode(string $parentCode, array $usedCodes): string
    {
        $number = 1;
        do {
            $candidate = $parentCode.'.'.$number;
            $number++;
        } while (isset($usedCodes[$candidate]));

        return $candidate;
    }

    /** @param array<string, list<object>> $reservations
     *  @param array<string, true> $usedCodes
     */
    private function reserveAllocatedCode(int $organizationId, string $code, string $testKey, ?string $scopeKey, array &$reservations, array &$usedCodes): void
    {
        $owner = $this->codeOwner($testKey, $scopeKey);
        foreach ($reservations[$code] ?? [] as $reservation) {
            if ($this->codeOwner((string) $reservation->test_key, $reservation->scope_key === null ? null : (string) $reservation->scope_key) !== $owner) {
                throw ValidationException::withMessages(['tests' => 'Постоянный код уже закреплён за другим тестом.']);
            }
        }

        $existing = DB::table('medical_test_definitions')
            ->where('organization_id', $organizationId)
            ->where('display_code', $code)
            ->where('key', '!=', $testKey)
            ->exists();
        if ($existing) {
            throw ValidationException::withMessages(['tests' => 'Постоянный код уже используется другим тестом.']);
        }

        $reservation = [
            'organization_id' => $organizationId,
            'code' => $code,
            'test_key' => $testKey,
            'scope_key' => $scopeKey,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (($reservations[$code] ?? []) === []) {
            DB::table('medical_test_code_reservations')->insert($reservation);
            $reservations[$code] = [(object) $reservation];
        }
        $usedCodes[$code] = true;
    }

    /** @param array<string, true> $usedCodes */
    private function validateCodeForOwner(string $code, string $prefix, string $testKey, ?string $scopeKey, array $usedCodes): void
    {
        $valid = $scopeKey === null
            ? MedicalClinicalTestCodeCatalog::isParentCode($code)
            : MedicalClinicalTestCodeCatalog::isSubtestCode($code);
        if (! $valid || MedicalClinicalTestCodeCatalog::codePrefix($code) !== $prefix) {
            throw ValidationException::withMessages(['tests' => 'Постоянный код не соответствует набору теста.']);
        }

        $fixedOwner = $scopeKey === null
            ? array_search($code, MedicalClinicalTestCodeCatalog::parentCodes(), true)
            : array_search($code, MedicalClinicalTestCodeCatalog::subtestCodes(), true);
        $expectedOwner = $scopeKey === null
            ? $testKey
            : $testKey.'|'.$scopeKey;
        if ($fixedOwner !== false && $fixedOwner !== $expectedOwner) {
            throw ValidationException::withMessages(['tests' => 'Этот постоянный код закреплён за другим тестом.']);
        }
    }

    private function codeOwner(string $testKey, ?string $scopeKey): string
    {
        return $testKey.'|'.($scopeKey ?? '');
    }

    private function normalizeParentCode(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (! is_string($value) || ! MedicalClinicalTestCodeCatalog::isParentCode(trim($value))) {
            throw ValidationException::withMessages(['tests' => 'Постоянный код теста должен иметь вид О1 или С1.']);
        }

        return trim($value);
    }

    private function normalizeSubtestCode(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (! is_string($value) || ! MedicalClinicalTestCodeCatalog::isSubtestCode(trim($value))) {
            throw ValidationException::withMessages(['tests' => 'Постоянный код подтеста должен иметь вид О1.1 или С1.1.']);
        }

        return trim($value);
    }

    /** @param list<array<string, mixed>> $tests
     * @return list<array<string, mixed>>
     */
    private function normalizeFirstMainTestOrder(array $tests): array
    {
        $test35Index = null;
        foreach ($tests as $index => &$test) {
            if (($test['key'] ?? null) !== 'medical_test_035'
                || ($test['is_active'] ?? false) !== true
                || ($test['stage_configured'] ?? false) !== true) {
                continue;
            }

            $test['catalog_set'] = 'main';
            $test['default_in_session'] = true;
            $test35Index = $index;
        }
        unset($test);

        if ($test35Index === null) {
            return $tests;
        }

        $mainIndexes = [];
        foreach ($tests as $index => $test) {
            if ($index === $test35Index
                || ($test['is_active'] ?? false) !== true
                || ($test['stage_configured'] ?? false) !== true
                || ($test['catalog_set'] ?? null) !== 'main') {
                continue;
            }
            $mainIndexes[] = $index;
        }
        usort($mainIndexes, static function (int $left, int $right) use ($tests): int {
            $sortComparison = ((int) ($tests[$left]['sort_order'] ?? $left)) <=> ((int) ($tests[$right]['sort_order'] ?? $right));

            return $sortComparison !== 0 ? $sortComparison : $left <=> $right;
        });

        $tests[$test35Index]['sort_order'] = 0;
        foreach ($mainIndexes as $offset => $index) {
            $tests[$index]['sort_order'] = $offset + 1;
        }

        return $tests;
    }

    /** @param list<array<string, mixed>> $tests */
    private function synchronizeFirstCervicalTagIdentity(int $organizationId, array $tests): void
    {
        $test34 = collect($tests)->first(static fn (array $test): bool => (
            ($test['key'] ?? null) === 'medical_test_034'
            && ($test['stage_configured'] ?? false) === true
        ));
        if (! is_array($test34)) {
            return;
        }

        $definition = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('key', 'medical_test_034')
            ->lockForUpdate()
            ->first();
        if (! $definition instanceof MedicalTestDefinition) {
            return;
        }

        $configuration = $definition->catalogConfiguration();
        $tagIds = $this->catalogOptionIds($configuration['tag_ids'] ?? []);
        if ($tagIds === []) {
            $tagNames = $this->catalogOptionValues($configuration['tag_names'] ?? []);
            if ($tagNames !== []) {
                $tagIds = MedicalProblemTag::query()
                    ->where('organization_id', $organizationId)
                    ->whereIn('name', $tagNames)
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
            }
        }
        if ($tagIds === []) {
            return;
        }

        $tagsById = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $tagIds)
            ->get(['id', 'name'])
            ->keyBy('id');
        if ($tagsById->count() !== count($tagIds)) {
            return;
        }

        $configuration['tag_ids'] = $tagIds;
        $configuration['tag_names'] = array_map(
            static fn (int $tagId): string => (string) $tagsById->get($tagId)->name,
            $tagIds,
        );
        $definition->forceFill(['catalog_config' => $configuration])->save();
    }

    private function enforcePersistedFirstMainTestOrder(int $organizationId): void
    {
        $test35 = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('key', 'medical_test_035')
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();
        if (! $test35 instanceof MedicalTestDefinition) {
            return;
        }

        $test35->forceFill([
            'catalog_set' => 'main',
            'default_in_session' => true,
        ])->save();
        $mainTests = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('catalog_set', 'main')
            ->where('is_active', true)
            ->lockForUpdate()
            ->get()
            ->sortBy(static fn (MedicalTestDefinition $test): array => [
                (int) $test->sort_order,
                (int) $test->getKey(),
            ])
            ->reject(static fn (MedicalTestDefinition $test): bool => $test->key === 'medical_test_035')
            ->prepend($test35)
            ->values();

        foreach ($mainTests as $index => $test) {
            $test->forceFill(['sort_order' => 1000000 + $index])->save();
        }
        foreach ($mainTests as $index => $test) {
            $test->forceFill(['sort_order' => $index])->save();
        }
    }

    /**
     * @param  array<string,mixed>  $raw
     * @return array{configured:bool,type:?MedicalTestType,catalog_set:?string,default_in_session:bool,configuration:array<string,mixed>,cause_links:list<array{cause_id:int,scope_key:?string}>}
     */
    private function normalizeStageConfiguration(array $raw): array
    {
        $typeRaw = array_key_exists('test_type', $raw) ? $raw['test_type'] : ($raw['type'] ?? null);
        $type = null;
        if ($typeRaw instanceof MedicalTestType) {
            $type = $typeRaw;
        } elseif ($typeRaw !== null && ! is_string($typeRaw)) {
            throw ValidationException::withMessages(['tests' => 'Укажите корректный тип клинического теста.']);
        } elseif (is_string($typeRaw) && trim($typeRaw) !== '') {
            $type = MedicalTestType::tryFrom(strtoupper(trim($typeRaw)));
            if ($type === null) {
                throw ValidationException::withMessages(['tests' => 'Укажите корректный тип клинического теста.']);
            }
        }

        $setRaw = array_key_exists('catalog_set', $raw) ? $raw['catalog_set'] : ($raw['set'] ?? null);
        $setProvided = $setRaw !== null && is_string($setRaw) && trim($setRaw) !== '';
        if ($setRaw !== null && ! is_string($setRaw)) {
            throw ValidationException::withMessages(['tests' => 'Укажите набор теста.']);
        }
        $catalogSet = $setProvided ? $this->normalizeCatalogSet($setRaw) : null;

        $configuration = null;
        foreach (['catalog_config', 'configuration'] as $field) {
            if (! array_key_exists($field, $raw)) {
                continue;
            }
            if ($raw[$field] === null) {
                $configuration = [];

                continue;
            }
            if (! is_array($raw[$field])) {
                throw ValidationException::withMessages(['tests' => 'Настройка клинического теста должна быть структурированной.']);
            }
            $configuration = $raw[$field];
        }
        $configuration ??= [];
        foreach (['rows', 'subtests', 'rules', 'help_text', 'safety_marker_text', 'default_subtests', 'measurement_units', 'movement_phases', 'knowledge', 'priority_options', 'movement_options', 'tone_options', 'finding_options', 'answer_options', 'violation_types', 'index_enabled', 'general_index_enabled', 'record_mode', 'entity_location_options', 'entity_type_options', 'entity_tor_options', 'tag_source', 'tag_names', 'tag_ids', 'tag_bindings', 'hypothesis_enabled', 'staff_medication_note_enabled', 'specialized_test_suggestion', 'specialized_test_suggestions'] as $field) {
            if (array_key_exists($field, $raw)) {
                $configuration[$field] = $raw[$field];
            }
        }
        if (is_array($configuration['tone_options'] ?? null)) {
            $configuration['tone_options'] = $this->preserveToneOptionKeys([], $configuration['tone_options']);
        }

        $defaultRaw = array_key_exists('default_in_session', $raw) ? $raw['default_in_session'] : ($raw['is_default'] ?? false);
        $defaultInSession = $this->normalizeBoolean($defaultRaw, false);
        $directCauseIds = $this->normalizeCauseIds($raw['cause_ids'] ?? ($raw['allowed_cause_ids'] ?? []));
        $directCauseLinks = $this->normalizeCauseLinks($raw['cause_links'] ?? []);
        $configurationMeaningful = $this->configurationIsMeaningful($configuration);
        $configured = $type !== null
            || $setProvided
            || $configurationMeaningful
            || $defaultInSession
            || $directCauseIds !== []
            || $directCauseLinks !== [];

        if (! $configured) {
            return [
                'configured' => false,
                'type' => null,
                'catalog_set' => null,
                'default_in_session' => false,
                'configuration' => [],
                'cause_links' => [],
            ];
        }
        if ($type === null) {
            throw ValidationException::withMessages(['tests' => 'Для настройки Stage 1B укажите тип клинического теста.']);
        }
        $catalogSet ??= 'main';
        if ($defaultInSession && $catalogSet !== 'main') {
            throw ValidationException::withMessages(['tests' => 'В набор по умолчанию можно добавлять только основной тест.']);
        }

        $normalizedConfiguration = $this->normalizeCatalogConfiguration($configuration, $type);
        $causeLinks = $normalizedConfiguration['cause_links'];
        foreach ($directCauseIds as $causeId) {
            $causeLinks[] = ['cause_id' => $causeId, 'scope_key' => null];
        }
        foreach ($directCauseLinks as $link) {
            $causeLinks[] = $link;
        }

        $uniqueLinks = [];
        foreach ($causeLinks as $link) {
            $key = ($link['scope_key'] ?? 'root').':'.$link['cause_id'];
            $uniqueLinks[$key] = $link;
        }

        return [
            'configured' => true,
            'type' => $type,
            'catalog_set' => $catalogSet,
            'default_in_session' => $defaultInSession,
            'configuration' => $normalizedConfiguration['configuration'],
            'cause_links' => array_values($uniqueLinks),
        ];
    }

    /** @param array<string,mixed> $configuration */
    private function configurationIsMeaningful(array $configuration): bool
    {
        foreach (['rows', 'subtests', 'default_subtests'] as $field) {
            if (is_array($configuration[$field] ?? null) && $configuration[$field] !== []) {
                return true;
            }
        }
        foreach (['help_text', 'safety_marker_text'] as $field) {
            if (is_string($configuration[$field] ?? null) && trim($configuration[$field]) !== '') {
                return true;
            }
        }
        if (is_array($configuration['rules'] ?? null)) {
            foreach ($configuration['rules'] as $value) {
                if ($value !== null && $value !== false && $value !== '' && $value !== []) {
                    return true;
                }
            }
        }

        return array_key_exists('version', $configuration) && $configuration['version'] !== null
            || (is_array($configuration['tag_ids'] ?? null) && $configuration['tag_ids'] !== [])
            || (is_array($configuration['tag_bindings'] ?? null) && $configuration['tag_bindings'] !== [])
            || (is_array($configuration['specialized_test_suggestions'] ?? null) && $configuration['specialized_test_suggestions'] !== []);
    }

    /**
     * @param  array<string,mixed>  $configuration
     * @return array{configuration:array<string,mixed>,cause_links:list<array{cause_id:int,scope_key:?string}>}
     */
    private function normalizeCatalogConfiguration(array $configuration, MedicalTestType $type): array
    {
        $version = $configuration['version'] ?? 1;
        if (! is_int($version) && ! (is_string($version) && ctype_digit($version))) {
            throw ValidationException::withMessages(['tests' => 'Версия настройки теста должна быть целым числом.']);
        }
        $version = (int) $version;
        if ($version < 1) {
            throw ValidationException::withMessages(['tests' => 'Версия настройки теста должна быть положительной.']);
        }

        $rawRows = $configuration['rows'] ?? [];
        if (! is_array($rawRows)) {
            throw ValidationException::withMessages(['tests' => 'Строки теста должны быть списком.']);
        }
        [$rows, $rowLinks] = $this->normalizeCatalogRows($rawRows, 'row');

        $rawFeelings = $configuration['feelings'] ?? [];
        if (! is_array($rawFeelings)) {
            throw ValidationException::withMessages(['tests' => 'Чувства теста должны быть списком.']);
        }
        [$feelings, $feelingLinks] = $this->normalizeCatalogRows($rawFeelings, 'feeling');

        $rawSubtests = $configuration['subtests'] ?? [];
        if (! is_array($rawSubtests)) {
            throw ValidationException::withMessages(['tests' => 'Подтесты должны быть списком.']);
        }
        [$subtests, $subtestLinks] = $this->normalizeCatalogSubtests($rawSubtests, $type);
        $subtestKeys = array_values(array_filter(array_map(static fn (array $subtest): string => (string) ($subtest['key'] ?? ''), $subtests)));

        $defaultSubtests = $configuration['default_subtests'] ?? null;
        if ($defaultSubtests !== null) {
            if (! is_array($defaultSubtests)) {
                throw ValidationException::withMessages(['tests' => 'Подтесты по умолчанию должны быть списком.']);
            }
            $defaultSubtests = array_values(array_filter(array_map(static fn (mixed $subtest): string => trim((string) $subtest), $defaultSubtests), static fn (string $subtest): bool => $subtest !== ''));
            if (array_diff($defaultSubtests, $subtestKeys) !== []) {
                throw ValidationException::withMessages(['tests' => 'Подтест по умолчанию должен существовать в настройке теста.']);
            }
        }

        $rules = $configuration['rules'] ?? [];
        if (! is_array($rules)) {
            throw ValidationException::withMessages(['tests' => 'Правила нарушения должны быть структурированными.']);
        }
        $rules = $this->normalizeRules($rules);
        $normalized = $configuration;
        $normalized['version'] = $version;
        $normalized['rows'] = $rows;
        $normalized['feelings'] = $feelings;
        $normalized['subtests'] = $subtests;
        $normalized['rules'] = $rules;
        if (array_key_exists('specialized_test_suggestion', $normalized)) {
            $normalized['specialized_test_suggestion'] = $this->normalizeSpecializedTestSuggestion(
                $normalized['specialized_test_suggestion'],
            );
        }
        if (array_key_exists('specialized_test_suggestions', $normalized)) {
            $normalized['specialized_test_suggestions'] = $this->normalizeSpecializedTestSuggestions(
                $normalized['specialized_test_suggestions'],
            );
        }
        if (array_key_exists('tag_ids', $normalized)) {
            $normalized['tag_ids'] = $this->normalizeTagIds($normalized['tag_ids']);
        }
        if (array_key_exists('tag_bindings', $normalized)) {
            $normalized['tag_bindings'] = $this->normalizeTagBindings($normalized['tag_bindings']);
        }
        if ($defaultSubtests !== null) {
            $normalized['default_subtests'] = $defaultSubtests;
        }
        foreach (['help_text', 'safety_marker_text'] as $field) {
            if (array_key_exists($field, $normalized) && $normalized[$field] !== null) {
                if (! is_string($normalized[$field]) || mb_strlen($normalized[$field]) > 2000) {
                    throw ValidationException::withMessages(['tests' => 'Текст настройки теста слишком длинный или имеет неверный формат.']);
                }
                $normalized[$field] = trim($normalized[$field]);
            }
        }
        unset($normalized['cause_ids'], $normalized['allowed_cause_ids']);

        return [
            'configuration' => $this->normalizeConfigValue($normalized),
            'cause_links' => [...$rowLinks, ...$feelingLinks, ...$subtestLinks, ...$this->linksForCauseIds($this->normalizeCauseIds($configuration['cause_ids'] ?? []), null)],
        ];
    }

    /**
     * @param  array<int|string,mixed>  $rows
     * @return array{0:list<array<string,mixed>>,1:list<array{cause_id:int,scope_key:?string}>}
     */
    private function normalizeCatalogRows(array $rows, string $prefix): array
    {
        $normalized = [];
        $links = [];
        $keys = [];
        foreach (array_values($rows) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['tests' => 'Строки теста должны быть структурированными.']);
            }
            $key = trim((string) ($raw['key'] ?? ''));
            if ($key === '') {
                $key = $prefix.'_'.($index + 1);
            }
            if (! preg_match('/^[A-Za-z0-9._-]{1,160}$/', $key) || isset($keys[$key])) {
                throw ValidationException::withMessages(['tests' => 'Обозначения строк теста должны быть уникальными.']);
            }
            $label = trim((string) ($raw['label'] ?? $raw['name'] ?? ''));
            if ($label === '' || mb_strlen($label) > 255) {
                throw ValidationException::withMessages(['tests' => 'Укажите название каждой строки теста.']);
            }
            $keys[$key] = true;
            $row = [];
            foreach ($raw as $field => $value) {
                if (in_array((string) $field, ['cause_ids', 'allowed_cause_ids'], true)) {
                    continue;
                }
                $row[(string) $field] = $this->normalizeConfigValue($value);
            }
            $row['key'] = $key;
            $row['label'] = $label;
            $row['sort_order'] = $this->normalizeInteger($raw['sort_order'] ?? $index, $index);
            $normalized[] = $row;
            $causeIds = $this->normalizeCauseIds($raw['cause_ids'] ?? ($raw['allowed_cause_ids'] ?? []));
            $links = [...$links, ...$this->linksForCauseIds($causeIds, $key)];
        }

        return [$normalized, $links];
    }

    /**
     * @param  array<int|string,mixed>  $subtests
     * @return array{0:list<array<string,mixed>>,1:list<array{cause_id:int,scope_key:?string}>}
     */
    private function normalizeCatalogSubtests(array $subtests, MedicalTestType $parentType): array
    {
        $normalized = [];
        $links = [];
        $keys = [];
        foreach (array_values($subtests) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['tests' => 'Подтесты должны быть структурированными.']);
            }
            $key = trim((string) ($raw['key'] ?? ''));
            if ($key === '') {
                $key = 'subtest_'.($index + 1);
            }
            if (! preg_match('/^[A-Za-z0-9._-]{1,160}$/', $key) || isset($keys[$key])) {
                throw ValidationException::withMessages(['tests' => 'Обозначения подтестов должны быть уникальными.']);
            }
            $label = trim((string) ($raw['label'] ?? $raw['name'] ?? ''));
            if ($label === '' || mb_strlen($label) > 255) {
                throw ValidationException::withMessages(['tests' => 'Укажите название каждого подтеста.']);
            }
            if (array_key_exists('type', $raw) && $raw['type'] !== null) {
                if ($raw['type'] instanceof MedicalTestType) {
                    $raw['type'] = $raw['type']->value;
                } elseif (! is_string($raw['type']) || trim($raw['type']) === '' || MedicalTestType::tryFrom(strtoupper(trim($raw['type']))) === null) {
                    throw ValidationException::withMessages(['tests' => 'Укажите корректный тип подтеста.']);
                }
            }
            $keys[$key] = true;
            $subtest = [];
            foreach ($raw as $field => $value) {
                if (in_array((string) $field, ['cause_ids', 'allowed_cause_ids', 'rows'], true)) {
                    continue;
                }
                $subtest[(string) $field] = $this->normalizeConfigValue($value);
            }
            $subtest['key'] = $key;
            $subtest['label'] = $label;
            $subtestCode = $this->normalizeSubtestCode($raw['display_code'] ?? null);
            if ($subtestCode !== null) {
                $subtest['display_code'] = $subtestCode;
            } else {
                unset($subtest['display_code']);
            }
            $subtest['sort_order'] = $this->normalizeInteger($raw['sort_order'] ?? $index, $index);
            $rawRows = $raw['rows'] ?? [];
            if (! is_array($rawRows)) {
                throw ValidationException::withMessages(['tests' => 'Строки подтеста должны быть списком.']);
            }
            [$subtest['rows'], $rowLinks] = $this->normalizeCatalogRows($rawRows, $key.'_row');
            if (array_key_exists('feelings', $raw)) {
                if ($raw['feelings'] !== null && ! is_array($raw['feelings'])) {
                    throw ValidationException::withMessages(['tests' => 'Чувства подтеста должны быть списком.']);
                }
                [$subtest['feelings'], $feelingLinks] = $this->normalizeCatalogRows($raw['feelings'] ?? [], $key.'_feeling');
                $rowLinks = [...$rowLinks, ...$feelingLinks];
            }
            if (array_key_exists('provoking_points', $raw)) {
                if ($raw['provoking_points'] !== null && ! is_array($raw['provoking_points'])) {
                    throw ValidationException::withMessages(['tests' => 'Провоцирующие точки должны быть списком.']);
                }
                [$subtest['provoking_points'], $provokingLinks] = $this->normalizeCatalogRows($raw['provoking_points'] ?? [], $key.'_point');
                $rowLinks = [...$rowLinks, ...$provokingLinks];
            }
            $normalized[] = $subtest;
            $causeIds = $this->normalizeCauseIds($raw['cause_ids'] ?? ($raw['allowed_cause_ids'] ?? []));
            $links = [...$links, ...$this->linksForCauseIds($causeIds, $key), ...$rowLinks];
        }

        return [$normalized, $links];
    }

    /**
     * @param  array<string,mixed>  $rules
     * @return array<string,mixed>
     */
    private function normalizeRules(array $rules): array
    {
        foreach (['energy_threshold', 'critical_energy_threshold'] as $field) {
            if (! array_key_exists($field, $rules) || $rules[$field] === null || $rules[$field] === '') {
                continue;
            }
            if (! is_numeric($rules[$field]) || (float) $rules[$field] < 0 || (float) $rules[$field] > 1000) {
                throw ValidationException::withMessages(['tests' => 'Энергетический порог должен быть числом от 0 до 1000.']);
            }
        }
        if (array_key_exists('critical_energy_warning', $rules) && $rules['critical_energy_warning'] !== null) {
            if (! is_string($rules['critical_energy_warning']) || mb_strlen(trim($rules['critical_energy_warning'])) > 255) {
                throw ValidationException::withMessages(['tests' => 'Текст критического предупреждения заполнен неверно.']);
            }
            $rules['critical_energy_warning'] = trim($rules['critical_energy_warning']);
        }
        if (array_key_exists('index_violation', $rules) && $rules['index_violation'] !== null) {
            if (! is_array($rules['index_violation'])) {
                throw ValidationException::withMessages(['tests' => 'Индексы нарушения должны быть списком.']);
            }
            $rules['index_violation'] = array_values(array_unique(array_map(function (mixed $index): int {
                if (! is_numeric($index) || (int) $index < 0 || (int) $index > 3 || (float) $index !== (float) (int) $index) {
                    throw ValidationException::withMessages(['tests' => 'Индекс нарушения должен быть от 0 до 3.']);
                }

                return (int) $index;
            }, $rules['index_violation'])));
        }
        if (array_key_exists('allowed_sequences', $rules) && $rules['allowed_sequences'] !== null) {
            if (! is_array($rules['allowed_sequences'])) {
                throw ValidationException::withMessages(['tests' => 'Допустимые последовательности должны быть списком.']);
            }
            $rules['allowed_sequences'] = array_values(array_map(static function (mixed $sequence): array {
                if (is_array($sequence) && array_key_exists('values', $sequence)) {
                    $sequence = $sequence['values'];
                }
                if (! is_array($sequence)) {
                    throw ValidationException::withMessages(['tests' => 'Каждая последовательность должна быть списком вариантов.']);
                }

                return array_values(array_map(static fn (mixed $value): string => trim((string) $value, " \t\n\r\0\x0B"), $sequence));
            }, $rules['allowed_sequences']));
        }
        if (array_key_exists('hypotonia_criterion', $rules)) {
            if ($rules['hypotonia_criterion'] === null || $rules['hypotonia_criterion'] === '') {
                $rules['hypotonia_criterion'] = null;
            } elseif (! is_string($rules['hypotonia_criterion']) || trim($rules['hypotonia_criterion']) === '') {
                throw ValidationException::withMessages(['tests' => 'Значение гипотонуса должно быть выбрано из методики.']);
            } else {
                $rules['hypotonia_criterion'] = trim($rules['hypotonia_criterion']);
            }
        }

        return $this->normalizeConfigValue($rules);
    }

    /** @return array<string, mixed> */
    private function normalizeSpecializedTestSuggestion(mixed $value): array
    {
        if (! is_array($value)) {
            throw ValidationException::withMessages(['tests' => 'Настройка предложения теста должна быть структурированной.']);
        }

        $energyPhase = $value['energy_phase'] ?? null;
        if ($energyPhase !== null && $energyPhase !== '' && ! in_array($energyPhase, ['before', 'after'], true)) {
            throw ValidationException::withMessages(['tests' => 'Фаза энергопотенциала выбрана неверно.']);
        }
        $hypotoniaPhase = $value['hypotonia_phase'] ?? null;
        if ($hypotoniaPhase !== null && $hypotoniaPhase !== '' && ! in_array($hypotoniaPhase, ['before', 'after'], true)) {
            throw ValidationException::withMessages(['tests' => 'Фаза гипотонуса выбрана неверно.']);
        }

        $threshold = $value['energy_threshold'] ?? null;
        if ($threshold === '') {
            $threshold = null;
        }
        if ($threshold !== null && (! is_numeric($threshold) || (float) $threshold < 0 || (float) $threshold > 1000)) {
            throw ValidationException::withMessages(['tests' => 'Порог энергопотенциала должен быть числом от 0 до 1000.']);
        }

        $sourceKeys = $value['hypotonia_source_test_keys'] ?? [];
        if ($sourceKeys === '') {
            $sourceKeys = [];
        }
        if (! is_array($sourceKeys)) {
            throw ValidationException::withMessages(['tests' => 'Источники гипотонуса должны быть списком тестов.']);
        }
        $sourceKeys = array_values(array_unique(array_filter(
            array_map(static function (mixed $key): string {
                if (! is_string($key)) {
                    throw ValidationException::withMessages(['tests' => 'Источник гипотонуса выбран неверно.']);
                }

                return trim($key);
            }, $sourceKeys),
            static fn (string $key): bool => $key !== '',
        )));

        $requiredRowKeys = $value['hypotonia_required_row_keys'] ?? [];
        if ($requiredRowKeys === '') {
            $requiredRowKeys = [];
        }
        if (! is_array($requiredRowKeys)) {
            throw ValidationException::withMessages(['tests.specialized_test_suggestion.hypotonia_required_row_keys' => 'Обязательные области гипотонуса должны быть выбраны из каталога.']);
        }
        $requiredRowKeys = array_values(array_unique(array_filter(
            array_map(static function (mixed $key): string {
                if (! is_string($key)) {
                    throw ValidationException::withMessages(['tests.specialized_test_suggestion.hypotonia_required_row_keys' => 'Обязательная область гипотонуса выбрана неверно.']);
                }

                return trim($key);
            }, $requiredRowKeys),
            static fn (string $key): bool => $key !== '',
        )));

        return $this->normalizeConfigValue([
            'enabled' => $this->normalizeBoolean($value['enabled'] ?? false, false),
            'energy_source_test_key' => $this->nullableCatalogKey($value['energy_source_test_key'] ?? null),
            'energy_phase' => $energyPhase === null || $energyPhase === '' ? null : (string) $energyPhase,
            'energy_threshold' => $threshold === null ? null : (float) $threshold,
            'hypotonia_source_test_keys' => $sourceKeys,
            'hypotonia_required_row_keys' => $requiredRowKeys,
            'hypotonia_phase' => $hypotoniaPhase === null || $hypotoniaPhase === '' ? null : (string) $hypotoniaPhase,
            'problem_tag_id' => $this->nullablePositiveInteger($value['problem_tag_id'] ?? null),
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function normalizeSpecializedTestSuggestions(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }
        if (! is_array($value)) {
            throw ValidationException::withMessages(['tests' => 'Связи подсказок должны быть списком.']);
        }

        $normalized = [];
        $keys = [];
        foreach (array_values($value) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['tests' => 'Связь подсказки заполнена неверно.']);
            }
            $conditionType = trim((string) ($raw['condition_type'] ?? ''));
            if (! in_array($conditionType, MedicalStage1BCatalogPreset::specializedSuggestionConditionKeys(), true)) {
                throw ValidationException::withMessages(['tests' => 'Укажите корректное условие подсказки.']);
            }
            $sourceKey = trim((string) ($raw['source_test_key'] ?? ''));
            $targetKey = trim((string) ($raw['target_test_key'] ?? ''));
            if ($sourceKey === '' || $targetKey === '') {
                throw ValidationException::withMessages(['tests' => 'Выберите исходный и предлагаемый тест.']);
            }
            $key = trim((string) ($raw['key'] ?? ''));
            if ($key === '') {
                $key = 'suggestion_'.substr(hash('sha256', implode('|', [
                    $conditionType,
                    $sourceKey,
                    $targetKey,
                    (string) ($raw['direction_key'] ?? ''),
                    (string) ($raw['source_scope_key'] ?? ''),
                    json_encode($raw['tag_ids'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ])), 0, 24);
            }
            if (! preg_match('/^[a-z0-9][a-z0-9._-]{1,159}$/', $key) || isset($keys[$key])) {
                throw ValidationException::withMessages(['tests' => 'Ключи подсказок должны быть уникальны.']);
            }
            $keys[$key] = true;

            $directionKey = $raw['direction_key'] ?? null;
            if ($directionKey !== null && $directionKey !== '') {
                $directionKey = trim((string) $directionKey);
                if (! array_key_exists($directionKey, MedicalStage1BCatalogPreset::violationDirections())) {
                    throw ValidationException::withMessages(['tests' => 'Направление подсказки выбрано неверно.']);
                }
            } else {
                $directionKey = null;
            }

            $violationTypeKey = $raw['violation_type_key'] ?? null;
            if ($violationTypeKey !== null && $violationTypeKey !== '') {
                $violationTypeKey = $this->canonicalViolationTypeKey($violationTypeKey);
                if ($violationTypeKey === null) {
                    throw ValidationException::withMessages(['tests' => 'Тип нарушения подсказки выбран неверно.']);
                }
            } else {
                $violationTypeKey = null;
            }

            $scopeKey = $raw['source_scope_key'] ?? null;
            if ($scopeKey !== null && $scopeKey !== '') {
                if (! is_string($scopeKey) || mb_strlen(trim($scopeKey)) > 160) {
                    throw ValidationException::withMessages(['tests' => 'Область исходного теста выбрана неверно.']);
                }
                $scopeKey = trim($scopeKey);
            } else {
                $scopeKey = null;
            }

            $normalized[] = [
                'key' => $key,
                'enabled' => $this->normalizeBoolean($raw['enabled'] ?? true, true),
                'condition_type' => $conditionType,
                'source_test_key' => $sourceKey,
                'source_scope_key' => $scopeKey,
                'target_test_key' => $targetKey,
                'direction_key' => $directionKey,
                'tag_ids' => $this->normalizeTagIds($raw['tag_ids'] ?? []),
                'violation_type_key' => $violationTypeKey,
            ];
        }

        return $normalized;
    }

    /** @return list<array{tag_id:int,scope_key:?string}> */
    private function normalizeTagBindings(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }
        if (! is_array($value)) {
            throw ValidationException::withMessages(['tests' => 'Привязки тегов должны быть списком.']);
        }

        $normalized = [];
        $seen = [];
        foreach (array_values($value) as $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['tests' => 'Привязка тега заполнена неверно.']);
            }
            $tagId = $raw['tag_id'] ?? null;
            if (! is_numeric($tagId) || (float) $tagId !== (float) (int) $tagId || (int) $tagId < 1) {
                throw ValidationException::withMessages(['tests' => 'Привязка должна содержать существующий тег.']);
            }
            $scopeKey = $raw['scope_key'] ?? null;
            if ($scopeKey !== null && $scopeKey !== '' && (! is_string($scopeKey) || mb_strlen(trim($scopeKey)) > 160)) {
                throw ValidationException::withMessages(['tests' => 'Область привязки тега выбрана неверно.']);
            }
            $scopeKey = $scopeKey === null || trim((string) $scopeKey) === '' ? null : trim((string) $scopeKey);
            $identity = (int) $tagId.':'.($scopeKey ?? 'root');
            if (isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $normalized[] = ['tag_id' => (int) $tagId, 'scope_key' => $scopeKey];
        }

        return $normalized;
    }

    private function canonicalViolationTypeKey(mixed $value): ?string
    {
        $value = mb_strtolower(trim((string) $value), 'UTF-8');
        if ($value === '') {
            return null;
        }
        if (in_array($value, ['mechanical', 'informational'], true)) {
            return $value;
        }

        return match ($value) {
            'механическое' => 'mechanical',
            'информационное' => 'informational',
            default => null,
        };
    }

    /**
     * @param  list<array<string,mixed>>  $tests
     * @param  list<array<string,mixed>>|null  $problemTags
     */
    private function validateSpecializedTestSuggestions(int $organizationId, array $tests, ?array $problemTags): void
    {
        $incomingByKey = [];
        $definitionKeys = [];
        foreach ($tests as $test) {
            $key = (string) ($test['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $incomingByKey[$key] = $test;
            $definitionKeys[] = $key;
            $configuration = is_array($test['catalog_config'] ?? null) ? $test['catalog_config'] : [];
            $suggestion = is_array($configuration['specialized_test_suggestion'] ?? null)
                ? $configuration['specialized_test_suggestion']
                : [];
            if (($suggestion['enabled'] ?? false) !== true) {
                continue;
            }
            $definitionKeys[] = is_string($suggestion['energy_source_test_key'] ?? null)
                ? trim($suggestion['energy_source_test_key'])
                : '';
            foreach (is_array($suggestion['hypotonia_source_test_keys'] ?? null) ? $suggestion['hypotonia_source_test_keys'] : [] as $sourceKey) {
                if (is_string($sourceKey)) {
                    $definitionKeys[] = trim($sourceKey);
                }
            }
            foreach (is_array($configuration['specialized_test_suggestions'] ?? null) ? $configuration['specialized_test_suggestions'] : [] as $configuredSuggestion) {
                if (! is_array($configuredSuggestion)) {
                    continue;
                }
                foreach (['source_test_key', 'target_test_key'] as $field) {
                    if (is_string($configuredSuggestion[$field] ?? null)) {
                        $definitionKeys[] = trim($configuredSuggestion[$field]);
                    }
                }
            }
        }

        $definitionKeys = array_values(array_unique(array_filter($definitionKeys, static fn (string $key): bool => $key !== '')));
        if ($definitionKeys === []) {
            return;
        }

        $existing = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->whereIn('key', $definitionKeys)
            ->lockForUpdate()
            ->get()
            ->keyBy('key');
        /** @var array<string, array{type: MedicalTestType|null, is_active: bool, configuration: array<string, mixed>}> $resolved */
        $resolved = [];
        foreach ($existing as $key => $definition) {
            $resolved[(string) $key] = [
                'type' => $definition->type(),
                'is_active' => (bool) $definition->is_active,
                'configuration' => $definition->catalogConfiguration(),
            ];
        }
        foreach ($incomingByKey as $key => $test) {
            if (($test['stage_configured'] ?? false) !== true) {
                continue;
            }
            $type = MedicalTestType::tryFrom((string) ($test['test_type'] ?? ''));
            $configuration = is_array($test['catalog_config'] ?? null) ? $test['catalog_config'] : [];
            $current = $resolved[$key] ?? null;
            if (is_array($current) && $current['type'] === $type) {
                $configuration = $this->mergeConfiguration(
                    $current['configuration'],
                    $configuration,
                );
            }
            $resolved[$key] = [
                'type' => $type,
                'is_active' => (bool) ($test['is_active'] ?? true),
                'configuration' => $configuration,
            ];
        }

        foreach ($incomingByKey as $key => $test) {
            $configuration = is_array($test['catalog_config'] ?? null) ? $test['catalog_config'] : [];
            $suggestion = is_array($configuration['specialized_test_suggestion'] ?? null)
                ? $configuration['specialized_test_suggestion']
                : [];
            if (($suggestion['enabled'] ?? false) !== true) {
                continue;
            }

            $errorPrefix = 'tests.specialized_test_suggestion.';
            if ($key !== 'medical_test_030') {
                throw ValidationException::withMessages([
                    $errorPrefix.'enabled' => 'Предложение можно настроить только для существующего специализированного теста 30.',
                ]);
            }
            $target = $resolved[$key] ?? null;
            if (! is_array($target) || $target['type'] !== MedicalTestType::T11 || $target['is_active'] !== true) {
                throw ValidationException::withMessages([
                    $errorPrefix.'enabled' => 'Выбранный тест 30 должен быть активным специализированным тестом.',
                ]);
            }

            $energyKey = is_string($suggestion['energy_source_test_key'] ?? null)
                ? trim($suggestion['energy_source_test_key'])
                : '';
            if ($energyKey === '') {
                throw ValidationException::withMessages([
                    $errorPrefix.'energy_source_test_key' => 'Выберите источник низкого энергопотенциала.',
                ]);
            }
            $energy = $resolved[$energyKey] ?? null;
            if (! is_array($energy) || $energy['type'] !== MedicalTestType::T12 || $energy['is_active'] !== true) {
                throw ValidationException::withMessages([
                    $errorPrefix.'energy_source_test_key' => 'Источник низкого энергопотенциала должен быть активным тестом с соответствующей формой.',
                ]);
            }
            if (! in_array($suggestion['energy_phase'] ?? null, ['before', 'after'], true)) {
                throw ValidationException::withMessages([
                    $errorPrefix.'energy_phase' => 'Выберите, когда учитывать энергопотенциал.',
                ]);
            }
            if (! is_numeric($suggestion['energy_threshold'] ?? null)) {
                throw ValidationException::withMessages([
                    $errorPrefix.'energy_threshold' => 'Укажите подтверждённый порог низкого энергопотенциала.',
                ]);
            }

            $sourceKeys = is_array($suggestion['hypotonia_source_test_keys'] ?? null)
                ? array_values(array_filter(array_map('strval', $suggestion['hypotonia_source_test_keys']), static fn (string $source): bool => trim($source) !== ''))
                : [];
            if ($sourceKeys === []) {
                throw ValidationException::withMessages([
                    $errorPrefix.'hypotonia_source_test_keys' => 'Выберите хотя бы один источник данных о гипотонусе.',
                ]);
            }
            if (! in_array($suggestion['hypotonia_phase'] ?? null, ['before', 'after'], true)) {
                throw ValidationException::withMessages([
                    $errorPrefix.'hypotonia_phase' => 'Выберите, когда учитывать данные о гипотонусе.',
                ]);
            }

            $requiredRowsBySource = $this->requiredRowsBySource($suggestion['hypotonia_required_row_keys'] ?? []);
            foreach ($sourceKeys as $sourceKey) {
                $source = $resolved[$sourceKey] ?? null;
                if (! is_array($source)
                    || ! in_array($source['type'] ?? null, [MedicalTestType::T1, MedicalTestType::T8], true)
                    || $source['is_active'] !== true
                ) {
                    throw ValidationException::withMessages([
                        $errorPrefix.'hypotonia_source_test_keys' => 'Каждый источник гипотонуса должен быть активным тестом поддерживаемого типа.',
                    ]);
                }
                $hypotoniaCriterion = $this->configuredHypotoniaCriterion($source['configuration']);
                if ($hypotoniaCriterion === null
                    || ! in_array($hypotoniaCriterion, $this->configuredToneValues($source['configuration']), true)
                ) {
                    throw ValidationException::withMessages([
                        $errorPrefix.'hypotonia_source_test_keys' => 'Для выбранного источника не задано подтверждённое условие гипотонуса.',
                    ]);
                }
                $requiredRows = $requiredRowsBySource[$sourceKey] ?? [];
                if ($requiredRows === []) {
                    throw ValidationException::withMessages([
                        $errorPrefix.'hypotonia_required_row_keys' => 'Укажите все обязательные области для каждого источника гипотонуса.',
                    ]);
                }
                $availableRows = $this->catalogRowIdentifiers($source['configuration']);
                if (array_diff($requiredRows, array_keys($availableRows)) !== []) {
                    throw ValidationException::withMessages([
                        $errorPrefix.'hypotonia_required_row_keys' => 'В списке обязательных областей есть строка, которой нет в выбранной методике.',
                    ]);
                }
                if (! is_int($this->catalogVersion($source['configuration']))) {
                    throw ValidationException::withMessages([
                        $errorPrefix.'hypotonia_source_test_keys' => 'Для выбранного источника не подтверждена совместимая версия методики.',
                    ]);
                }
            }

            $tagId = is_numeric($suggestion['problem_tag_id'] ?? null) ? (int) $suggestion['problem_tag_id'] : 0;
            if ($tagId < 1) {
                throw ValidationException::withMessages([
                    $errorPrefix.'problem_tag_id' => 'Выберите категорию жалобы.',
                ]);
            }
            $pendingTag = collect($problemTags ?? [])->first(
                static fn (array $tag): bool => (int) ($tag['id'] ?? 0) === $tagId,
            );
            $tagIsActive = is_array($pendingTag)
                ? (bool) ($pendingTag['is_active'] ?? false)
                : MedicalProblemTag::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($tagId)
                    ->where('is_active', true)
                    ->exists();
            if (! $tagIsActive) {
                throw ValidationException::withMessages([
                    $errorPrefix.'problem_tag_id' => 'Выбранная категория жалобы недоступна в этом справочнике.',
                ]);
            }
        }

        $this->validateConfiguredSpecializedTestSuggestions(
            organizationId: $organizationId,
            incomingByKey: $incomingByKey,
            resolved: $resolved,
            problemTags: $problemTags,
        );
    }

    /**
     * @param  array<string,array<string,mixed>>  $incomingByKey
     * @param  array<string,array{type:MedicalTestType|null,is_active:bool,configuration:array<string,mixed>}>  $resolved
     * @param  list<array<string,mixed>>|null  $problemTags
     */
    private function validateConfiguredSpecializedTestSuggestions(
        int $organizationId,
        array $incomingByKey,
        array $resolved,
        ?array $problemTags,
    ): void {
        $configuredTagIds = collect($problemTags ?? [])
            ->filter(static fn (mixed $tag): bool => is_array($tag) && (bool) ($tag['is_active'] ?? false))
            ->mapWithKeys(static fn (array $tag): array => [(int) ($tag['id'] ?? 0) => true])
            ->all();
        foreach (MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->pluck('id') as $tagId) {
            $configuredTagIds[(int) $tagId] = true;
        }

        foreach ($incomingByKey as $testKey => $test) {
            $configuration = is_array($test['catalog_config'] ?? null) ? $test['catalog_config'] : [];
            $suggestions = is_array($configuration['specialized_test_suggestions'] ?? null)
                ? $configuration['specialized_test_suggestions']
                : [];
            if ($suggestions === []) {
                continue;
            }
            if ($testKey !== 'medical_test_035') {
                throw ValidationException::withMessages([
                    'tests.specialized_test_suggestions' => 'Связи подсказок настраиваются в карточке теста 35.',
                ]);
            }

            foreach ($suggestions as $index => $suggestion) {
                if (! is_array($suggestion) || ($suggestion['enabled'] ?? false) !== true) {
                    continue;
                }
                $prefix = 'tests.specialized_test_suggestions.'.(int) $index;
                $conditionType = (string) ($suggestion['condition_type'] ?? '');
                $sourceKey = trim((string) ($suggestion['source_test_key'] ?? ''));
                $targetKey = trim((string) ($suggestion['target_test_key'] ?? ''));
                $source = $resolved[$sourceKey] ?? null;
                $target = $resolved[$targetKey] ?? null;
                if (! is_array($source) || $source['is_active'] !== true || $source['type'] === null) {
                    throw ValidationException::withMessages([$prefix.'.source_test_key' => 'Исходный тест должен быть активным и настроенным.']);
                }
                if (! is_array($target) || $target['is_active'] !== true || $target['type'] === null) {
                    throw ValidationException::withMessages([$prefix.'.target_test_key' => 'Предлагаемый тест должен быть активным и настроенным.']);
                }
                if ($sourceKey === $targetKey) {
                    throw ValidationException::withMessages([$prefix.'.target_test_key' => 'Нельзя предлагать тот же тест.']);
                }

                if (in_array($conditionType, ['test_35_direction', 'test_35_direction_tag'], true)) {
                    if ($sourceKey !== 'medical_test_035') {
                        throw ValidationException::withMessages([$prefix.'.source_test_key' => 'Для направления источником должен быть тест 35.']);
                    }
                    if (! is_string($suggestion['direction_key'] ?? null)
                        || ! array_key_exists($suggestion['direction_key'], MedicalStage1BCatalogPreset::violationDirections())) {
                        throw ValidationException::withMessages([$prefix.'.direction_key' => 'Выберите направление теста 35.']);
                    }
                }
                if ($conditionType === 'test_35_direction_tag' && (string) ($suggestion['direction_key'] ?? '') !== 'biochemical') {
                    throw ValidationException::withMessages([$prefix.'.direction_key' => 'Для условия с тегом выберите биохимическое направление.']);
                }
                if (in_array($conditionType, ['test_tag', 'nested_tag', 'test_35_direction_tag'], true)) {
                    $tagIds = $this->catalogOptionIds($suggestion['tag_ids'] ?? []);
                    if ($tagIds === []) {
                        throw ValidationException::withMessages([$prefix.'.tag_ids' => 'Выберите хотя бы один тег из справочника.']);
                    }
                    if (array_diff($tagIds, array_keys($configuredTagIds)) !== []) {
                        throw ValidationException::withMessages([$prefix.'.tag_ids' => 'Выберите только активные теги этой организации.']);
                    }
                }
                if ($conditionType === 'violation_type') {
                    if ($this->canonicalViolationTypeKey($suggestion['violation_type_key'] ?? null) === null) {
                        throw ValidationException::withMessages([$prefix.'.violation_type_key' => 'Выберите тип нарушения.']);
                    }
                }
                $scopeKey = $suggestion['source_scope_key'] ?? null;
                if ($scopeKey !== null && $scopeKey !== '' && ! $this->catalogScopeExists($source['configuration'], (string) $scopeKey)) {
                    throw ValidationException::withMessages([$prefix.'.source_scope_key' => 'Выбранная область отсутствует в исходном тесте.']);
                }
            }
        }
    }

    /** @param array<string,mixed> $configuration */
    private function catalogScopeExists(array $configuration, string $scopeKey): bool
    {
        if (array_key_exists($scopeKey, $this->catalogRowIdentifiers($configuration))) {
            return true;
        }
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (is_array($subtest) && (string) ($subtest['key'] ?? '') === $scopeKey) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, list<string>> */
    private function requiredRowsBySource(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            $parts = explode('|', trim($entry), 2);
            if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
                continue;
            }
            $sourceKey = trim($parts[0]);
            $rowKey = trim($parts[1]);
            $result[$sourceKey] ??= [];
            $result[$sourceKey][] = $rowKey;
        }
        foreach ($result as $sourceKey => $rows) {
            $result[$sourceKey] = array_values(array_unique($rows));
        }

        return $result;
    }

    /** @param array<string,mixed> $configuration */
    private function configuredHypotoniaCriterion(array $configuration): ?string
    {
        $rules = is_array($configuration['rules'] ?? null) ? $configuration['rules'] : [];
        $criterion = $rules['hypotonia_criterion'] ?? null;
        if (! is_string($criterion)) {
            return null;
        }

        $criterion = mb_strtolower(trim($criterion), 'UTF-8');

        return $criterion === '' ? null : $criterion;
    }

    /** @param array<string,mixed> $configuration
     * @return list<string>
     */
    private function configuredToneValues(array $configuration): array
    {
        $values = [];
        $append = static function (mixed $options) use (&$values): void {
            if (! is_array($options)) {
                return;
            }
            foreach ($options as $key => $label) {
                $value = is_int($key) ? $label : $key;
                if (! is_string($value)) {
                    continue;
                }
                $value = mb_strtolower(trim($value), 'UTF-8');
                if ($value !== '') {
                    $values[] = $value;
                    $values[] = match ($value) {
                        'норма' => 'normal',
                        'слабость' => 'weakness',
                        'гипотонус' => 'гипотонус',
                        'гипертонус' => 'hypertone',
                        default => null,
                    };
                }
            }
        };
        $append($configuration['tone_options'] ?? null);
        foreach (is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [] as $row) {
            $append(is_array($row) ? ($row['tone_options'] ?? null) : null);
        }
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            foreach (is_array($subtest['rows'] ?? null) ? $subtest['rows'] : [] as $row) {
                $append(is_array($row) ? ($row['tone_options'] ?? null) : null);
            }
        }

        return array_values(array_unique(array_filter($values, static fn (?string $value): bool => $value !== null)));
    }

    /** @param array<string,mixed> $configuration
     * @return array<string,string>
     */
    private function catalogRowIdentifiers(array $configuration): array
    {
        $rows = [];
        $add = static function (mixed $value, string $prefix = '') use (&$rows): void {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $key = trim((string) ($row['key'] ?? ''));
                if ($key === '') {
                    continue;
                }
                $identifier = $prefix === '' ? $key : $prefix.'.'.$key;
                $rows[$identifier] = trim((string) ($row['label'] ?? $row['name'] ?? $identifier));
            }
        };
        $add($configuration['rows'] ?? []);
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            $subtestKey = trim((string) ($subtest['key'] ?? ''));
            if ($subtestKey === '') {
                continue;
            }
            $add($subtest['rows'] ?? [], $subtestKey);
            $add($subtest['provoking_points'] ?? [], $subtestKey);
        }

        return $rows;
    }

    private function catalogVersion(mixed $configuration): ?int
    {
        if (! is_array($configuration) || ! is_int($configuration['version'] ?? null) || $configuration['version'] < 1) {
            return null;
        }

        return $configuration['version'];
    }

    private function nullableCatalogKey(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages(['tests' => 'Источник теста выбран неверно.']);
        }

        return trim($value);
    }

    private function nullablePositiveInteger(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || (float) $value !== (float) (int) $value || (int) $value < 1) {
            throw ValidationException::withMessages(['tests' => 'Тег для предложения выбран неверно.']);
        }

        return (int) $value;
    }

    private function normalizeConfigValue(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 8) {
            throw ValidationException::withMessages(['tests' => 'Настройка теста слишком глубоко вложена.']);
        }
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $child) {
                $normalized[$key] = $this->normalizeConfigValue($child, $depth + 1);
            }

            return $normalized;
        }
        if (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }

        throw ValidationException::withMessages(['tests' => 'Настройка теста содержит неподдерживаемое значение.']);
    }

    private function normalizeCatalogSet(mixed $value): string
    {
        if (! is_string($value)) {
            throw ValidationException::withMessages(['tests' => 'Укажите набор теста.']);
        }
        $value = match (mb_strtolower(trim($value))) {
            'основные', 'основные тесты' => 'main',
            'специализированные', 'специализированные тесты' => 'specialized',
            default => trim($value),
        };
        if (! in_array($value, ['main', 'specialized'], true)) {
            throw ValidationException::withMessages(['tests' => 'Укажите корректный набор теста.']);
        }

        return $value;
    }

    private function normalizeValueType(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || ! in_array($value, ['normal', 'choice', 'boolean', 'integer', 'decimal', 'text'], true)) {
            throw ValidationException::withMessages(['tests' => 'Укажите корректный тип значения теста.']);
        }

        return $value;
    }

    private function normalizeBoolean(mixed $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return match (mb_strtolower(trim($value))) {
                '1', 'true', 'yes', 'да' => true,
                '0', 'false', 'no', 'нет' => false,
                default => throw ValidationException::withMessages(['tests' => 'Поле каталога должно быть логическим.']),
            };
        }

        throw ValidationException::withMessages(['tests' => 'Поле каталога должно быть логическим.']);
    }

    private function normalizeInteger(mixed $value, int $default): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (! is_int($value) && ! (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw ValidationException::withMessages(['tests' => 'Порядок элементов каталога должен быть целым числом.']);
        }

        return (int) $value;
    }

    /** @return list<int> */
    private function normalizeCauseIds(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (! is_array($value)) {
            $value = [$value];
        }
        $ids = [];
        foreach ($value as $id) {
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                throw ValidationException::withMessages(['causes' => 'Причины должны быть выбраны из справочника.']);
            }
            $id = (int) $id;
            if ($id < 1) {
                throw ValidationException::withMessages(['causes' => 'Причины должны быть выбраны из справочника.']);
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /** @return list<array{cause_id:int,scope_key:?string}> */
    private function normalizeCauseLinks(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }
        if (! is_array($value)) {
            throw ValidationException::withMessages(['causes' => 'Связи причин должны быть списком.']);
        }
        $links = [];
        foreach (array_values($value) as $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['causes' => 'Связи причин должны быть структурированными.']);
            }
            $scope = $raw['scope_key'] ?? null;
            if ($scope !== null && (! is_string($scope) || mb_strlen(trim($scope)) > 160)) {
                throw ValidationException::withMessages(['causes' => 'Обозначение строки причины слишком длинное.']);
            }
            foreach ($this->normalizeCauseIds($raw['cause_ids'] ?? ($raw['cause_id'] ?? [])) as $causeId) {
                $links[] = ['cause_id' => $causeId, 'scope_key' => $scope === null || trim($scope) === '' ? null : trim($scope)];
            }
        }

        return $links;
    }

    /** @param list<int> $causeIds
     * @return list<array{cause_id:int,scope_key:?string}>
     */
    private function linksForCauseIds(array $causeIds, ?string $scopeKey): array
    {
        return array_map(static fn (int $causeId): array => ['cause_id' => $causeId, 'scope_key' => $scopeKey], $causeIds);
    }

    /** @param list<array<string,mixed>> $tests */
    private function validateCauseLinks(int $organizationId, array $tests): void
    {
        $causeIds = [];
        foreach ($tests as $test) {
            foreach ($test['cause_links'] ?? [] as $link) {
                $causeIds[(int) $link['cause_id']] = true;
            }
        }
        if ($causeIds === []) {
            return;
        }

        $validCount = MedicalCauseDefinition::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_keys($causeIds))
            ->count();
        if ($validCount !== count($causeIds)) {
            throw ValidationException::withMessages(['causes' => 'Выберите причины только из справочника этой организации.']);
        }
    }

    /**
     * @param list<array<string,mixed>> $tests
     * @param list<array<string,mixed>>|null $problemTags
     */
    private function validateC1Contracts(int $organizationId, array $tests, ?array $problemTags): void
    {
        $expectedDirections = array_keys(MedicalStage1BCatalogPreset::violationDirections());
        $expectedWaveCategories = array_keys(MedicalStage1BCatalogPreset::waveCategories());
        $expectedFirstCervicalTags = array_values(MedicalStage1BCatalogPreset::firstCervicalTags());
        $expectedEntityLocations = [
            'Чакра 1',
            'Чакра 2',
            'Чакра 3',
            'Чакра 4',
            'Чакра 5',
            'Чакра 6',
            'Чакра 7',
            'Тонкие тела',
        ];

        foreach ($tests as $test) {
            if (($test['is_active'] ?? false) !== true) {
                continue;
            }
            $key = (string) ($test['key'] ?? '');
            if (! in_array($key, ['medical_test_033', 'medical_test_034', 'medical_test_035', 'medical_test_038'], true)) {
                continue;
            }
            $configuration = is_array($test['catalog_config'] ?? null) ? $test['catalog_config'] : [];
            $rows = is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [];
            $rowByKey = [];
            foreach ($rows as $row) {
                if (is_array($row) && filled($row['key'] ?? null)) {
                    $rowByKey[(string) $row['key']] = $row;
                }
            }

            if ($key === 'medical_test_033') {
                if (($configuration['record_mode'] ?? null) !== 'entity_records') {
                    $this->c1ContractError($key, 'record_mode', 'Выберите формат внутренних записей сущностей.');
                }
                $locations = $this->catalogOptionValues($configuration['entity_location_options'] ?? []);
                if (array_diff($expectedEntityLocations, $locations) !== [] || count($locations) !== count($expectedEntityLocations)) {
                    $this->c1ContractError($key, 'entity_location_options', 'Укажите все доступные места: чакры 1–7 и тонкие тела.');
                }
                if ($this->catalogOptionValues($configuration['entity_type_options'] ?? []) === []) {
                    $this->c1ContractError($key, 'entity_type_options', 'Добавьте хотя бы один вид сущности в справочник.');
                }
                $torOptions = $this->catalogOptionValues($configuration['entity_tor_options'] ?? []);
                if (array_diff(['R', 'L'], $torOptions) !== []) {
                    $this->c1ContractError($key, 'entity_tor_options', 'Оставьте оба направления тор-вращения: вправо и влево.');
                }
            }

            if ($key === 'medical_test_034') {
                if (($configuration['tag_source'] ?? null) !== 'problem_tags') {
                    $this->c1ContractError($key, 'tag_ids', 'Выберите существующий справочник категорий первого шейного позвонка.');
                }
                $tagIds = $this->catalogOptionIds($configuration['tag_ids'] ?? []);
                if ($tagIds !== []) {
                    if (count($tagIds) !== count($expectedFirstCervicalTags)) {
                        $configuredTags = MedicalProblemTag::query()
                            ->where('organization_id', $organizationId)
                            ->whereIn('id', $tagIds)
                            ->get(['id', 'name'])
                            ->keyBy('id');
                        if ($configuredTags->count() !== count($tagIds)) {
                            $this->c1ContractError($key, 'tag_ids', 'В справочнике не хватает одной или нескольких категорий теста.');
                        }
                        $configuredNames = $configuredTags->pluck('name')->map(static fn (mixed $name): string => (string) $name)->all();
                        if (array_diff($expectedFirstCervicalTags, $configuredNames) !== []) {
                            $this->c1ContractError($key, 'tag_ids', 'Выберите все категории теста из существующего справочника.');
                        }
                    }
                    $availableTagIds = MedicalProblemTag::query()
                        ->where('organization_id', $organizationId)
                        ->whereIn('id', $tagIds)
                        ->pluck('id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->all();
                    if (array_diff($tagIds, $availableTagIds) !== []) {
                        $this->c1ContractError($key, 'tag_ids', 'В справочнике не хватает одной или нескольких категорий теста.');
                    }
                } else {
                    $tagNames = $this->catalogOptionValues($configuration['tag_names'] ?? []);
                    if (array_diff($expectedFirstCervicalTags, $tagNames) !== [] || count($tagNames) !== count($expectedFirstCervicalTags)) {
                        $this->c1ContractError($key, 'tag_names', 'Выберите все утверждённые категории теста.');
                    }
                    $availableTagNames = $problemTags === null
                        ? MedicalProblemTag::query()
                            ->where('organization_id', $organizationId)
                            ->where('is_active', true)
                            ->whereIn('name', $expectedFirstCervicalTags)
                            ->pluck('name')
                            ->map(static fn (mixed $name): string => (string) $name)
                            ->all()
                        : collect($problemTags)
                            ->filter(static fn (mixed $tag): bool => is_array($tag) && (bool) ($tag['is_active'] ?? false))
                            ->map(static fn (array $tag): string => trim((string) ($tag['name'] ?? '')))
                            ->filter()
                            ->values()
                            ->all();
                    if (array_diff($expectedFirstCervicalTags, $availableTagNames) !== []) {
                        $this->c1ContractError($key, 'tag_names', 'В справочнике не хватает одной или нескольких категорий теста.');
                    }
                }
                if (($configuration['general_index_enabled'] ?? true) !== true
                    || count($rowByKey) !== 1
                    || ! isset($rowByKey['c1_tags'])
                    || ($rowByKey['c1_tags']['input_mode'] ?? null) !== 'finding_list'
                    || ($rowByKey['c1_tags']['finding_enabled'] ?? true) !== false
                    || ($rowByKey['c1_tags']['answer_enabled'] ?? true) !== false
                    || ($rowByKey['c1_tags']['tag_selection_enabled'] ?? false) !== true) {
                    $this->c1ContractError($key, 'rows', 'Сохраните индекс 0–3 и отметки из утверждённого справочника.');
                }
            }

            if ($key === 'medical_test_035') {
                $this->validateC1AnswerRows($key, $rowByKey, $expectedDirections, 'Укажите все шесть направлений теста.');
                if (($configuration['hypothesis_enabled'] ?? false) !== true) {
                    $this->c1ContractError($key, 'hypothesis_enabled', 'Включите выбор одной или двух гипотез специалиста.');
                }
                if (($configuration['general_index_enabled'] ?? true) !== false) {
                    $this->c1ContractError($key, 'general_index_enabled', 'Для этого теста общий индекс не используется.');
                }
            }

            if ($key === 'medical_test_038') {
                $this->validateC1AnswerRows($key, $rowByKey, $expectedWaveCategories, 'Укажите все 23 категории волнового теста.');
                if (($configuration['staff_medication_note_enabled'] ?? false) !== true) {
                    $this->c1ContractError($key, 'staff_medication_note_enabled', 'Включите внутреннюю запись специалиста о препаратах.');
                }
                if (($configuration['general_index_enabled'] ?? true) !== false) {
                    $this->c1ContractError($key, 'general_index_enabled', 'Для этого теста общий индекс не используется.');
                }
                $rules = is_array($configuration['rules'] ?? null) ? $configuration['rules'] : [];
                if (($rules['evaluation_enabled'] ?? true) !== false) {
                    $this->c1ContractError($key, 'rules', 'Автоматическая интерпретация для этого теста должна оставаться выключенной.');
                }
            }
        }
    }

    /** @param array<string,array<string,mixed>> $rowByKey
     * @param list<string> $expectedKeys
     */
    private function validateC1AnswerRows(string $testKey, array $rowByKey, array $expectedKeys, string $message): void
    {
        if (array_diff($expectedKeys, array_keys($rowByKey)) !== [] || count($rowByKey) !== count($expectedKeys)) {
            $this->c1ContractError($testKey, 'rows', $message);
        }
        foreach ($expectedKeys as $rowKey) {
            $row = $rowByKey[$rowKey] ?? [];
            if (($row['input_mode'] ?? null) !== 'yesno') {
                $this->c1ContractError($testKey, 'rows', 'Для каждой строки выберите ответ «Да или нет».');
            }
        }
    }

    /** @return list<string> */
    private function catalogOptionValues(mixed $options): array
    {
        if (! is_array($options)) {
            return [];
        }

        $values = [];
        foreach ($options as $key => $option) {
            $value = is_string($key) ? $key : $option;
            if (is_array($option)) {
                $value = $option['value'] ?? $option['key'] ?? $value;
            }
            if (is_scalar($value) && trim((string) $value) !== '') {
                $values[] = trim((string) $value);
            }
        }

        return array_values(array_unique($values));
    }

    /** @return list<int> */
    private function catalogOptionIds(mixed $options): array
    {
        if (! is_array($options)) {
            return [];
        }

        $ids = [];
        foreach ($options as $option) {
            if (! is_numeric($option) || (float) $option !== (float) (int) $option || (int) $option < 1) {
                continue;
            }
            $ids[] = (int) $option;
        }

        return array_values(array_unique($ids));
    }

    /** @return list<int> */
    private function normalizeTagIds(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (! is_array($value)) {
            throw ValidationException::withMessages(['tests' => 'Категории теста должны быть выбраны из существующего справочника.']);
        }

        $ids = [];
        foreach ($value as $id) {
            if (! is_numeric($id) || (float) $id !== (float) (int) $id || (int) $id < 1) {
                throw ValidationException::withMessages(['tests' => 'Категории теста должны быть выбраны из существующего справочника.']);
            }
            $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
    }

    private function c1ContractError(string $testKey, string $field, string $message): never
    {
        throw ValidationException::withMessages(['tests.'.$testKey.'.'.$field => $message]);
    }

    /** @param list<array{cause_id:int,scope_key:?string}> $links */
    private function syncCauseLinks(int $organizationId, int $testId, array $links): void
    {
        MedicalTestCauseLink::query()
            ->where('organization_id', $organizationId)
            ->where('medical_test_definition_id', $testId)
            ->update(['is_active' => false]);

        foreach ($links as $link) {
            $query = MedicalTestCauseLink::query()
                ->where('organization_id', $organizationId)
                ->where('medical_test_definition_id', $testId)
                ->where('medical_cause_definition_id', $link['cause_id']);
            if ($link['scope_key'] === null) {
                $query->whereNull('scope_key');
            } else {
                $query->where('scope_key', $link['scope_key']);
            }
            $model = $query->lockForUpdate()->first() ?? new MedicalTestCauseLink;
            $model->forceFill([
                'organization_id' => $organizationId,
                'medical_test_definition_id' => $testId,
                'medical_cause_definition_id' => $link['cause_id'],
                'scope_key' => $link['scope_key'],
                'is_active' => true,
            ])->save();
        }
    }

    /**
     * @param  array<string,mixed>  $existing
     * @param  array<string,mixed>  $incoming
     * @return array<string,mixed>
     */
    private function mergeConfiguration(array $existing, array $incoming): array
    {
        foreach ($incoming as $key => $value) {
            if ($key === 'specialized_test_suggestions' && is_array($value)) {
                $existing[$key] = $value;

                continue;
            }
            if ($key === 'tone_options' && is_array($value)) {
                $existing[$key] = $this->preserveToneOptionKeys($existing[$key] ?? [], $value);

                continue;
            }
            if (in_array($key, ['rows', 'subtests'], true) && is_array($value) && is_array($existing[$key] ?? null)) {
                $existingByKey = [];
                foreach ($existing[$key] as $existingItem) {
                    if (is_array($existingItem) && filled($existingItem['key'] ?? null)) {
                        $existingByKey[(string) $existingItem['key']] = $existingItem;
                    }
                }
                $value = array_map(function (mixed $item) use ($existingByKey): mixed {
                    if (! is_array($item) || ! filled($item['key'] ?? null) || ! isset($existingByKey[(string) $item['key']])) {
                        return $item;
                    }

                    return $this->mergeConfiguration($existingByKey[(string) $item['key']], $item);
                }, $value);
                $existing[$key] = $value;

                continue;
            }
            if (is_array($value) && is_array($existing[$key] ?? null)) {
                $existing[$key] = $this->mergeConfiguration($existing[$key], $value);

                continue;
            }
            $existing[$key] = $value;
        }

        return $existing;
    }

    /** @return array<string, string> */
    private function preserveToneOptionKeys(mixed $existing, array $incoming): array
    {
        $existingPairs = [];
        if (is_array($existing)) {
            foreach ($existing as $key => $option) {
                $label = is_array($option)
                    ? ($option['label'] ?? $option['value'] ?? $option['key'] ?? null)
                    : $option;
                if (! is_scalar($label) || trim((string) $label) === '') {
                    continue;
                }
                $existingPairs[] = [
                    'key' => is_string($key) && ! ctype_digit($key) ? $key : null,
                    'label' => (string) $label,
                ];
            }
        }

        $result = [];
        $usedExisting = [];
        foreach ($incoming as $incomingKey => $option) {
            $label = is_array($option)
                ? ($option['label'] ?? $option['value'] ?? $option['key'] ?? null)
                : $option;
            if (! is_scalar($label) || trim((string) $label) === '') {
                continue;
            }
            $label = trim((string) $label);
            $candidate = is_string($incomingKey) && ! ctype_digit($incomingKey) ? $incomingKey : null;

            foreach ($existingPairs as $index => $pair) {
                if (isset($usedExisting[$index])) {
                    continue;
                }
                if ($pair['label'] === $label || $pair['key'] === $label) {
                    $candidate ??= $pair['key'];
                    if ($pair['key'] !== null) {
                        $usedExisting[$index] = true;
                    }
                    if ($pair['key'] === $label) {
                        $label = $pair['label'];
                    }
                    break;
                }
            }

            $candidate ??= $this->toneOptionKey($label);
            $base = $candidate;
            $suffix = 2;
            while (array_key_exists($candidate, $result)) {
                $candidate = $base.'_'.$suffix;
                $suffix++;
            }
            $result[$candidate] = $label;
        }

        return $result;
    }

    private function toneOptionKey(string $label): string
    {
        return match (mb_strtolower($label, 'UTF-8')) {
            'normal', 'норма' => 'normal',
            'weakness', 'слабость' => 'weakness',
            'hypotone', 'гипотонус' => 'hypotone',
            'hypertone', 'гипертонус' => 'hypertone',
            default => 'tone_'.substr(sha1(mb_strtolower($label, 'UTF-8')), 0, 12),
        };
    }

    /**
     * @param  array<int, mixed>  $causes
     * @return list<array{id:int|null,name:string,group_name:?string,synonyms:list<string>,tooltip:?string,moderation_status:string,is_active:bool,sort_order:int,identities:list<string>}>
     */
    private function normalizeCauses(array $causes): array
    {
        $normalized = [];
        $names = [];
        foreach (array_values($causes) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['causes' => 'Проверьте справочник причин.']);
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255) {
                throw ValidationException::withMessages(['causes' => 'Укажите название причины длиной до 255 символов.']);
            }
            $id = is_numeric($raw['id'] ?? null) && (int) $raw['id'] > 0 ? (int) $raw['id'] : null;
            $synonyms = MedicalCauseDirectory::normalizeSynonyms($raw['synonyms'] ?? []);
            $identities = array_values(array_unique(array_filter([
                MedicalCauseDirectory::normalizeIdentityValue($name),
                ...array_map(static fn (string $synonym): string => MedicalCauseDirectory::normalizeIdentityValue($synonym), $synonyms),
            ])));
            if ($identities === [] || array_intersect_key(array_flip($identities), $names) !== []) {
                throw ValidationException::withMessages(['causes' => 'Названия причин и синонимы должны быть уникальны.']);
            }
            foreach ($identities as $identity) {
                $names[$identity] = true;
            }
            $moderationStatus = trim((string) ($raw['moderation_status'] ?? MedicalCauseDefinition::MODERATION_ACTIVE));
            if ($moderationStatus === 'pending') {
                $moderationStatus = MedicalCauseDefinition::MODERATION_PENDING;
            }
            if (! in_array($moderationStatus, [
                MedicalCauseDefinition::MODERATION_ACTIVE,
                MedicalCauseDefinition::MODERATION_PENDING,
                MedicalCauseDefinition::MODERATION_HIDDEN,
            ], true)) {
                throw ValidationException::withMessages(['causes' => 'Укажите корректный статус причины.']);
            }
            $isActive = filter_var($raw['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
            if ($moderationStatus === MedicalCauseDefinition::MODERATION_HIDDEN) {
                $isActive = false;
            }
            $tooltip = $raw['tooltip'] ?? null;
            if ($tooltip !== null && ! is_string($tooltip)) {
                throw ValidationException::withMessages(['causes' => 'Подсказка причины должна быть текстом.']);
            }
            $tooltip = trim((string) ($tooltip ?? ''));
            if (mb_strlen($tooltip) > 4000) {
                throw ValidationException::withMessages(['causes' => 'Подсказка причины слишком длинная.']);
            }
            $normalized[] = [
                'id' => $id,
                'name' => $name,
                'group_name' => filled($raw['group_name'] ?? null) ? trim((string) $raw['group_name']) : null,
                'synonyms' => $synonyms,
                'tooltip' => $tooltip === '' ? null : $tooltip,
                'moderation_status' => $moderationStatus,
                'is_active' => $isActive,
                'sort_order' => (int) ($raw['sort_order'] ?? $index),
                'identities' => $identities,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<int, mixed>  $tags
     * @return list<array{id:int|null,name:string,group_name:?string,is_global:bool,direction_key:?string,is_active:bool,sort_order:int}>
     */
    private function normalizeProblemTags(array $tags): array
    {
        $normalized = [];
        $names = [];
        foreach (array_values($tags) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['problem_tags' => 'Проверьте категории проблем.']);
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '' || isset($names[$name])) {
                throw ValidationException::withMessages(['problem_tags' => 'Названия категорий проблем должны быть заполнены и уникальны.']);
            }
            if (mb_strlen($name) > 255) {
                throw ValidationException::withMessages(['problem_tags' => 'Название категории слишком длинное.']);
            }
            $names[$name] = true;
            $normalized[] = [
                'id' => isset($raw['id']) && is_numeric($raw['id']) ? (int) $raw['id'] : null,
                'name' => $name,
                'group_name' => filled($raw['group_name'] ?? null) ? trim((string) $raw['group_name']) : null,
                'is_global' => (bool) ($raw['is_global'] ?? false),
                'direction_key' => $this->normalizeProblemTagDirection($raw['direction_key'] ?? null),
                'is_active' => (bool) ($raw['is_active'] ?? true),
                'sort_order' => (int) ($raw['sort_order'] ?? $index),
            ];
        }

        return $normalized;
    }

    private function normalizeProblemTagDirection(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $value = trim((string) $value);
        $directions = MedicalStage1BCatalogPreset::violationDirections();
        if (array_key_exists($value, $directions)) {
            return $value;
        }

        foreach ($directions as $key => $label) {
            if (mb_strtolower($label) === mb_strtolower($value)) {
                return $key;
            }
        }

        throw ValidationException::withMessages(['problem_tags' => 'Направление тега должно быть выбрано из шести направлений теста 35.']);
    }

    /**
     * @param  array<int, mixed>  $complaints
     * @return list<array{id:int|null,name:string,group_name:?string,synonyms:list<string>,is_active:bool,sort_order:int}>
     */
    private function normalizeComplaints(array $complaints): array
    {
        $normalized = [];
        $names = [];
        foreach (array_values($complaints) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['complaints' => 'Проверьте справочник жалоб.']);
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255 || isset($names[$name])) {
                throw ValidationException::withMessages(['complaints' => 'Названия жалоб должны быть заполнены и уникальны.']);
            }
            $names[$name] = true;
            $synonyms = preg_split('/\R/u', (string) ($raw['synonyms'] ?? '')) ?: [];
            $synonyms = array_values(array_unique(array_filter(array_map(static fn (string $value): string => trim($value), $synonyms), static fn (string $value): bool => $value !== '')));
            $normalized[] = [
                'id' => isset($raw['id']) && is_numeric($raw['id']) ? (int) $raw['id'] : null,
                'name' => $name,
                'group_name' => filled($raw['group_name'] ?? null) ? trim((string) $raw['group_name']) : null,
                'synonyms' => $synonyms,
                'is_active' => (bool) ($raw['is_active'] ?? true),
                'sort_order' => (int) ($raw['sort_order'] ?? $index),
            ];
        }

        return $normalized;
    }
}
