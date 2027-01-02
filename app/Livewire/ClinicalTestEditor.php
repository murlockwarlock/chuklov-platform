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

    public string $lastSavedDataHash = '';

    public string $saveStatus = 'saved';

    public string $saveError = '';

    private bool $saveInProgress = false;

    public function mount(int $sessionId, int $testId): void
    {
        $this->sessionId = $sessionId;
        $this->testId = $testId;
        $this->authorizeEditor();
        $this->expectedSnapshot = app(MedicalSessionSnapshotHasher::class)->forTest($this->session(), $this->testId);
        $state = $this->editorState();
        $this->form->fill($state);
        $this->lastSavedDataHash = $this->stateHash($this->form->getRawState());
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

    public function save(bool $notify = true): void
    {
        if ($this->saveInProgress) {
            return;
        }

        $this->authorizeEditor();
        $this->saveInProgress = true;
        $this->saveStatus = 'saving';
        $this->saveError = '';
        $validated = [];
        $raw = [];
        $current = [];
        $updatedItem = [];
        try {
            $validated = $this->form->getState();
            $raw = $this->form->getRawState();
            $rawHash = $this->stateHash(is_array($raw) ? $raw : []);
            if ($rawHash === $this->lastSavedDataHash) {
                $this->saveStatus = 'saved';
                $this->dispatchSaveStatus('saved');

                return;
            }
            $current = $this->editorState();
            if ($current === []) {
                $this->setSaveError(__('Не удалось прочитать тест. Обновите страницу и повторите действие.'));
                if ($notify) {
                    Notification::make()
                        ->danger()
                        ->title(__('Тест не сохранён'))
                        ->body($this->saveError)
                        ->send();
                }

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
            $this->lastSavedDataHash = $rawHash;
            $this->saveStatus = 'saved';
            $this->saveError = '';
            $this->dispatchSaveStatus('saved');
            if ($notify) {
                Notification::make()->success()->title(__('Тест сохранён в сеансе'))->send();
            }
            $this->dispatch(
                'clinical-test-editor-saved',
                sessionId: $this->sessionId,
                testId: $this->testId,
                summary: $summary,
            );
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
                $this->setSaveConflict($body);
            } else {
                $this->setSaveError($body);
            }
            if ($notify) {
                Notification::make()
                    ->danger()
                    ->title(__('Изменения не сохранены'))
                    ->body($body)
                    ->persistent()
                    ->send();
            }
        } catch (Throwable $exception) {
            $message = __('Не удалось сохранить тест. Введённые значения остались в форме. Повторите действие.');
            $this->setSaveError($message);
            if ($notify) {
                Notification::make()
                    ->danger()
                    ->title(__('Изменения не сохранены'))
                    ->body($message)
                    ->persistent()
                    ->send();
            }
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

    private function setSaveError(string $message): void
    {
        $this->saveStatus = 'error';
        $this->saveError = $message;
        $this->dispatchSaveStatus('error', $message);
    }

    private function setSaveConflict(string $message): void
    {
        $this->saveStatus = 'conflict';
        $this->saveError = $message;
        $this->dispatchSaveStatus('conflict', $message);
    }

    private function dispatchSaveStatus(string $status, ?string $message = null): void
    {
        $this->dispatch(
            'clinical-test-save-status',
            sessionId: $this->sessionId,
            testId: $this->testId,
            status: $status,
            message: $message ?? '',
        );
    }

    /** @param array<string, mixed> $state */
    private function stateHash(array $state): string
    {
        return hash('sha256', json_encode(
            self::canonicalState($state),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    private static function canonicalState(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::canonicalState(...), $value);
        }

        $keys = array_keys($value);
        sort($keys);
        $normalized = [];
        foreach ($keys as $key) {
            $normalized[(string) $key] = self::canonicalState($value[$key]);
        }

        return $normalized;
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
