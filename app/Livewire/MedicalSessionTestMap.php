<?php

namespace App\Livewire;

use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Sessions\Application\DTOs\MedicalSessionData;
use App\Modules\Sessions\Application\DTOs\MedicalSessionRootCauseData;
use App\Modules\Sessions\Application\DTOs\MedicalSessionTestData;
use App\Modules\Sessions\Application\DTOs\UpdateSessionCommand;
use App\Modules\Sessions\Application\GetSession;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalSessionAuthorization;
use App\Modules\Sessions\Application\MedicalSessionSnapshotHasher;
use App\Modules\Sessions\Application\SuggestSpecializedTest;
use App\Modules\Sessions\Application\UpdateSession;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Illuminate\Validation\ValidationException;

final class MedicalSessionTestMap extends Component
{
    #[Locked]
    public int $sessionId = 0;

    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $testGroups = [
        'main' => [],
        'specialized' => [],
    ];

    /** @var list<int> */
    public array $expandedTestIds = [];

    /** @var list<int> */
    public array $mountedTestIds = [];

    /** @var array{before:int,after:int,resolved:int,new:int,filled:int,total:int} */
    public array $counters = [
        'before' => 0,
        'after' => 0,
        'resolved' => 0,
        'new' => 0,
        'filled' => 0,
        'total' => 0,
    ];

    /** @var list<array{target_test_id:int,target_test_name:string,reason:string}> */
    public array $recommendations = [];

    /** @var list<array{key:string,label:string,cause_id:int|null,tag_id:int|null,free_text:string|null,is_primary:bool,status:string,region:string|null,influences:list<int>}> */
    public array $rootCauseOptions = [];

    /** @var array<int, list<string>> */
    public array $rootCauseSelections = [
        1 => [],
        2 => [],
        3 => [],
    ];

    #[Locked]
    public string $rootCauseExpectedSnapshot = '';

    public bool $rootCauseSelectionDirty = false;

    private bool $syncingRootCauseState = false;

    /** @var list<array{tier:int,label:string,names:list<string>}> */
    public array $rootCauseSummary = [];

    public string $rootCauseSaveStatus = 'saved';

    public string $rootCauseSaveError = '';

    public bool $showAllAfterTests = false;

    public function mount(int $sessionId): void
    {
        $this->sessionId = $sessionId;
        $this->authorizeMap();
        $this->refreshMap();
    }

    public function toggleTest(int $testId): void
    {
        $this->authorizeMap();
        if (! $this->hasTest($testId)) {
            abort(404);
        }

        $expandedTestIds = array_values(array_unique(array_map('intval', $this->expandedTestIds)));
        $this->expandedTestIds = $expandedTestIds;
        if (in_array($testId, $expandedTestIds, true)) {
            $this->expandedTestIds = array_values(array_filter(
                $expandedTestIds,
                static fn (int $expandedTestId): bool => $expandedTestId !== $testId,
            ));

            return;
        }

        if (! in_array($testId, $this->mountedTestIds, true)) {
            $this->mountedTestIds[] = $testId;
        }
        $this->expandedTestIds[] = $testId;
    }

    public function openSuggestedTest(int $testId): void
    {
        $this->authorizeMap();
        if (! $this->hasTest($testId)) {
            abort(404);
        }

        if (! in_array($testId, $this->mountedTestIds, true)) {
            $this->mountedTestIds[] = $testId;
        }
        if (! in_array($testId, $this->expandedTestIds, true)) {
            $this->expandedTestIds[] = $testId;
        }
    }

    public function updatedRootCauseSelections(mixed $value = null, ?string $key = null): void
    {
        if ($this->syncingRootCauseState) {
            return;
        }

        $this->rootCauseSelectionDirty = true;
        $this->rootCauseSaveStatus = 'dirty';
        $this->rootCauseSaveError = '';
    }

    public function discardRootCauseChanges(): void
    {
        $this->authorizeMap();
        $this->rootCauseSelectionDirty = false;
        $this->rootCauseSaveStatus = 'saved';
        $this->rootCauseSaveError = '';
        $this->refreshMap();
    }

    public function clinicalTestSession(): MedicalSession
    {
        return MedicalSession::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->whereKey($this->sessionId)
            ->firstOrFail();
    }

