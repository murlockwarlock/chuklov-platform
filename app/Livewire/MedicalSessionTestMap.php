<?php

namespace App\Livewire;

use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Sessions\Application\DTOs\MedicalSessionData;
use App\Modules\Sessions\Application\GetSession;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalSessionAuthorization;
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

        $expandedTestIds = array_map('intval', $this->expandedTestIds);
        $this->expandedTestIds = $expandedTestIds;
        if (in_array($testId, $expandedTestIds, true)) {
            $this->expandedTestIds = array_values(array_filter(
                $expandedTestIds,
                static fn (int $expandedTestId): bool => $expandedTestId !== $testId,
            ));

            return;
        }

        $this->expandedTestIds[] = $testId;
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
        $definitions = app(MedicalClinicalCatalog::class)->sessionMapRows(
            app(OrganizationContext::class)->id(),
            $summaryById->keys()->map(static fn (mixed $id): int => (int) $id)->all(),
        );
        $groups = ['main' => [], 'specialized' => []];
        $ordinal = 0;

        foreach ($definitions as $definition) {
            $ordinal++;
            $testId = (int) $definition->getKey();
            $summary = $summaryById->get($testId, []);
            $hasResult = is_array($summary) && $summary !== [];
            $group = $definition->catalog_set === 'specialized' ? 'specialized' : 'main';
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
                'summary' => $hasResult && is_array($summary['summary'] ?? null) ? $summary['summary'] : [],
                'cause_ids' => $hasResult && is_array($summary['cause_ids'] ?? null) ? $summary['cause_ids'] : [],
            ];
        }

        $this->testGroups = $groups;
        $this->data = [
            'test_results' => $summaryResults,
        ];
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
