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
        $data = $this->sessions->handle($actor, $session, $client);
        if (! $data instanceof MedicalSessionData) {
            return null;
        }

        $marker = $this->test18Safety->snapshotForRequest(
            organizationId: $data->organizationId,
            clientId: $data->clientId,
            capability: AiCapability::ClinicalSynthesizer,
        );
        if (is_array($marker) && ($marker['active'] ?? false) === true) {
            return null;
        }

        return $this->evaluate($data);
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