    public function clinicalTestClient(): Client
    {
        return $this->clinicalTestSession()->client;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    #[On('clinical-test-editor-saved')]
    public function refreshAfterEditorSave(int $sessionId, int $testId, array $summary = []): void
    {
        if ($sessionId !== $this->sessionId || $testId < 1) {
            return;
        }
        $this->authorizeMap();
        if (! $this->hasTest($testId)) {
            return;
        }

        $this->refreshMap();
    }

    public function render(): \Illuminate\Contracts\View\View
    {
        return view('livewire.medical-session-test-map');
    }

    private function refreshMap(): void
    {
        $session = $this->clinicalTestSession();
        $source = app(GetSession::class)->handle($this->actor(), $session, $this->clinicalTestClient());
        abort_unless($source instanceof MedicalSessionData, 404);

        $summaryResults = ClinicalTestProtocol::summaryStateForSession($source, $session, $this->clinicalTestClient());
        $summaryById = collect($summaryResults)->keyBy(static fn (array $row): int => (int) ($row['test_id'] ?? 0));
        $sourceTests = collect($source->testResults)->keyBy(static fn (MedicalSessionTestData $test): int => $test->testId);
        $definitions = app(MedicalClinicalCatalog::class)->sessionMapRows(
            app(OrganizationContext::class)->id(),
            $summaryById->keys()->map(static fn (mixed $id): int => (int) $id)->all(),
        );
        $groups = ['main' => [], 'specialized' => []];
        $ordinal = 0;
        $counters = [
            'before' => 0,
            'after' => 0,
            'resolved' => 0,
            'new' => 0,
            'filled' => 0,
            'total' => $definitions->count(),
        ];
        $this->syncRootCauseState($source, $session);

        foreach ($definitions as $definition) {
            $ordinal++;
            $testId = (int) $definition->getKey();
            $summary = $summaryById->get($testId, []);
            $hasResult = is_array($summary) && $summary !== [];
            $sourceTest = $sourceTests->get($testId);
            $group = $definition->catalog_set === 'specialized' ? 'specialized' : 'main';
            $counts = is_array($summary['summary'] ?? null) ? $summary['summary'] : [];
            $causeLabels = $sourceTest instanceof MedicalSessionTestData
                ? array_values(array_filter(array_map(
                    static fn (array $cause): string => trim((string) ($cause['name'] ?? '')),
                    $sourceTest->causes,
                )))
                : [];

            foreach (['before', 'after', 'resolved', 'new'] as $counter) {
                $counters[$counter] += (int) ($counts[$counter] ?? 0);
            }
            if ($hasResult) {
                $counters['filled']++;
            }

            $groups[$group][] = [
                'test_id' => $testId,
                'ordinal' => $ordinal,
                'display_code' => trim((string) ($definition->display_code ?? '')),
                'name' => (string) $definition->name,
                'section' => (string) ($definition->section ?? ''),
                'is_active' => (bool) $definition->is_active,
                'has_result' => $hasResult,
                'status_label' => $hasResult
                    ? (string) ($summary['status_label'] ?? __('Заполнено'))
                    : __('Не заполнено'),
                'review_again' => $hasResult && (bool) ($summary['review_again'] ?? false),
                'priority' => $hasResult && (bool) ($summary['priority'] ?? false),
                'summary' => $counts,
                'collapsed_summary' => $this->collapsedSummary($hasResult, $counts),
                'cause_ids' => $hasResult && is_array($summary['cause_ids'] ?? null) ? $summary['cause_ids'] : [],
                'cause_labels' => $causeLabels,
                'has_before' => (bool) ($counts['has_before'] ?? false),
                'has_after' => (bool) ($counts['has_after'] ?? false),
            ];
        }

        $validTestIds = collect($groups)->flatten(1)
            ->map(static fn (mixed $test): int => is_array($test) ? (int) ($test['test_id'] ?? 0) : 0)
            ->filter(static fn (int $testId): bool => $testId > 0)
            ->values()
            ->all();
        $this->mountedTestIds = array_values(array_intersect($this->mountedTestIds, $validTestIds));
        $this->expandedTestIds = array_values(array_intersect($this->expandedTestIds, $validTestIds));

        $this->testGroups = $groups;
        $this->counters = $counters;
        $this->recommendations = array_values(array_map(
            static fn (object $suggestion): array => [
                'target_test_id' => (int) $suggestion->targetTestId,
                'target_test_name' => (string) $suggestion->targetTestName,
                'reason' => trim((string) ($suggestion->reason ?? '')),
            ],
            app(SuggestSpecializedTest::class)->suggestions($this->actor(), $session, $this->clinicalTestClient()),
        ));
        $this->data = [
            'test_results' => $summaryResults,
        ];
    }

    public function saveRootCauseTiers(): void
    {
        $this->authorizeMap();
        $session = $this->clinicalTestSession();
        $source = app(GetSession::class)->handle($this->actor(), $session, $this->clinicalTestClient());
        abort_unless($source instanceof MedicalSessionData, 404);

        try {
            $available = $this->rootCauseOptionMap($source);
            $selectedTiers = $this->normalizedRootCauseSelections($available);
            $roots = [];
            $existingKeys = [];

            foreach ($source->rootCauses as $rootCause) {
                $key = $this->rootCauseKey($rootCause);
                $existingKeys[$key] = true;
                $roots[] = $this->rootCausePayload(
                    $rootCause,
                    $selectedTiers[$key] ?? null,
                );
            }

            foreach ($selectedTiers as $key => $tier) {
                if (isset($existingKeys[$key])) {
                    continue;
                }
                $option = $available[$key] ?? null;
                if ($option === null) {
                    throw ValidationException::withMessages([
                        'root_causes' => __('Выбранная первопричина недоступна.'),
                    ]);
                }
                $roots[] = [
                    'cause_id' => $option['cause_id'],
                    'tag_id' => $option['tag_id'],
                    'free_text' => $option['free_text'],
                    'is_primary' => $option['is_primary'],
                    'status' => $option['status'],
                    'region' => $option['region'],
                    'influences' => $option['influences'],
                    'tier' => $tier,
                ];
            }

            $payload = [
                'pain' => $source->pain,
                'tests' => $source->tests,
                'observations' => $source->observations,
                'root_cause_hypothesis' => $source->rootCauseHypothesis,
                'protocol' => $source->protocol,
                'result' => $source->result,
                'root_causes' => $roots,
                'expected_snapshot' => $this->rootCauseExpectedSnapshot,
            ];
            app(UpdateSession::class)->handle(
                $this->actor(),
                $session,
                UpdateSessionCommand::fromArray($payload),
                $this->clinicalTestClient(),
            );
            $this->rootCauseSelectionDirty = false;
            $this->rootCauseSaveStatus = 'saved';
            $this->rootCauseSaveError = '';
            $this->refreshMap();
        } catch (ValidationException $exception) {
            $this->rootCauseSaveStatus = $this->isSnapshotConflict($exception) ? 'conflict' : 'error';
            $this->rootCauseSaveError = $this->isSnapshotConflict($exception)
                ? __('Сеанс изменён в другой вкладке. Загрузите актуальные эшелоны и повторите выбор.')
                : (string) collect($exception->errors())->flatten()->first();
            throw $exception;
        }
    }

    private function syncRootCauseState(MedicalSessionData $source, MedicalSession $session): void
    {
        $available = $this->rootCauseOptionMap($source);
        $this->rootCauseOptions = array_values($available);
        if ($this->rootCauseSelectionDirty) {
            return;
        }

        $selections = [1 => [], 2 => [], 3 => []];
        foreach ($source->rootCauses as $rootCause) {
            if (in_array($rootCause->tier, [1, 2, 3], true)) {
                $selections[$rootCause->tier][] = $this->rootCauseKey($rootCause);
            }
        }

        $this->syncingRootCauseState = true;
        $this->rootCauseSelections = $selections;
        $this->rootCauseSummary = $this->rootCauseSummary($source->rootCauses);
        $this->syncingRootCauseState = false;
        $this->rootCauseExpectedSnapshot = app(MedicalSessionSnapshotHasher::class)->forSessionWithoutTestResults($session);
    }

    private function isSnapshotConflict(ValidationException $exception): bool
    {
        return collect($exception->errors())
            ->flatten()
            ->contains(static fn (mixed $message): bool => str_contains((string) $message, 'изменился в другой вкладке'));
    }

    /**
     * @return array<string, array{key:string,label:string,cause_id:int|null,tag_id:int|null,free_text:string|null,is_primary:bool,status:string,region:string|null,influences:list<int>}>
     */
    private function rootCauseOptionMap(MedicalSessionData $source): array
    {
        $options = [];
        foreach ($source->causes as $cause) {
            $causeId = (int) ($cause['id'] ?? 0);
            if ($causeId < 1) {
                continue;
            }
            $key = 'cause:'.$causeId;
            $options[$key] = [
                'key' => $key,
                'label' => (string) ($cause['name'] ?? __('Причина')),
                'cause_id' => $causeId,
                'tag_id' => null,
                'free_text' => null,
                'is_primary' => false,
                'status' => 'новая',
                'region' => null,
                'influences' => [],
            ];
        }

        foreach ($source->rootCauses as $rootCause) {
            $key = $this->rootCauseKey($rootCause);
            $label = trim((string) ($rootCause->causeName ?? $rootCause->tagName ?? $rootCause->freeText ?? ''));
            $options[$key] = [
                'key' => $key,
                'label' => $label === '' ? __('Сохранённая первопричина') : $label,
                'cause_id' => $rootCause->causeId,
                'tag_id' => $rootCause->tagId,
                'free_text' => $rootCause->freeText,
                'is_primary' => $rootCause->isPrimary,
                'status' => $rootCause->status,
                'region' => $rootCause->region,
                'influences' => $rootCause->influences,
            ];
        }

        return $options;
    }

    /** @param array<string, array{key:string,label:string,cause_id:int|null,tag_id:int|null,free_text:string|null,is_primary:bool,status:string,region:string|null,influences:list<int>}> $available */
    private function normalizedRootCauseSelections(array $available): array
    {
        $selected = [];
        foreach ([1, 2, 3] as $tier) {
            $values = $this->rootCauseSelections[$tier] ?? [];
            if (! is_array($values)) {
                throw ValidationException::withMessages(['root_causes' => __('Выберите первопричины из доступного списка.')]);
            }
            foreach ($values as $value) {
                $key = (string) $value;
                if (! isset($available[$key])) {
                    throw ValidationException::withMessages(['root_causes' => __('Выбранная первопричина недоступна.')]);
                }
                if (isset($selected[$key])) {
                    throw ValidationException::withMessages(['root_causes' => __('Одна первопричина не может находиться сразу в нескольких эшелонах.')]);
                }
                $selected[$key] = $tier;
            }
        }

        return $selected;
    }

    /** @return array{cause_id:int|null,tag_id:int|null,free_text:string|null,is_primary:bool,status:string,region:string|null,influences:list<int>,tier:int|null} */
    private function rootCausePayload(MedicalSessionRootCauseData $rootCause, ?int $tier): array
    {
        return [
            'cause_id' => $rootCause->causeId,
            'tag_id' => $rootCause->tagId,
            'free_text' => $rootCause->freeText,
            'is_primary' => $rootCause->isPrimary,
            'status' => $rootCause->status,
            'region' => $rootCause->region,
            'influences' => $rootCause->influences,
            'tier' => $tier,
        ];
    }

    private function rootCauseKey(MedicalSessionRootCauseData $rootCause): string
    {
        if ($rootCause->causeId !== null && $rootCause->causeId > 0) {
            return 'cause:'.$rootCause->causeId;
        }
        if ($rootCause->tagId !== null && $rootCause->tagId > 0) {
            return 'tag:'.$rootCause->tagId;
        }

        return 'text:'.hash('sha256', mb_strtolower(trim((string) ($rootCause->freeText ?? $rootCause->causeName ?? $rootCause->tagName ?? '')), 'UTF-8'));
    }

    /** @param list<MedicalSessionRootCauseData> $rootCauses */
    private function rootCauseSummary(array $rootCauses): array
    {
        $tiers = [1 => [], 2 => [], 3 => []];
        foreach ($rootCauses as $rootCause) {
            $name = trim((string) ($rootCause->causeName ?? $rootCause->tagName ?? $rootCause->freeText ?? ''));
            if ($name === '' || ! in_array($rootCause->tier, [1, 2, 3], true)) {
                continue;
            }
            $tiers[$rootCause->tier][] = $name;
        }

        $summary = [];
        foreach ($tiers as $tier => $names) {
            $names = array_values(array_unique($names));
            if ($names !== []) {
                $summary[] = [
                    'tier' => $tier,
                    'label' => __('Эшелон :tier', ['tier' => $tier]),
                    'names' => $names,
                ];
            }
        }

        return $summary;
    }

    /**
     * @param  array{before?:int,after?:int,resolved?:int,new?:int}  $counts
     */
    private function collapsedSummary(bool $hasResult, array $counts): string
    {
        if (! $hasResult) {
            return __('Результат ещё не заполнен');
        }

        return __('До: :before · После: :after · Устранено: :resolved · Новых: :new', [
            'before' => (int) ($counts['before'] ?? 0),
            'after' => (int) ($counts['after'] ?? 0),
            'resolved' => (int) ($counts['resolved'] ?? 0),
            'new' => (int) ($counts['new'] ?? 0),
        ]);
    }

    private function hasTest(int $testId): bool
    {
        foreach ($this->testGroups as $tests) {
            foreach ($tests as $test) {
                if ((int) ($test['test_id'] ?? 0) === $testId) {
                    return true;
                }
            }
        }

        return false;
    }

    private function authorizeMap(): void
    {
        app(MedicalSessionAuthorization::class)->authorizeManageSession(
            $this->actor(),
            $this->clinicalTestSession(),
            $this->clinicalTestClient(),
        );
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
