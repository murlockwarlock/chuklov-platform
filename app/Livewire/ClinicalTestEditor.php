<?php

namespace App\Livewire;

use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Models\User;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalSessionAuthorization;
use App\Modules\Sessions\Application\MedicalSessionSnapshotHasher;
use App\Modules\Sessions\Application\DTOs\UpdateMedicalSessionTestCommand;
use App\Modules\Sessions\Application\UpdateMedicalSessionTest;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

final class ClinicalTestEditor extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use RestrictsFileUploadsToSchemaComponents;

    #[Locked]
    public int $sessionId = 0;

    #[Locked]
    public int $testId = 0;

    #[Locked]
    public string $expectedSnapshot = '';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    private bool $saveInProgress = false;

    public function mount(int $sessionId, int $testId): void
    {
        $this->sessionId = $sessionId;
        $this->testId = $testId;
        $this->authorizeEditor();
        $this->expectedSnapshot = app(MedicalSessionSnapshotHasher::class)->forTest($this->session(), $this->testId);
        $this->form->fill($this->editorState());
    }

    public function form(Schema $schema): Schema
    {
        $test = $this->definition();
        abort_unless($test instanceof MedicalTestDefinition, 404);

        return $schema
            ->components(ClinicalTestProtocol::editorSchemaFor($test))
            ->statePath('data')
            ->operation('edit');
    }

    public function save(): void
    {
        if ($this->saveInProgress) {
            return;
        }

        $this->authorizeEditor();
        $this->saveInProgress = true;
        $validated = [];
        $raw = [];
        $current = [];
        $updatedItem = [];
        try {
            $validated = $this->form->getState();
            $raw = $this->form->getRawState();
            $current = $this->editorState();
            if ($current === []) {
                Notification::make()
                    ->danger()
                    ->title(__('Тест не сохранён'))
                    ->body(__('Не удалось прочитать тест. Обновите страницу и повторите действие.'))
                    ->send();

                return;
            }

            $updatedItem = ClinicalTestProtocol::mergeEditorState(
                $current,
                is_array($validated) ? $validated : [],
                is_array($raw) ? $raw : [],
            );
            $result = app(UpdateMedicalSessionTest::class)->handle(
                $this->actor(),
                $this->session(),
                new UpdateMedicalSessionTestCommand(
                    testId: $this->testId,
                    test: $updatedItem,
                    expectedSnapshot: $this->expectedSnapshot,
                ),
                $this->session()->client,
            );
            $summary = [];
            if ($result !== null) {
                $savedState = $this->editorState();
                $summary = ClinicalTestProtocol::summaryStateFor([$savedState])[0] ?? [];
            }
            $this->expectedSnapshot = app(MedicalSessionSnapshotHasher::class)->forTest(
                $this->session(),
                $this->testId,
            );
            Notification::make()->success()->title(__('Тест сохранён в сеансе'))->send();
            $this->dispatch(
                'clinical-test-editor-saved',
                sessionId: $this->sessionId,
                testId: $this->testId,
                summary: $summary,
            );
            $this->skipRender();
        } catch (ValidationException $exception) {
            logger()->warning('clinical_test_editor.validation_failed', [
                'organization_id' => app(OrganizationContext::class)->id(),
                'actor_user_id' => $this->actor()->getKey(),
                'session_id' => $this->sessionId,
                'test_id' => $this->testId,
                'error_keys' => array_values(array_map('strval', array_keys($exception->errors()))),
                'error_messages' => collect($exception->errors())
                    ->flatten()
                    ->map(static function (mixed $message): string {
                        $message = (string) $message;
                        $separator = strpos($message, ': ');

                        return $separator === false ? $message : substr($message, $separator + 2);
                    })
                    ->values()
                    ->all(),
                'editor_row_keys' => [
                    'current' => self::structuredRowKeys(
                        is_array($current['structured'] ?? null) ? $current['structured'] : [],
                    ),
                    'validated' => self::structuredRowKeys(
                        is_array($validated['structured'] ?? null) ? $validated['structured'] : [],
                    ),
                    'raw' => self::structuredRowKeys(
                        is_array($raw['structured'] ?? null) ? $raw['structured'] : [],
                    ),
                    'merged' => self::structuredRowKeys(
                        is_array($updatedItem['structured'] ?? null) ? $updatedItem['structured'] : [],
                    ),
                ],
            ]);
            $body = $this->isSnapshotConflict($exception)
                ? __('Тест изменился в другой вкладке, поэтому данные не сохранены. Введённые значения остались в форме. Сверьте актуальные данные и нажмите «Сохранить тест» ещё раз.')
                : (string) collect($exception->errors())->flatten()->first();
            if ($this->isSnapshotConflict($exception)) {
                $this->expectedSnapshot = app(MedicalSessionSnapshotHasher::class)->forTest($this->session(), $this->testId);
            }
            Notification::make()
                ->danger()
                ->title(__('Изменения не сохранены'))
                ->body($body)
                ->persistent()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()
                ->danger()
                ->title(__('Изменения не сохранены'))
                ->body(__('Не удалось сохранить тест. Введённые значения остались в форме. Повторите действие.'))
                ->send();
            report($exception);
        } finally {
            $this->saveInProgress = false;
        }
    }

    public function render(): View
    {
        return view('livewire.clinical-test-editor');
    }

    /** @return array<string, mixed> */
    private function editorState(): array
    {
        return ClinicalTestProtocol::editorStateFor(
            $this->actor(),
            $this->session(),
            $this->session()->client,
            $this->testId,
        );
    }

    private function authorizeEditor(): void
    {
        $session = $this->session();
        app(MedicalSessionAuthorization::class)->authorizeManageSession(
            $this->actor(),
            $session,
            $session->client,
        );
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function session(): MedicalSession
    {
        return MedicalSession::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->whereKey($this->sessionId)
            ->firstOrFail();
    }

    private function definition(): ?MedicalTestDefinition
    {
        if ($this->testId < 1) {
            return null;
        }

        return app(MedicalClinicalCatalog::class)->testDefinition(
            app(OrganizationContext::class)->id(),
            $this->testId,
        );
    }

    private function isSnapshotConflict(ValidationException $exception): bool
    {
        return collect($exception->errors())
            ->flatten()
            ->contains(static fn (mixed $message): bool => str_contains(mb_strtolower((string) $message), 'измен')
                && str_contains(mb_strtolower((string) $message), 'друг'));
    }

    /** @return array<string, list<string>> */
    private static function structuredRowKeys(array $structured): array
    {
        $keys = [];
        foreach (['before', 'after'] as $phase) {
            $rows = $structured[$phase]['rows'] ?? [];
            $keys[$phase] = array_values(array_map(
                static fn (mixed $row): string => is_array($row)
                    ? (string) ($row['key'] ?? '')
                    : get_debug_type($row),
                is_array($rows) ? $rows : [],
            ));
        }

        return $keys;
    }
}
