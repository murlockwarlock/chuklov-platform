<?php

namespace App\Filament\Resources\Clients\Resources\Sessions\Schemas;

use App\Filament\Pages\MedicalClinicalCatalogConfiguration;
use App\Filament\Forms\Components\CompactToggleButtons;
use App\Filament\Resources\Clients\Resources\Sessions\Pages\EditMedicalSession;
use App\Filament\Resources\Clients\Resources\Sessions\MedicalSessionResource;
use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Sessions\Application\ApplyMedicalCauseToTests;
use App\Modules\Sessions\Application\DTOs\MedicalSpecializedTestSuggestionData;
use App\Modules\Sessions\Application\MedicalCauseDirectory;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalClinicalTypeEngine;
use App\Modules\Sessions\Application\MedicalSessionAuthorization;
use App\Modules\Sessions\Application\MedicalSessionTestReader;
use App\Modules\Sessions\Application\MedicalSessionTestHistoryReader;
use App\Modules\Sessions\Application\MedicalSessionTagSelection;
use App\Modules\Sessions\Application\DTOs\MedicalSessionData;
use App\Modules\Sessions\Application\SaveMedicalCauseDefinition;
use App\Modules\Sessions\Domain\Enums\MedicalTestType;
use App\Modules\Sessions\Domain\Models\MedicalCauseDefinition;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

final class ClinicalTestProtocol
{
    /**
     * @param  array<int, mixed>  $previousResults
     * @return list<array<string, mixed>>
     */
    public static function defaultState(array $previousResults = []): array
    {
        $testIds = app(MedicalClinicalCatalog::class)->defaultSessionTestIds(app(OrganizationContext::class)->id());

        return self::stateFor(
            array_map(static fn (int $testId): array => ['test_id' => $testId], $testIds),
            $previousResults,
        );
    }

    /** @param array<int, mixed> $results
     * @param  array<int, mixed>  $previousResults
     * @return list<array<string, mixed>>
     */
    public static function stateFor(array $results, array $previousResults = []): array
    {
        $currentById = collect($results)
            ->filter(static fn (mixed $result): bool => is_array($result))
            ->keyBy(static fn (array $result): int => (int) ($result['test_id'] ?? 0));
        foreach ($previousResults as $previous) {
            if (! is_array($previous)) {
                continue;
            }
            $testId = (int) ($previous['test_id'] ?? 0);
            if ($testId < 1) {
                continue;
            }
            if ($currentById->has($testId)) {
                $current = $currentById->get($testId);
                if (is_array($current) && filled($previous['previous_after'] ?? null)) {
                    $current['previous_after'] = (string) $previous['previous_after'];
                    $current['review_again'] = true;
                    $current['priority'] = (bool) ($current['priority'] ?? false) || (bool) ($previous['priority'] ?? false);
                    if (($current['priority_regions'] ?? []) === [] && is_array($previous['priority_regions'] ?? null)) {
                        $current['priority_regions'] = array_values($previous['priority_regions']);
                    }
                    $currentById->put($testId, $current);
                }

                continue;
            }
            $currentById->put($testId, [
                'test_id' => $testId,
                'previous_after' => $previous['previous_after'] ?? null,
                'review_again' => true,
                'priority' => (bool) ($previous['priority'] ?? false),
                'priority_regions' => is_array($previous['priority_regions'] ?? null) ? array_values($previous['priority_regions']) : [],
            ]);
        }
        $results = $currentById->values()->all();
        /** @var list<array<string, mixed>> $results */
        $selected = collect($results)
            ->map(static fn (array $result): int => (int) ($result['test_id'] ?? 0))
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
        $existing = collect($results)
            ->keyBy(static fn (array $result): int => (int) ($result['test_id'] ?? 0));

        return array_values(app(MedicalClinicalCatalog::class)
            ->testProtocolRows(app(OrganizationContext::class)->id(), $selected)
            ->values()
            ->map(static function (MedicalTestDefinition $test, int $position) use ($existing): array {
                $testId = (int) $test->getKey();
                $result = $existing->get($testId, []);
                $type = $test->type();
                $label = self::testDisplayLabel($test, $position + 1);

                if (! $type instanceof MedicalTestType) {
                    return [
                        'test_id' => $testId,
                        'test_label' => $label,
                        'before_value_id' => $result['before_value_id'] ?? null,
                        'after_value_id' => $result['after_value_id'] ?? null,
                        'before_abnormal' => (bool) ($result['before_abnormal'] ?? false),
                        'after_abnormal' => (bool) ($result['after_abnormal'] ?? false),
                        'cause_ids' => is_array($result['cause_ids'] ?? null) ? array_values($result['cause_ids']) : [],
                    ];
                }

                $structured = self::structuredStateForForm($test, $result['structured'] ?? null);
                $structured = self::normalizeTagFields($test, $structured);
                $structured['global_tag_search_ids'] = self::positiveIds($structured['global_tag_ids'] ?? []);
                $structured['review_again'] = (bool) ($result['review_again'] ?? $structured['review_again'] ?? false);
                $tagSelection = [
                    'tag_ids' => self::positiveIds($structured['tag_ids'] ?? []),
                    'global_tag_ids' => self::positiveIds($structured['global_tag_ids'] ?? []),
                    'global_tag_search_ids' => self::positiveIds($structured['global_tag_ids'] ?? []),
                ];

                return [
                    'test_id' => $testId,
                    'test_label' => $label,
                    'before_value_id' => $result['before_value_id'] ?? null,
                    'after_value_id' => $result['after_value_id'] ?? null,
                    'before_abnormal' => (bool) ($result['before_abnormal'] ?? false),
                    'after_abnormal' => (bool) ($result['after_abnormal'] ?? false),
                    'structured' => $structured,
                    'tag_selection' => $tagSelection,
                    'review_again' => (bool) $structured['review_again'],
                    'previous_after' => $result['previous_after'] ?? null,
                    'cause_ids' => is_array($result['cause_ids'] ?? null) ? array_values($result['cause_ids']) : [],
                    'priority' => (bool) ($result['priority'] ?? false),
                    'priority_regions' => is_array($result['priority_regions'] ?? null) ? array_values($result['priority_regions']) : [],
                ];
            })
            ->values()
            ->all());
    }

    /** @return list<array<string, mixed>> */
    public static function fullStateForSession(MedicalSessionData $session, MedicalSession $model, Client $client): array
    {
        $results = array_map(static fn ($test): array => [
            'test_id' => $test->testId,
            'before_value_id' => $test->beforeValueId,
            'after_value_id' => $test->afterValueId,
            'before_abnormal' => $test->beforeAbnormal,
            'after_abnormal' => $test->afterAbnormal,
            'cause_ids' => array_map(static fn (array $cause): int => $cause['id'], $test->causes),
            'structured' => $test->structuredPayload,
            'before_violation_count' => $test->beforeViolationCount,
            'after_violation_count' => $test->afterViolationCount,
            'review_again' => $test->reviewAgain,
            'priority' => $test->priority,
            'priority_regions' => $test->priorityRegions,
            'stabilized' => $test->stabilized,
            'complex_case' => $test->complexCase,
            'new_cause_ids' => $test->newCauseIds,
        ], $session->testResults);

        return self::stateFor(
            $results,
            app(MedicalSessionTestHistoryReader::class)->previousForClient(
                $client,
                $model->occurred_at,
                (int) $model->getKey(),
            ),
        );
    }

