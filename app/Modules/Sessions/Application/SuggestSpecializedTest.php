<?php

namespace App\Modules\Sessions\Application;

use App\Models\User;
use App\Modules\AI\Application\Services\MedicalTest18AiSafety;
use App\Modules\AI\Domain\Enums\AiCapability;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Application\DTOs\MedicalPainData;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\Sessions\Application\DTOs\MedicalSessionData;
use App\Modules\Sessions\Application\DTOs\MedicalSessionTestData;
use App\Modules\Sessions\Application\DTOs\MedicalSpecializedTestSuggestionData;
use App\Modules\Sessions\Domain\Enums\MedicalTestType;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;

final readonly class SuggestSpecializedTest
{
    private const string TargetTestKey = 'medical_test_030';

    public function __construct(
        private GetSession $sessions,
        private MedicalTest18AiSafety $test18Safety,
        private MedicalClinicalTypeEngine $typeEngine,
    ) {}

    public function handle(User $actor, MedicalSession $session, Client $client): ?MedicalSpecializedTestSuggestionData
    {
        return $this->suggestions($actor, $session, $client)[0] ?? null;
    }

    /** @return list<MedicalSpecializedTestSuggestionData> */
    public function suggestions(User $actor, MedicalSession $session, Client $client): array
    {
        $data = $this->sessions->handle($actor, $session, $client);
        if (! $data instanceof MedicalSessionData) {
            return [];
        }

        $marker = $this->test18Safety->snapshotForRequest(
            organizationId: $data->organizationId,
            clientId: $data->clientId,
            capability: AiCapability::ClinicalSynthesizer,
        );
        if (is_array($marker) && ($marker['active'] ?? false) === true) {
            return [];
        }

        $suggestions = [];
        $legacy = $this->evaluate($data);
        if ($legacy instanceof MedicalSpecializedTestSuggestionData) {
            $suggestions[] = $legacy;
        }
        foreach ($this->evaluateConfiguredSuggestions($data) as $suggestion) {
            if (collect($suggestions)->contains(static fn (MedicalSpecializedTestSuggestionData $existing): bool => $existing->targetTestId === $suggestion->targetTestId)) {
                continue;
            }
            $suggestions[] = $suggestion;
        }

        return $suggestions;
    }

    /** @return list<MedicalSpecializedTestSuggestionData> */
    private function evaluateConfiguredSuggestions(MedicalSessionData $session): array
    {
        $directionTest = MedicalTestDefinition::query()
            ->where('organization_id', $session->organizationId)
            ->where('key', 'medical_test_035')
            ->where('is_active', true)
            ->first();
        if (! $directionTest instanceof MedicalTestDefinition) {
            return [];
        }

        $rules = $directionTest->catalogConfiguration()['specialized_test_suggestions'] ?? [];
        if (! is_array($rules) || $rules === []) {
            return [];
        }

        $sourceKeys = [];
        $targetKeys = [];
        foreach ($rules as $rule) {
            if (! is_array($rule) || ($rule['enabled'] ?? false) !== true) {
                continue;
            }
            $sourceKey = trim((string) ($rule['source_test_key'] ?? ''));
            $targetKey = trim((string) ($rule['target_test_key'] ?? ''));
            if ($sourceKey !== '') {
                $sourceKeys[] = $sourceKey;
            }
            if ($targetKey !== '') {
                $targetKeys[] = $targetKey;
            }
        }
        $keys = array_values(array_unique([...$sourceKeys, ...$targetKeys]));
        if ($keys === []) {
            return [];
        }
        $definitions = MedicalTestDefinition::query()
            ->where('organization_id', $session->organizationId)
            ->where('is_active', true)
            ->whereIn('key', $keys)
            ->get()
            ->keyBy('key');
        $results = collect($session->testResults)->keyBy(static fn (MedicalSessionTestData $test): int => $test->testId);
        $addedTestIds = $results->keys()->map(static fn (mixed $id): int => (int) $id)->all();
        $sessionTagIds = $this->sessionTagIds($session);
        $suggestions = [];
        $suggestedTargetIds = [];
        foreach ($rules as $rule) {
            if (! is_array($rule) || ($rule['enabled'] ?? false) !== true) {
                continue;
            }
            $sourceKey = trim((string) ($rule['source_test_key'] ?? ''));
            $targetKey = trim((string) ($rule['target_test_key'] ?? ''));
            $source = $definitions->get($sourceKey);
            $target = $definitions->get($targetKey);
            if (! $source instanceof MedicalTestDefinition || ! $target instanceof MedicalTestDefinition) {
                continue;
            }
            if (in_array((int) $target->getKey(), $addedTestIds, true)) {
                continue;
            }
            if (in_array((int) $target->getKey(), $suggestedTargetIds, true)) {
                continue;
            }
            $sourceResult = $results->first(function (MedicalSessionTestData $result) use ($source): bool {
                return $result->testId === (int) $source->getKey();
            });
            if (! $sourceResult instanceof MedicalSessionTestData || ! $this->conditionMatches($rule, $sourceResult, $sessionTagIds)) {
                continue;
            }
            $suggestions[] = new MedicalSpecializedTestSuggestionData(
                targetTestId: (int) $target->getKey(),
                targetTestName: (string) $target->name,
                energySourceName: '',
                energyValue: 0,
                energyThreshold: 0,
                energyPhase: '',
                hypotoniaSourceNames: [],
                hypotoniaPhase: '',
                problemTagName: '',
                reason: $this->conditionDescription($rule, $source),
            );
            $suggestedTargetIds[] = (int) $target->getKey();
        }

        return $suggestions;
    }

    /** @param array<string,mixed> $rule */
    private function conditionMatches(array $rule, MedicalSessionTestData $sourceResult, array $sessionTagIds): bool
    {
        $condition = (string) ($rule['condition_type'] ?? '');
        $tagIds = $this->positiveIds($rule['tag_ids'] ?? []);
        $structured = is_array($sourceResult->structuredPayload) ? $sourceResult->structuredPayload : [];
        return match ($condition) {
            'test_35_direction' => $this->hasDirection($structured, (string) ($rule['direction_key'] ?? '')),
            'test_35_direction_tag' => $this->hasDirection($structured, (string) ($rule['direction_key'] ?? ''))
                && array_intersect($tagIds, $sessionTagIds) !== [],
            'test_tag' => array_intersect($tagIds, $this->structuredTagIds($structured, false)) !== [],
            'nested_tag' => $this->hasNestedTag($structured, $tagIds, $rule['source_scope_key'] ?? null),
            'entity_records' => $this->hasEntityRecords($structured, $rule['source_scope_key'] ?? null),
            'violation_type' => $this->hasViolationType($structured, (string) ($rule['violation_type_key'] ?? '')),
            default => false,
        };
    }

    /** @param array<string,mixed> $structured */
    private function hasDirection(array $structured, string $directionKey): bool
    {
        if ($directionKey === '') {
            return false;
        }
        foreach ([$structured['before'] ?? null, $structured['after'] ?? null] as $phase) {
            if (! is_array($phase)) {
                continue;
            }
            foreach (is_array($phase['rows'] ?? null) ? $phase['rows'] : [] as $row) {
                if (is_array($row)
                    && (string) ($row['key'] ?? '') === $directionKey
                    && in_array(mb_strtolower(trim((string) ($row['answer'] ?? '')), 'UTF-8'), ['yes', 'да'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string,mixed> $structured */
    private function hasNestedTag(array $structured, array $tagIds, mixed $scopeKey): bool
    {
        if ($tagIds === []) {
            return false;
        }
        $scopeKey = $scopeKey === null || $scopeKey === '' ? null : trim((string) $scopeKey);
        foreach ([$structured['before'] ?? null, $structured['after'] ?? null] as $phase) {
            if (! is_array($phase)) {
                continue;
            }
            if ($scopeKey === null) {
                if (array_intersect($tagIds, $this->structuredTagIds($phase, true)) !== []) {
                    return true;
                }

                continue;
            }
            if ($this->scopeContainsTags($phase, $scopeKey, $tagIds)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $value */
    private function scopeContainsTags(array $value, string $scopeKey, array $tagIds): bool
    {
        foreach ($value as $key => $child) {
            if (! is_array($child)) {
                continue;
            }
            if ((string) ($child['key'] ?? '') === $scopeKey
                && array_intersect($tagIds, $this->structuredTagIds($child, true)) !== []) {
                return true;
            }
            if ($this->scopeContainsTags($child, $scopeKey, $tagIds)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $structured */
    private function hasEntityRecords(array $structured, mixed $scopeKey): bool
    {
        $scopeKey = $scopeKey === null || $scopeKey === '' ? null : trim((string) $scopeKey);
        if ($scopeKey === null) {
            return $this->containsNonEmptyList($structured, 'entity_records');
        }
        return $this->scopeContainsList($structured, $scopeKey, 'entity_records');
    }

    /** @param array<string,mixed> $structured */
    private function hasViolationType(array $structured, string $expected): bool
    {
        $expected = $this->canonicalViolationTypeKey($expected);
        if ($expected === null) {
            return false;
        }
        $values = [$structured['violation_type'] ?? null];
        foreach ([$structured['before'] ?? null, $structured['after'] ?? null] as $phase) {
            if (is_array($phase)) {
                $values[] = $phase['violation_type'] ?? null;
            }
        }
        foreach ($values as $value) {
            if ($this->canonicalViolationTypeKey($value) === $expected) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $value */
    private function containsNonEmptyList(array $value, string $field): bool
    {
        if (is_array($value[$field] ?? null) && $value[$field] !== []) {
            return true;
        }
        foreach ($value as $child) {
            if (is_array($child) && $this->containsNonEmptyList($child, $field)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $value */
    private function scopeContainsList(array $value, string $scopeKey, string $field): bool
    {
        foreach ($value as $child) {
            if (! is_array($child)) {
                continue;
            }
            if ((string) ($child['key'] ?? '') === $scopeKey
                && is_array($child[$field] ?? null)
                && $child[$field] !== []) {
                return true;
            }
            if ($this->scopeContainsList($child, $scopeKey, $field)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private function sessionTagIds(MedicalSessionData $session): array
    {
        $ids = [];
        foreach ($session->testResults as $result) {
            $ids = [...$ids, ...$this->structuredTagIds(is_array($result->structuredPayload) ? $result->structuredPayload : [], true)];
        }

        return array_values(array_unique($ids));
    }

    /** @param array<string,mixed> $structured
     * @return list<int>
     */
    private function structuredTagIds(array $structured, bool $includeNested): array
    {
        $ids = [];
        foreach (['tag_ids', 'global_tag_ids', 'selected_tag_ids'] as $key) {
            foreach (is_array($structured[$key] ?? null) ? $structured[$key] : [] as $id) {
                if (is_numeric($id) && (int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
        }
        if ($includeNested) {
            $walk = function (mixed $value) use (&$walk, &$ids): void {
                if (! is_array($value)) {
                    return;
                }
                foreach (is_array($value['tag_keys'] ?? null) ? $value['tag_keys'] : [] as $id) {
                    if (is_numeric($id) && (int) $id > 0) {
                        $ids[] = (int) $id;
                    }
                }
                foreach ($value as $child) {
                    if (is_array($child)) {
                        $walk($child);
                    }
                }
            };
            $walk($structured);
        }

        return array_values(array_unique($ids));
    }

    /** @param array<string,mixed> $rule */
    private function conditionDescription(array $rule, MedicalTestDefinition $source): string
    {
        $condition = (string) ($rule['condition_type'] ?? '');
        $directions = MedicalStage1BCatalogPreset::violationDirections();
        return match ($condition) {
            'test_35_direction', 'test_35_direction_tag' => 'отмечено направление «'.($directions[(string) ($rule['direction_key'] ?? '')] ?? 'теста 35').'» в тесте 35'.($condition === 'test_35_direction_tag' ? ' и настроенный тег сеанса' : ''),
            'test_tag' => 'отмечен настроенный тег в тесте «'.$source->name.'»',
            'nested_tag' => 'отмечен настроенный тег в области теста «'.$source->name.'»',
            'entity_records' => 'в тесте «'.$source->name.'» сохранена запись сущности',
            'violation_type' => 'в тесте «'.$source->name.'» выбран настроенный тип нарушения',
            default => 'выполнено настроенное условие',
        };
    }

    private function canonicalViolationTypeKey(mixed $value): ?string
    {
        $value = mb_strtolower(trim((string) $value), 'UTF-8');
        return match ($value) {
            'mechanical', 'механическое' => 'mechanical',
            'informational', 'информационное' => 'informational',
            default => null,
        };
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

    private function evaluate(MedicalSessionData $session): ?MedicalSpecializedTestSuggestionData
    {
        $organizationId = $session->organizationId;
        $target = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('key', self::TargetTestKey)
            ->where('is_active', true)
            ->first();
        if (! $target instanceof MedicalTestDefinition) {
            return null;
        }

        $policy = $target->catalogConfiguration()['specialized_test_suggestion'] ?? null;
        if (! is_array($policy) || ($policy['enabled'] ?? false) !== true) {
            return null;
        }

        $energyKey = is_string($policy['energy_source_test_key'] ?? null)
            ? trim($policy['energy_source_test_key'])
            : '';
        $energyPhase = is_string($policy['energy_phase'] ?? null)
            ? trim($policy['energy_phase'])
            : '';
        $threshold = $policy['energy_threshold'] ?? null;
        $hypotoniaKeys = $this->stringList($policy['hypotonia_source_test_keys'] ?? null);
        $requiredRowKeys = $this->stringList($policy['hypotonia_required_row_keys'] ?? null);
        $hypotoniaPhase = is_string($policy['hypotonia_phase'] ?? null)
            ? trim($policy['hypotonia_phase'])
            : '';
        $problemTagId = is_numeric($policy['problem_tag_id'] ?? null) ? (int) $policy['problem_tag_id'] : 0;

        if ($energyKey === ''
            || ! in_array($energyPhase, ['before', 'after'], true)
            || ! is_numeric($threshold)
            || (float) $threshold < 0
            || (float) $threshold > 1000
            || $hypotoniaKeys === []
            || $requiredRowKeys === []
            || ! in_array($hypotoniaPhase, ['before', 'after'], true)
            || $problemTagId < 1
        ) {
            return null;
        }

        $tag = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->whereKey($problemTagId)
            ->where('is_active', true)
            ->first(['id', 'name']);
        if (! $tag instanceof MedicalProblemTag) {
            return null;
        }

        $keys = array_values(array_unique([$energyKey, ...$hypotoniaKeys]));
        $definitions = MedicalTestDefinition::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('key', $keys)
            ->get()
            ->keyBy('key');
        $energyDefinition = $definitions->get($energyKey);
        if (! $energyDefinition instanceof MedicalTestDefinition || $energyDefinition->type() !== MedicalTestType::T12) {
            return null;
        }

        $hypotoniaDefinitions = [];
        foreach ($hypotoniaKeys as $key) {
            $definition = $definitions->get($key);
            if (! $definition instanceof MedicalTestDefinition || ! in_array($definition->type(), [MedicalTestType::T1, MedicalTestType::T8], true)) {
                return null;
            }
            $hypotoniaDefinitions[] = $definition;
        }

        $results = collect($session->testResults)->keyBy(static fn (MedicalSessionTestData $test): int => $test->testId);
        if ($results->has((int) $target->getKey())) {
            return null;
        }

        $energyResult = $results->get((int) $energyDefinition->getKey());
        if (! $energyResult instanceof MedicalSessionTestData) {
            return null;
        }
        if (! $this->isCompatibleResult($energyResult, $energyDefinition)) {
            return null;
        }
        $energyPhaseData = $this->phase($energyResult->structuredPayload, $energyPhase);
        $energyValue = $this->singleEnergyValue($energyPhaseData);
        $energyType = $energyDefinition->type();
        if ($energyValue === null) {
            return null;
        }
        $energyConfiguration = $energyDefinition->catalogConfiguration();
        $energyRules = is_array($energyConfiguration['rules'] ?? null) ? $energyConfiguration['rules'] : [];
        $energyConfiguration['rules'] = [...$energyRules, 'energy_threshold' => (float) $threshold];
        $energyEvaluation = $this->typeEngine->evaluate(
            type: $energyType,
            configuration: $energyConfiguration,
            before: $energyPhase === 'before' ? $energyPhaseData : null,
            after: $energyPhase === 'after' ? $energyPhaseData : null,
        );
        $energyViolationKeys = $energyPhase === 'before'
            ? $energyEvaluation->beforeViolationKeys
            : $energyEvaluation->afterViolationKeys;
        $hasLowEnergy = collect($energyViolationKeys)->contains(
            static fn (string $key): bool => $key === 'energy' || str_starts_with($key, 'energy:'),
        );
        if ($energyEvaluation->failClosed || ! $hasLowEnergy) {
            return null;
        }

        foreach ($hypotoniaKeys as $index => $key) {
            $definition = $hypotoniaDefinitions[$index] ?? null;
            if (! $definition instanceof MedicalTestDefinition) {
                return null;
            }
            $result = $results->get((int) $definition->getKey());
            if (! $result instanceof MedicalSessionTestData) {
                return null;
            }
            if (! $this->isCompatibleResult($result, $definition)) {
                return null;
            }
            $configuration = $definition->catalogConfiguration();
            $hypotoniaCriterion = $this->configuredHypotoniaCriterion($configuration);
            if ($hypotoniaCriterion === null
                || ! in_array($hypotoniaCriterion, $this->configuredToneValues($configuration), true)
            ) {
                return null;
            }
            $requiredRows = $this->requiredRowsForSource($requiredRowKeys, $key);
            if ($requiredRows === [] || ! $this->isTotalHypotonia(
                $this->phase($result->structuredPayload, $hypotoniaPhase),
                $hypotoniaCriterion,
                $requiredRows,
            )) {
                return null;
            }
        }

        if (! collect($session->pains)->contains(
            static fn (MedicalPainData $pain): bool => in_array($problemTagId, $pain->tagIds, true),
        )) {
            return null;
        }

        return new MedicalSpecializedTestSuggestionData(
            targetTestId: (int) $target->getKey(),
            targetTestName: (string) $target->name,
            energySourceName: (string) $energyDefinition->name,
            energyValue: $this->number($energyValue),
            energyThreshold: $this->number((float) $threshold),
            energyPhase: $energyPhase,
            hypotoniaSourceNames: array_map(static fn (MedicalTestDefinition $definition): string => (string) $definition->name, $hypotoniaDefinitions),
            hypotoniaPhase: $hypotoniaPhase,
            problemTagName: (string) $tag->name,
        );
    }

    /**
     * @param  array<string, mixed>|null  $structured
     * @return array<string, mixed>|null
     */
    private function phase(?array $structured, string $phase): ?array
    {
        $value = is_array($structured) ? ($structured[$phase] ?? null) : null;

        return is_array($value) ? $value : null;
    }

    /** @param array<string, mixed>|null $phase */
    private function singleEnergyValue(?array $phase): int|float|null
    {
        if ($phase === null) {
            return null;
        }

        $sources = [$phase];
        foreach (is_array($phase['subtests'] ?? null) ? $phase['subtests'] : [] as $subtest) {
            if (is_array($subtest) && ($subtest['enabled'] ?? true) !== false) {
                $sources[] = $subtest;
            }
        }

        $values = [];
        foreach ($sources as $source) {
            if (array_key_exists('energy', $source) && is_numeric($source['energy'])) {
                $values[] = (float) $source['energy'];
            }
        }
        if (count($values) !== 1 || ! is_finite($values[0])) {
            return null;
        }

        return $this->number($values[0]);
    }

    private function isCompatibleResult(MedicalSessionTestData $result, MedicalTestDefinition $definition): bool
    {
        $configuration = $definition->catalogConfiguration();
        $version = $configuration['version'] ?? null;
        $payload = $result->structuredPayload;

        return is_int($version)
            && $version > 0
            && is_array($payload)
            && is_int($payload['version'] ?? null)
            && $payload['version'] === $version
            && ($payload['type'] ?? null) === $definition->type()?->value;
    }

    /** @param array<string, mixed>|null $phase
     * @param  list<string>  $requiredRows
     */
    private function isTotalHypotonia(?array $phase, string $hypotoniaCriterion, array $requiredRows): bool
    {
        if ($phase === null || $requiredRows === []) {
            return false;
        }

        $rows = $this->phaseRows($phase);
        if ($rows === null) {
            return false;
        }

        foreach ($requiredRows as $rowKey) {
            $row = $rows[$rowKey] ?? null;
            if (! is_array($row)
                || ! is_string($row['tone'] ?? null)
                || mb_strtolower(trim($row['tone']), 'UTF-8') !== $hypotoniaCriterion
            ) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $configuration */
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

    /** @param array<string, mixed> $configuration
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

    /** @param list<string> $requiredRowKeys
     * @return list<string>
     */
    private function requiredRowsForSource(array $requiredRowKeys, string $sourceKey): array
    {
        $rows = [];
        foreach ($requiredRowKeys as $entry) {
            $parts = explode('|', $entry, 2);
            if (count($parts) !== 2 || trim($parts[0]) !== $sourceKey || trim($parts[1]) === '') {
                continue;
            }
            $rows[] = trim($parts[1]);
        }

        return array_values(array_unique($rows));
    }

    /** @param array<string, mixed> $phase
     * @return array<string, array<string, mixed>>|null
     */
    private function phaseRows(array $phase): ?array
    {
        $rows = [];
        $valid = true;
        $add = static function (mixed $value, string $prefix = '') use (&$rows, &$valid): void {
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
                if (array_key_exists($identifier, $rows)) {
                    $valid = false;

                    continue;
                }
                $rows[$identifier] = $row;
            }
        };
        $add($phase['rows'] ?? []);
        foreach (is_array($phase['subtests'] ?? null) ? $phase['subtests'] : [] as $subtest) {
            if (! is_array($subtest) || ($subtest['enabled'] ?? true) === false) {
                continue;
            }
            $subtestKey = trim((string) ($subtest['key'] ?? ''));
            if ($subtestKey === '') {
                continue;
            }
            $add($subtest['rows'] ?? [], $subtestKey);
            $add($subtest['provoking_points'] ?? [], $subtestKey);
        }

        return $valid ? $rows : null;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $item): string => trim((string) $item), $value),
            static fn (string $item): bool => $item !== '',
        )));
    }

    private function number(float $value): int|float
    {
        return fmod($value, 1.0) === 0.0 ? (int) $value : $value;
    }
}
