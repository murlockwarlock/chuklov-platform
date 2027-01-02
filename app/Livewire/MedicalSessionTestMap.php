<?php

namespace App\Livewire;

use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Sessions\Application\DTOs\MedicalSessionData;
use App\Modules\Sessions\Application\DTOs\MedicalSessionRootCauseData;
use App\Modules\Sessions\Application\DTOs\MedicalSessionTestData;
use App\Modules\Sessions\Application\GetSession;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalSessionAuthorization;
use App\Modules\Sessions\Application\SuggestSpecializedTest;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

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
        $rootCauseTiers = $this->rootCauseTiers($source->rootCauses);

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
                'root_cause_tiers' => $rootCauseTiers,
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

    /**
     * @param  list<MedicalSessionRootCauseData>  $rootCauses
     * @return list<array{label:string,names:list<string>}>
     */
    private function rootCauseTiers(array $rootCauses): array
    {
        $primary = [];
        $linked = [];
        foreach ($rootCauses as $rootCause) {
            $name = trim((string) ($rootCause->causeName ?? $rootCause->tagName ?? $rootCause->freeText ?? ''));
            if ($name === '') {
                continue;
            }
            if ($rootCause->isPrimary) {
                $primary[] = $name;
            }
            if ($rootCause->influences !== []) {
                $linked[] = $name;
            }
        }

        $tiers = [];
        if ($primary !== []) {
            $tiers[] = ['label' => __('Основная причина'), 'names' => array_values(array_unique($primary))];
        }
        if ($linked !== []) {
            $tiers[] = ['label' => __('Связанные влияния'), 'names' => array_values(array_unique($linked))];
        }

        return $tiers;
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