    /** @return list<array<string, mixed>> */
    public static function summaryStateForSession(MedicalSessionData $session, MedicalSession $model, Client $client): array
    {
        $current = [];
        foreach ($session->testResults as $test) {
            $current[] = [
                'test_id' => $test->testId,
                'before_value_id' => $test->beforeValueId,
                'after_value_id' => $test->afterValueId,
                'before_abnormal' => $test->beforeAbnormal,
                'after_abnormal' => $test->afterAbnormal,
                'cause_ids' => array_map(static fn (array $cause): int => $cause['id'], $test->causes),
                'structured' => $test->structuredPayload,
                'before_violation_count' => $test->beforeViolationCount,
                'after_violation_count' => $test->afterViolationCount,
                'review_again' => $test->reviewAgain,
                'priority' => $test->priority,
                'priority_regions' => $test->priorityRegions,
                'stabilized' => $test->stabilized,
                'complex_case' => $test->complexCase,
                'new_cause_ids' => $test->newCauseIds,
            ];
        }

        $previous = app(MedicalSessionTestHistoryReader::class)->previousForClient(
            $client,
            $model->occurred_at,
            (int) $model->getKey(),
        );
        $byId = collect($current)->keyBy(static fn (array $row): int => (int) ($row['test_id'] ?? 0));
        foreach ($previous as $history) {
            $testId = (int) ($history['test_id'] ?? 0);
            if ($testId < 1) {
                continue;
            }
            $existing = $byId->get($testId);
            if (is_array($existing)) {
                if (filled($history['previous_after'] ?? null)) {
                    $existing['previous_after'] = (string) $history['previous_after'];
                    $existing['review_again'] = true;
                    $existing['priority'] = (bool) ($existing['priority'] ?? false) || (bool) ($history['priority'] ?? false);
                    if (($existing['priority_regions'] ?? []) === [] && is_array($history['priority_regions'] ?? null)) {
                        $existing['priority_regions'] = array_values($history['priority_regions']);
                    }
                }
                $byId->put($testId, $existing);

                continue;
            }
            $byId->put($testId, [
                'test_id' => $testId,
                'previous_after' => $history['previous_after'] ?? null,
                'review_again' => true,
                'priority' => (bool) ($history['priority'] ?? false),
                'priority_regions' => is_array($history['priority_regions'] ?? null) ? array_values($history['priority_regions']) : [],
            ]);
        }

        $definitions = app(MedicalClinicalCatalog::class)->testSummaryRows(
            (int) $model->organization_id,
            $byId->keys()->map(static fn (mixed $id): int => (int) $id)->all(),
        );
        $typeEngine = app(MedicalClinicalTypeEngine::class);
        $tagSelection = app(MedicalSessionTagSelection::class);
        $rows = [];

        foreach ($definitions->values() as $position => $definition) {
            $testId = (int) $definition->getKey();
            $raw = $byId->get($testId);
            if (! is_array($raw)) {
                continue;
            }
            $structured = is_array($raw['structured'] ?? null) ? $raw['structured'] : [];
            $structured = $tagSelection->normalize($definition, $structured, (int) $model->organization_id);
            $structured['global_tag_search_ids'] = self::positiveIds($structured['global_tag_ids'] ?? []);
            $sources = MedicalSessionTagSelection::sources($structured);
            $causeIds = self::positiveIds(array_merge(
                is_array($raw['cause_ids'] ?? null) ? $raw['cause_ids'] : [],
                is_array($structured['cause_ids'] ?? null) ? $structured['cause_ids'] : [],
            ));
            $summary = self::summaryCounts($definition, $raw, $structured, $typeEngine);
            $label = self::testDisplayLabel($definition, $position + 1);

            $rows[] = [
                'test_id' => $testId,
                'test_label' => $label,
                'before_value_id' => $raw['before_value_id'] ?? null,
                'after_value_id' => $raw['after_value_id'] ?? null,
                'before_abnormal' => array_key_exists('before_abnormal', $raw) ? (bool) $raw['before_abnormal'] : false,
                'after_abnormal' => array_key_exists('after_abnormal', $raw) ? (bool) $raw['after_abnormal'] : false,
                'cause_ids' => $causeIds,
                'tag_selection' => [
                    'tag_ids' => self::positiveIds($structured['tag_ids'] ?? []),
                    'global_tag_ids' => self::positiveIds($structured['global_tag_ids'] ?? []),
                    'global_tag_search_ids' => self::positiveIds($structured['global_tag_ids'] ?? []),
                ],
                'nested_tag_ids' => $sources['nested'],
                'primary_tag_ids' => $sources['primary'],
                'review_again' => (bool) ($raw['review_again'] ?? false),
                'previous_after' => $raw['previous_after'] ?? null,
                'priority' => (bool) ($raw['priority'] ?? false),
                'priority_regions' => is_array($raw['priority_regions'] ?? null) ? array_values($raw['priority_regions']) : [],
                'status_label' => self::measurementSummary($structured, (bool) ($raw['review_again'] ?? false)),
                'summary' => [
                    ...$summary,
                    'cause_ids' => $causeIds,
                    'has_before' => self::phaseHasEvidence($structured['before'] ?? null)
                        || ($raw['before_value_id'] ?? null) !== null,
                    'has_after' => self::phaseHasEvidence($structured['after'] ?? null)
                        || ($raw['after_value_id'] ?? null) !== null,
                ],
                'summary_only' => true,
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public static function editorStateFor(User $actor, MedicalSession $session, Client $client, int $testId): array
    {
        if ($testId < 1) {
            return [];
        }

        app(MedicalSessionAuthorization::class)->authorizeManageSession($actor, $session, $client);
        $test = app(MedicalSessionTestReader::class)->test($session, $testId);
        $previous = array_values(array_filter(
            app(MedicalSessionTestHistoryReader::class)->previousForTest($client, $session->occurred_at, (int) $session->getKey(), $testId),
            static fn (array $item): bool => (int) ($item['test_id'] ?? 0) === $testId,
        ));
        $results = $test === null ? [['test_id' => $testId]] : [[
            'test_id' => $test->testId,
            'before_value_id' => $test->beforeValueId,
            'after_value_id' => $test->afterValueId,
            'before_abnormal' => $test->beforeAbnormal,
            'after_abnormal' => $test->afterAbnormal,
            'cause_ids' => array_map(static fn (array $cause): int => $cause['id'], $test->causes),
            'structured' => $test->structuredPayload,
            'before_violation_count' => $test->beforeViolationCount,
            'after_violation_count' => $test->afterViolationCount,
            'review_again' => $test->reviewAgain,
            'priority' => $test->priority,
            'priority_regions' => $test->priorityRegions,
            'stabilized' => $test->stabilized,
            'complex_case' => $test->complexCase,
            'new_cause_ids' => $test->newCauseIds,
        ]];

        return self::stateFor($results, $previous)[0] ?? [];
    }

    /**
     * @param  array<int, mixed>  $results
     * @param  array<int, mixed>  $previousResults
     * @return list<array<string, mixed>>
     */
    public static function summaryStateFor(array $results, array $previousResults = []): array
    {
        $rawById = collect($results)
            ->filter(static fn (mixed $result): bool => is_array($result))
            ->keyBy(static fn (array $result): int => (int) ($result['test_id'] ?? 0));
        foreach ($previousResults as $previous) {
            if (! is_array($previous)) {
                continue;
            }
            $testId = (int) ($previous['test_id'] ?? 0);
            if ($testId < 1) {
                continue;
            }
            $current = $rawById->get($testId);
            if (is_array($current)) {
                if (filled($previous['previous_after'] ?? null)) {
                    $current['previous_after'] = (string) $previous['previous_after'];
                    $current['review_again'] = true;
                    $current['priority'] = (bool) ($current['priority'] ?? false) || (bool) ($previous['priority'] ?? false);
                    if (($current['priority_regions'] ?? []) === [] && is_array($previous['priority_regions'] ?? null)) {
                        $current['priority_regions'] = array_values($previous['priority_regions']);
                    }
                }
                $rawById->put($testId, $current);

                continue;
            }
            $rawById->put($testId, [
                'test_id' => $testId,
                'previous_after' => $previous['previous_after'] ?? null,
                'review_again' => true,
                'priority' => (bool) ($previous['priority'] ?? false),
                'priority_regions' => is_array($previous['priority_regions'] ?? null) ? array_values($previous['priority_regions']) : [],
            ]);
        }

        $definitions = app(MedicalClinicalCatalog::class)
            ->testSummaryRows(
                app(OrganizationContext::class)->id(),
                $rawById->keys()->map(static fn (mixed $id): int => (int) $id)->all(),
            );
        $typeEngine = app(MedicalClinicalTypeEngine::class);
        $tagSelection = app(MedicalSessionTagSelection::class);
        $rows = [];

        foreach ($definitions->values() as $position => $definition) {
            $testId = (int) $definition->getKey();
            $raw = $rawById->get($testId, []);
            if (! is_array($raw)) {
                continue;
            }
            $structured = is_array($raw['structured'] ?? null) ? $raw['structured'] : [];
            $selection = is_array($raw['tag_selection'] ?? null) ? $raw['tag_selection'] : [];
            if (! array_key_exists('tag_ids', $structured) && array_key_exists('tag_ids', $selection)) {
                $structured['tag_ids'] = $selection['tag_ids'];
            }
            if (! array_key_exists('global_tag_ids', $structured) && array_key_exists('global_tag_ids', $selection)) {
                $structured['global_tag_ids'] = $selection['global_tag_ids'];
            }
            $structured = $tagSelection->normalize($definition, $structured, app(OrganizationContext::class)->id());
            $structured['global_tag_search_ids'] = self::positiveIds($structured['global_tag_ids'] ?? []);
            $sources = MedicalSessionTagSelection::sources($structured);
            $causeIds = self::positiveIds(array_merge(
                is_array($raw['cause_ids'] ?? null) ? $raw['cause_ids'] : [],
                is_array($structured['cause_ids'] ?? null) ? $structured['cause_ids'] : [],
            ));
            $summary = self::summaryCounts($definition, $raw, $structured, $typeEngine);
            $label = self::testDisplayLabel($definition, $position + 1);

            $rows[] = [
                'test_id' => $testId,
                'test_label' => $label,
                'before_value_id' => $raw['before_value_id'] ?? null,
                'after_value_id' => $raw['after_value_id'] ?? null,
                'before_abnormal' => array_key_exists('before_abnormal', $raw) ? (bool) $raw['before_abnormal'] : false,
                'after_abnormal' => array_key_exists('after_abnormal', $raw) ? (bool) $raw['after_abnormal'] : false,
                'cause_ids' => $causeIds,
                'tag_selection' => [
                    'tag_ids' => self::positiveIds($structured['tag_ids'] ?? ($selection['tag_ids'] ?? [])),
                    'global_tag_ids' => self::positiveIds($structured['global_tag_ids'] ?? ($selection['global_tag_ids'] ?? [])),
                    'global_tag_search_ids' => self::positiveIds($structured['global_tag_ids'] ?? ($selection['global_tag_ids'] ?? [])),
                ],
                'nested_tag_ids' => $sources['nested'],
                'primary_tag_ids' => $sources['primary'],
                'review_again' => (bool) ($raw['review_again'] ?? false),
                'previous_after' => $raw['previous_after'] ?? null,
                'priority' => (bool) ($raw['priority'] ?? false),
                'priority_regions' => is_array($raw['priority_regions'] ?? null) ? array_values($raw['priority_regions']) : [],
                'status_label' => self::measurementSummary($structured, (bool) ($raw['review_again'] ?? false)),
                'summary' => [
                    ...$summary,
                    'cause_ids' => $causeIds,
                    'has_before' => self::phaseHasEvidence($structured['before'] ?? null)
                        || ($raw['before_value_id'] ?? null) !== null,
                    'has_after' => self::phaseHasEvidence($structured['after'] ?? null)
                        || ($raw['after_value_id'] ?? null) !== null,
                ],
                'summary_only' => true,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, mixed>  $fullResults
     * @param  array<int, mixed>  $summaryResults
     * @return list<array<string, mixed>>
     */
    public static function mergeSummaryTestResults(array $fullResults, array $summaryResults): array
    {
        $fullById = collect($fullResults)
            ->filter(static fn (mixed $row): bool => is_array($row))
            ->keyBy(static fn (array $row): int => (int) ($row['test_id'] ?? 0));
        $merged = [];

        foreach (array_values($summaryResults) as $summary) {
            if (! is_array($summary)) {
                continue;
            }
            $testId = (int) ($summary['test_id'] ?? 0);
            if ($testId < 1) {
                continue;
            }
            $current = $fullById->get($testId);
            if (! is_array($current)) {
                $current = self::stateFor([['test_id' => $testId]])[0] ?? $summary;
            }

            foreach (['before_value_id', 'after_value_id', 'before_abnormal', 'after_abnormal', 'cause_ids', 'review_again', 'previous_after', 'priority', 'priority_regions'] as $key) {
                if (array_key_exists($key, $summary)) {
                    $current[$key] = $summary[$key];
                }
            }
            if (is_array($summary['tag_selection'] ?? null)) {
                $structured = is_array($current['structured'] ?? null) ? $current['structured'] : [];
                $structured['tag_ids'] = is_array($summary['tag_selection']['tag_ids'] ?? null)
                    ? array_values($summary['tag_selection']['tag_ids'])
                    : [];
                $structured['global_tag_ids'] = is_array($summary['tag_selection']['global_tag_ids'] ?? null)
                    ? array_values($summary['tag_selection']['global_tag_ids'])
                    : [];
                $structured['global_tag_search_ids'] = $structured['global_tag_ids'];
                $current['structured'] = $structured;
            }
            $merged[] = $current;
        }

        return $merged;
    }

    /** @return array{before:int,after:int,resolved:int,new:int,stabilized:bool,complex:bool} */
    private static function summaryCounts(
        ?MedicalTestDefinition $definition,
        array $raw,
        array $structured,
        MedicalClinicalTypeEngine $typeEngine,
    ): array {
        $type = $definition?->type();
        if ($type instanceof MedicalTestType) {
            $evaluation = $typeEngine->evaluate(
                $type,
                $definition->catalogConfiguration(),
                is_array($structured['before'] ?? null) ? $structured['before'] : null,
                is_array($structured['after'] ?? null) ? $structured['after'] : null,
                is_array($structured['general_index'] ?? null) ? $structured['general_index'] : null,
            );

            return [
                'before' => $evaluation->beforeCount,
                'after' => $evaluation->afterCount,
                'resolved' => $evaluation->resolvedCount,
                'new' => $evaluation->newCount,
                'stabilized' => (bool) ($structured['stabilization']['is_stabilized'] ?? $raw['stabilized'] ?? false),
                'complex' => (bool) ($structured['complex_case'] ?? $raw['complex_case'] ?? false),
            ];
        }

        $values = $definition instanceof MedicalTestDefinition && $definition->relationLoaded('values')
            ? $definition->getRelation('values')
            : collect();
        $beforeViolation = array_key_exists('before_abnormal', $raw)
            ? (bool) $raw['before_abnormal']
            : $values->firstWhere('id', (int) ($raw['before_value_id'] ?? 0))?->is_abnormal === true;
        $afterViolation = array_key_exists('after_abnormal', $raw)
            ? (bool) $raw['after_abnormal']
            : $values->firstWhere('id', (int) ($raw['after_value_id'] ?? 0))?->is_abnormal === true;

        return [
            'before' => (int) $beforeViolation,
            'after' => (int) $afterViolation,
            'resolved' => (int) ($beforeViolation && ! $afterViolation),
            'new' => (int) (! $beforeViolation && $afterViolation),
            'stabilized' => (bool) ($raw['stabilized'] ?? false),
            'complex' => (bool) ($raw['complex_case'] ?? false),
        ];
    }

    private static function phaseHasEvidence(mixed $phase): bool
    {
        if (! is_array($phase)) {
            return false;
        }

        $evidenceFields = [
            'index',
            'tone',
            'finding',
            'answer',
            'marked',
            'deviation',
            'angle',
            'measurement',
            'unit',
            'movement_phase',
            'degrees',
            'additional_answers',
            'pain_point',
            'pain_intensity',
            'symptoms',
            'chakra_tor',
            'tag_keys',
            'violation_type',
            'tor_rotation',
            'entity_records',
            'sequence',
            'energy',
            'tor_direction',
            'general_index',
        ];

        foreach ($phase as $key => $value) {
            if (in_array((string) $key, $evidenceFields, true) && self::hasEvidenceValue($value)) {
                return true;
            }

            if (is_array($value) && self::phaseHasEvidence($value)) {
                return true;
            }
        }

        return false;
    }

    private static function hasEvidenceValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_array($value)) {
            foreach ($value as $child) {
                if (self::hasEvidenceValue($child)) {
                    return true;
                }
            }

            return false;
        }

        return $value !== null && trim((string) $value) !== '';
    }

    public static function isSummaryState(mixed $results): bool
    {
        return is_array($results)
            && $results !== []
            && collect($results)->filter(static fn (mixed $row): bool => is_array($row))->every(
                static fn (array $row): bool => ($row['summary_only'] ?? false) === true
                    && ! array_key_exists('structured', $row),
            );
    }

    public static function field(): Repeater
    {
        return Repeater::make('test_results')
            ->label(__('Клинические тесты'))
            ->schema(self::testSchema())
            ->default(self::defaultState())
            ->generateUuidUsing(false)
            ->itemLabel(fn (array $state): string => self::itemLabel($state))
            ->addable(false)
            ->deletable(true)
            ->reorderable(true)
            ->reorderableWithButtons()
            ->collapsible()
            ->collapsed(fn (Schema $item): bool => ! str_contains((string) ($item->getStateSnapshot()['test_label'] ?? ''), 'Тест по запросу нарушений'))
            ->afterStateUpdated(function (Component $livewire, mixed $state): void {
                if (method_exists($livewire, 'persistClinicalTestResults')) {
                    $livewire->persistClinicalTestResults('test_results', $state);
                }
            })
            ->extraItemActions([self::editTestAction()])
            ->key('clinical-test-results-map')
            ->columnSpanFull();
    }

    public static function suggestedTest(Closure $provider): Section
    {
        $providerResolved = false;
        $providerValue = null;
        $readProvider = static function () use ($provider, &$providerResolved, &$providerValue): mixed {
            if (! $providerResolved) {
                $providerValue = $provider();
                $providerResolved = true;
            }

            return $providerValue;
        };

        return Section::make(__('Предложение по сохранённым условиям'))
            ->schema([
                Placeholder::make('specialized_test_suggestion_text')
                    ->hiddenLabel()
                    ->content(fn (): string => self::suggestionDescription($readProvider()))
                    ->extraAttributes(['class' => 'text-gray-700'])
                    ->columnSpanFull(),
                Actions::make([
                    Action::make('addSuggestedSpecializedTest')
                        ->label(fn (): string => self::suggestionButtonLabel($readProvider()))
                        ->icon('heroicon-o-plus-circle')
                        ->requiresConfirmation()
                        ->schema(fn (): array => self::suggestionSelectSchema($readProvider))
                        ->modalHeading(__('Добавить предложенный тест?'))
                        ->modalDescription(__('В протокол добавится пустой тест. Специалист заполнит и подтвердит его результат отдельно.'))
                        ->modalSubmitActionLabel(__('Добавить тест'))
                        ->visible(fn (): bool => self::suggestionList($readProvider) !== [])
                        ->action(function (Action $action, array $data, Get $get, Set $set, Component $livewire) use ($readProvider): void {
                            $suggestions = self::suggestionList($readProvider);
                            $targetTestId = (int) ($data['suggested_test_id'] ?? ($suggestions[0]->targetTestId ?? 0));
                            $suggestion = collect($suggestions)->first(static fn (MedicalSpecializedTestSuggestionData $item): bool => $item->targetTestId === $targetTestId);
                            if (! $suggestion instanceof MedicalSpecializedTestSuggestionData) {
                                return;
                            }
                            $next = self::stateWithAddedTest($get('test_results'), $suggestion->targetTestId);
                            if ($next === null) {
                                Notification::make()
                                    ->warning()
                                    ->title(__('Тест уже добавлен в протокол'))
                                    ->send();

                                return;
                            }
                            $set('test_results', $next);
                            if (method_exists($livewire, 'persistClinicalTestResults') && ! $livewire->persistClinicalTestResults('test_results', $next)) {
                                $action->halt();

                                return;
                            }
                            Notification::make()
                                ->success()
                                ->title(__('Тест добавлен в протокол'))
                                ->body(__('Заполните поля теста и сохраните подтверждённый результат специалиста.'))
                                ->send();
                            if ($livewire instanceof EditMedicalSession) {
                                $livewire->redirect(MedicalSessionResource::getUrl('edit', [
                                    'record' => $livewire->getRecord(),
                                ], shouldGuessMissingParameters: true), navigate: false);
                            }
                        }),
                ])->columnSpanFull(),
            ])
            ->visible(fn (): bool => self::suggestionList($readProvider) !== [])
            ->columnSpanFull();
    }

    public static function addTest(): Actions
    {
        return Actions::make([
            Action::make('addSpecializedTest')
                ->label(__('+ Тест'))
                ->icon('heroicon-o-plus')
                ->schema([
                    Select::make('test_id')
                        ->label(__('Специализированный тест'))
                        ->options(fn (): array => app(MedicalClinicalCatalog::class)->specializedTestOptions(app(OrganizationContext::class)->id()))
                        ->getSearchResultsUsing(fn (string $search): array => app(MedicalClinicalCatalog::class)->specializedTestOptions(app(OrganizationContext::class)->id(), $search))
                        ->searchable()
                        ->required(),
                ])
                ->modalSubmitActionLabel(__('Добавить тест'))
                ->action(function (array $data, Get $get, Set $set): void {
                    $testId = (int) ($data['test_id'] ?? 0);
                    if ($testId < 1) {
                        return;
                    }
                    $next = self::stateWithAddedTest($get('test_results'), $testId);
                    if ($next === null) {
                        return;
                    }
                    $set('test_results', $next, false, true);
                }),
        ])->columnSpanFull();
    }

    /**
     * @param  array<int, mixed>|null  $current
     * @return list<array<string, mixed>>|null
     */
    private static function stateWithAddedTest(mixed $current, int $testId): ?array
    {
        $current = is_array($current) ? array_values($current) : [];
        if (collect($current)->contains(static fn (mixed $row): bool => is_array($row) && (int) ($row['test_id'] ?? 0) === $testId)) {
            return null;
        }

        $added = self::stateFor([['test_id' => $testId]]);
        if ($added === []) {
            return null;
        }

        return [...$current, $added[0]];
    }

    private static function suggestionButtonLabel(mixed $value): string
    {
        $suggestions = self::suggestionListFromValue($value);

        return count($suggestions) === 1
            ? __('Добавить :test', ['test' => $suggestions[0]->targetTestName])
            : __('Добавить тест');
    }

    private static function suggestionDescription(mixed $value): string
    {
        $suggestions = self::suggestionListFromValue($value);
        if ($suggestions === []) {
            return '';
        }

        return implode("\n", array_map(static function (MedicalSpecializedTestSuggestionData $suggestion): string {
            if ($suggestion->reason !== null && trim($suggestion->reason) !== '') {
                return __(':test предложен по внутреннему условию: :reason. Это не диагноз и не рекомендация клиенту.', [
                    'test' => $suggestion->targetTestName,
                    'reason' => $suggestion->reason,
                ]);
            }

            return self::legacySuggestionDescription($suggestion);
        }, $suggestions));
    }

    /** @return list<MedicalSpecializedTestSuggestionData> */
    private static function suggestionList(Closure $provider): array
    {
        return self::suggestionListFromValue($provider());
    }

    /** @return list<MedicalSpecializedTestSuggestionData> */
    private static function suggestionListFromValue(mixed $value): array
    {
        if ($value instanceof MedicalSpecializedTestSuggestionData) {
            return [$value];
        }
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $item): bool => $item instanceof MedicalSpecializedTestSuggestionData));
    }

    /** @return list<\Filament\Forms\Components\Select> */
    private static function suggestionSelectSchema(Closure $provider): array
    {
        $suggestions = self::suggestionList($provider);
        if (count($suggestions) <= 1) {
            return [];
        }

        return [
            Select::make('suggested_test_id')
                ->label(__('Предлагаемый тест'))
                ->options(collect($suggestions)->mapWithKeys(static fn (MedicalSpecializedTestSuggestionData $suggestion): array => [
                    $suggestion->targetTestId => $suggestion->targetTestName,
                ])->all())
                ->required(),
        ];
    }

    private static function legacySuggestionDescription(MedicalSpecializedTestSuggestionData $value): string
    {

        $energyPhase = $value->energyPhase === 'before' ? __('до сеанса') : __('после сеанса');
        $hypotoniaPhase = $value->hypotoniaPhase === 'before' ? __('до сеанса') : __('после сеанса');

        return __(':test предложен на основании сохранённых фактов: :energy = :value (:energy_phase), порог :threshold; обязательные области источника заполнены (:hypotonia, :hypotonia_phase); категория жалобы «:tag».', [
            'test' => $value->targetTestName,
            'energy' => $value->energySourceName,
            'value' => $value->energyValue,
            'energy_phase' => $energyPhase,
            'threshold' => $value->energyThreshold,
            'hypotonia' => implode(', ', $value->hypotoniaSourceNames),
            'hypotonia_phase' => $hypotoniaPhase,
            'tag' => $value->problemTagName,
        ]);
    }

    private static function editTestAction(): Action
    {
        return Action::make('editMedicalTest')
            ->label(__('Заполнить тест'))
            ->tooltip(__('Открыть структурированные поля теста'))
            ->icon('heroicon-o-pencil-square')
            ->schema([])
            ->modalContent(function (array $arguments, Repeater $component, Component $livewire) {
                $item = self::itemState($component, $arguments);
                $testId = (int) ($item['test_id'] ?? 0);
                $record = $livewire instanceof EditMedicalSession
                    ? $livewire->getRecord()
                    : (method_exists($livewire, 'clinicalTestSession') ? $livewire->clinicalTestSession() : null);

                return view('filament.resources.clients.resources.sessions.actions.clinical-test-editor', [
                    'sessionId' => $record instanceof MedicalSession ? (int) $record->getKey() : 0,
                    'testId' => $testId,
                    'error' => $record instanceof MedicalSession && $testId > 0
                        ? null
                        : __('Не удалось определить тест. Обновите страницу и повторите действие.'),
                ]);
            })
            ->modalHeading(__('Заполнить клинический тест'))
            ->modalSubmitAction(false)
            ->modalWidth('7xl')
            ->modalCancelActionLabel(__('Отмена'));
    }

    /** @return list<\Filament\Schemas\Components\Component> */
    public static function editorSchemaFor(MedicalTestDefinition $test): array
    {
        $schema = $test->type() instanceof MedicalTestType
            ? self::typedSchema($test, compactRows: true)
            : self::legacySchema();

        $schema[] = self::inlineTagSelectionFields();

        return $schema;
    }

    /** @return array<string, mixed> */
    public static function mergeEditorState(array $testResult, array $validated, array $raw): array
    {
        $updatedItem = $testResult;
        foreach ($validated as $key => $value) {
            if ($key !== 'structured') {
                $updatedItem[$key] = $value;
            }
        }
        if (isset($testResult['test_id'])) {
            $updatedItem['test_id'] = (int) $testResult['test_id'];
        }

        $actionStructured = is_array($validated['structured'] ?? null) ? $validated['structured'] : [];
        if (is_array($raw['structured'] ?? null)) {
            $actionStructured = self::mergeMissingStructuredValues(
                $actionStructured,
                $raw['structured'],
            );
        }
        $actionStructured = self::removeEmptyClinicalRows($actionStructured);
        $validatedTagSelection = is_array($validated['tag_selection'] ?? null) ? $validated['tag_selection'] : [];
        $rawTagSelection = is_array($raw['tag_selection'] ?? null) ? $raw['tag_selection'] : null;
        $tagSelection = array_key_exists('tag_selection', $validated)
            ? $validatedTagSelection
            : $rawTagSelection;
        if ($actionStructured === [] && $tagSelection === null) {
            return $updatedItem;
        }

        $currentStructured = is_array($testResult['structured'] ?? null) ? $testResult['structured'] : [];
        $currentStructured = self::removeEmptyClinicalRows($currentStructured);
        $updatedStructured = self::mergeMissingStructuredValues($actionStructured, $currentStructured);
        if ($tagSelection !== null) {
            $actionStructured['tag_ids'] = self::positiveIds($tagSelection['tag_ids'] ?? []);
            $actionStructured['global_tag_ids'] = self::positiveIds($tagSelection['global_tag_ids'] ?? []);
            $actionStructured['global_tag_search_ids'] = $actionStructured['global_tag_ids'];
            $updatedStructured = self::mergeMissingStructuredValues($actionStructured, $currentStructured);
        }
        foreach ([
            'tag_ids',
            'global_tag_ids',
            MedicalSessionTagSelection::MIRROR_IDS_KEY,
            MedicalSessionTagSelection::LEGACY_NESTED_IDS_KEY,
        ] as $key) {
            if (! array_key_exists($key, $actionStructured) && array_key_exists($key, $currentStructured)) {
                $updatedStructured[$key] = $currentStructured[$key];
            }
        }
        if ($tagSelection !== null) {
            $updatedStructured['tag_ids'] = self::positiveIds($tagSelection['tag_ids'] ?? []);
            $updatedStructured['global_tag_ids'] = self::positiveIds($tagSelection['global_tag_ids'] ?? []);
            $updatedStructured['global_tag_search_ids'] = $updatedStructured['global_tag_ids'];
        }
        $test = self::definition((int) ($updatedItem['test_id'] ?? 0));
        if ($test instanceof MedicalTestDefinition) {
            $updatedStructured = self::normalizeHypothesisState($test, $updatedStructured);
        }
        $updatedItem['structured'] = $updatedStructured;

        return $updatedItem;
    }

    /** @param array<string, mixed> $arguments */
    private static function itemState(Repeater $component, array $arguments): array
    {
        $itemKey = (string) ($arguments['item'] ?? '');
        if ($itemKey === '') {
            return [];
        }

        $state = $component->getRawItemState($itemKey);

        return is_array($state) ? $state : [];
    }

    private static function mergeMissingStructuredValues(array $validated, array $raw): array
    {
        if (self::isClinicalRowCollection($validated) && self::isClinicalRowCollection($raw)) {
            return self::mergeClinicalRowCollection($validated, $raw);
        }

        foreach ($raw as $key => $rawValue) {
            if (! array_key_exists($key, $validated)) {
                $validated[$key] = $rawValue;

                continue;
            }

            if (is_array($validated[$key]) && is_array($rawValue)) {
                $validated[$key] = self::mergeMissingStructuredValues($validated[$key], $rawValue);

                continue;
            }

            if ($validated[$key] === null && $rawValue !== null) {
                $validated[$key] = $rawValue;
            }
        }

        return $validated;
    }

    private static function isClinicalRowCollection(array $value): bool
    {
        if ($value === []) {
            return false;
        }

        $hasClinicalRow = false;
        foreach ($value as $row) {
            if (! is_array($row)) {
                return false;
            }
            if (array_key_exists('key', $row) || array_key_exists('input_mode', $row)) {
                $hasClinicalRow = true;
            }
        }

        return $hasClinicalRow;
    }

    /** @param array<int|string, array<string, mixed>> $validatedRows
     *  @param array<int|string, array<string, mixed>> $rawRows
     *  @return array<int|string, array<string, mixed>>
     */
    private static function mergeClinicalRowCollection(array $validatedRows, array $rawRows): array
    {
        $rawByKey = [];
        $rawRowsByPosition = array_values($rawRows);
        foreach ($rawRowsByPosition as $row) {
            $key = trim((string) ($row['key'] ?? ''));
            if ($key !== '') {
                $rawByKey[$key] = $row;
            }
        }

        $merged = [];
        $mergedByKey = [];
        $pendingRows = [];
        foreach (array_values($validatedRows) as $index => $row) {
            $key = trim((string) ($row['key'] ?? ''));
            $source = $key !== ''
                ? ($rawByKey[$key] ?? ($rawRowsByPosition[$index] ?? null))
                : ($rawRowsByPosition[$index] ?? null);
            if (is_array($source)) {
                $row = self::mergeMissingStructuredValues($row, $source);
            }

            if ($key === '') {
                $pendingRows[] = $row;

                continue;
            }

            foreach ($pendingRows as $pendingRow) {
                $row = self::mergeMissingStructuredValues($row, $pendingRow);
            }
            $pendingRows = [];

            if (isset($mergedByKey[$key])) {
                $merged[$mergedByKey[$key]] = self::mergeMissingStructuredValues(
                    $merged[$mergedByKey[$key]],
                    $row,
                );

                continue;
            }

            $mergedByKey[$key] = count($merged);
            $merged[] = $row;
        }

        if ($pendingRows !== [] && $merged !== []) {
            foreach ($pendingRows as $pendingRow) {
                $lastIndex = array_key_last($merged);
                if ($lastIndex === null) {
                    break;
                }
                $merged[$lastIndex] = self::mergeMissingStructuredValues(
                    $merged[$lastIndex],
                    $pendingRow,
                );
            }
        }

        foreach ($rawRowsByPosition as $row) {
            $key = trim((string) ($row['key'] ?? ''));
            if ($key === '' || isset($mergedByKey[$key])) {
                continue;
            }

            $mergedByKey[$key] = count($merged);
            $merged[] = $row;
        }

        return $merged;
    }

    private static function removeEmptyClinicalRows(array $structured): array
    {
        foreach (['before', 'after'] as $phase) {
            if (! is_array($structured[$phase] ?? null)) {
                continue;
            }

            foreach (['rows', 'feelings'] as $field) {
                if (! is_array($structured[$phase][$field] ?? null)) {
                    continue;
                }

                $structured[$phase][$field] = array_values(array_filter(
                    $structured[$phase][$field],
                    static fn (mixed $row): bool => is_array($row) && trim((string) ($row['key'] ?? '')) !== '',
                ));
            }

            if (! is_array($structured[$phase]['subtests'] ?? null)) {
                continue;
            }

            $subtests = [];
            foreach ($structured[$phase]['subtests'] as $subtest) {
                if (! is_array($subtest) || trim((string) ($subtest['key'] ?? '')) === '') {
                    continue;
                }
                foreach (['rows', 'provoking_points', 'feelings'] as $field) {
                    if (! is_array($subtest[$field] ?? null)) {
                        continue;
                    }

                    $subtest[$field] = array_values(array_filter(
                        $subtest[$field],
                        static fn (mixed $row): bool => is_array($row) && trim((string) ($row['key'] ?? '')) !== '',
                    ));
                }
                $subtests[] = $subtest;
            }
            $structured[$phase]['subtests'] = $subtests;
        }

        return $structured;
    }

    public static function counters(): Placeholder
    {
        return Placeholder::make('test_counters')
            ->label(__('Нарушения'))
            ->content(function (Get $get): string {
                $results = $get('/data.test_results');
                $results = is_array($results) ? $results : [];
                $catalog = app(MedicalClinicalCatalog::class);
                $counts = $catalog->sessionCounters(app(OrganizationContext::class)->id(), $results);

                return __('До: :before · После: :after · Устранено: :resolved · Новых: :new · Причин: :unique_causes · Стабилизировано: :stabilized · Сложных случаев: :complex', $counts);
            })
            ->live()
            ->columnSpanFull();
    }

    /** @return list<\Filament\Schemas\Components\Component> */
    private static function testSchema(): array
    {
        return [
            Hidden::make('test_id')->dehydrated()->live(),
            Hidden::make('test_label')->dehydrated(),
            Hidden::make('before_value_id')->dehydrated()->nullable(),
            Hidden::make('after_value_id')->dehydrated()->nullable(),
            Hidden::make('cause_ids')->dehydrated()->default([]),
            Hidden::make('structured.tag_ids')
                ->dehydrated()
                ->dehydrateStateUsing(static function (Get $get, mixed $state): array {
                    $selection = $get('tag_selection.tag_ids');

                    return self::positiveIds(is_array($selection) ? $selection : $state);
                }),
            Hidden::make('structured.global_tag_ids')
                ->dehydrated()
                ->dehydrateStateUsing(static function (Get $get, mixed $state): array {
                    $selection = $get('tag_selection.global_tag_ids');

                    return self::positiveIds(is_array($selection) ? $selection : $state);
                }),
            Hidden::make('nested_tag_ids')->dehydrated()->default([]),
            Hidden::make('primary_tag_ids')->dehydrated()->default([]),
            Hidden::make('summary')->dehydrated()->default([]),
            Hidden::make('summary_only')->dehydrated()->default(true),
            Hidden::make('status_label')->dehydrated(),
            Hidden::make('review_again')->dehydrated(),
            Hidden::make('previous_after')->dehydrated(),
            Placeholder::make('test_status')
                ->label(__('Состояние теста'))
                ->content(fn (Get $get): string => (string) ($get('status_label') ?: __('Не заполнено')))
                ->columnSpanFull(),
            self::inlineTagSelectionFields(),
            Placeholder::make('previous_after_hint')
                ->label(__('После предыдущего сеанса'))
                ->content(fn (Get $get): string => self::previousAfterLabel($get('previous_after')))
                ->extraAttributes(['class' => 'text-gray-500'])
                ->visible(fn (Get $get): bool => filled($get('previous_after')))
                ->columnSpanFull(),
        ];
    }

    /** @return list<\Filament\Schemas\Components\Component> */
    private static function typedSchema(MedicalTestDefinition $test, bool $compactRows = false): array
    {
        return [
            Hidden::make('test_id')->dehydrated(),
            Hidden::make('review_again')->dehydrated(),
            Hidden::make('previous_after')->dehydrated(),
            Toggle::make('priority')->label(__('Перепроверить в следующем сеансе'))->helperText(__('Тест поднимется выше в следующем сеансе.')),
            Select::make('priority_regions')
                ->label(__('Приоритетные регионы'))
                ->options(fn (Get $get): array => self::priorityRegionOptions((int) $get('test_id')))
                ->multiple()
                ->searchable()
                ->helperText(__('Можно отметить конкретные стороны или регионы для повторной проверки.')),
            Placeholder::make('test_type_hint')
                ->label(__('Тип ввода'))
                ->content(fn (): string => self::typeLabel($test->type()))
                ->columnSpanFull(),
            Placeholder::make('review_again_hint')
                ->hiddenLabel()
                ->content(__('Перепроверить'))
                ->extraAttributes(['class' => 'text-amber-700 font-semibold'])
                ->visible(fn (Get $get): bool => (bool) $get('review_again'))
                ->columnSpanFull(),
            Placeholder::make('previous_after_hint')
                ->label(__('После предыдущего сеанса'))
                ->content(fn (Get $get): string => self::previousAfterLabel($get('previous_after')))
                ->extraAttributes(['class' => 'text-gray-500'])
                ->visible(fn (Get $get): bool => filled($get('previous_after')))
                ->columnSpanFull(),
            Section::make(__('Общий индекс теста'))
                ->schema([
                    ToggleButtons::make('structured.general_index.before')->label(__('До сеанса'))->options([0 => '0', 1 => '1', 2 => '2', 3 => '3'])->inline(),
                    ToggleButtons::make('structured.general_index.after')->label(__('После сеанса'))->options([0 => '0', 1 => '1', 2 => '2', 3 => '3'])->inline(),
                ])
                ->columns(2)
                ->visible(fn (): bool => $test->type() !== MedicalTestType::T2
                    && (bool) (self::sessionConfiguration($test)['general_index_enabled'] ?? true)
                    && ! self::autoIndexesFromRows($test))
                ->columnSpanFull(),
            Section::make(__('Рассчитанный индекс теста'))
                ->schema([
                    Placeholder::make('calculated_general_index_before')
                        ->label(__('До сеанса'))
                        ->content(fn (Get $get): string => self::calculatedToneIndexLabel($test, $get('structured.before'))),
                    Placeholder::make('calculated_general_index_after')
                        ->label(__('После сеанса'))
                        ->content(fn (Get $get): string => self::calculatedToneIndexLabel($test, $get('structured.after'))),
                ])
                ->columns(2)
                ->visible(fn (): bool => self::autoIndexesFromRows($test))
                ->columnSpanFull(),
            self::phaseGroup('before', __('До сеанса'), $test, $compactRows),
            self::phaseGroup('after', __('После сеанса'), $test, $compactRows),
            ...self::hypothesisField($test),
            ...self::staffMedicationNoteField($test),
            Placeholder::make('typed_warnings')
                ->label(__('Предупреждения'))
                ->content(fn (Get $get): string => self::warnings($get))
                ->extraAttributes(['class' => 'text-amber-700'])
                ->visible(fn (Get $get): bool => self::warnings($get) !== '')
                ->columnSpanFull(),
            Placeholder::make('critical_energy_warning')
                ->hiddenLabel()
                ->content(fn (): string => self::criticalEnergyWarningLabel($test))
                ->extraAttributes(['class' => 'text-red-700 font-semibold'])
                ->visible(fn (Get $get): bool => self::hasCriticalEnergyWarning($test, $get))
                ->columnSpanFull(),
            Textarea::make('structured.correction_point')
                ->label(__('Точка коррекции'))
                ->rows(2)
                ->maxLength(1000)
                ->visible(fn (): bool => $test->type() === MedicalTestType::T4),
            ToggleButtons::make('structured.violation_type')
                ->label(__('Тип нарушения'))
                ->options(fn (): array => self::simpleOptions(self::sessionConfiguration($test)['violation_types'] ?? []))
                ->inline()
                ->visible(fn (): bool => is_array(self::sessionConfiguration($test)['violation_types'] ?? null) && self::sessionConfiguration($test)['violation_types'] !== []),
        ];
    }

    private static function autoIndexesFromRows(MedicalTestDefinition $test): bool
    {
        $configuration = self::sessionConfiguration($test);
        $rules = is_array($configuration['rules'] ?? null) ? $configuration['rules'] : [];

        return (bool) ($rules['auto_index_from_tone'] ?? false);
    }

    private static function calculatedToneIndexLabel(MedicalTestDefinition $test, mixed $phase): string
    {
        $index = app(MedicalClinicalTypeEngine::class)->calculatedGeneralIndexFromTone(
            self::sessionConfiguration($test),
            is_array($phase) ? $phase : null,
        );

        return $index === null ? __('Не рассчитан') : (string) $index;
    }

    private static function inlineTagSelectionFields(): Section
    {
        return Section::make(__('Теги теста'))
            ->description(__('Отметки остаются наблюдениями специалиста. Частота не определяет медицинскую первопричину.'))
            ->schema([
                ToggleButtons::make('tag_selection.tag_ids')
                    ->label(__('Связанные с тестом'))
                    ->options(fn (Get $get): array => self::inlineRelatedTagOptions($get))
                    ->multiple()
                    ->grouped()
                    ->inline()
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                        $selected = self::positiveIds($state);
                        $global = self::positiveIds($get('tag_selection.global_tag_ids'));
                        $nextGlobal = array_values(array_diff($global, $selected));
                        $set('tag_selection.global_tag_ids', $nextGlobal);
                        $set('tag_selection.global_tag_search_ids', $nextGlobal);
                    })
                    ->helperText(__('Одно касание выбирает тег, повторное касание снимает выбор.'))
                    ->visible(fn (Get $get): bool => self::inlineRelatedTagOptions($get) !== [])
                    ->columnSpanFull(),
                Section::make(__('Глобальные теги и поиск по справочнику'))
                    ->description(__('Глобальные теги доступны в каждом тесте. Поиск ниже охватывает весь справочник.'))
                    ->schema([
                        ToggleButtons::make('tag_selection.global_tag_ids')
                            ->label(__('Глобальные теги'))
                            ->options(fn (Get $get): array => self::inlineGlobalTagOptions($get))
                            ->multiple()
                            ->grouped()
                            ->inline()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                $selected = self::positiveIds($state);
                                $related = self::positiveIds($get('tag_selection.tag_ids'));
                                $set('tag_selection.tag_ids', array_values(array_diff($related, $selected)));
                                $set('tag_selection.global_tag_search_ids', $selected);
                            })
                            ->visible(fn (Get $get): bool => self::inlineGlobalTagOptions($get) !== [])
                            ->columnSpanFull(),
                        Select::make('tag_selection.global_tag_search_ids')
                            ->label(__('Поиск по всему справочнику'))
                            ->multiple()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search, Get $get): array => self::inlineDirectoryTagOptions($search, $get))
                            ->getOptionLabelsUsing(static function (array $values): array {
                                $selected = self::positiveIds($values);
                                $options = self::directoryTagOptions('', $selected);

                                return array_intersect_key($options, array_flip($selected));
                            })
                            ->dynamicOptions(false)
                            ->live(onBlur: true)
                            ->dehydrated(false)
                            ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                $selected = self::positiveIds($state);
                                $related = self::positiveIds($get('tag_selection.tag_ids'));
                                $set('tag_selection.tag_ids', array_values(array_diff($related, $selected)));
                                $set('tag_selection.global_tag_ids', $selected);
                            })
                            ->optionsLimit(50)
                            ->helperText(__('Можно найти и выбрать любой активный тег. Неактивные сохранённые теги можно снять, но нельзя выбрать заново.'))
                            ->columnSpanFull(),
                    ])
                    ->collapsible()
                    ->collapsed()
                    ->columnSpanFull(),
            ])
            ->visible(fn (Get $get): bool => self::inlineTagSelectionAvailable($get))
            ->columnSpanFull();
    }

    private static function inlineRelatedTagOptions(Get $get): array
    {
        $test = self::definition((int) $get('test_id'));

        return $test instanceof MedicalTestDefinition
            ? self::relatedTagOptions($test, self::positiveIds($get('tag_selection.tag_ids')))
            : [];
    }

    private static function inlineGlobalTagOptions(Get $get): array
    {
        return self::globalTagOptions(self::positiveIds($get('tag_selection.global_tag_ids')));
    }

    private static function inlineDirectoryTagOptions(string $search, Get $get): array
    {
        return self::directoryTagOptions($search, self::positiveIds($get('tag_selection.global_tag_ids')));
    }

    private static function inlineTagSelectionAvailable(Get $get): bool
    {
        $test = self::definition((int) $get('test_id'));
        if (! $test instanceof MedicalTestDefinition) {
            return false;
        }

        return self::inlineRelatedTagOptions($get) !== []
            || self::inlineGlobalTagOptions($get) !== []
            || self::inlineDirectoryTagOptions('', $get) !== [];
    }

    /** @param list<int>|array<int, mixed> $selectedIds */
    private static function relatedTagOptions(MedicalTestDefinition $test, array $selectedIds = []): array
    {
        $configuration = self::sessionConfiguration($test);
        $catalog = app(MedicalClinicalCatalog::class);
        $relatedIds = app(MedicalSessionTagSelection::class)->relatedTagIds($test);
        $tagNames = is_array($configuration['tag_names'] ?? null) ? $configuration['tag_names'] : [];
        if (is_array($configuration['tag_bindings'] ?? null) && $configuration['tag_bindings'] !== []) {
            $tagNames = [];
        }

        return $catalog->problemTagOptionsForTest(
            app(OrganizationContext::class)->id(),
            $relatedIds,
            $tagNames,
            $selectedIds,
        );
    }

    /** @param list<int>|array<int, mixed> $selectedIds */
    private static function globalTagOptions(array $selectedIds = []): array
    {
        $catalog = app(MedicalClinicalCatalog::class);
        $global = $catalog->globalProblemTagOptions(
            app(OrganizationContext::class)->id(),
            $selectedIds,
        );
        $selected = $catalog->problemTagSearchOptions(
            app(OrganizationContext::class)->id(),
            '',
            $selectedIds,
        );

        return array_replace($global, array_intersect_key($selected, array_flip(self::positiveIds($selectedIds))));
    }

    /** @param list<int>|array<int, mixed> $selectedIds */
    private static function directoryTagOptions(string $search, array $selectedIds = []): array
    {
        if (trim($search) === '') {
            return app(MedicalClinicalCatalog::class)->problemTagDirectoryOptions(
                app(OrganizationContext::class)->id(),
                $selectedIds,
            );
        }

        return app(MedicalClinicalCatalog::class)->problemTagSearchOptions(
            app(OrganizationContext::class)->id(),
            $search,
            $selectedIds,
        );
    }

    /** @param array<string, mixed> $structured
     * @return array<string, mixed>
     */
    private static function normalizeTagFields(MedicalTestDefinition $test, array $structured): array
    {
        return app(MedicalSessionTagSelection::class)->normalize(
            $test,
            $structured,
            app(OrganizationContext::class)->id(),
        );
    }

    /** @param array<string, mixed> $payload
     * @return list<int>
     */
    private static function structuredTagIds(array $payload): array
    {
        $ids = [];
        foreach (['tag_ids', 'global_tag_ids', 'selected_tag_ids'] as $key) {
            foreach (is_array($payload[$key] ?? null) ? $payload[$key] : [] as $id) {
                if (is_numeric($id) && (float) $id === (float) (int) $id && (int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
        }
        $walk = function (mixed $value) use (&$walk, &$ids): void {
            if (! is_array($value)) {
                return;
            }
            foreach (is_array($value['tag_keys'] ?? null) ? $value['tag_keys'] : [] as $id) {
                if (is_numeric($id) && (float) $id === (float) (int) $id && (int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
            foreach ($value as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($payload['before'] ?? []);
        $walk($payload['after'] ?? []);

        return array_values(array_unique($ids));
    }

    /** @return list<int> */
    private static function positiveIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $value),
            static fn (int $id): bool => $id > 0,
        )));
    }

    /** @return list<\Filament\Schemas\Components\Component> */
    private static function legacySchema(): array
    {
        return [
            Hidden::make('test_id')->dehydrated(false),
            Toggle::make('priority')->label(__('Перепроверить в следующем сеансе'))->helperText(__('Тест поднимется выше в следующем сеансе.')),
            TextInput::make('priority_regions')->label(__('Приоритетные регионы'))->helperText(__('Укажите стороны или регионы через запятую.')),
            Select::make('before_value_id')
                ->label(__('До сеанса'))
                ->options(fn (Get $get): array => app(MedicalClinicalCatalog::class)->valueOptionsForSelection(app(OrganizationContext::class)->id(), (int) $get('test_id'), [$get('before_value_id')]))
                ->placeholder(__('Не заполнено'))
                ->nullable()
                ->searchable()
                ->live(),
            Select::make('after_value_id')
                ->label(__('После сеанса'))
                ->options(fn (Get $get): array => app(MedicalClinicalCatalog::class)->valueOptionsForSelection(app(OrganizationContext::class)->id(), (int) $get('test_id'), [$get('after_value_id')]))
                ->placeholder(__('Не заполнено'))
                ->nullable()
                ->searchable()
                ->live(),
            Select::make('cause_ids')
                ->label(__('Причины нарушений'))
                ->options(fn (Get $get): array => app(MedicalClinicalCatalog::class)->causeOptionsForSelection(app(OrganizationContext::class)->id(), (array) $get('cause_ids')))
                ->multiple()
                ->searchable()
                ->live(),
        ];
    }

    private static function phaseGroup(string $phase, string $label, MedicalTestDefinition $test, bool $compactRows = false): Section
    {
        $configuration = self::sessionConfiguration($test);
        $hasSubtests = is_array($configuration['subtests'] ?? null) && $configuration['subtests'] !== [];
        $hasRows = is_array($configuration['rows'] ?? null) && $configuration['rows'] !== [];
        $hasFeelings = is_array($configuration['feelings'] ?? null) && $configuration['feelings'] !== [];
        $hasSequence = collect(is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [])
            ->contains(static fn (mixed $row): bool => is_array($row) && is_array($row['choices'] ?? null) && $row['choices'] !== []);

        $schema = [
            Hidden::make('allowed_cause_ids')->dehydrated(),
            Hidden::make('priority_options')->dehydrated(),
        ];

        if ($hasSequence) {
            $schema[] = self::sequenceField($configuration);
        }

        if ($test->type() === MedicalTestType::T4) {
            $schema[] = Placeholder::make('formula_preview')
                ->label(__('Формула и нарушенные переходы'))
                ->content(fn (Get $get): string => self::formulaDisplay($get('sequence')))
                ->extraAttributes(['class' => 'font-semibold'])
                ->columnSpanFull();
        }

        if ($test->type() === MedicalTestType::T2 && ($configuration['index_enabled'] ?? true)) {
            $schema[] = ToggleButtons::make('index')
                ->label(__('Общий индекс'))
                ->options([0 => '0', 1 => '1', 2 => '2', 3 => '3'])
                ->inline()
                ->live()
                ->afterStateUpdated(static function (Set $set, mixed $state): void {
                    if ((int) $state === 0) {
                        self::clearCauses($set);
                    }
                });
            $schema[] = Select::make('cause_ids')
                ->label(__('Причины метода'))
                ->options(fn (Get $get): array => self::allowedCauseOptions($get))
                ->multiple()
                ->searchable()
                ->live()
                ->visible(fn (Get $get): bool => (int) ($get('index') ?? 0) > 0);
            $schema[] = Select::make('primary_cause_ids')
                ->label(__('Главные причины'))
                ->options(fn (Get $get): array => self::allowedCauseOptions($get))
                ->multiple()
                ->searchable()
                ->helperText(__('До шести причин на регион.'))
                ->visible(fn (Get $get): bool => (int) ($get('index') ?? 0) > 0 && (array) $get('cause_ids') !== []);
        }

        if ($test->type() === MedicalTestType::T12 && ! $hasSubtests) {
            $schema[] = TextInput::make('energy')->label(__('Энергетический потенциал'))->numeric()->minValue(0)->maxValue(1000);
            $schema[] = ToggleButtons::make('tor_direction')->label(__('Тор-поле'))->options(['R' => __('Вправо'), 'L' => __('Влево')])->inline();
        }

        if ($hasSubtests) {
            $schema[] = self::subtestsField($test, $compactRows);
        }
        if (($configuration['record_mode'] ?? null) === 'entity_records') {
            $schema[] = self::entityRecordsField($configuration);
        } elseif ($hasRows) {
            $schema[] = self::rowsField($test, $compactRows);
        }
        if ($hasFeelings) {
            $schema[] = self::feelingsField($configuration, (int) $test->getKey(), $compactRows);
        }

        if ($test->type() === MedicalTestType::T6) {
            $schema[] = Select::make('movement')->label(__('Движение провокации'))->options(self::movementOptions($configuration['movement_options'] ?? null))->nullable();
            $schema[] = TextInput::make('pain_intensity')->label(__('Интенсивность боли'))->numeric()->minValue(0)->maxValue(10);
            $schema[] = TextInput::make('tl_reduction_percent')->label(__('Снижение боли TL, %'))->numeric()->minValue(-100)->maxValue(100);
        }

        if (is_array($configuration['priority_options'] ?? null) && $configuration['priority_options'] !== []) {
            $schema[] = Select::make('priority_chain')
                ->label(__('Приоритетная цепь'))
                ->options(fn (Get $get): array => self::priorityOptions($get('priority_options')))
                ->nullable()
                ->searchable();
        }

        return Section::make($label)
            ->schema($schema)
            ->statePath('structured.'.$phase)
            ->collapsible()
            ->columnSpanFull();
    }

    /** @return list<FilamentSchemasComponentsComponent> */
    private static function hypothesisField(MedicalTestDefinition $test): array
    {
        $configuration = self::sessionConfiguration($test);
        if (($configuration['hypothesis_enabled'] ?? false) !== true) {
            return [];
        }

        return [
            Select::make('structured.hypothesis_keys')
                ->label(__('Гипотеза специалиста'))
                ->options(fn (Get $get): array => self::hypothesisOptions(
                    $configuration,
                    $get('structured.before'),
                    $get('structured.after'),
                    $get('structured.hypothesis_keys'),
                ))
                ->multiple()
                ->maxItems(2)
                ->searchable()
                ->live()
                ->nullable()
                ->dehydrateStateUsing(static function (Get $get, mixed $state) use ($configuration): array {
                    $options = self::hypothesisOptions(
                        $configuration,
                        $get('structured.before'),
                        $get('structured.after'),
                    );

                    return array_values(array_intersect(self::hypothesisKeys($state), array_keys($options)));
                })
                ->helperText(__('Выберите одну или две отмеченные области. Это рабочая гипотеза специалиста, а не автоматическая интерпретация.'))
                ->columnSpanFull(),
        ];
    }

    /** @return list<FilamentSchemasComponentsComponent> */
    private static function staffMedicationNoteField(MedicalTestDefinition $test): array
    {
        if ((self::sessionConfiguration($test)['staff_medication_note_enabled'] ?? false) !== true) {
            return [];
        }

        return [
            Textarea::make('structured.staff_medication_note')
                ->label(__('Внутренняя запись специалиста о препаратах'))
                ->rows(3)
                ->maxLength(2000)
                ->helperText(__('Запись видна только сотрудникам. Тест не интерпретирует результат и не назначает препараты.'))
                ->columnSpanFull(),
        ];
    }

    /** @param array<string,mixed> $structured */
    private static function normalizeHypothesisState(MedicalTestDefinition $test, array $structured): array
    {
        $configuration = self::sessionConfiguration($test);
        $options = self::hypothesisOptions(
            $configuration,
            $structured['before'] ?? [],
            $structured['after'] ?? [],
        );
        $structured['hypothesis_keys'] = array_values(array_intersect(
            self::hypothesisKeys($structured['hypothesis_keys'] ?? []),
            array_keys($options),
        ));

        return $structured;
    }

    /** @param array<string,mixed> $configuration */
    private static function hypothesisOptions(array $configuration, mixed $before, mixed $after, mixed $selected = []): array
    {
        $marked = [];
        foreach ([$before, $after] as $phase) {
            if (! is_array($phase)) {
                continue;
            }
            foreach (is_array($phase['rows'] ?? null) ? $phase['rows'] : [] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $answer = mb_strtolower(trim((string) ($row['answer'] ?? '')), 'UTF-8');
                if (in_array($answer, ['yes', 'да'], true)) {
                    $marked[(string) ($row['key'] ?? '')] = true;
                }
            }
        }

        $options = [];
        foreach (is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = trim((string) ($row['key'] ?? ''));
            $label = trim((string) ($row['label'] ?? ''));
            if ($key !== '' && $label !== '' && (isset($marked[$key]) || in_array($key, self::hypothesisKeys($selected), true))) {
                $options[$key] = $label;
            }
        }

        return $options;
    }

    /** @return list<string> */
    private static function hypothesisKeys(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $key): string => trim((string) $key), $value),
            static fn (string $key): bool => $key !== '',
        )));
    }

    /** @param array<string,mixed> $configuration */
    private static function entityRecordsField(array $configuration): Repeater
    {
        return Repeater::make('entity_records')
            ->label(__('Внутренние записи о сущностях'))
            ->schema([
                Select::make('location')
                    ->label(__('Место'))
                    ->options(self::simpleOptions($configuration['entity_location_options'] ?? []))
                    ->searchable()
                    ->required(),
                Select::make('entity_type')
                    ->label(__('Вид сущности'))
                    ->options(self::simpleOptions($configuration['entity_type_options'] ?? []))
                    ->searchable()
                    ->required(),
                TextInput::make('quantity')
                    ->label(__('Количество'))
                    ->numeric()
                    ->minValue(1)
                    ->required(),
                ToggleButtons::make('tor_rotation')
                    ->label(__('Тор вращения'))
                    ->options(self::simpleOptions($configuration['entity_tor_options'] ?? ['R' => 'Вправо', 'L' => 'Влево']))
                    ->inline()
                    ->required(),
                Select::make('cause_ids')
                    ->label(__('Причины'))
                    ->options(fn (Get $get): array => self::allowedCauseOptions($get))
                    ->multiple()
                    ->searchable(),
                Textarea::make('cause_note')
                    ->label(__('Пояснение причины'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->defaultItems(0)
            ->addActionLabel(__('Добавить запись'))
            ->reorderable()
            ->collapsible()
            ->itemLabel(fn (array $state): string => trim(implode(' · ', array_filter([
                $state['location'] ?? null,
                $state['entity_type'] ?? null,
            ]))) ?: __('Новая запись'))
            ->columnSpanFull();
    }

    /** @param array<string, mixed> $configuration */
    private static function sequenceField(array $configuration): Repeater
    {
        $hasSequence = collect(is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [])
            ->contains(static fn (mixed $row): bool => is_array($row) && is_array($row['choices'] ?? null) && $row['choices'] !== []);

        return Repeater::make('sequence')
            ->label(__('Формула по зонам'))
            ->schema([
                ToggleButtons::make('value')->label(__('Вариант'))->options(self::sequenceOptions($configuration))->inline()->required(),
            ])
            ->minItems(4)
            ->maxItems(4)
            ->defaultItems($hasSequence ? 4 : 0)
            ->addable($hasSequence)
            ->deletable($hasSequence)
            ->reorderable(false)
            ->visible($hasSequence)
            ->columnSpanFull();
    }

    private static function subtestsField(MedicalTestDefinition $test, bool $compactRows = false): Repeater
    {
        $configuration = self::sessionConfiguration($test);
        $subtests = $configuration['subtests'] ?? [];

        return Repeater::make('subtests')
            ->label(__('Подтесты'))
            ->schema([
                Hidden::make('key')->dehydrated(),
                TextInput::make('display_code')->label(__('Постоянный код'))->readOnly()->dehydrated(),
                Hidden::make('type')->dehydrated(),
                Hidden::make('allowed_cause_ids')->dehydrated(),
                Hidden::make('method_options')->dehydrated(),
                Hidden::make('movement_options')->dehydrated(),
                Hidden::make('energy_enabled')->dehydrated(),
                Hidden::make('tor_enabled')->dehydrated(),
                Hidden::make('index_enabled')->dehydrated(),
                Hidden::make('choices')->dehydrated(),
                Toggle::make('enabled')->label(__('Включить подтест'))->live(),
                TextInput::make('label')->label(__('Подтест'))->readOnly()->dehydrated()->columnSpanFull(),
                ToggleButtons::make('index')
                    ->label(__('Общий индекс'))
                    ->options([0 => '0', 1 => '1', 2 => '2', 3 => '3'])
                    ->inline()
                    ->live()
                    ->afterStateUpdated(static function (Set $set, mixed $state): void {
                        if ((int) $state === 0) {
                            self::clearCauses($set);
                        }
                    })
                    ->visible(fn (Get $get): bool => $get('type') === MedicalTestType::T2->value && (bool) ($get('index_enabled') ?? true)),
                Select::make('cause_ids')
                    ->label(__('Причины метода'))
                    ->options(fn (Get $get): array => self::allowedCauseOptions($get))
                    ->multiple()
                    ->searchable()
                    ->live()
                    ->visible(fn (Get $get): bool => $get('type') === MedicalTestType::T2->value && (bool) ($get('index_enabled') ?? true) && (int) ($get('index') ?? 0) > 0),
                Select::make('primary_cause_ids')
                    ->label(__('Главные причины'))
                    ->options(fn (Get $get): array => self::allowedCauseOptions($get))
                    ->multiple()
                    ->searchable()
                    ->helperText(__('До шести причин на регион.'))
                    ->visible(fn (Get $get): bool => $get('type') === MedicalTestType::T2->value && (bool) ($get('index_enabled') ?? true) && (int) ($get('index') ?? 0) > 0 && (array) $get('cause_ids') !== []),
                TextInput::make('energy')->label(__('Энергетический потенциал'))->numeric()->minValue(0)->maxValue(1000)->visible(fn (Get $get): bool => (bool) $get('enabled') && (bool) $get('energy_enabled')),
                ToggleButtons::make('tor_direction')->label(__('Тор-поле'))->options(['R' => __('Вправо'), 'L' => __('Влево')])->inline()->visible(fn (Get $get): bool => (bool) $get('enabled') && (bool) $get('tor_enabled')),
                self::subtestRowsField('rows', 'Позиции', (int) $test->getKey(), $configuration, $compactRows)->visible(fn (Get $get): bool => (bool) $get('enabled')),
                self::subtestRowsField('provoking_points', __('Провоцирующие точки'), (int) $test->getKey(), $configuration, $compactRows)->visible(fn (Get $get): bool => (bool) $get('enabled') && $get('type') === MedicalTestType::T6->value),
                Repeater::make('feelings')->label(__('Чувства'))->schema(self::rowSchema($configuration, $compactRows))->addable(false)->deletable(false)->reorderable(false)->extraItemActions(self::rowExtraActions((int) $test->getKey(), $compactRows))->itemLabel($compactRows ? self::compactRowItemLabel() : null)->visible(fn (Get $get): bool => (bool) $get('enabled') && self::subtestHasFeelings($configuration, (string) $get('key'))),
                Select::make('method')
                    ->label(__('Метод'))
                    ->options(fn (Get $get): array => self::simpleOptions($get('method_options')))
                    ->nullable()
                    ->visible(fn (Get $get): bool => (bool) $get('enabled') && (array) $get('method_options') !== []),
                Select::make('movement')->label(__('Движение провокации'))->options(fn (Get $get): array => self::movementOptions($get('movement_options')))->nullable()->visible(fn (Get $get): bool => (bool) $get('enabled') && $get('type') === MedicalTestType::T6->value),
                TextInput::make('pain_intensity')->label(__('Интенсивность боли'))->numeric()->minValue(0)->maxValue(10)->visible(fn (Get $get): bool => (bool) $get('enabled') && $get('type') === MedicalTestType::T6->value),
                TextInput::make('tl_reduction_percent')->label(__('Снижение боли TL, %'))->numeric()->minValue(-100)->maxValue(100)->visible(fn (Get $get): bool => (bool) $get('enabled') && $get('type') === MedicalTestType::T6->value),
            ])
            ->addable(false)
            ->deletable(false)
            ->reorderable(false)
            ->visible($subtests !== [])
            ->columnSpanFull();
    }

    /** @param array<string, mixed> $configuration */
    private static function subtestHasFeelings(array $configuration, string $key): bool
    {
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (is_array($subtest)
                && (string) ($subtest['key'] ?? '') === $key
                && is_array($subtest['feelings'] ?? null)
                && $subtest['feelings'] !== []) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed>|null $configuration */
    private static function subtestRowsField(string $name = 'rows', string $label = 'Позиции', ?int $testId = null, ?array $configuration = null, bool $compactRows = false): Repeater
    {
        return Repeater::make($name)
            ->label(__($label))
            ->schema(self::rowSchema($configuration, $compactRows))
            ->addable(false)
            ->deletable(false)
            ->reorderable(false)
            ->extraItemActions(self::rowExtraActions($testId, $compactRows))
            ->itemLabel($compactRows ? self::compactRowItemLabel() : null)
            ->columnSpanFull();
    }

    private static function rowsField(MedicalTestDefinition $test, bool $compactRows = false): Repeater
    {
        $configuration = self::sessionConfiguration($test);

        return Repeater::make('rows')
            ->label(__('Позиции и стороны'))
            ->schema(self::rowSchema($configuration, $compactRows))
            ->addable(false)
            ->deletable(false)
            ->reorderable(false)
            ->extraItemActions(self::rowExtraActions((int) $test->getKey(), $compactRows))
            ->itemLabel($compactRows ? self::compactRowItemLabel() : null)
            ->visible(fn (): bool => is_array($configuration['rows'] ?? null) && $configuration['rows'] !== [])
            ->columnSpanFull();
    }

    /** @param array<string, mixed> $configuration */
    private static function feelingsField(array $configuration, ?int $testId = null, bool $compactRows = false): Repeater
    {
        return Repeater::make('feelings')
            ->label(__('Непроработанные чувства'))
            ->schema(self::rowSchema($configuration, $compactRows))
            ->addable(false)
            ->deletable(false)
            ->reorderable(false)
            ->visible(is_array($configuration['feelings'] ?? null) && $configuration['feelings'] !== [])
            ->extraItemActions(self::rowExtraActions($testId, $compactRows))
            ->itemLabel($compactRows ? self::compactRowItemLabel() : null)
            ->columnSpanFull();
    }

    /** @return list<Action> */
    private static function rowExtraActions(?int $testId, bool $compactRows): array
    {
        return $compactRows ? [] : [self::addCauseAction($testId), self::copyCausesAction()];
    }

    private static function compactRowItemLabel(): Closure
    {
        return static fn (array $state): string => trim((string) ($state['label'] ?? ''));
    }

    private static function addCauseAction(?int $testId = null): Action
    {
        return Action::make('addCause')
            ->label(__('+ Другая причина'))
            ->icon('heroicon-o-plus')
            ->color('gray')
            ->schema([
                Select::make('cause_id')
                    ->label(__('Причина из общего справочника'))
                    ->options(fn (): array => self::globalCauseOptions())
                    ->getSearchResultsUsing(fn (string $search): array => self::globalCauseOptions($search))
                    ->searchable()
                    ->required()
                    ->helperText(__('Поиск проверяет название, группу и синонимы до создания новой причины.'))
                    ->createOptionForm([
                        TextInput::make('name')
                            ->label(__('Название причины'))
                            ->required()
                            ->maxLength(255),
                        Textarea::make('synonyms')
                            ->label(__('Синонимы'))
                            ->rows(3)
                            ->helperText(__('По одному синониму в строке')),
                        TextInput::make('group_name')
                            ->label(__('Группа'))
                            ->maxLength(255),
                        Textarea::make('tooltip')
                            ->label(__('Подсказка'))
                            ->rows(2)
                            ->maxLength(4000),
                    ])
                    ->createOptionUsing(static function (array $data): int {
                        $actor = Auth::user();
                        if (! $actor instanceof User) {
                            abort(403);
                        }

                        return (int) app(SaveMedicalCauseDefinition::class)->handle($actor, $data)->getKey();
                    }),
                Select::make('apply_test_ids')
                    ->label(__('Применить к…'))
                    ->options(fn (): array => app(MedicalClinicalCatalog::class)->testOptions(app(OrganizationContext::class)->id()))
                    ->multiple()
                    ->searchable()
                    ->helperText(__('Необязательно. Связь добавится к выбранным тестам в каталоге.')),
            ])
            ->modalSubmitActionLabel(__('Добавить причину'))
            ->action(function (array $arguments, array $data, Repeater $component) use ($testId): void {
                $causeId = (int) ($data['cause_id'] ?? 0);
                if ($causeId < 1) {
                    return;
                }

                $applyTestIds = is_array($data['apply_test_ids'] ?? null) ? $data['apply_test_ids'] : [];
                $actor = Auth::user();
                if ($applyTestIds !== []) {
                    if (! $actor instanceof User) {
                        abort(403);
                    }

                    try {
                        app(ApplyMedicalCauseToTests::class)->handle($actor, $causeId, $applyTestIds);
                    } catch (AuthorizationException) {
                        Notification::make()
                            ->danger()
                            ->title(__('Недостаточно прав для изменения каталога'))
                            ->body(__('Выберите причину из уже разрешённых для строки или попросите администратора применить её к тесту в CRM.'))
                            ->send();

                        return;
                    } catch (ValidationException $exception) {
                        $message = collect($exception->errors())->flatten()->first();
                        Notification::make()
                            ->danger()
                            ->title(__('Причину не удалось применить'))
                            ->body(is_string($message) ? $message : __('Проверьте выбранные тесты.'))
                            ->send();

                        return;
                    }
                }

                $state = $component->getState();
                if (! is_array($state)) {
                    return;
                }
                $itemKey = (string) ($arguments['item'] ?? '');
                $item = $state[$itemKey] ?? null;
                if (! is_array($item)) {
                    return;
                }

                $allowed = is_array($item['allowed_cause_ids'] ?? null)
                    ? array_values(array_unique(array_map('intval', $item['allowed_cause_ids'])))
                    : [];
                $currentTestWasSelected = $testId !== null && in_array($testId, array_map('intval', $applyTestIds), true);
                if (! in_array($causeId, $allowed, true) && $currentTestWasSelected) {
                    $allowed[] = $causeId;
                    $item['allowed_cause_ids'] = array_values(array_unique($allowed));
                }

                if (! in_array($causeId, $allowed, true)) {
                    Notification::make()
                        ->warning()
                        ->title(__('Причина найдена в общем справочнике'))
                        ->body(__('Чтобы выбрать её в этой строке, укажите текущий тест в поле «Применить к…» или настройте связь в CRM.'))
                        ->actions([
                            Action::make('configureCause')
                                ->label(__('Открыть CRM'))
                                ->url(MedicalClinicalCatalogConfiguration::getUrl())
                                ->button(),
                        ])
                        ->send();

                    return;
                }

                $selected = is_array($item['cause_ids'] ?? null) ? array_map('intval', $item['cause_ids']) : [];
                $item['cause_ids'] = array_values(array_unique([...$selected, $causeId]));
                $state[$itemKey] = $item;
                $component->state($state);
                Notification::make()->success()->title(__('Причина добавлена к строке'))->send();
            });
    }

    /** @return array<int, string> */
    private static function globalCauseOptions(string $term = ''): array
    {
        return app(MedicalCauseDirectory::class)
            ->search(app(OrganizationContext::class)->id(), $term)
            ->mapWithKeys(static function (MedicalCauseDefinition $cause): array {
                $label = filled($cause->group_name)
                    ? $cause->group_name.': '.MedicalClinicalCatalog::causeDisplayName((string) $cause->name)
                    : MedicalClinicalCatalog::causeDisplayName((string) $cause->name);

                return [(int) $cause->getKey() => $label];
            })
            ->all();
    }

    private static function copyCausesAction(): Action
    {
        return Action::make('copyCauses')
            ->label(__('Также, как в прошлой'))
            ->icon('heroicon-o-clipboard-document')
            ->color('gray')
            ->action(static function (array $arguments, Repeater $component): void {
                $state = $component->getState();
                if (! is_array($state)) {
                    return;
                }
                $itemKey = (string) ($arguments['item'] ?? '');
                $keys = array_map('strval', array_keys($state));
                $index = array_search($itemKey, $keys, true);
                if ($index === false || $index < 1 || ! is_array($state[$itemKey] ?? null)) {
                    Notification::make()->warning()->title(__('Для первой строки нет предыдущих причин'))->send();

                    return;
                }
                $previous = $state[$keys[$index - 1]] ?? null;
                if (! is_array($previous)) {
                    return;
                }
                $state[$itemKey]['cause_ids'] = is_array($previous['cause_ids'] ?? null) ? array_values($previous['cause_ids']) : [];
                $state[$itemKey]['primary_cause_ids'] = is_array($previous['primary_cause_ids'] ?? null)
                    ? array_values($previous['primary_cause_ids'])
                    : (($previous['primary_cause_id'] ?? null) === null ? [] : [(int) $previous['primary_cause_id']]);
                $component->state($state);
            });
    }

    /**
     * @param array<string, mixed>|null $configuration
     * @return list<\Filament\Schemas\Components\Component>
     */
    private static function rowSchema(?array $configuration = null, bool $compactRows = false): array
    {
        $configuration ??= [];
        $rowOptionMap = self::rowOptionMap($configuration);
        $rowOptions = static function (Get $get, string $field) use ($rowOptionMap): array {
            $state = $get($field);
            if (is_array($state)) {
                return $state;
            }

            $key = trim((string) $get('key'));
            $options = $rowOptionMap[$key][$field] ?? [];

            return is_array($options) ? $options : [];
        };

        $hidden = static function (string $name): Hidden {
            return Hidden::make($name)->dehydrated();
        };

        $hiddenOptions = static function (string $name) use ($compactRows): ?Hidden {
            return $compactRows ? null : Hidden::make($name)->dehydrated();
        };

        $optionHiddenFields = [
            'deviation_options',
            'tone_options',
            'finding_options',
            'answer_options',
            'tor_options',
            'tag_options',
            'tag_hints',
            'symptom_options',
            'unit_options',
            'phase_options',
        ];
        $hiddenFields = $compactRows ? [] : array_map($hidden, [
            'key',
            'label',
            'dedupe_key',
            'side',
            'linked_segment',
            'method',
            'input_mode',
            'index_enabled',
            'allowed_cause_ids',
            'finding_enabled',
            'answer_enabled',
            'tag_selection_enabled',
            'pain_enabled',
            'angle_enabled',
            'angle_min',
            'angle_max',
            'fixed_movement_phase',
            'measurement_min',
            'measurement_max',
        ]);
        if (! $compactRows) {
            $hiddenFields = [
                ...$hiddenFields,
                ...array_map($hiddenOptions, $optionHiddenFields),
            ];
        }

        $labelField = $compactRows ? [] : [
            Placeholder::make('label_display')->hiddenLabel()->content(fn (Get $get): string => (string) $get('label'))->columnSpanFull(),
        ];
        $linkedSegmentField = ! $compactRows || self::configurationHasRowValue($configuration, 'linked_segment')
            ? [Placeholder::make('linked_segment_display')->hiddenLabel()->content(fn (Get $get): string => filled($get('linked_segment')) ? __('Связанный сегмент: :segment', ['segment' => $get('linked_segment')]) : '')->visible(fn (Get $get): bool => filled($get('linked_segment')))->columnSpanFull()]
            : [];
        $causeFields = ! $compactRows || self::configurationHasRowValue($configuration, 'cause_ids')
            ? [
                Select::make('cause_ids')->label(__('Причины по результатам тестов'))->options(fn (Get $get): array => self::allowedCauseOptions($get))->multiple()->searchable()->visible(fn (Get $get): bool => self::rowNeedsCauses($get))->live()->dehydratedWhenHidden(),
                Select::make('primary_cause_ids')->label(__('Главные причины'))->options(fn (Get $get): array => self::allowedCauseOptions($get))->multiple()->searchable()->helperText(__('До шести причин на регион.'))->visible(fn (Get $get): bool => self::rowNeedsCauses($get) && is_array($get('cause_ids')) && $get('cause_ids') !== [])->dehydratedWhenHidden(),
            ]
            : [];

        return [
            ...$hiddenFields,
            ...$labelField,
            ...$linkedSegmentField,
            Group::make()
                ->schema(fn (Get $get): array => self::rowInputSchema($get, $rowOptions))
                ->columnSpanFull(),
            ...$causeFields,
        ];
    }

    private static function configurationHasRowValue(array $configuration, string $field): bool
    {
        $collections = [
            $configuration['rows'] ?? [],
            $configuration['feelings'] ?? [],
        ];
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            $collections[] = $subtest['rows'] ?? [];
            $collections[] = $subtest['provoking_points'] ?? [];
            $collections[] = $subtest['feelings'] ?? [];
        }

        foreach ($collections as $rows) {
            if (! is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                if (is_array($row) && filled($row[$field] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<\Filament\Schemas\Components\Component> */
    private static function rowInputSchema(Get $get, Closure $rowOptions): array
    {
        $mode = (string) $get('input_mode');
        $schema = [];

        if ((bool) $get('index_enabled')) {
            $schema[] = ToggleButtons::make('index')
                ->label(__('Индекс'))
                ->options([0 => '0', 1 => '1', 2 => '2', 3 => '3'])
                ->inline()
                ->live()
                ->dehydratedWhenHidden()
                ->afterStateUpdated(static function (Set $set, mixed $state): void {
                    if ((int) $state === 0) {
                        self::clearCauses($set);
                    }
                });
        }

        if (in_array($mode, ['tone', 'traction'], true)) {
            $schema[] = Select::make('tone')
                ->label(__('Тонус'))
                ->options(fn (Get $get): array => self::toneOptions($rowOptions($get, 'tone_options')))
                ->visible(fn (Get $get): bool => ! (bool) $get('index_enabled') || (int) ($get('index') ?? 0) > 0)
                ->live()
                ->dehydratedWhenHidden();
            $schema[] = Placeholder::make('traction_warning')
                ->hiddenLabel()
                ->content(__('вытяжение в этом отделе не делать'))
                ->extraAttributes(['class' => 'text-amber-700 font-semibold'])
                ->visible(fn (Get $get): bool => in_array(mb_strtolower(trim((string) $get('tone')), 'UTF-8'), ['hypotone', 'гипотонус'], true))
                ->columnSpanFull();
        }

        if ((bool) ($get('finding_enabled') ?? true) && in_array($mode, ['finding', 'finding_list'], true)) {
            $schema[] = Select::make('finding')
                ->label(__('Находка'))
                ->options(fn (Get $get): array => self::findingOptions($rowOptions($get, 'finding_options')))
                ->live()
                ->dehydratedWhenHidden()
                ->afterStateUpdated(static function (Set $set, mixed $state): void {
                    if (! filled($state)) {
                        self::clearCauses($set);
                    }
                });
        }

        if ((bool) ($get('answer_enabled') ?? true) && in_array($mode, ['yesno', 'finding_list', 'energy_chakra'], true)) {
            $schema[] = CompactToggleButtons::make('answer')
                ->label(__('Ответ'))
                ->options(fn (Get $get): array => self::answerOptions($rowOptions($get, 'answer_options')))
                ->inline()
                ->live()
                ->dehydratedWhenHidden()
                ->afterStateUpdated(static function (Set $set, mixed $state): void {
                    if ((string) $state !== 'yes') {
                        self::clearCauses($set);
                    }
                });
        }

        if (! (bool) $get('tag_selection_enabled') && in_array($mode, ['finding', 'finding_list', 'visual', 'energy_chakra'], true)) {
            $schema[] = Toggle::make('marked')
                ->label(__('Отмечено'))
                ->visible(fn (Get $get): bool => ! (bool) $get('index_enabled') || (int) ($get('index') ?? 0) !== 0)
                ->live()
                ->dehydratedWhenHidden()
                ->afterStateUpdated(static function (Set $set, mixed $state): void {
                    if (! $state) {
                        self::clearCauses($set);
                    }
                });
        }

        if ($mode === 'visual') {
            $schema[] = Select::make('deviation')
                ->label(__('Отклонение'))
                ->options(fn (Get $get): array => self::deviationOptions($rowOptions($get, 'deviation_options')))
                ->nullable()
                ->live()
                ->dehydratedWhenHidden();
        }

        if ($mode === 'mobility' && (bool) ($get('angle_enabled') ?? true)) {
            $schema[] = TextInput::make('angle')
                ->label(__('Угол, °'))
                ->numeric()
                ->minValue(fn (Get $get): int|float => is_numeric($get('angle_min')) ? (float) $get('angle_min') : 0)
                ->maxValue(fn (Get $get): int|float => is_numeric($get('angle_max')) ? (float) $get('angle_max') : 180)
                ->dehydratedWhenHidden();
        }

        if ($mode === 'measurement') {
            $schema[] = TextInput::make('measurement')
                ->label(__('Замер'))
                ->numeric()
                ->minValue(fn (Get $get): ?float => is_numeric($get('measurement_min')) ? (float) $get('measurement_min') : null)
                ->maxValue(fn (Get $get): ?float => is_numeric($get('measurement_max')) ? (float) $get('measurement_max') : null)
                ->dehydratedWhenHidden();
            $schema[] = Select::make('unit')
                ->label(__('Единица'))
                ->options(fn (Get $get): array => self::simpleOptions($rowOptions($get, 'unit_options')))
                ->nullable()
                ->dehydratedWhenHidden();
            $schema[] = Select::make('movement_phase')
                ->label(__('Фаза движения'))
                ->options(fn (Get $get): array => self::simpleOptions($rowOptions($get, 'phase_options')))
                ->nullable()
                ->dehydrated()
                ->dehydratedWhenHidden()
                ->afterStateHydrated(function (Select $component, mixed $state, Get $get): void {
                    $fixedPhase = $get('fixed_movement_phase');
                    if (! filled($state) && filled($fixedPhase)) {
                        $component->state((string) $fixedPhase);
                    }
                })
                ->visible(fn (Get $get): bool => ! filled($get('fixed_movement_phase')));
            $schema[] = TextInput::make('degrees')->label(__('Градусы'))->numeric()->dehydratedWhenHidden();
            $schema[] = Textarea::make('additional_answers')->label(__('Дополнительные ответы'))->rows(2)->maxLength(2000)->dehydratedWhenHidden();
        }

        if ($mode === 'pain_point') {
            $schema[] = TextInput::make('pain_point')->label(__('Болевая точка'))->maxLength(255)->dehydratedWhenHidden();
        }

        if ((bool) $get('pain_enabled')) {
            $schema[] = TextInput::make('pain_intensity')->label(__('Боль, 0–10'))->numeric()->minValue(0)->maxValue(10)->dehydratedWhenHidden();
        }

        if ($rowOptions($get, 'symptom_options') !== []) {
            $schema[] = Select::make('symptoms')
                ->label(__('Симптомы'))
                ->options(fn (Get $get): array => self::simpleOptions($rowOptions($get, 'symptom_options')))
                ->multiple()
                ->searchable()
                ->dehydratedWhenHidden();
        }

        if ($mode === 'energy_chakra' && $rowOptions($get, 'tor_options') !== []) {
            $schema[] = ToggleButtons::make('chakra_tor')
                ->label(__('Тор вращения чакры'))
                ->options(fn (Get $get): array => self::simpleOptions($rowOptions($get, 'tor_options')))
                ->inline()
                ->dehydratedWhenHidden();
        }

        if ($rowOptions($get, 'tag_options') !== []) {
            $schema[] = Select::make('tag_keys')
                ->label(__('Теги'))
                ->options(fn (Get $get): array => self::simpleOptions($rowOptions($get, 'tag_options')))
                ->multiple()
                ->searchable()
                ->dehydratedWhenHidden();
        }

        if ($rowOptions($get, 'tag_hints') !== []) {
            $schema[] = Placeholder::make('tag_hints_display')
                ->label(__('Утверждённые теги'))
                ->content(fn (Get $get): string => implode(', ', array_values(array_filter(array_map('strval', $rowOptions($get, 'tag_hints'))))))
                ->columnSpanFull();
        }

        if ($mode === 'violation_type') {
            $schema[] = Select::make('violation_type')
                ->label(__('Тип нарушения'))
                ->options(['механическое' => __('Механическое'), 'информационное' => __('Информационное')])
                ->dehydratedWhenHidden();
        }

        return $schema;
    }

    /** @return array<string, array<string, array<mixed>>> */
    private static function rowOptionMap(array $configuration): array
    {
        $fields = [
            'deviation_options',
            'tone_options',
            'finding_options',
            'answer_options',
            'tor_options',
            'tag_options',
            'tag_hints',
            'symptom_options',
            'unit_options',
            'phase_options',
        ];
        $map = [];
        $appendRows = static function (mixed $rows, array $parent) use (&$map, $fields): void {
            if (! is_array($rows)) {
                return;
            }

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $key = trim((string) ($row['key'] ?? ''));
                if ($key === '') {
                    continue;
                }

                $options = [];
                foreach ($fields as $field) {
                    if ($field === 'unit_options') {
                        $options[$field] = array_replace(
                            self::simpleOptions($parent['measurement_units'] ?? []),
                            self::simpleOptions($row['unit_options'] ?? []),
                        );

                        continue;
                    }
                    if ($field === 'phase_options') {
                        $options[$field] = is_array($row['phase_options'] ?? null)
                            ? $row['phase_options']
                            : (is_array($parent['movement_phases'] ?? null) ? $parent['movement_phases'] : []);

                        continue;
                    }
                    if (is_array($row[$field] ?? null)) {
                        $options[$field] = $row[$field];

                        continue;
                    }
                    $options[$field] = is_array($parent[$field] ?? null) ? $parent[$field] : [];
                }
                $map[$key] = $options;
            }
        };

        $appendRows($configuration['rows'] ?? [], $configuration);
        $appendRows($configuration['feelings'] ?? [], $configuration);
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            $subtestConfiguration = array_replace($configuration, $subtest);
            $appendRows($subtest['rows'] ?? [], $subtestConfiguration);
            $appendRows($subtest['provoking_points'] ?? [], $subtestConfiguration);
            $appendRows($subtest['feelings'] ?? [], $subtestConfiguration);
        }

        return $map;
    }

    private static function rowNeedsCauses(Get $get): bool
    {
        return self::rowStateNeedsCauses([
            'finding' => $get('finding'),
            'tone' => $get('tone'),
            'answer' => $get('answer'),
            'index' => $get('index'),
            'marked' => $get('marked'),
            'deviation' => $get('deviation'),
            'tag_selection_enabled' => $get('tag_selection_enabled'),
            'allowed_cause_ids' => $get('allowed_cause_ids'),
        ]);
    }

    private static function rowStateNeedsCauses(array $state): bool
    {
        $finding = mb_strtolower(trim((string) ($state['finding'] ?? '')), 'UTF-8');
        $tone = mb_strtolower(trim((string) ($state['tone'] ?? '')), 'UTF-8');
        $answer = mb_strtolower(trim((string) ($state['answer'] ?? '')), 'UTF-8');

        return (int) ($state['index'] ?? 0) > 0
            || (bool) ($state['marked'] ?? false)
            || in_array($answer, ['yes', 'да'], true)
            || ($answer !== '' && ! in_array($answer, ['no', 'нет', 'normal', 'норма'], true))
            || in_array($tone, ['weakness', 'слабость', 'hypotone', 'гипотонус'], true)
            || ($finding !== '' && ! in_array($finding, ['normal', 'none', 'нет', 'норма'], true))
            || in_array((string) ($state['deviation'] ?? ''), ['yes', 'да', 'true', '1', 'deviation', 'abnormal'], true)
            || ((bool) ($state['tag_selection_enabled'] ?? false) && (array) ($state['allowed_cause_ids'] ?? []) !== []);
    }

    private static function clearCauses(Set $set): void
    {
        $set('cause_ids', []);
        $set('primary_cause_id', null);
        $set('primary_cause_ids', []);
    }

    /** @return array<string, mixed> */
    private static function sessionConfiguration(MedicalTestDefinition $test): array
    {
        $configuration = $test->catalogConfiguration();
        $links = [];
        if ($test->relationLoaded('causeLinks')) {
            foreach ($test->causeLinks as $link) {
                if (! $link->is_active) {
                    continue;
                }
                $scope = $link->scope_key === null ? '__root' : (string) $link->scope_key;
                $links[$scope][] = (int) $link->medical_cause_definition_id;
            }
        }
        foreach ($links as $scope => $causeIds) {
            $links[$scope] = array_values(array_unique($causeIds));
        }

        $rootCauseIds = $links['__root'] ?? [];
        $configuration['cause_ids'] = $rootCauseIds;
        $attachRowCauses = static function (mixed $rows) use ($links, $rootCauseIds): array {
            if (! is_array($rows)) {
                return [];
            }
            foreach ($rows as &$row) {
                if (! is_array($row)) {
                    continue;
                }
                $key = trim((string) ($row['key'] ?? ''));
                $row['cause_ids'] = $key === ''
                    ? $rootCauseIds
                    : array_values(array_unique([...$rootCauseIds, ...($links[$key] ?? [])]));
            }
            unset($row);

            return array_values($rows);
        };
        $configuration['rows'] = $attachRowCauses($configuration['rows'] ?? []);
        $subtests = [];
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            $key = trim((string) ($subtest['key'] ?? ''));
            $subtest['cause_ids'] = $key === ''
                ? $rootCauseIds
                : array_values(array_unique([...$rootCauseIds, ...($links[$key] ?? [])]));
            $subtest['rows'] = $attachRowCauses($subtest['rows'] ?? []);
            $subtest['provoking_points'] = $attachRowCauses($subtest['provoking_points'] ?? []);
            $subtest['feelings'] = $attachRowCauses($subtest['feelings'] ?? []);
            $subtests[] = $subtest;
        }
        $configuration['subtests'] = $subtests;
        $configuration['feelings'] = $attachRowCauses($configuration['feelings'] ?? []);

        if (($configuration['tag_source'] ?? null) === 'problem_tags'
            || (is_array($configuration['tag_bindings'] ?? null) && $configuration['tag_bindings'] !== [])) {
            $tagNames = is_array($configuration['tag_names'] ?? null)
                ? array_values(array_filter(array_map('strval', $configuration['tag_names'])))
                : [];
            $tagIds = is_array($configuration['tag_ids'] ?? null)
                ? array_values(array_filter(array_map('intval', $configuration['tag_ids']), static fn (int $id): bool => $id > 0))
                : [];
            $tagBindings = is_array($configuration['tag_bindings'] ?? null) ? $configuration['tag_bindings'] : [];
            $boundTagIds = [];
            foreach ($tagBindings as $binding) {
                if (is_array($binding) && is_numeric($binding['tag_id'] ?? null)) {
                    $boundTagIds[] = (int) $binding['tag_id'];
                }
            }
            $rootTagIds = $tagBindings === [] ? $tagIds : array_values(array_diff($tagIds, array_values(array_unique($boundTagIds))));
            $scopedTagIds = [];
            foreach ($tagBindings as $binding) {
                if (! is_array($binding) || ! is_numeric($binding['tag_id'] ?? null)) {
                    continue;
                }
                $tagId = (int) $binding['tag_id'];
                $scopeKey = $binding['scope_key'] ?? null;
                if ($scopeKey === null || trim((string) $scopeKey) === '') {
                    $rootTagIds[] = $tagId;
                } else {
                    $scopedTagIds[trim((string) $scopeKey)][] = $tagId;
                }
            }
            $rootTagIds = array_values(array_unique($rootTagIds));
            foreach ($scopedTagIds as $scopeKey => $ids) {
                $scopedTagIds[$scopeKey] = array_values(array_unique($ids));
            }
            $tagOptions = app(MedicalClinicalCatalog::class)->problemTagIdOptions(
                app(OrganizationContext::class)->id(),
                $rootTagIds === [] ? $tagNames : [],
                $rootTagIds,
            );
            $scopedTagOptions = [];
            foreach ($scopedTagIds as $scopeKey => $ids) {
                $scopedTagOptions[$scopeKey] = app(MedicalClinicalCatalog::class)->problemTagIdOptions(
                    app(OrganizationContext::class)->id(),
                    [],
                    $ids,
                );
            }
            $attachTagOptions = static function (mixed $rows, ?string $parentScope = null) use ($tagOptions, $scopedTagOptions): array {
                if (! is_array($rows)) {
                    return [];
                }
                foreach ($rows as &$row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $scopeKey = trim((string) ($row['key'] ?? ''));
                    $options = $tagOptions;
                    if ($parentScope !== null && isset($scopedTagOptions[$parentScope])) {
                        $options = array_replace($options, $scopedTagOptions[$parentScope]);
                    }
                    if ($scopeKey !== '' && isset($scopedTagOptions[$scopeKey])) {
                        $options = array_replace($options, $scopedTagOptions[$scopeKey]);
                    }
                    if (($row['tag_selection_enabled'] ?? false) === true || $options !== []) {
                        $row['tag_options'] = $options;
                    }
                }
                unset($row);

                return array_values($rows);
            };
            $configuration['rows'] = $attachTagOptions($configuration['rows'] ?? []);
            $configuration['feelings'] = $attachTagOptions($configuration['feelings'] ?? []);
            foreach ($configuration['subtests'] as &$subtest) {
                if (! is_array($subtest)) {
                    continue;
                }
                $subtestKey = trim((string) ($subtest['key'] ?? ''));
                $subtest['rows'] = $attachTagOptions($subtest['rows'] ?? [], $subtestKey);
                $subtest['feelings'] = $attachTagOptions($subtest['feelings'] ?? [], $subtestKey);
                $subtest['provoking_points'] = $attachTagOptions($subtest['provoking_points'] ?? [], $subtestKey);
            }
            unset($subtest);
        }

        return $configuration;
    }

    /** @return array<string, mixed> */
    private static function blankStructured(MedicalTestDefinition $test): array
    {
        $configuration = self::sessionConfiguration($test);
        $type = $test->type();

        return [
            'before' => self::blankPhase($configuration, $type),
            'after' => self::blankPhase($configuration, $type),
            'general_index' => ['before' => null, 'after' => null],
            'cause_ids' => [],
            'primary_cause_id' => null,
            'primary_cause_ids' => [],
            'tag_ids' => [],
            'global_tag_ids' => [],
            'tag_selection_mirror_ids' => [],
            'tag_selection_legacy_nested_ids' => [],
            'correction_point' => null,
            'violation_type' => null,
            'hypothesis_keys' => [],
            'staff_medication_note' => null,
            'review_again' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function structuredStateForForm(MedicalTestDefinition $test, mixed $stored): array
    {
        $defaults = self::blankStructured($test);
        if (! is_array($stored)) {
            return $defaults;
        }

        $structured = array_replace($defaults, $stored);
        $structured['general_index'] = is_array($stored['general_index'] ?? null)
            ? array_replace($defaults['general_index'], $stored['general_index'])
            : $defaults['general_index'];
        foreach (['before', 'after'] as $phase) {
            $defaultPhase = is_array($defaults[$phase] ?? null) ? $defaults[$phase] : [];
            $storedPhase = is_array($stored[$phase] ?? null) ? $stored[$phase] : [];
            $phaseState = array_replace($defaultPhase, $storedPhase);

            if (is_array($defaultPhase['rows'] ?? null) && $defaultPhase['rows'] !== []) {
                $phaseState['rows'] = self::configuredRowsForForm(
                    $defaultPhase['rows'],
                    is_array($storedPhase['rows'] ?? null) ? $storedPhase['rows'] : [],
                );
            }

            $structured[$phase] = $phaseState;
        }

        return $structured;
    }

    /** @param list<array<string, mixed>> $defaults
     * @param list<array<string, mixed>> $stored
     * @return list<array<string, mixed>>
     */
    private static function configuredRowsForForm(array $defaults, array $stored): array
    {
        if ($stored === []) {
            return array_values($defaults);
        }

        $presentKeys = [];
        foreach ($stored as $row) {
            $key = trim((string) ($row['key'] ?? ''));
            if ($key !== '') {
                $presentKeys[$key] = true;
            }
        }

        $rows = array_values($stored);
        foreach ($defaults as $default) {
            $key = trim((string) ($default['key'] ?? ''));
            if ($key === '' || ! isset($presentKeys[$key])) {
                $rows[] = $default;
                if ($key !== '') {
                    $presentKeys[$key] = true;
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    private static function blankPhase(array $configuration, ?MedicalTestType $type): array
    {
        $rows = [];
        foreach (is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [] as $row) {
            if (is_array($row)) {
                $rows[] = self::blankRow($row, $type, $configuration);
            }
        }
        $subtests = [];
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            $subtestType = self::typeFromString($subtest['type'] ?? null) ?? $type;
            $subtestConfiguration = array_replace($configuration, $subtest);
            $subtestRows = [];
            foreach (is_array($subtest['rows'] ?? null) ? $subtest['rows'] : [] as $row) {
                if (is_array($row)) {
                    $subtestRows[] = self::blankRow($row, $subtestType, $subtestConfiguration);
                }
            }
            $provokingPoints = [];
            foreach (is_array($subtest['provoking_points'] ?? null) ? $subtest['provoking_points'] : [] as $row) {
                if (is_array($row)) {
                    $provokingPoints[] = self::blankRow($row, $subtestType, $subtestConfiguration);
                }
            }
            $defaultSubtests = is_array($configuration['default_subtests'] ?? null) ? $configuration['default_subtests'] : [];
            $subtests[] = [
                'key' => (string) ($subtest['key'] ?? ''),
                'display_code' => (string) ($subtest['display_code'] ?? ''),
                'label' => (string) ($subtest['label'] ?? ''),
                'type' => (string) ($subtest['type'] ?? ($type === null ? '' : $type->value)),
                'enabled' => $defaultSubtests === [] || in_array((string) ($subtest['key'] ?? ''), $defaultSubtests, true),
                'index' => null,
                'allowed_cause_ids' => is_array($subtest['cause_ids'] ?? null) ? array_values($subtest['cause_ids']) : [],
                'cause_ids' => [],
                'primary_cause_id' => null,
                'primary_cause_ids' => [],
                'rows' => $subtestRows,
                'provoking_points' => $provokingPoints,
                'feelings' => array_map(
                    static fn (mixed $row): array => is_array($row) ? self::blankRow($row, $subtestType, $subtestConfiguration) : [],
                    is_array($subtest['feelings'] ?? null) ? $subtest['feelings'] : [],
                ),
                'energy' => null,
                'tor_direction' => null,
                'method_options' => is_array($subtest['method_options'] ?? null) ? array_values($subtest['method_options']) : [],
                'method' => null,
                'movement_options' => is_array($subtestConfiguration['movement_options'] ?? null) ? array_values($subtestConfiguration['movement_options']) : [],
                'energy_enabled' => array_key_exists('energy_enabled', $subtest)
                    ? (bool) $subtest['energy_enabled']
                    : array_key_exists('range', $subtest),
                'tor_enabled' => is_array($subtest['choices'] ?? null) && array_intersect(['R', 'L'], array_map('strval', $subtest['choices'])) !== [],
                'index_enabled' => (bool) ($subtest['index_enabled'] ?? true),
                'choices' => is_array($subtest['choices'] ?? null) ? array_values($subtest['choices']) : [],
            ];
        }

        $hasSequence = collect(is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [])
            ->contains(static fn (mixed $row): bool => is_array($row) && is_array($row['choices'] ?? null) && $row['choices'] !== []);

        return [
            'rows' => $rows,
            'entity_records' => [],
            'subtests' => $subtests,
            'sequence' => $hasSequence ? array_fill(0, 4, ['value' => null]) : [],
            'index' => null,
            'allowed_cause_ids' => is_array($configuration['cause_ids'] ?? null) ? array_values($configuration['cause_ids']) : [],
            'cause_ids' => [],
            'primary_cause_id' => null,
            'primary_cause_ids' => [],
            'chakras' => [],
            'energy' => null,
            'tor_direction' => null,
            'movement' => null,
            'pain_intensity' => null,
            'tl_reduction_percent' => null,
            'priority_options' => is_array($configuration['priority_options'] ?? null) ? array_values($configuration['priority_options']) : [],
            'priority_chain' => null,
            'correction_point' => null,
            'violation_type' => null,
            'feelings' => array_map(
                static fn (mixed $row): array => is_array($row) ? self::blankRow($row, $type, $configuration) : [],
                is_array($configuration['feelings'] ?? null) ? $configuration['feelings'] : [],
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    private static function blankRow(array $row, ?MedicalTestType $type, array $configuration = []): array
    {
        $inputMode = match ($type) {
            MedicalTestType::T1, MedicalTestType::T8 => 'tone',
            MedicalTestType::T3, MedicalTestType::T11 => 'finding_list',
            MedicalTestType::T5 => 'yesno',
            MedicalTestType::T6 => 'pain_point',
            MedicalTestType::T9 => 'mobility',
            MedicalTestType::T10 => 'visual',
            MedicalTestType::T12 => 'energy_chakra',
            MedicalTestType::T13 => 'measurement',
            default => 'index',
        };
        if (is_string($row['input_mode'] ?? null) && trim($row['input_mode']) !== '') {
            $inputMode = trim($row['input_mode']);
        }

        return [
            'key' => (string) ($row['key'] ?? ''),
            'label' => (string) ($row['label'] ?? ''),
            'side' => $row['side'] ?? null,
            'linked_segment' => $row['linked_segment'] ?? null,
            'method' => $row['method'] ?? null,
            'dedupe_key' => $row['dedupe_key'] ?? null,
            'index_enabled' => (bool) ($row['index_enabled'] ?? ! in_array($type, [MedicalTestType::T4, MedicalTestType::T5, MedicalTestType::T11, MedicalTestType::T12], true)),
            'input_mode' => $inputMode,
            'tone_options' => is_array($row['tone_options'] ?? ($configuration['tone_options'] ?? null))
                ? ($row['tone_options'] ?? $configuration['tone_options'])
                : [],
            'finding_options' => is_array($row['finding_options'] ?? ($configuration['finding_options'] ?? null))
                ? ($row['finding_options'] ?? $configuration['finding_options'])
                : [],
            'answer_options' => is_array($row['answer_options'] ?? ($configuration['answer_options'] ?? null))
                ? ($row['answer_options'] ?? $configuration['answer_options'])
                : [],
            'finding_enabled' => (bool) ($row['finding_enabled'] ?? ($configuration['finding_enabled'] ?? true)),
            'answer_enabled' => (bool) ($row['answer_enabled'] ?? ($configuration['answer_enabled'] ?? true)),
            'tor_options' => is_array($row['tor_options'] ?? ($configuration['tor_options'] ?? null))
                ? ($row['tor_options'] ?? $configuration['tor_options'])
                : [],
            'tag_options' => is_array($row['tag_options'] ?? ($configuration['tag_options'] ?? null))
                ? ($row['tag_options'] ?? $configuration['tag_options'])
                : [],
            'symptom_options' => is_array($row['symptom_options'] ?? ($configuration['symptom_options'] ?? null))
                ? ($row['symptom_options'] ?? $configuration['symptom_options'])
                : [],
            'pain_enabled' => (bool) ($row['pain_enabled'] ?? ($configuration['pain_enabled'] ?? false)),
            'unit_options' => is_array($row['unit_options'] ?? ($configuration['measurement_units'] ?? null))
                ? ($row['unit_options'] ?? $configuration['measurement_units'])
                : [],
            'phase_options' => is_array($row['phase_options'] ?? ($configuration['movement_phases'] ?? null))
                ? ($row['phase_options'] ?? $configuration['movement_phases'])
                : [],
            'allowed_cause_ids' => is_array($row['cause_ids'] ?? null) ? array_values($row['cause_ids']) : [],
            'deviation_options' => is_array($row['deviation_options'] ?? null) ? $row['deviation_options'] : [],
            'angle_enabled' => (bool) ($row['angle_enabled'] ?? true),
            'index' => null,
            'tone' => null,
            'finding' => null,
            'answer' => null,
            'chakra_tor' => null,
            'symptoms' => [],
            'tag_keys' => [],
            'tag_hints' => is_array($row['tag_hints'] ?? ($configuration['tag_hints'] ?? null))
                ? array_values($row['tag_hints'] ?? $configuration['tag_hints'])
                : [],
            'tag_selection_enabled' => (bool) ($row['tag_selection_enabled'] ?? ($configuration['tag_selection_enabled'] ?? false)),
            'pain_intensity' => null,
            'marked' => false,
            'deviation' => null,
            'angle' => null,
            'angle_min' => is_numeric($row['angle_min'] ?? null) ? (float) $row['angle_min'] : 0,
            'angle_max' => is_numeric($row['angle_max'] ?? null) ? (float) $row['angle_max'] : 180,
            'pain_point' => null,
            'measurement' => null,
            'measurement_min' => is_numeric($row['measurement_min'] ?? null) ? (float) $row['measurement_min'] : null,
            'measurement_max' => is_numeric($row['measurement_max'] ?? null) ? (float) $row['measurement_max'] : null,
            'measurement_value' => null,
            'degrees' => null,
            'movement_phase' => $row['fixed_movement_phase'] ?? null,
            'fixed_movement_phase' => $row['fixed_movement_phase'] ?? null,
            'unit' => null,
            'additional_answers' => null,
            'violation_type' => null,
            'cause_ids' => [],
            'primary_cause_id' => null,
        ];
    }

    private static function definition(int $id): ?MedicalTestDefinition
    {
        if ($id < 1) {
            return null;
        }

        return app(MedicalClinicalCatalog::class)->testSummaryDefinition(
            app(OrganizationContext::class)->id(),
            $id,
        );
    }

    /** @param array<string, mixed> $state */
    private static function itemLabel(array $state): string
    {
        $label = trim((string) ($state['test_label'] ?? __('Тест')));

        return (bool) ($state['review_again'] ?? false) ? $label.' · '.__('перепроверить') : $label;
    }

    private static function testDisplayLabel(MedicalTestDefinition $test, int $position): string
    {
        $label = filled($test->section) ? $test->section.' · '.$test->name : (string) $test->name;
        $code = trim((string) ($test->display_code ?? ''));

        return $code === '' ? $label : $position.' '.$code.' · '.$label;
    }

    private static function measurementSummary(mixed $structured, bool $reviewAgain): string
    {
        if ($reviewAgain) {
            return __('Перепроверить');
        }
        if (! is_array($structured)) {
            return __('Не заполнено');
        }

        $phases = [];
        foreach (['before' => 'До', 'after' => 'После'] as $phase => $label) {
            if (self::containsMeasurement($structured[$phase] ?? null)) {
                $phases[] = __($label.' заполнено');
            }
        }
        if (is_array($structured['general_index'] ?? null)
            && collect($structured['general_index'])->contains(static fn (mixed $value): bool => $value !== null && $value !== '')) {
            $phases[] = __('Общий индекс заполнен');
        }

        return $phases === [] ? __('Не заполнено') : implode(' · ', $phases);
    }

    private static function containsMeasurement(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        foreach (['index', 'tone', 'finding', 'answer', 'deviation', 'angle', 'pain_point', 'measurement', 'measurement_value', 'degrees', 'unit', 'movement_phase', 'additional_answers', 'energy', 'tor_direction', 'method', 'movement', 'pain_intensity', 'tl_reduction_percent', 'tag_keys', 'entity_records', 'cause_note'] as $field) {
            if (array_key_exists($field, $value)
                && ((is_array($value[$field]) && $value[$field] !== [])
                    || (! is_array($value[$field]) && $value[$field] !== null && $value[$field] !== ''))) {
                return true;
            }
        }
        if (($value['marked'] ?? false) === true) {
            return true;
        }
        foreach (['sequence', 'rows', 'feelings', 'subtests', 'provoking_points'] as $field) {
            if (is_array($value[$field] ?? null) && collect($value[$field])->contains(static fn (mixed $child): bool => self::containsMeasurement($child))) {
                return true;
            }
        }

        return false;
    }

    private static function previousAfterLabel(mixed $value): string
    {
        return is_string($value) && trim($value) !== '' ? $value : __('Нет сохранённого значения');
    }

    private static function formulaDisplay(mixed $sequence): string
    {
        if (! is_array($sequence) || $sequence === []) {
            return __('Укажите четыре стороны формулы.');
        }

        $values = array_map(static fn (mixed $item): string => is_array($item)
            ? strtoupper(trim((string) ($item['value'] ?? '')))
            : strtoupper(trim((string) $item)), array_values($sequence));
        $parts = [];
        foreach ($values as $index => $value) {
            if ($index > 0) {
                $previous = $values[$index - 1] ?? '';
                $parts[] = $value !== '' && $value === $previous ? '⚠' : '→';
            }
            $parts[] = $value === '' ? '·' : $value;
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<string, string>
     */
    private static function sequenceOptions(array $configuration): array
    {
        $choices = [];
        foreach (is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [] as $row) {
            if (is_array($row) && is_array($row['choices'] ?? null)) {
                $choices = $row['choices'];
                break;
            }
        }
        if ($choices === []) {
            $choices = ['L', 'R'];
        }

        return self::simpleOptions($choices);
    }

    /**
     * @return array<string, string>
     */
    private static function simpleOptions(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }
        $options = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $optionValue = trim((string) ($value['value'] ?? $value['key'] ?? ''));
                $label = trim((string) ($value['label'] ?? $optionValue));
            } elseif (is_string($key)) {
                $optionValue = trim($key);
                $label = trim((string) $value);
            } else {
                $optionValue = trim((string) $value);
                $label = $optionValue;
            }
            if ($optionValue === '') {
                continue;
            }
            $options[$optionValue] = $label !== '' ? $label : $optionValue;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private static function toneOptions(mixed $values): array
    {
        $options = self::simpleOptions($values);

        return $options !== [] ? $options : [
            'normal' => __('Нормотонус'),
            'hypotone' => __('Гипотонус'),
            'hypertone' => __('Гипертонус'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function findingOptions(mixed $values): array
    {
        $options = self::simpleOptions($values);

        return $options !== [] ? $options : [
            'shift_right' => __('Смещение R'),
            'shift_left' => __('Смещение L'),
            'spasm' => __('Спазм'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function answerOptions(mixed $values): array
    {
        $options = self::simpleOptions($values);

        return $options !== [] ? $options : ['no' => __('Нет'), 'yes' => __('Да')];
    }

    /**
     * @return array<string, string>
     */
    private static function movementOptions(mixed $values): array
    {
        $options = self::simpleOptions($values);

        return $options !== [] ? $options : [
            'standing' => __('Стоя'),
            'bending' => __('Наклон'),
            'rising_from_chair' => __('Подъём со стула'),
            'walking' => __('Ходьба'),
            'rest' => __('Покой'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function deviationOptions(mixed $values): array
    {
        $options = self::simpleOptions($values);

        return $options !== [] ? $options : [
            'normal' => __('Норма'),
            'deviation' => __('Отклонение'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function priorityOptions(mixed $values): array
    {
        $options = self::simpleOptions($values);
        if ($options === []) {
            return [];
        }
        $labels = [
            'deep' => __('Глубокая'),
            'lateral' => __('Латеральная'),
            'front' => __('Передняя'),
            'back' => __('Задняя'),
            'spiral' => __('Спиральная'),
        ];

        $result = [];
        foreach ($options as $key => $label) {
            $result[$key] = $labels[$key] ?? $label;
        }

        return $result;
    }

    /** @return array<string, string> */
    private static function priorityRegionOptions(int $testId): array
    {
        $test = self::definition($testId);
        if (! $test instanceof MedicalTestDefinition) {
            return [];
        }
        $configuration = self::sessionConfiguration($test);
        $options = [];
        $addRows = static function (mixed $rows, string $prefix = '') use (&$options): void {
            if (! is_array($rows)) {
                return;
            }
            foreach ($rows as $row) {
                if (! is_array($row) || ! filled($row['key'] ?? null)) {
                    continue;
                }
                $key = trim((string) $row['key']);
                $label = trim((string) ($row['label'] ?? $key));
                $options[$prefix.$key] = $label;
            }
        };
        $addRows($configuration['rows'] ?? null);
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            $prefix = trim((string) ($subtest['key'] ?? '')).':';
            $addRows($subtest['rows'] ?? null, $prefix);
            $addRows($subtest['provoking_points'] ?? null, $prefix);
        }

        return $options;
    }

    /** @return array<int, string> */
    private static function allowedCauseOptions(Get $get): array
    {
        $allowed = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, is_array($get('allowed_cause_ids')) ? $get('allowed_cause_ids') : []),
            static fn (int $id): bool => $id > 0,
        )));
        $selected = is_array($get('cause_ids')) ? array_map(static fn (mixed $id): int => (int) $id, $get('cause_ids')) : [];
        $options = app(MedicalClinicalCatalog::class)->causeOptionsForSelection(
            app(OrganizationContext::class)->id(),
            [...$allowed, ...$selected],
        );

        return array_intersect_key($options, array_fill_keys([...$allowed, ...$selected], true));
    }

    private static function warnings(Get $get): string
    {
        $structured = $get('structured');
        if (! is_array($structured)) {
            return '';
        }
        $warnings = [];
        $storedWarnings = $structured['evaluation']['warnings'] ?? [];
        if (is_array($storedWarnings)) {
            $warnings = [...$warnings, ...array_filter($storedWarnings, 'is_string')];
        }
        foreach (['before', 'after'] as $phase) {
            $phaseWarnings = $structured[$phase]['warnings'] ?? [];
            if (is_array($phaseWarnings)) {
                $warnings = [...$warnings, ...array_filter($phaseWarnings, 'is_string')];
            }
        }

        return implode(' · ', array_values(array_unique($warnings)));
    }

    private static function criticalEnergyWarningLabel(MedicalTestDefinition $test): string
    {
        $rules = self::sessionConfiguration($test)['rules'] ?? [];
        $warning = is_array($rules) ? trim((string) ($rules['critical_energy_warning'] ?? '')) : '';

        return $warning !== '' ? $warning : __('Критически мало');
    }

    private static function hasCriticalEnergyWarning(MedicalTestDefinition $test, Get $get): bool
    {
        $warning = mb_strtolower(trim(self::criticalEnergyWarningLabel($test)), 'UTF-8');

        return $warning !== '' && str_contains(mb_strtolower(self::warnings($get), 'UTF-8'), $warning);
    }

    private static function typeLabel(?MedicalTestType $type): string
    {
        return match ($type) {
            MedicalTestType::T1 => __('Индекс и тонус по сторонам'),
            MedicalTestType::T2 => __('Метод-компьютер с общим индексом'),
            MedicalTestType::T3 => __('Пальпация по сегментам'),
            MedicalTestType::T4 => __('Четырёхзонная формула'),
            MedicalTestType::T5 => __('Ответы да/нет по позициям'),
            MedicalTestType::T6 => __('Локальные болевые точки'),
            MedicalTestType::T7 => __('Мышца или сегмент'),
            MedicalTestType::T8 => __('Вытяжение и тонус'),
            MedicalTestType::T9 => __('Угол и подвижность'),
            MedicalTestType::T10 => __('Визуальная карта'),
            MedicalTestType::T11 => __('Список находок'),
            MedicalTestType::T12 => __('Энергетические структуры'),
            MedicalTestType::T13 => __('Замеры и ортопедические пробы'),
            null => __('Исторический формат'),
        };
    }

    private static function typeFromString(mixed $value): ?MedicalTestType
    {
        return is_string($value) ? MedicalTestType::tryFrom($value) : null;
    }
}
