<?php

namespace App\Livewire;

use App\Filament\Pages\MedicalClinicalCatalogConfiguration;
use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Sessions\Application\DTOs\MedicalSessionData;
use App\Modules\Sessions\Application\DTOs\UpdateSessionCommand;
use App\Modules\Sessions\Application\GetSession;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalSessionAuthorization;
use App\Modules\Sessions\Application\MedicalSessionSnapshotHasher;
use App\Modules\Sessions\Application\SuggestSpecializedTest;
use App\Modules\Sessions\Application\UpdateSession;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Placeholder;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

final class MedicalSessionTestMap extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use RestrictsFileUploadsToSchemaComponents;

    #[Locked]
    public int $sessionId = 0;

    #[Locked]
    public string $expectedSnapshot = '';

    /** @var array<string, mixed> */
    public array $data = [];

    private bool $saveInProgress = false;

    public function mount(int $sessionId): void
    {
        $this->sessionId = $sessionId;
        $this->authorizeMap();
        $this->refreshMap();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->operation('edit')
            ->components([
                Placeholder::make('test_catalog_empty')
                    ->content(__('Каталог клинических тестов пока пуст. Настройте его перед заполнением протокола.'))
                    ->visible(fn (): bool => ! app(MedicalClinicalCatalog::class)->hasActiveTests(app(OrganizationContext::class)->id()))
                    ->columnSpanFull(),
                ClinicalTestProtocol::counters(),
                ClinicalTestProtocol::suggestedTest(fn () => app(SuggestSpecializedTest::class)->suggestions(
                    actor: $this->actor(),
                    session: $this->clinicalTestSession(),
                    client: $this->clinicalTestClient(),
                )),
                ClinicalTestProtocol::addTest(),
                ClinicalTestProtocol::field(),
            ]);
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

    public function persistClinicalTestResults(?string $changedKey = null, mixed $changedValue = null): bool
    {
        if ($this->saveInProgress) {
            return false;
        }

        if ($changedKey !== null && ! str_starts_with($changedKey, 'test_results')) {
            return true;
        }

        $summaryResults = is_array($changedValue)
            ? array_values($changedValue)
            : (is_array($this->data['test_results'] ?? null) ? array_values($this->data['test_results']) : []);
        $this->data['test_results'] = $summaryResults;
        $this->saveInProgress = true;

        try {
            $session = $this->clinicalTestSession();
            $source = app(GetSession::class)->handle($this->actor(), $session, $this->clinicalTestClient());
            if (! $source instanceof MedicalSessionData) {
                return false;
            }

            $formData = $this->formDataForUpdate(
                $source,
                ClinicalTestProtocol::mergeSummaryTestResults(
                    ClinicalTestProtocol::fullStateForSession($source, $session, $this->clinicalTestClient()),
                    $summaryResults,
                ),
            );
            $command = UpdateSessionCommand::fromArray($formData);
            $updated = app(UpdateSession::class)->handle(
                $this->actor(),
                $session,
                $command,
                $this->clinicalTestClient(),
            );
            $fresh = $this->clinicalTestSession();
            $this->expectedSnapshot = app(MedicalSessionSnapshotHasher::class)->forSession($fresh);
            $this->data['test_results'] = ClinicalTestProtocol::summaryStateForSession($updated, $fresh, $this->clinicalTestClient());
            $this->form->fill($this->data);
            Notification::make()->success()->title(__('Изменения тестов сохранены'))->send();

            return true;
        } catch (ValidationException $exception) {
            $body = $this->isSnapshotConflict($exception)
                ? __('Сеанс изменился в другой вкладке, поэтому данные тестов не сохранены. Введённые значения остались в карте. Сверьте актуальные данные и повторите сохранение.')
                : (string) collect($exception->errors())->flatten()->first();
            Notification::make()
                ->danger()
                ->title(__('Изменения не сохранены'))
                ->body($body)
                ->persistent()
                ->send();

            return false;
        } catch (Throwable $exception) {
            Notification::make()
                ->danger()
                ->title(__('Изменения не сохранены'))
                ->body(__('Не удалось сохранить тесты. Обновите карту и повторите действие.'))
                ->send();

            report($exception);

            return false;
        } finally {
            $this->saveInProgress = false;
        }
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

        $rows = is_array($this->data['test_results'] ?? null) ? array_values($this->data['test_results']) : [];
        $replaced = false;
        foreach ($rows as $index => $row) {
            if (! is_array($row) || (int) ($row['test_id'] ?? 0) !== $testId) {
                continue;
            }
            if ($summary !== []) {
                $rows[$index] = $summary;
            }
            $replaced = true;
            break;
        }
        if (! $replaced && $summary !== []) {
            $rows[] = $summary;
        }
        $this->data['test_results'] = $rows;
        $this->expectedSnapshot = app(MedicalSessionSnapshotHasher::class)->forSession($this->clinicalTestSession());
        $this->form->fill($this->data);
        $this->unmountAction(cancelParentActions: false);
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

        $this->data = [
            'test_results' => ClinicalTestProtocol::summaryStateForSession($source, $session, $this->clinicalTestClient()),
        ];
        $this->expectedSnapshot = app(MedicalSessionSnapshotHasher::class)->forSession($session);
        $this->form->fill($this->data);
    }

    /** @return array<string, mixed> */
    private function formDataForUpdate(MedicalSessionData $source, array $testResults): array
    {
        return [
            'pain' => $source->pain,
            'pain_vas' => $source->painVas,
            'tests' => $source->tests,
            'observations' => $source->observations,
            'subjective_feelings' => $source->subjectiveFeelings,
            'visual_posture_diagnostics' => $source->visualPostureDiagnostics,
            'measurements' => $source->measurements,
            'root_cause_hypothesis' => $source->rootCauseHypothesis,
            'protocol' => $source->protocol,
            'result' => $source->result,
            'therapist_notes' => $source->therapistNotes,
            'protocol_steps' => $source->protocolSteps,
            'pains' => array_map(static fn ($pain): array => $pain->toArray(), $source->pains),
            'test_results' => $testResults,
            'root_causes' => array_map(static fn ($cause): array => $cause->toArray(), $source->rootCauses),
            'cause_ids' => array_map(static fn (array $cause): int => (int) $cause['id'], $source->causes),
            'causes_manual_override' => $source->causesManualOverride,
            'expected_snapshot' => $this->expectedSnapshot,
        ];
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

    private function isSnapshotConflict(ValidationException $exception): bool
    {
        return collect($exception->errors())
            ->flatten()
            ->contains(static fn (mixed $message): bool => str_contains(mb_strtolower((string) $message), 'измен')
                && str_contains(mb_strtolower((string) $message), 'друг'));
    }
}
