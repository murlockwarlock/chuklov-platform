<?php

namespace App\Filament\Resources\Clients\Resources\Sessions\Pages;

use App\Filament\Pages\MedicalClinicalCatalogConfiguration;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Resources\Sessions\MedicalSessionResource;
use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Filament\Resources\Clients\Resources\Sessions\Schemas\MedicalComplaintSelect;
use App\Filament\Resources\Clients\Resources\Sessions\Schemas\MedicalMeasurementForm;
use App\Filament\Resources\Clients\Resources\Sessions\Schemas\SessionForm;
use App\Filament\Support\ClinicalAiPresentation;
use App\Filament\Support\CrmLabel;
use App\Filament\Support\FormValidationFeedback;
use App\Filament\Support\InteractsWithFormValidationFeedback;
use App\Filament\Support\LocalizedEditRecord;
use App\Models\User;
use App\Modules\AI\Application\Actions\GetClinicalAiResult;
use App\Modules\AI\Application\Actions\GetClinicalSessionDocumentAiResult;
use App\Modules\AI\Application\Actions\ReviewClinicalSessionDocumentAiRun;
use App\Modules\AI\Application\Actions\StartClinicalDocumentAnalysis;
use App\Modules\AI\Application\Actions\StartClinicalSynthesis;
use App\Modules\AI\Application\Actions\StartPostureAnalysis;
use App\Modules\AI\Application\Services\ListClinicalSessionAiRuns;
use App\Modules\AI\Application\Services\ListClinicalSessionDocumentAiRuns;
use App\Modules\AI\Application\Services\ListSessionPostureAiRuns;
use App\Modules\AI\Application\Services\MedicalTest18AiSafety;
use App\Modules\AI\Application\Services\PostureAnalysisAvailability;
use App\Modules\AI\Domain\Enums\AiCapability;
use App\Modules\AI\Domain\Enums\AiRunStatus;
use App\Modules\AI\Domain\Enums\HumanReviewDecision;
use App\Modules\AI\Domain\Enums\HumanReviewReasonCode;
use App\Modules\AI\Domain\Enums\HumanReviewStatus;
use App\Modules\AI\Domain\Models\AiRun;
use App\Modules\Analytics\Application\AcceptAnalyticsClassification;
use App\Modules\Analytics\Application\SuggestAnalyticsTags;
use App\Modules\Analytics\Domain\Enums\ClassificationRunStatus;
use App\Modules\Analytics\Domain\Models\AnalyticsClassificationRun;
use App\Modules\Attachments\Application\AttachmentAuthorization;
use App\Modules\Attachments\Application\ListClientAttachments;
use App\Modules\Attachments\Domain\Enums\AttachmentType;
use App\Modules\Attachments\Domain\Models\MedicalAttachment;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Application\DTOs\MedicalPainData;
use App\Modules\MedicalProfiles\Application\MedicalFrequencyPeriodCatalog;
use App\Modules\MedicalProfiles\Application\MedicalProblemTagCatalog;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Scheduling\Domain\Models\Booking;
use App\Modules\Sessions\Application\AcceptClinicalSessionAiDraft;
use App\Modules\Sessions\Application\AggregateMedicalSessionCauses;
use App\Modules\Sessions\Application\CalculateSessionEffectiveness;
use App\Modules\Sessions\Application\CompleteSession;
use App\Modules\Sessions\Application\DTOs\MedicalSessionData;
use App\Modules\Sessions\Application\DTOs\UpdateSessionCommand;
use App\Modules\Sessions\Application\GenerateSessionResult;
use App\Modules\Sessions\Application\GetSession;
use App\Modules\Sessions\Application\LinkMedicalSessionBooking;
use App\Modules\Sessions\Application\ListClientSessionRecommendations;
use App\Modules\Sessions\Application\ListSessionAttachments;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalSafetyMarkerReader;
use App\Modules\Sessions\Application\MedicalSessionFieldLimits;
use App\Modules\Sessions\Application\MedicalSessionSnapshotHasher;
use App\Modules\Sessions\Application\MedicalSessionTestHistoryReader;
use App\Modules\Sessions\Application\MedicalSessionTestReader;
use App\Modules\Sessions\Application\RejectClinicalSessionAiDraft;
use App\Modules\Sessions\Application\ReviewSessionPostureAiDraft;
use App\Modules\Sessions\Application\SaveSessionRecommendationDraft;
use App\Modules\Sessions\Application\SendSessionRecommendation;
use App\Modules\Sessions\Application\SuggestSpecializedTest;
use App\Modules\Sessions\Application\UpdateSession;
use App\Modules\Sessions\Application\UploadSessionPhoto;
use App\Modules\Sessions\Domain\Enums\ClinicalSessionAiDraftTarget;
use App\Modules\Sessions\Domain\Enums\MedicalSessionAttachmentGallery;
use App\Modules\Sessions\Domain\Enums\MedicalSessionAttachmentPlane;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalSessionPain;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Support\Images\SupportedImageTypes;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Slider;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

class EditMedicalSession extends LocalizedEditRecord
{
    use InteractsWithFormValidationFeedback;

    protected static string $resource = MedicalSessionResource::class;

    protected static ?string $title = 'Редактирование сеанса';

    protected static ?string $breadcrumb = 'Редактирование';

    public int $resultFormVersion = 0;

    #[Locked]
    public bool $autosaveReady = false;

    protected bool $autosaveInProgress = false;

    private ?bool $canUseClinicalSessionAiCache = null;

    private ?bool $canReviewClinicalSessionAiCache = null;

    private ?Collection $sessionAiRunsCache = null;

    private ?Collection $clinicalDocumentAiRunsCache = null;

    private ?Collection $postureAiRunsCache = null;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('linkBooking')
                ->label(fn (): string => $this->session()->booking_id === null ? __('Связать с записью') : __('Изменить связь с записью'))
                ->icon('heroicon-o-link')
                ->schema([
                    Select::make('booking_id')
                        ->label(__('Запись на приём'))
                        ->placeholder(__('Без записи на приём'))
                        ->options(fn (): array => $this->bookingOptions())
                        ->getSearchResultsUsing(fn (string $search): array => $this->bookingOptions($search))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => $this->bookingLabel($value))
                        ->searchable()
                        ->native(false)
                        ->required(),
                ])
                ->fillForm(fn (): array => ['booking_id' => $this->session()->booking_id])
                ->modalSubmitActionLabel(__('Сохранить связь'))
                ->action(function (Action $action, array $data): void {
                    try {
                        app(LinkMedicalSessionBooking::class)->handle(
                            $this->actor(),
                            $this->session(),
                            $this->parentClient(),
                            (int) $data['booking_id'],
                        );
                        Notification::make()->success()->title(__('Связь с записью сохранена'))->send();
                        $this->record = $this->session()->fresh();
                        $this->form->model($this->record);
                        $this->fillForm();
                    } catch (ValidationException $exception) {
                        $mapped = FormValidationFeedback::forAction($exception, $action);
                        FormValidationFeedback::notifyValidation($mapped, __('Не удалось выполнить действие. Попробуйте ещё раз.'));
                        throw $mapped;
                    } catch (Throwable $exception) {
                        $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                        FormValidationFeedback::notifyValidation($mapped);
                        throw $mapped;
                    }
                })
                ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord())),
            Action::make('unlinkBooking')
                ->label(__('Отвязать запись'))
                ->icon('heroicon-o-link-slash')
                ->color('gray')
                ->requiresConfirmation()
                ->action(function (Action $action): void {
                    try {
                        app(LinkMedicalSessionBooking::class)->handle(
                            $this->actor(),
                            $this->session(),
                            $this->parentClient(),
                            null,
                        );
                        Notification::make()->success()->title(__('Запись отвязана от сеанса'))->send();
                        $this->record = $this->session()->fresh();
                        $this->form->model($this->record);
                        $this->fillForm();
                    } catch (ValidationException $exception) {
                        $mapped = FormValidationFeedback::forAction($exception, $action);
                        FormValidationFeedback::notifyValidation($mapped, __('Не удалось выполнить действие. Попробуйте ещё раз.'));
                        throw $mapped;
                    } catch (Throwable $exception) {
                        $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                        FormValidationFeedback::notifyValidation($mapped);
                        throw $mapped;
                    }
                })
                ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->session()->booking_id !== null),
            $this->collectResultAction(),
            $this->editRecommendationAction(),
            $this->sendRecommendationAction(),
            Action::make('completeSession')
                ->label(__('Завершить сеанс'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->session()->status->value !== 'completed')
                ->action(function (Action $action): void {
                    try {
                        $this->record = app(CompleteSession::class)->handle($this->actor(), $this->session(), $this->parentClient());
                        $this->form->model($this->record);
                        $this->fillForm();
                        Notification::make()->success()->title(__('Сеанс завершён'))->send();
                    } catch (ValidationException $exception) {
                        $mapped = FormValidationFeedback::forAction($exception, $action);
                        FormValidationFeedback::notifyValidation($mapped);
                        throw $mapped;
                    } catch (Throwable $exception) {
                        $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                        FormValidationFeedback::notifyValidation($mapped);
                        throw $mapped;
                    }
                }),
            $this->suggestSessionPainTagsAction(),
            $this->acceptSessionPainTagsAction(),
        ];
    }

    public function getFormContentComponent(): Component
    {
        return Group::make([
            parent::getFormContentComponent(),
        ])->extraAttributes([
            'wire:loading.attr' => 'inert',
        ]);
    }

    private function prepareClinicalSessionAiAction(): Action
    {
        return Action::make('prepareClinicalSessionAi')
            ->label(fn (): string => $this->sessionAiPrepareLabel())
            ->icon('heroicon-o-sparkles')
            ->color('primary')
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canUseClinicalSessionAi())
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canUseClinicalSessionAi())
            ->disabled(fn (): bool => $this->sessionAiRunInProgress())
            ->action(function (Action $action): void {
                try {
                    $latest = $this->latestSessionAiRun();
                    app(StartClinicalSynthesis::class)->handleSession(
                        actor: $this->actor(),
                        client: $this->parentClient(),
                        session: $this->session(),
                        rerun: $latest?->status->isTerminal() ?? false,
                    );
                    $this->invalidateClinicalAiCaches();
                    Notification::make()
                        ->success()
                        ->title($latest === null ? __('Подготовка с ИИ запущена') : __('Новая версия черновика запущена'))
                        ->body(__('Предыдущие версии останутся в истории.'))
                        ->send();
                } catch (ValidationException $exception) {
                    $mapped = FormValidationFeedback::forAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped, __('Не удалось запустить подготовку.'));
                    throw $mapped;
                } catch (InvalidArgumentException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('AI пока недоступен'))
                        ->body(ClinicalAiPresentation::failure(null, $exception))
                        ->send();
                } catch (Throwable $exception) {
                    $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped);
                    throw $mapped;
                }
            });
    }

    private function openClinicalSessionAiDraftAction(): Action
    {
        return Action::make('openClinicalSessionAiDraft')
            ->label(__('Проверить черновик'))
            ->icon('heroicon-o-pencil-square')
            ->color('warning')
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canReviewClinicalSessionAi())
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canReviewClinicalSessionAi() && $this->reviewableSessionAiRun(true) instanceof AiRun)
            ->fillForm(function (): array {
                $run = $this->reviewableSessionAiRun(true);
                abort_unless($run instanceof AiRun, 404);
                $result = app(GetClinicalAiResult::class)->handle($this->actor(), $run->getKey(), $this->parentClient()->getKey());

                return [
                    'run_id' => $run->getKey(),
                    'expected_snapshot' => app(MedicalSessionSnapshotHasher::class)->forSession($this->session()),
                    'edited_output' => ClinicalAiPresentation::result(
                        $run->capability,
                        $result->outputPayload,
                        $result->outputText,
                        $run->workflow_key,
                    ),
                    'ai_version' => ClinicalAiPresentation::aiVersion($run),
                    'specialist_version' => ClinicalAiPresentation::specialistVersion($run),
                    'sources' => $this->sessionAiSourcesForRun($run),
                    'target' => ClinicalSessionAiDraftTarget::Result->value,
                ];
            })
            ->schema([
                Hidden::make('run_id')->dehydrated(),
                Hidden::make('expected_snapshot')->dehydrated(),
                TextInput::make('ai_version')
                    ->label(__('Версия AI'))
                    ->disabled()
                    ->dehydrated(false),
                TextInput::make('specialist_version')
                    ->label(__('Версия специалиста'))
                    ->disabled()
                    ->dehydrated(false),
                Textarea::make('edited_output')
                    ->label(__('Черновик для проверки и исправления'))
                    ->rows(14)
                    ->required()
                    ->maxLength(MedicalSessionFieldLimits::MaxTextLength),
                Select::make('target')
                    ->label(__('Куда перенести после принятия'))
                    ->options(collect(ClinicalSessionAiDraftTarget::cases())
                        ->filter(static fn (ClinicalSessionAiDraftTarget $target): bool => $target->isAvailable())
                        ->mapWithKeys(static fn (ClinicalSessionAiDraftTarget $target): array => [$target->value => __($target->label())])
                        ->all())
                    ->default(ClinicalSessionAiDraftTarget::Result->value)
                    ->native(false)
                    ->required(),
                Textarea::make('sources')
                    ->label(__('Факты и сеансы, использованные для подготовки'))
                    ->rows(5)
                    ->disabled()
                    ->dehydrated(false),
                Placeholder::make('disabled_targets')
                    ->label(__('Пока выключено'))
                    ->content(fn (): string => $this->sessionAiDisabledTargets())
                    ->dehydrated(false),
            ])
            ->modalHeading(__('Проверка черновика AI'))
            ->modalDescription(__('Измените текст и выберите только допустимое поле. Принятие не отправляет сообщение клиенту.'))
            ->modalSubmitActionLabel(__('Принять в сеанс'))
            ->action(function (Action $action, array $data): void {
                try {
                    $target = ClinicalSessionAiDraftTarget::tryFrom((string) ($data['target'] ?? ''));
                    if ($target === null) {
                        throw ValidationException::withMessages(['target' => 'Выберите допустимое поле сеанса.']);
                    }
                    app(AcceptClinicalSessionAiDraft::class)->handle(
                        actor: $this->actor(),
                        session: $this->session(),
                        client: $this->parentClient(),
                        runId: (int) ($data['run_id'] ?? 0),
                        target: $target,
                        editedOutput: (string) ($data['edited_output'] ?? ''),
                        expectedSnapshot: is_string($data['expected_snapshot'] ?? null) ? $data['expected_snapshot'] : null,
                    );
                    $this->refreshAfterClinicalSessionAiAction();
                    Notification::make()->success()->title(__('Черновик принят и перенесён в сеанс'))->send();
                } catch (ValidationException $exception) {
                    $message = collect($exception->errors())->flatten()->first();
                    Notification::make()
                        ->danger()
                        ->title(__('Черновик не перенесён.'))
                        ->body(is_string($message) && filled($message)
                            ? __($message)
                            : __('Проверьте поля, отмеченные ошибкой.'))
                        ->send();
                    $action->halt();
                } catch (Throwable $exception) {
                    FormValidationFeedback::notifyValidation(FormValidationFeedback::unexpectedForAction($exception, $action));
                    $action->halt();
                }
            });
    }

    private function rejectClinicalSessionAiDraftAction(): Action
    {
        return Action::make('rejectClinicalSessionAiDraft')
            ->label(__('Отклонить черновик'))
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canReviewClinicalSessionAi())
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canReviewClinicalSessionAi() && $this->reviewableSessionAiRun(false) instanceof AiRun)
            ->schema([
                Hidden::make('run_id')->dehydrated(),
                Select::make('reason_code')
                    ->label(__('Причина'))
                    ->options(collect(HumanReviewReasonCode::cases())->mapWithKeys(
                        static fn (HumanReviewReasonCode $code): array => [$code->value => CrmLabel::enum($code) ?? ''],
                    )->all())
                    ->default(HumanReviewReasonCode::IncorrectContent->value)
                    ->native(false)
                    ->required(),
                Textarea::make('notes')
                    ->label(__('Заметка специалиста'))
                    ->rows(4)
                    ->maxLength(MedicalSessionFieldLimits::MaxTextLength),
            ])
            ->fillForm(fn (): array => [
                'run_id' => $this->reviewableSessionAiRun(false)?->getKey(),
                'reason_code' => HumanReviewReasonCode::IncorrectContent->value,
            ])
            ->modalHeading(__('Отклонить черновик AI'))
            ->modalDescription(__('Черновик останется в истории. Данные медицинского сеанса не изменятся.'))
            ->modalSubmitActionLabel(__('Отклонить'))
            ->action(function (Action $action, array $data): void {
                try {
                    app(RejectClinicalSessionAiDraft::class)->handle(
                        actor: $this->actor(),
                        session: $this->session(),
                        client: $this->parentClient(),
                        runId: (int) ($data['run_id'] ?? 0),
                        reasonCode: (string) ($data['reason_code'] ?? ''),
                        notes: filled($data['notes'] ?? null) ? (string) $data['notes'] : null,
                    );
                    Notification::make()->danger()->title(__('Черновик отклонён и сохранён в истории'))->send();
                } catch (ValidationException $exception) {
                    FormValidationFeedback::notifyValidation(
                        FormValidationFeedback::forAction($exception, $action),
                        __('Черновик не отклонён.'),
                    );
                    $action->halt();
                } catch (Throwable $exception) {
                    FormValidationFeedback::notifyValidation(FormValidationFeedback::unexpectedForAction($exception, $action));
                    $action->halt();
                }
            });
    }

    private function analyzeClinicalDocumentAction(): Action
    {
        return Action::make('analyzeClinicalDocument')
            ->label(fn (): string => $this->clinicalDocumentAiActionLabel())
            ->icon('heroicon-o-document-magnifying-glass')
            ->color('primary')
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canUseClinicalSessionAi())
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canUseClinicalSessionAi())
            ->disabled(fn (): bool => $this->clinicalDocumentAiActionDisabled())
            ->schema([
                Placeholder::make('clinical_document_selection_hint')
                    ->hiddenLabel()
                    ->content(__('Выберите загруженный документ клиента. AI извлекает сведения из файла, но не ставит диагноз и не меняет поля сеанса.'))
                    ->columnSpanFull(),
                Select::make('attachment_id')
                    ->label(__('Медицинский документ'))
                    ->options(fn (): array => $this->clinicalDocumentOptions())
                    ->native(false)
                    ->searchable()
                    ->required(),
            ])
            ->fillForm(fn (): array => ['attachment_id' => $this->clinicalDocumentSelection()])
            ->modalHeading(__('Разбор медицинского документа с ИИ'))
            ->modalDescription(__('Результат останется в истории текущего сеанса. После завершения его нужно проверить и явно принять или отклонить. Клиенту результат не отправляется.'))
            ->modalSubmitActionLabel(__('Разобрать с ИИ'))
            ->action(function (Action $action, array $data): void {
                try {
                    $attachment = $this->clinicalDocumentForAction((int) ($data['attachment_id'] ?? 0));
                    $latest = $this->latestClinicalDocumentAiRunForAttachment((int) $attachment->getKey());
                    app(StartClinicalDocumentAnalysis::class)->handleSession(
                        actor: $this->actor(),
                        client: $this->parentClient(),
                        session: $this->session(),
                        attachment: $attachment,
                        rerun: $latest?->status->isTerminal() ?? false,
                    );
                    $this->invalidateClinicalAiCaches();
                    Notification::make()
                        ->success()
                        ->title($latest === null ? __('Разбор документа запущен') : __('Новая версия разбора запущена'))
                        ->body(__('Предыдущие версии останутся в истории текущего сеанса.'))
                        ->send();
                } catch (ValidationException $exception) {
                    FormValidationFeedback::notifyValidation(
                        FormValidationFeedback::forAction($exception, $action),
                        __('Разбор документа не запущен.'),
                    );
                    $action->halt();
                } catch (InvalidArgumentException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('Разбор документа недоступен'))
                        ->body(ClinicalAiPresentation::failure(null, $exception))
                        ->send();
                    $action->halt();
                } catch (Throwable $exception) {
                    FormValidationFeedback::notifyValidation(FormValidationFeedback::unexpectedForAction($exception, $action));
                    $action->halt();
                }
            });
    }

    private function openClinicalDocumentAiDraftAction(): Action
    {
        return Action::make('openClinicalDocumentAiDraft')
            ->label(__('Проверить результат'))
            ->icon('heroicon-o-pencil-square')
            ->color('warning')
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canReviewClinicalSessionAi())
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord())
                && $this->canReviewClinicalSessionAi()
                && $this->reviewableClinicalDocumentAiRun() instanceof AiRun)
            ->fillForm(function (): array {
                $run = $this->reviewableClinicalDocumentAiRun();
                abort_unless($run instanceof AiRun, 404);
                $result = app(GetClinicalSessionDocumentAiResult::class)->handle(
                    $this->actor(),
                    $this->parentClient(),
                    $this->session(),
                    $run->getKey(),
                );
                $original = ClinicalAiPresentation::result(
                    $run->capability,
                    $result->outputPayload,
                    $result->outputText,
                    $run->workflow_key,
                );

                return [
                    'run_id' => $run->getKey(),
                    'ai_version' => ClinicalAiPresentation::aiVersion($run),
                    'specialist_version' => ClinicalAiPresentation::specialistVersion($run),
                    'original_output' => $original,
                    'edited_output' => $result->humanEditedOutput ?? $original,
                    'sources' => $this->clinicalDocumentAiSourcesForRun($run, $result->attachmentProvenance),
                ];
            })
            ->schema([
                Hidden::make('run_id')->dehydrated(),
                TextInput::make('ai_version')
                    ->label(__('Версия AI'))
                    ->disabled()
                    ->dehydrated(false),
                TextInput::make('specialist_version')
                    ->label(__('Версия специалиста'))
                    ->disabled()
                    ->dehydrated(false),
                Textarea::make('original_output')
                    ->label(__('Оригинальный результат AI'))
                    ->rows(12)
                    ->disabled()
                    ->dehydrated(false),
                Textarea::make('edited_output')
                    ->label(__('Проверенная версия: исправьте только извлечённые сведения'))
                    ->rows(12)
                    ->required()
                    ->maxLength(MedicalSessionFieldLimits::MaxTextLength),
                Textarea::make('sources')
                    ->label(__('Источник результата'))
                    ->rows(4)
                    ->disabled()
                    ->dehydrated(false),
            ])
            ->modalHeading(__('Проверка разбора медицинского документа'))
            ->modalDescription(__('Оригинальный результат сохраняется отдельно. Принятие не меняет диагноз, причины, тесты, протокол или рекомендации сеанса.'))
            ->modalSubmitActionLabel(__('Принять результат'))
            ->action(function (Action $action, array $data): void {
                try {
                    $run = $this->reviewableClinicalDocumentAiRun((int) ($data['run_id'] ?? 0));
                    abort_unless($run instanceof AiRun, 404);
                    $editedOutput = trim((string) ($data['edited_output'] ?? ''));
                    if ($editedOutput === '') {
                        throw ValidationException::withMessages(['edited_output' => __('Введите проверенную версию результата.')]);
                    }

                    $result = app(GetClinicalSessionDocumentAiResult::class)->handle(
                        $this->actor(),
                        $this->parentClient(),
                        $this->session(),
                        $run->getKey(),
                    );
                    $originalOutput = trim(ClinicalAiPresentation::result(
                        $run->capability,
                        $result->outputPayload,
                        $result->outputText,
                        $run->workflow_key,
                    ));
                    $edited = $editedOutput !== $originalOutput;
                    app(ReviewClinicalSessionDocumentAiRun::class)->handle(
                        actor: $this->actor(),
                        client: $this->parentClient(),
                        session: $this->session(),
                        runId: (int) $run->getKey(),
                        decision: $edited ? HumanReviewDecision::EditedAndAccepted : HumanReviewDecision::Accepted,
                        safeReasonCode: ($edited ? HumanReviewReasonCode::SpecialistEdited : HumanReviewReasonCode::SpecialistConfirmed)->value,
                        editedOutput: $edited ? $editedOutput : null,
                    );
                    $this->refreshAfterClinicalDocumentAiAction();
                    Notification::make()->success()->title(__('Результат документа принят и сохранён в истории'))->send();
                } catch (ValidationException $exception) {
                    FormValidationFeedback::notifyValidation(
                        FormValidationFeedback::forAction($exception, $action),
                        __('Результат документа не принят.'),
                    );
                    $action->halt();
                } catch (Throwable $exception) {
                    FormValidationFeedback::notifyValidation(FormValidationFeedback::unexpectedForAction($exception, $action));
                    $action->halt();
                }
            });
    }

    private function rejectClinicalDocumentAiDraftAction(): Action
    {
        return Action::make('rejectClinicalDocumentAiDraft')
            ->label(__('Отклонить результат'))
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canReviewClinicalSessionAi())
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord())
                && $this->canReviewClinicalSessionAi()
                && $this->reviewableClinicalDocumentAiRun() instanceof AiRun)
            ->schema([
                Hidden::make('run_id')->dehydrated(),
                Select::make('reason_code')
                    ->label(__('Причина'))
                    ->options(collect(HumanReviewReasonCode::cases())->mapWithKeys(
                        static fn (HumanReviewReasonCode $code): array => [$code->value => CrmLabel::enum($code) ?? ''],
                    )->all())
                    ->default(HumanReviewReasonCode::IncorrectContent->value)
                    ->native(false)
                    ->required(),
                Textarea::make('notes')
                    ->label(__('Заметка специалиста'))
                    ->rows(4)
                    ->maxLength(MedicalSessionFieldLimits::MaxTextLength),
            ])
            ->fillForm(fn (): array => [
                'run_id' => $this->reviewableClinicalDocumentAiRun()?->getKey(),
                'reason_code' => HumanReviewReasonCode::IncorrectContent->value,
            ])
            ->modalHeading(__('Отклонить разбор медицинского документа'))
            ->modalDescription(__('Результат останется в истории текущего сеанса и не станет подтверждённым источником. Поля сеанса не изменятся.'))
            ->modalSubmitActionLabel(__('Отклонить результат'))
            ->action(function (Action $action, array $data): void {
                try {
                    $run = $this->reviewableClinicalDocumentAiRun((int) ($data['run_id'] ?? 0));
                    abort_unless($run instanceof AiRun, 404);
                    app(ReviewClinicalSessionDocumentAiRun::class)->handle(
                        actor: $this->actor(),
                        client: $this->parentClient(),
                        session: $this->session(),
                        runId: (int) $run->getKey(),
                        decision: HumanReviewDecision::Rejected,
                        safeReasonCode: (string) ($data['reason_code'] ?? HumanReviewReasonCode::IncorrectContent->value),
                        notes: filled($data['notes'] ?? null) ? (string) $data['notes'] : null,
                    );
                    $this->refreshAfterClinicalDocumentAiAction();
                    Notification::make()->danger()->title(__('Результат документа отклонён и сохранён в истории'))->send();
                } catch (ValidationException $exception) {
                    FormValidationFeedback::notifyValidation(
                        FormValidationFeedback::forAction($exception, $action),
                        __('Результат документа не отклонён.'),
                    );
                    $action->halt();
                } catch (Throwable $exception) {
                    FormValidationFeedback::notifyValidation(FormValidationFeedback::unexpectedForAction($exception, $action));
                    $action->halt();
                }
            });
    }

    private function analyzePostureAction(MedicalSessionAttachmentGallery $gallery): Action
    {
        $phaseLabel = $gallery->label();

        return Action::make('analyzePosture'.ucfirst($gallery->value))
            ->label(fn (): string => $this->postureAiActionLabel($gallery))
            ->icon('heroicon-o-camera')
            ->color('primary')
            ->authorize(fn (): bool => $this->canUsePostureAi())
            ->visible(fn (): bool => $this->canUsePostureAi())
            ->disabled(fn (): bool => $this->postureAiActionDisabled($gallery))
            ->tooltip(fn (): ?string => $this->postureAiActionTooltip($gallery))
            ->schema([
                Placeholder::make('posture_selection_hint')
                    ->hiddenLabel()
                    ->content(__('Выберите три фото из галереи «:phase»: спереди, сбоку и сзади. Внешнему AI уйдут только эти изображения через приватный контролируемый контур.', ['phase' => $phaseLabel]))
                    ->columnSpanFull(),
                Select::make('front')
                    ->label(__('Спереди'))
                    ->options(fn (): array => $this->sessionPosturePhotoOptions($gallery, MedicalSessionAttachmentPlane::Front))
                    ->native(false)
                    ->required(),
                Select::make('side')
                    ->label(__('Сбоку'))
                    ->options(fn (): array => $this->sessionPosturePhotoOptions($gallery, MedicalSessionAttachmentPlane::Side))
                    ->native(false)
                    ->required(),
                Select::make('back')
                    ->label(__('Сзади'))
                    ->options(fn (): array => $this->sessionPosturePhotoOptions($gallery, MedicalSessionAttachmentPlane::Back))
                    ->native(false)
                    ->required(),
            ])
            ->fillForm(fn (): array => $this->postureAiSelection($gallery))
            ->modalHeading(__('Анализ осанки: :phase', ['phase' => $phaseLabel]))
            ->modalDescription(__('Анализ создаст отдельный черновик. Подтверждённые данные сеанса и тест №2 не изменяются.'))
            ->modalSubmitActionLabel(__('Анализировать с ИИ'))
            ->action(function (Action $action, array $data) use ($gallery): void {
                try {
                    $latest = $this->latestPostureAiRun($gallery);
                    app(StartPostureAnalysis::class)->handleSession(
                        actor: $this->actor(),
                        client: $this->parentClient(),
                        session: $this->session(),
                        gallery: $gallery,
                        attachmentIds: [
                            'front' => (int) ($data['front'] ?? 0),
                            'side' => (int) ($data['side'] ?? 0),
                            'back' => (int) ($data['back'] ?? 0),
                        ],
                        rerun: $latest?->status->isTerminal() ?? false,
                    );
                    $this->invalidateClinicalAiCaches();
                    Notification::make()
                        ->success()
                        ->title(__('Анализ осанки запущен'))
                        ->body(__('Предыдущие версии этой фазы останутся в истории.'))
                        ->send();
                } catch (ValidationException $exception) {
                    FormValidationFeedback::notifyValidation(
                        FormValidationFeedback::forAction($exception, $action),
                        __('Анализ не запущен.'),
                    );
                    $action->halt();
                } catch (InvalidArgumentException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('Анализ осанки недоступен'))
                        ->body($exception->getMessage())
                        ->send();
                    $action->halt();
                } catch (Throwable $exception) {
                    FormValidationFeedback::notifyValidation(FormValidationFeedback::unexpectedForAction($exception, $action));
                    $action->halt();
                }
            });
    }

    private function openPostureAiDraftAction(MedicalSessionAttachmentGallery $gallery): Action
    {
        $phaseLabel = $gallery->label();

        return Action::make('openPostureAiDraft'.ucfirst($gallery->value))
            ->label(__('Проверить черновик'))
            ->icon('heroicon-o-pencil-square')
            ->color('warning')
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canReviewPostureAi())
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord())
                && $this->canReviewPostureAi()
                && $this->reviewablePostureAiRun($gallery, true) instanceof AiRun)
            ->fillForm(function () use ($gallery): array {
                $run = $this->reviewablePostureAiRun($gallery, true);
                abort_unless($run instanceof AiRun, 404);
                $result = app(GetClinicalAiResult::class)->handle($this->actor(), $run->getKey(), $this->parentClient()->getKey());

                return [
                    'run_id' => $run->getKey(),
                    'ai_version' => ClinicalAiPresentation::aiVersion($run),
                    'specialist_version' => ClinicalAiPresentation::specialistVersion($run),
                    'edited_output' => ClinicalAiPresentation::postureObservationResult($result->outputPayload, $result->outputText),
                    'sources' => $this->postureAiSourcesForRun($run),
                ];
            })
            ->schema([
                Hidden::make('run_id')->dehydrated(),
                TextInput::make('ai_version')->label(__('Версия AI'))->disabled()->dehydrated(false),
                TextInput::make('specialist_version')->label(__('Версия специалиста'))->disabled()->dehydrated(false),
                Textarea::make('edited_output')
                    ->label(__('Наблюдения по изображениям: проверьте и исправьте'))
                    ->rows(12)
                    ->required()
                    ->maxLength(MedicalSessionFieldLimits::MaxTextLength),
                Textarea::make('sources')
                    ->label(__('Использованные фото и связанные факты'))
                    ->rows(6)
                    ->disabled()
                    ->dehydrated(false),
            ])
            ->modalHeading(__('Проверка анализа осанки: :phase', ['phase' => $phaseLabel]))
            ->modalDescription(__('Оставьте только наблюдения, которые подтверждаются фото. Принятие не изменяет тест №2, показатели или подтверждённые поля сеанса.'))
            ->modalSubmitActionLabel(__('Принять наблюдения'))
            ->action(function (Action $action, array $data): void {
                try {
                    app(ReviewSessionPostureAiDraft::class)->accept(
                        actor: $this->actor(),
                        session: $this->session(),
                        client: $this->parentClient(),
                        runId: (int) ($data['run_id'] ?? 0),
                        editedOutput: (string) ($data['edited_output'] ?? ''),
                    );
                    $this->invalidateClinicalAiCaches();
                    Notification::make()->success()->title(__('Наблюдения приняты и сохранены в истории'))->send();
                } catch (ValidationException $exception) {
                    FormValidationFeedback::notifyValidation(
                        FormValidationFeedback::forAction($exception, $action),
                        __('Наблюдения не приняты.'),
                    );
                    $action->halt();
                } catch (Throwable $exception) {
                    FormValidationFeedback::notifyValidation(FormValidationFeedback::unexpectedForAction($exception, $action));
                    $action->halt();
                }
            });
    }

    private function rejectPostureAiDraftAction(MedicalSessionAttachmentGallery $gallery): Action
    {
        $phaseLabel = $gallery->label();

        return Action::make('rejectPostureAiDraft'.ucfirst($gallery->value))
            ->label(__('Отклонить черновик'))
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->canReviewPostureAi())
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord())
                && $this->canReviewPostureAi()
                && $this->reviewablePostureAiRun($gallery, false) instanceof AiRun)
            ->schema([
                Hidden::make('run_id')->dehydrated(),
                Select::make('reason_code')
                    ->label(__('Причина'))
                    ->options(collect(HumanReviewReasonCode::cases())->mapWithKeys(
                        static fn (HumanReviewReasonCode $code): array => [$code->value => CrmLabel::enum($code) ?? ''],
                    )->all())
                    ->default(HumanReviewReasonCode::IncorrectContent->value)
                    ->native(false)
                    ->required(),
                Textarea::make('notes')
                    ->label(__('Заметка специалиста'))
                    ->rows(4)
                    ->maxLength(MedicalSessionFieldLimits::MaxTextLength),
            ])
            ->fillForm(fn (): array => [
                'run_id' => $this->reviewablePostureAiRun($gallery, false)?->getKey(),
                'reason_code' => HumanReviewReasonCode::IncorrectContent->value,
            ])
            ->modalHeading(__('Отклонить анализ осанки: :phase', ['phase' => $phaseLabel]))
            ->modalDescription(__('Черновик останется в истории. Данные медицинского сеанса не изменятся.'))
            ->modalSubmitActionLabel(__('Отклонить'))
            ->action(function (Action $action, array $data): void {
                try {
                    app(ReviewSessionPostureAiDraft::class)->reject(
                        actor: $this->actor(),
                        session: $this->session(),
                        client: $this->parentClient(),
                        runId: (int) ($data['run_id'] ?? 0),
                        reasonCode: (string) ($data['reason_code'] ?? ''),
                        notes: filled($data['notes'] ?? null) ? (string) $data['notes'] : null,
                    );
                    $this->invalidateClinicalAiCaches();
                    Notification::make()->danger()->title(__('Черновик отклонён и сохранён в истории'))->send();
                } catch (ValidationException $exception) {
                    FormValidationFeedback::notifyValidation(
                        FormValidationFeedback::forAction($exception, $action),
                        __('Черновик не отклонён.'),
                    );
                    $action->halt();
                } catch (Throwable $exception) {
                    FormValidationFeedback::notifyValidation(FormValidationFeedback::unexpectedForAction($exception, $action));
                    $action->halt();
                }
            });
    }

    /** @return array<string, mixed> */
    public function postureAiPanelData(): array
    {
        if (! $this->canUsePostureAi()) {
            return ['before' => [], 'after' => [], 'confirmed_text' => null, 'test_two' => null];
        }

        $runs = $this->postureAiRuns();

        $phaseData = [];
        foreach ([MedicalSessionAttachmentGallery::Before, MedicalSessionAttachmentGallery::After] as $gallery) {
            /** @var AiRun|null $run */
            $run = $runs->first(fn (AiRun $candidate): bool => $this->runGallery($candidate) === $gallery->value);
            $result = null;
            if ($run instanceof AiRun
                && $run->status === AiRunStatus::Succeeded
                && app(MedicalTest18AiSafety::class)->resultViewAllowed($run)) {
                $result = app(GetClinicalAiResult::class)->handle($this->actor(), $run->getKey(), $this->parentClient()->getKey());
            }

            $phaseData[$gallery->value] = [
                'label' => $gallery->label(),
                'status' => $this->postureAiStatus($gallery, $run),
                'run' => $run,
                'result' => $result === null ? null : ClinicalAiPresentation::postureObservationResult($result->outputPayload, $result->outputText),
                'specialist_result' => $result?->humanEditedOutput,
                'photos' => $run instanceof AiRun ? $this->postureAiUsedPhotos($run, $gallery) : [],
                'history' => $runs
                    ->filter(fn (AiRun $candidate): bool => $this->runGallery($candidate) === $gallery->value)
                    ->take(8)
                    ->map(fn (AiRun $candidate): array => $this->postureAiHistoryRow($candidate))
                    ->all(),
            ];
        }

        $current = app(GetSession::class)->handle($this->actor(), $this->session(), $this->parentClient());

        return [
            'before' => $phaseData[MedicalSessionAttachmentGallery::Before->value],
            'after' => $phaseData[MedicalSessionAttachmentGallery::After->value],
            'confirmed_text' => $current?->visualPostureDiagnostics,
            'test_two' => $this->visualTestTwo(),
        ];
    }

    private function canUsePostureAi(): bool
    {
        return MedicalSessionResource::canEdit($this->getRecord()) && $this->canUseClinicalSessionAi();
    }

    private function canReviewPostureAi(): bool
    {
        return $this->canReviewClinicalSessionAi();
    }

    private function postureAiActionLabel(MedicalSessionAttachmentGallery $gallery): string
    {
        $run = $this->latestPostureAiRun($gallery);
        if ($run instanceof AiRun && ! $run->status->isTerminal()) {
            return __('Анализ выполняется');
        }
        if ($run instanceof AiRun) {
            return __('Повторить анализ с ИИ');
        }

        return __('Анализировать с ИИ');
    }

    private function postureAiActionDisabled(MedicalSessionAttachmentGallery $gallery): bool
    {
        return ! $this->postureAiHasThreePhotos($gallery)
            || ! app(PostureAnalysisAvailability::class)->isReady()
            || (($run = $this->latestPostureAiRun($gallery)) instanceof AiRun && ! $run->status->isTerminal());
    }

    private function postureAiActionTooltip(MedicalSessionAttachmentGallery $gallery): ?string
    {
        if (! $this->postureAiHasThreePhotos($gallery)) {
            return __('Нужны три фото этой фазы: спереди, сбоку и сзади.');
        }

        return app(PostureAnalysisAvailability::class)->message();
    }

    /** @return array<int, string> */
    private function sessionPosturePhotoOptions(
        MedicalSessionAttachmentGallery $gallery,
        MedicalSessionAttachmentPlane $plane,
    ): array {
        return collect(app(ListSessionAttachments::class)->handle($this->actor(), $this->session(), $this->parentClient()))
            ->filter(fn ($attachment): bool => $attachment->galleryKey === $gallery->value
                && $attachment->plane === $plane->label())
            ->mapWithKeys(fn ($attachment): array => [
                $attachment->attachmentId => $attachment->filename.' · '.$attachment->uploadedAt,
            ])
            ->all();
    }

    private function postureAiHasThreePhotos(MedicalSessionAttachmentGallery $gallery): bool
    {
        return collect(MedicalSessionAttachmentPlane::cases())
            ->every(fn (MedicalSessionAttachmentPlane $plane): bool => $this->sessionPosturePhotoOptions($gallery, $plane) !== []);
    }

    /** @return array<string, int> */
    private function postureAiSelection(MedicalSessionAttachmentGallery $gallery): array
    {
        $run = $this->latestPostureAiRun($gallery);
        if (! $run instanceof AiRun) {
            return [];
        }

        $usedPhotos = collect((array) $run->input_references)
            ->filter(static fn (mixed $reference): bool => is_array($reference) && ($reference['type'] ?? null) === 'medical_attachment')
            ->mapWithKeys(static fn (array $reference): array => [(string) ($reference['role'] ?? '') => (int) ($reference['id'] ?? 0)])
            ->filter(static fn (int $id): bool => $id > 0)
            ->all();

        /** @var array<string, int> $usedPhotos */
        return $usedPhotos;
    }

    private function latestPostureAiRun(MedicalSessionAttachmentGallery $gallery): ?AiRun
    {
        return $this->postureAiRuns()
            ->first(fn (AiRun $run): bool => $this->runGallery($run) === $gallery->value);
    }

    private function reviewablePostureAiRun(MedicalSessionAttachmentGallery $gallery, bool $requireView): ?AiRun
    {
        $run = $this->latestPostureAiRun($gallery);

        return $run instanceof AiRun
            && $run->status === AiRunStatus::Succeeded
            && $run->human_review_status === HumanReviewStatus::PendingReview
            && (! $requireView || app(MedicalTest18AiSafety::class)->resultViewAllowed($run))
            ? $run
            : null;
    }

    private function postureAiRunInProgress(): bool
    {
        if (! $this->canUseClinicalSessionAi()) {
            return false;
        }

        return $this->postureAiRuns()
            ->contains(static fn (AiRun $run): bool => ! $run->status->isTerminal());
    }

    private function postureAiStatus(MedicalSessionAttachmentGallery $gallery, ?AiRun $run): string
    {
        if (! $this->postureAiHasThreePhotos($gallery)) {
            return __('Нужны три фото этой фазы: спереди, сбоку и сзади.');
        }
        if ($run === null) {
            if (! app(PostureAnalysisAvailability::class)->isReady()) {
                return app(PostureAnalysisAvailability::class)->message()
                    ?? __('Анализ осанки сейчас недоступен.');
            }

            return __('Черновик этой фазы ещё не подготовлен.');
        }
        if (! $run->status->isTerminal()) {
            return __('AI анализирует выбранные фото.');
        }
        if ($run->status !== AiRunStatus::Succeeded) {
            return __('Ошибка: :message. Можно повторить анализ.', ['message' => ClinicalAiPresentation::failure($run->error_category)]);
        }

        return match ($run->human_review_status) {
            HumanReviewStatus::PendingReview => __('Черновик готов. Проверьте наблюдения, исправьте и примите или отклоните.'),
            HumanReviewStatus::Accepted, HumanReviewStatus::EditedAndAccepted => __('Наблюдения приняты специалистом.'),
            HumanReviewStatus::Rejected => __('Черновик отклонён специалистом. Можно подготовить новую версию.'),
            default => __('Результат сохранён в истории.'),
        };
    }

    private function runGallery(AiRun $run): ?string
    {
        $reference = collect((array) $run->input_references)->first(
            static fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === 'medical_session',
        );

        return is_array($reference) && is_string($reference['role'] ?? null) ? $reference['role'] : null;
    }

    /** @return list<array<string, mixed>> */
    private function postureAiUsedPhotos(AiRun $run, MedicalSessionAttachmentGallery $gallery): array
    {
        $photos = collect(app(ListSessionAttachments::class)->handle($this->actor(), $this->session(), $this->parentClient()))
            ->filter(fn ($attachment): bool => $attachment->galleryKey === $gallery->value)
            ->keyBy('attachmentId');

        $usedPhotos = collect((array) $run->input_references)
            ->filter(static fn (mixed $reference): bool => is_array($reference) && ($reference['type'] ?? null) === 'medical_attachment')
            ->map(function (array $reference) use ($photos): array {
                $attachment = $photos->get((int) ($reference['id'] ?? 0));

                return [
                    'role' => (string) ($reference['role'] ?? ''),
                    'filename' => $attachment === null ? (string) __('Фото из истории сеанса') : $attachment->filename,
                    'preview_url' => $attachment?->previewUrl,
                ];
            })
            ->values()
            ->all();

        /** @var list<array<string, mixed>> $usedPhotos */
        return $usedPhotos;
    }

    private function postureAiSourcesForRun(AiRun $run): string
    {
        $gallery = MedicalSessionAttachmentGallery::tryFrom((string) $this->runGallery($run));
        $photos = $gallery === null ? [] : $this->postureAiUsedPhotos($run, $gallery);
        $photoLabels = collect($photos)
            ->map(static fn (array $photo): string => implode(': ', array_filter([
                match ($photo['role']) {
                    'front' => __('Спереди'),
                    'side' => __('Сбоку'),
                    'back' => __('Сзади'),
                    default => __('Фото'),
                },
                $photo['filename'] ?? null,
            ])))
            ->implode(', ');
        $test = $this->visualTestTwo();

        return implode("\n", array_filter([
            __('Фаза сеанса: :phase.', ['phase' => $gallery?->label() ?? __('не определена')]),
            __('Фото: :photos.', ['photos' => $photoLabels !== '' ? $photoLabels : __('не доступны')]),
            $test === null
                ? __('Визуальный тест №2: данных в этом сеансе нет.')
                : __('Визуальный тест №2: до: :before; после: :after.', [
                    'before' => $test['before'] ?? __('не заполнено'),
                    'after' => $test['after'] ?? __('не заполнено'),
                ]),
        ]));
    }

    /** @return array<string, string|null> */
    private function postureAiHistoryRow(AiRun $run): array
    {
        $review = $run->humanReviews()->orderByDesc('review_step')->first();

        return [
            'date' => $run->created_at?->format('d.m.Y H:i'),
            'status' => ClinicalAiPresentation::status($run->status),
            'review' => $run->status === AiRunStatus::Succeeded ? ClinicalAiPresentation::review($run->human_review_status) : null,
            'author' => $review?->reviewer?->name,
            'reviewed_at' => $review?->reviewed_at?->format('d.m.Y H:i'),
            'ai_version' => ClinicalAiPresentation::aiVersion($run),
            'specialist_version' => ClinicalAiPresentation::specialistVersion($run),
        ];
    }

    /** @return array<string, string|null>|null */
    private function visualTestTwo(): ?array
    {
        $definition = MedicalTestDefinition::query()
            ->where('organization_id', $this->session()->organization_id)
            ->where('sort_order', 2)
            ->orderBy('id')
            ->first();
        if ($definition === null) {
            return null;
        }

        $test = collect(app(MedicalSessionTestReader::class)->tests($this->session()))
            ->first(fn ($candidate): bool => (int) $candidate->testId === (int) $definition->getKey());
        if ($test === null) {
            return null;
        }

        $before = $test->beforeLabel;
        $after = $test->afterLabel;
        $beforeIndex = $test->structuredPayload['general_index']['before'] ?? null;
        $afterIndex = $test->structuredPayload['general_index']['after'] ?? null;

        return [
            'name' => $test->testName,
            'before' => $before ?? ($beforeIndex === null ? null : (string) __('Индекс: :value', ['value' => $beforeIndex])),
            'after' => $after ?? ($afterIndex === null ? null : (string) __('Индекс: :value', ['value' => $afterIndex])),
        ];
    }

    public function refreshClinicalSessionAiPanel(): void
    {
        $this->invalidateClinicalAiCaches();
    }

    /** @return array<string, mixed> */
    public function clinicalDocumentAiPanelData(): array
    {
        if (! $this->canUseClinicalSessionAi()) {
            return [
                'status' => null,
                'document' => null,
                'sources' => null,
                'result' => null,
                'specialist_result' => null,
                'review' => null,
                'history' => [],
                'ai_version' => null,
                'specialist_version' => null,
            ];
        }

        $runs = $this->clinicalDocumentAiRuns();
        $run = $runs->first();
        $result = null;
        if ($run instanceof AiRun && $run->status === AiRunStatus::Succeeded) {
            $result = app(GetClinicalSessionDocumentAiResult::class)->handle(
                $this->actor(),
                $this->parentClient(),
                $this->session(),
                $run->getKey(),
            );
        }

        $attachmentProvenance = $result === null ? [] : $result->attachmentProvenance;

        return [
            'status' => $this->clinicalDocumentAiStatus($run),
            'document' => $run instanceof AiRun ? $this->clinicalDocumentLabelForRun($run) : null,
            'sources' => $run instanceof AiRun
                ? $this->clinicalDocumentAiSourcesForRun($run, $attachmentProvenance)
                : null,
            'result' => $result === null ? null : ClinicalAiPresentation::result(
                $run->capability,
                $result->outputPayload,
                $result->outputText,
                $run->workflow_key,
            ),
            'specialist_result' => $result?->humanEditedOutput,
            'review' => $run?->status === AiRunStatus::Succeeded
                ? ClinicalAiPresentation::review($run->human_review_status)
                : null,
            'history' => $runs
                ->take(8)
                ->map(fn (AiRun $candidate): array => $this->clinicalDocumentAiHistoryRow($candidate))
                ->all(),
            'ai_version' => $run instanceof AiRun ? ClinicalAiPresentation::aiVersion($run) : null,
            'specialist_version' => $run instanceof AiRun ? ClinicalAiPresentation::specialistVersion($run) : null,
        ];
    }

    private function canUseClinicalSessionAi(): bool
    {
        if ($this->canUseClinicalSessionAiCache !== null) {
            return $this->canUseClinicalSessionAiCache;
        }

        $actor = auth()->user();
        if (! $actor instanceof User) {
            return $this->canUseClinicalSessionAiCache = false;
        }

        $organization = app(OrganizationContext::class)->organization();
        $authorizer = app(OrganizationAuthorizer::class);

        return $this->canUseClinicalSessionAiCache = $authorizer->allows($actor, $organization, OrganizationPermission::ViewClients)
            && $authorizer->allows($actor, $organization, OrganizationPermission::ViewAiRuns);
    }

    private function canReviewClinicalSessionAi(): bool
    {
        if ($this->canReviewClinicalSessionAiCache !== null) {
            return $this->canReviewClinicalSessionAiCache;
        }

        if (! $this->canUseClinicalSessionAi()) {
            return $this->canReviewClinicalSessionAiCache = false;
        }

        $actor = auth()->user();
        if (! $actor instanceof User) {
            return $this->canReviewClinicalSessionAiCache = false;
        }

        return $this->canReviewClinicalSessionAiCache = app(OrganizationAuthorizer::class)->allows(
            $actor,
            app(OrganizationContext::class)->organization(),
            OrganizationPermission::ReviewAiProposals,
        );
    }

    private function sessionAiRuns(): Collection
    {
        return $this->sessionAiRunsCache ??= app(ListClinicalSessionAiRuns::class)
            ->handle($this->actor(), $this->session(), $this->parentClient());
    }

    private function clinicalDocumentAiRuns(): Collection
    {
        return $this->clinicalDocumentAiRunsCache ??= app(ListClinicalSessionDocumentAiRuns::class)
            ->handle($this->actor(), $this->session(), $this->parentClient());
    }

    private function postureAiRuns(): Collection
    {
        return $this->postureAiRunsCache ??= app(ListSessionPostureAiRuns::class)
            ->handle($this->actor(), $this->session(), $this->parentClient());
    }

    private function invalidateClinicalAiCaches(): void
    {
        $this->canUseClinicalSessionAiCache = null;
        $this->canReviewClinicalSessionAiCache = null;
        $this->sessionAiRunsCache = null;
        $this->clinicalDocumentAiRunsCache = null;
        $this->postureAiRunsCache = null;
    }

    private function latestSessionAiRun(): ?AiRun
    {
        return $this->sessionAiRuns()->first();
    }

    private function reviewableSessionAiRun(bool $requireView): ?AiRun
    {
        return $this->sessionAiRuns()
            ->first(static fn (AiRun $run): bool => $run->status === AiRunStatus::Succeeded
                && $run->human_review_status === HumanReviewStatus::PendingReview
                && (! $requireView || app(MedicalTest18AiSafety::class)->resultViewAllowed($run)));
    }

    private function sessionAiRunInProgress(): bool
    {
        $run = $this->latestSessionAiRun();

        return $run instanceof AiRun && ! $run->status->isTerminal();
    }

    private function sessionAiPrepareLabel(): string
    {
        $run = $this->latestSessionAiRun();
        if ($run === null) {
            return __('Подготовить с ИИ');
        }
        if (! $run->status->isTerminal()) {
            return __('Подготовка выполняется');
        }
        if ($run->status !== AiRunStatus::Succeeded) {
            return __('Повторить подготовку');
        }

        return __('Подготовить новую версию');
    }

    private function sessionAiStatus(): string
    {
        $run = $this->latestSessionAiRun();
        if ($run === null) {
            return __('Черновики ещё не подготовлены.');
        }
        if (! $run->status->isTerminal()) {
            return __('AI готовит фактический черновик. Можно продолжать заполнять сеанс.');
        }
        if ($run->status !== AiRunStatus::Succeeded) {
            return __('Ошибка: :message', ['message' => ClinicalAiPresentation::failure($run->error_category)]);
        }

        return match ($run->human_review_status) {
            HumanReviewStatus::PendingReview => __('Черновик готов. Проверьте его, исправьте и примите или отклоните.'),
            HumanReviewStatus::Accepted, HumanReviewStatus::EditedAndAccepted => __('Последняя версия принята специалистом.'),
            HumanReviewStatus::Rejected => __('Последняя версия отклонена специалистом. Можно подготовить новую.'),
            default => __('Черновик сохранён в истории.'),
        };
    }

    private function sessionAiVersions(): string
    {
        $run = $this->latestSessionAiRun();
        if (! $run instanceof AiRun) {
            return __('Версии появятся после подготовки черновика.');
        }

        return implode("\n", [
            __('AI: :version', ['version' => ClinicalAiPresentation::aiVersion($run)]),
            __('Специалист: :version', ['version' => ClinicalAiPresentation::specialistVersion($run)]),
        ]);
    }

    private function sessionAiSources(): string
    {
        $run = $this->latestSessionAiRun();

        return $run instanceof AiRun ? $this->sessionAiSourcesForRun($run) : __('Источники появятся после подготовки черновика.');
    }

    private function sessionAiSourcesForRun(AiRun $run): string
    {
        $references = collect((array) $run->input_references);
        $sessionIds = $references
            ->filter(static fn (mixed $reference): bool => is_array($reference) && ($reference['type'] ?? null) === 'medical_session')
            ->map(static fn (array $reference): int => (int) ($reference['id'] ?? 0))
            ->filter()
            ->unique()
            ->values();
        $sessionDates = MedicalSession::query()
            ->where('organization_id', $this->session()->organization_id)
            ->where('client_id', $this->parentClient()->getKey())
            ->whereIn('id', $sessionIds->all())
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->get(['id', 'occurred_at'])
            ->map(fn (MedicalSession $session): string => (int) $session->getKey() === (int) $this->session()->getKey()
                ? __('текущий сеанс #:id · :date', [
                    'id' => $session->getKey(),
                    'date' => $session->occurred_at->format('d.m.Y H:i'),
                ])
                : __('сеанс #:id · :date', [
                    'id' => $session->getKey(),
                    'date' => $session->occurred_at->format('d.m.Y H:i'),
                ]))
            ->all();
        $surveyCount = $references->filter(static fn (mixed $reference): bool => is_array($reference) && ($reference['type'] ?? null) === 'survey_attempt')->count();
        $upstreamRunIds = $references
            ->filter(static fn (mixed $reference): bool => is_array($reference) && ($reference['type'] ?? null) === 'ai_run')
            ->map(static fn (array $reference): int => (int) ($reference['id'] ?? 0))
            ->filter()
            ->unique()
            ->values();
        $upstreamRuns = AiRun::query()
            ->where('organization_id', $this->session()->organization_id)
            ->where('client_id', $this->parentClient()->getKey())
            ->whereIn('id', $upstreamRunIds->all())
            ->whereIn('capability', [
                AiCapability::ClinicalDocumentExtraction,
                AiCapability::PostureAnalysis,
            ])
            ->with(['promptVersion', 'modelRelease'])
            ->get()
            ->keyBy(fn (AiRun $candidate): int => (int) $candidate->getKey());
        $sourceLines = $upstreamRunIds
            ->map(function (int $sourceRunId) use ($upstreamRuns): ?string {
                $sourceRun = $upstreamRuns->get($sourceRunId);
                if (! $sourceRun instanceof AiRun) {
                    return null;
                }

                if ($sourceRun->capability === AiCapability::ClinicalDocumentExtraction) {
                    return __('Документ: :document · AiRun #:run · :version', [
                        'document' => $this->clinicalDocumentLabelForRun($sourceRun),
                        'run' => $sourceRun->getKey(),
                        'version' => ClinicalAiPresentation::aiVersion($sourceRun),
                    ]);
                }

                return __('Проверенный AI-источник: :source · AiRun #:run · :version', [
                    'source' => ClinicalAiPresentation::capability($sourceRun->capability, $sourceRun->workflow_key),
                    'run' => $sourceRun->getKey(),
                    'version' => ClinicalAiPresentation::aiVersion($sourceRun),
                ]);
            })
            ->filter()
            ->values()
            ->all();
        $upstreamCount = $upstreamRunIds->count();

        return implode("\n", [
            __('Текущий сеанс: жалобы, результаты тестов и сохранённые записи включены.'),
            __('Использованные сеансы: :sessions.', ['sessions' => $sessionDates === [] ? __('не доступны') : implode(', ', $sessionDates)]),
            __('Медицинский профиль: :state.', ['state' => ($run->context_provenance['medical_summary_included'] ?? false) ? __('доступен') : __('не включён')]),
            ...($sourceLines === [] ? [__('Фактические версии источников недоступны.')] : [__('Фактические проверенные источники:'), ...$sourceLines]),
            __('Проверенные AI-источники: :count.', ['count' => $upstreamCount]),
            __('Завершённые опросы: :count.', ['count' => $surveyCount]),
        ]);
    }

    private function sessionAiTargetAvailability(): string
    {
        return implode("\n", [
            __('Доступно после ручной правки: результат сеанса.'),
            __('Выключено: гипотезы, протокол и рекомендации. Нужны утверждённые клинические правила.'),
            __('Принятие не меняет подтверждённые тесты, причины или данные клиента автоматически.'),
        ]);
    }

    private function sessionAiDisabledTargets(): string
    {
        return implode("\n", [
            ClinicalSessionAiDraftTarget::RootCauseHypothesis->label().': '.ClinicalSessionAiDraftTarget::RootCauseHypothesis->unavailableReason(),
            ClinicalSessionAiDraftTarget::ProtocolSteps->label().': '.ClinicalSessionAiDraftTarget::ProtocolSteps->unavailableReason(),
            ClinicalSessionAiDraftTarget::RecommendationDraft->label().': '.ClinicalSessionAiDraftTarget::RecommendationDraft->unavailableReason(),
        ]);
    }

    private function sessionAiHistory(): string
    {
        $runs = $this->sessionAiRuns()->take(8);
        if ($runs->isEmpty()) {
            return __('История решений пока пуста.');
        }

        return $runs->map(function (AiRun $run): string {
            $review = $run->humanReviews()->orderByDesc('review_step')->first();
            $target = $review?->target_field === null
                ? null
                : ClinicalSessionAiDraftTarget::tryFrom((string) $review->target_field)?->label();

            return implode(' · ', array_filter([
                $run->created_at?->format('d.m.Y H:i'),
                ClinicalAiPresentation::status($run->status),
                $run->status === AiRunStatus::Succeeded ? ClinicalAiPresentation::review($run->human_review_status) : null,
                $target === null ? null : (string) __('поле: :target', ['target' => $target]),
                $review?->reviewer?->name,
                $review?->reviewed_at?->format('d.m.Y H:i'),
            ]));
        })->implode("\n");
    }

    /** @return array<int|string, string> */
    private function clinicalDocumentOptions(): array
    {
        return app(ListClientAttachments::class)
            ->query($this->actor(), $this->parentClient())
            ->where('attachment_type', AttachmentType::MedicalReport)
            ->whereNull('evaluation_fixture_key')
            ->whereIn('mime_type', [
                'application/pdf',
                'text/plain',
                ...SupportedImageTypes::acceptedMimeTypes(),
            ])
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (MedicalAttachment $attachment): array => [
                (int) $attachment->getKey() => $this->clinicalDocumentLabel($attachment),
            ])
            ->all();
    }

    private function clinicalDocumentSelection(): ?int
    {
        $run = $this->latestClinicalDocumentAiRun();
        if ($run instanceof AiRun) {
            $attachmentId = collect((array) $run->input_references)
                ->first(fn (mixed $reference): bool => is_array($reference) && ($reference['type'] ?? null) === 'medical_attachment');
            if (is_array($attachmentId) && (int) ($attachmentId['id'] ?? 0) > 0) {
                return (int) $attachmentId['id'];
            }
        }

        $first = array_key_first($this->clinicalDocumentOptions());

        return $first === null ? null : (int) $first;
    }

    private function clinicalDocumentLabel(MedicalAttachment $attachment): string
    {
        $format = match (strtolower((string) $attachment->mime_type)) {
            'application/pdf' => 'PDF',
            'text/plain' => __('Текст'),
            'image/jpeg', 'image/png', 'image/webp' => __('Изображение'),
            default => __('Файл'),
        };

        return implode(' · ', array_filter([
            $attachment->presentationName,
            $format,
            $attachment->created_at->format('d.m.Y H:i'),
        ]));
    }

    private function clinicalDocumentForAction(int $attachmentId): MedicalAttachment
    {
        $organization = app(OrganizationContext::class)->organization();
        app(AttachmentAuthorization::class)->authorizeView($this->actor(), $this->parentClient());

        $attachment = MedicalAttachment::query()
            ->where('organization_id', $organization->getKey())
            ->where('client_id', $this->parentClient()->getKey())
            ->whereKey($attachmentId)
            ->where('attachment_type', AttachmentType::MedicalReport)
            ->whereNull('evaluation_fixture_key')
            ->first();

        if (! $attachment instanceof MedicalAttachment) {
            throw new InvalidArgumentException('Выбранный медицинский документ недоступен в текущем клиентском контексте.');
        }

        return $attachment;
    }

    private function latestClinicalDocumentAiRun(): ?AiRun
    {
        return $this->clinicalDocumentAiRuns()
            ->first();
    }

    private function latestClinicalDocumentAiRunForAttachment(int $attachmentId): ?AiRun
    {
        return $this->clinicalDocumentAiRuns()
            ->first(fn (AiRun $run): bool => collect((array) $run->input_references)->contains(
                static fn (mixed $reference): bool => is_array($reference)
                    && ($reference['type'] ?? null) === 'medical_attachment'
                    && (int) ($reference['id'] ?? 0) === $attachmentId,
            ));
    }

    private function reviewableClinicalDocumentAiRun(?int $runId = null): ?AiRun
    {
        $run = $this->latestClinicalDocumentAiRun();
        if (! $run instanceof AiRun
            || ($runId !== null && (int) $run->getKey() !== $runId)
            || $run->status !== AiRunStatus::Succeeded
            || $run->human_review_status !== HumanReviewStatus::PendingReview) {
            return null;
        }

        return $run;
    }

    private function clinicalDocumentAiRunInProgress(): bool
    {
        if (! $this->canUseClinicalSessionAi()) {
            return false;
        }

        return $this->clinicalDocumentAiRuns()
            ->contains(static fn (AiRun $run): bool => ! $run->status->isTerminal());
    }

    private function clinicalDocumentAiActionDisabled(): bool
    {
        return $this->clinicalDocumentOptions() === [] || $this->clinicalDocumentAiRunInProgress();
    }

    private function clinicalDocumentAiActionLabel(): string
    {
        $run = $this->latestClinicalDocumentAiRun();
        if ($run instanceof AiRun && ! $run->status->isTerminal()) {
            return __('Разбор выполняется');
        }
        if ($run instanceof AiRun) {
            return __('Повторить разбор с ИИ');
        }

        return __('Разобрать с ИИ');
    }

    private function clinicalDocumentAiStatus(?AiRun $run): string
    {
        if ($run === null) {
            return $this->clinicalDocumentOptions() === []
                ? __('У клиента нет доступных медицинских документов. Загрузите МРТ, УЗИ или выписку в карточке клиента.')
                : __('Выберите медицинский документ и запустите разбор с ИИ.');
        }
        if (! $run->status->isTerminal()) {
            return __('AI анализирует выбранный документ. Поля сеанса пока не изменяются.');
        }
        if ($run->status !== AiRunStatus::Succeeded) {
            return __('Ошибка: :message. Можно повторить разбор.', [
                'message' => ClinicalAiPresentation::failure($run->error_category),
            ]);
        }

        return match ($run->human_review_status) {
            HumanReviewStatus::PendingReview => __('Результат готов. Проверьте извлечённые сведения, исправьте при необходимости и явно примите или отклоните их.'),
            HumanReviewStatus::Accepted, HumanReviewStatus::EditedAndAccepted => __('Результат принят специалистом и сохранён как проверенный источник.'),
            HumanReviewStatus::Rejected => __('Результат отклонён специалистом и сохранён в истории. Можно подготовить новую версию.'),
            default => __('Результат сохранён в истории.'),
        };
    }

    private function clinicalDocumentLabelForRun(AiRun $run): string
    {
        $provenance = collect((array) ($run->context_provenance['attachments'] ?? []))
            ->first(static fn (mixed $item): bool => is_array($item)
                && ($item['reference_type'] ?? null) === 'medical_attachment'
                && filled($item['original_filename'] ?? null));
        if (is_array($provenance)) {
            return implode(' · ', array_filter([
                (string) $provenance['original_filename'],
                $this->clinicalDocumentFormat($provenance['mime_type'] ?? null),
            ]));
        }

        $attachmentId = collect((array) $run->input_references)
            ->first(fn (mixed $reference): bool => is_array($reference) && ($reference['type'] ?? null) === 'medical_attachment');
        if (! is_array($attachmentId) || (int) ($attachmentId['id'] ?? 0) < 1) {
            return __('Медицинский документ из истории');
        }

        $attachment = app(ListClientAttachments::class)
            ->query($this->actor(), $this->parentClient())
            ->whereKey((int) $attachmentId['id'])
            ->where('attachment_type', AttachmentType::MedicalReport)
            ->whereNull('evaluation_fixture_key')
            ->first();

        return $attachment instanceof MedicalAttachment
            ? $this->clinicalDocumentLabel($attachment)
            : __('Медицинский документ из истории');
    }

    /** @param list<array<string, mixed>> $attachmentProvenance */
    private function clinicalDocumentAiSourcesForRun(AiRun $run, array $attachmentProvenance = []): string
    {
        $provenanceLabels = collect($attachmentProvenance !== []
            ? $attachmentProvenance
            : (array) ($run->context_provenance['attachments'] ?? []))
            ->filter(static fn (mixed $item): bool => is_array($item)
                && ($item['reference_type'] ?? null) === 'medical_attachment')
            ->map(function (array $item): ?string {
                $filename = trim((string) ($item['original_filename'] ?? ''));
                if ($filename === '') {
                    return null;
                }

                return __('Документ: :name', ['name' => implode(' · ', array_filter([
                    $filename,
                    $this->clinicalDocumentFormat($item['mime_type'] ?? null),
                ]))]);
            })
            ->filter()
            ->values()
            ->all();
        if ($provenanceLabels !== []) {
            return implode("\n", array_merge([
                __('Сеанс: текущий медицинский сеанс.'),
            ], $provenanceLabels));
        }

        $attachmentLabels = collect((array) $run->input_references)
            ->filter(static fn (mixed $reference): bool => is_array($reference) && ($reference['type'] ?? null) === 'medical_attachment')
            ->map(static fn (array $reference): int => (int) ($reference['id'] ?? 0))
            ->filter()
            ->unique()
            ->map(function (int $attachmentId): ?string {
                $attachment = app(ListClientAttachments::class)
                    ->query($this->actor(), $this->parentClient())
                    ->whereKey($attachmentId)
                    ->where('attachment_type', AttachmentType::MedicalReport)
                    ->whereNull('evaluation_fixture_key')
                    ->first();

                return $attachment instanceof MedicalAttachment
                    ? (string) __('Документ: :name', ['name' => $this->clinicalDocumentLabel($attachment)])
                    : null;
            })
            ->filter()
            ->values()
            ->all();

        return implode("\n", array_merge([
            __('Сеанс: текущий медицинский сеанс.'),
        ], $attachmentLabels === [] ? [__('Документ: источник недоступен.')] : $attachmentLabels));
    }

    private function clinicalDocumentFormat(?string $mimeType): ?string
    {
        return match (strtolower((string) $mimeType)) {
            'application/pdf' => 'PDF',
            'text/plain' => (string) __('Текст'),
            'image/jpeg', 'image/png', 'image/webp' => (string) __('Изображение'),
            default => null,
        };
    }

    /** @return array<string, string|null> */
    private function clinicalDocumentAiHistoryRow(AiRun $run): array
    {
        $review = $run->humanReviews()->orderByDesc('review_step')->first();

        return [
            'date' => $run->created_at?->format('d.m.Y H:i'),
            'document' => $this->clinicalDocumentLabelForRun($run),
            'status' => ClinicalAiPresentation::status($run->status),
            'review' => $run->status === AiRunStatus::Succeeded ? ClinicalAiPresentation::review($run->human_review_status) : null,
            'author' => $review?->reviewer?->name,
            'reviewed_at' => $review?->reviewed_at?->format('d.m.Y H:i'),
            'ai_version' => ClinicalAiPresentation::aiVersion($run),
            'specialist_version' => ClinicalAiPresentation::specialistVersion($run),
        ];
    }

    private function refreshAfterClinicalDocumentAiAction(): void
    {
        $this->invalidateClinicalAiCaches();
        $this->record = $this->session()->fresh();
    }

    private function refreshAfterClinicalSessionAiAction(): void
    {
        $this->invalidateClinicalAiCaches();
        $this->record = $this->session()->fresh();
        $this->form->model($this->record);
        $this->fillForm();
    }

    private function collectResultAction(bool $inline = false): Action
    {
        return Action::make($inline ? 'collectResultInline' : 'collectResult')
            ->label(__('Собрать результат'))
            ->icon('heroicon-o-arrow-path')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading(__('Собрать результат из данных сеанса'))
            ->modalDescription(__('Будет сохранён детерминированный текст из жалоб, ощущений, осанки и результатов тестов.'))
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()))
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()))
            ->action(function (Action $action): void {
                try {
                    $this->save(false, false);
                    $result = app(GenerateSessionResult::class)->collect(
                        $this->actor(),
                        $this->session(),
                        $this->parentClient(),
                        confirmOverwrite: true,
                    );
                    $this->data['result'] = $result->summary;
                    Notification::make()->success()->title(__('Результат собран'))->send();
                } catch (ValidationException $exception) {
                    $mapped = FormValidationFeedback::forAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped, __('Результат не собран.'));
                    throw $mapped;
                } catch (Throwable $exception) {
                    $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped);
                    throw $mapped;
                }
            });
    }

    private function collectResultFormAction(): Action
    {
        return $this->collectResultAction(true);
    }

    private function editRecommendationAction(bool $inline = false): Action
    {
        return Action::make($inline ? 'editRecommendationInline' : 'editRecommendation')
            ->label(__('Подготовить рекомендацию'))
            ->icon('heroicon-o-pencil-square')
            ->schema([
                Textarea::make('draft')
                    ->label(__('Текст для клиента'))
                    ->rows(8)
                    ->required()
                    ->maxLength(MedicalSessionFieldLimits::MaxTextLength),
            ])
            ->fillForm(fn (): array => ['draft' => $this->currentRecommendationDraft()])
            ->modalHeading(__('Рекомендация специалиста'))
            ->modalSubmitActionLabel(__('Сохранить рекомендацию'))
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()))
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()))
            ->action(function (Action $action, array $data): void {
                try {
                    app(SaveSessionRecommendationDraft::class)->handle(
                        $this->actor(),
                        $this->session(),
                        $this->parentClient(),
                        (string) ($data['draft'] ?? ''),
                    );
                    Notification::make()->success()->title(__('Рекомендация сохранена'))->send();
                } catch (ValidationException $exception) {
                    $mapped = FormValidationFeedback::forAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped, __('Рекомендация не сохранена.'));
                    throw $mapped;
                } catch (Throwable $exception) {
                    $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped);
                    throw $mapped;
                }
            });
    }

    private function sendRecommendationAction(bool $inline = false): Action
    {
        return Action::make($inline ? 'sendRecommendationInline' : 'sendRecommendation')
            ->label(__('Одобрить и отправить'))
            ->icon('heroicon-o-paper-airplane')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading(__('Одобрить и отправить рекомендацию'))
            ->modalDescription(__('Сообщение будет отправлено один раз для текущей версии текста.'))
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()))
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->currentRecommendationDraft() !== null)
            ->action(function (Action $action): void {
                try {
                    $delivery = app(SendSessionRecommendation::class)->handle(
                        $this->actor(),
                        $this->session(),
                        $this->parentClient(),
                    );
                    if ($delivery->isDelivered()) {
                        Notification::make()->success()->title(__('Рекомендация отправлена'))->send();
                    } else {
                        Notification::make()
                            ->warning()
                            ->title(__('Рекомендация не подтверждена как доставленная'))
                            ->body($this->recommendationDeliveryLabel($delivery->status))
                            ->send();
                    }
                } catch (ValidationException $exception) {
                    $mapped = FormValidationFeedback::forAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped, __('Рекомендация не отправлена.'));
                    throw $mapped;
                } catch (Throwable $exception) {
                    $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped);
                    throw $mapped;
                }
            });
    }

    private function currentRecommendationDraft(): ?string
    {
        foreach (app(ListClientSessionRecommendations::class)->handle($this->actor(), $this->parentClient()) as $recommendation) {
            if ($recommendation->sessionId === (int) $this->session()->getKey()) {
                return $recommendation->draft;
            }
        }

        return null;
    }

    private function recommendationStatus(): string
    {
        $current = collect(app(ListClientSessionRecommendations::class)->handle($this->actor(), $this->parentClient()))
            ->first(fn ($recommendation): bool => $recommendation->sessionId === (int) $this->session()->getKey());
        if ($current === null) {
            return __('Текст рекомендации ещё не сохранён.');
        }
        $delivery = collect($current->deliveries)->last();
        if ($delivery === null) {
            return __('Текст сохранён, но ещё не одобрен и не отправлен.');
        }

        $date = $delivery->deliveredAt ?? $delivery->failedAt ?? $delivery->claimedAt;

        $formattedDate = $date === null
            ? null
            : CarbonImmutable::instance($date)->setTimezone(app(OrganizationContext::class)->defaultTimezone())->format('d.m.Y H:i');

        return $this->recommendationDeliveryLabel($delivery->status, $formattedDate);
    }

    private function recommendationDeliveryLabel(string $status, ?string $date = null): string
    {
        $label = match ($status) {
            'delivered' => __('Доставлено'),
            'unknown' => __('Исход доставки неизвестен'),
            'unavailable' => __('Канал доставки недоступен'),
            'suppressed' => __('Отправка подавлена'),
            'failed' => __('Ошибка доставки'),
            'claimed' => __('Отправка выполняется'),
            default => __('Отправка не подтверждена'),
        };

        return $date === null ? $label : $label.' · '.__('дата: :date', ['date' => $date]);
    }

    private function effectivenessSummary(): string
    {
        $data = app(GetSession::class)->handle($this->actor(), $this->session(), $this->parentClient());
        if ($data === null) {
            return __('Данные эффективности недоступны.');
        }
        $effectiveness = app(CalculateSessionEffectiveness::class)->handle($data);
        $pain = $effectiveness->averagePainReductionPercentage === null
            ? __('нет данных')
            : number_format($effectiveness->averagePainReductionPercentage, 2, ',', ' ').'%';

        return implode(' · ', [
            __('Изменение боли: :value', ['value' => $pain]),
            __('Полностью снятых жалоб: :count', ['count' => $effectiveness->fullyResolvedComplaints]),
            __('До: :count', ['count' => $effectiveness->violationsBefore]),
            __('После: :count', ['count' => $effectiveness->violationsAfter]),
            __('Устранено: :count', ['count' => $effectiveness->resolvedTests]),
            __('Новых: :count', ['count' => $effectiveness->newViolations]),
            __('Уникальных причин: :count', ['count' => $effectiveness->uniqueCauseCount]),
        ]);
    }

    private function sessionSafetyMarkerText(): ?string
    {
        $marker = app(MedicalSafetyMarkerReader::class)
            ->forSession($this->actor(), $this->session(), $this->parentClient())[0] ?? null;

        return is_array($marker) && is_string($marker['marker_text'] ?? null)
            ? $marker['marker_text']
            : null;
    }

    public function form(Schema $schema): Schema
    {
        $selectedProblemTagIds = $this->session()->pains()
            ->with('problemTags')
            ->get()
            ->flatMap(static fn ($pain): array => $pain->problemTags->modelKeys())
            ->all();
        $problemTagOptions = app(MedicalProblemTagCatalog::class)->optionsForSelection(
            app(OrganizationContext::class)->id(),
            $selectedProblemTagIds,
        );

        return $schema
            ->statePath('data')
            ->model($this->getRecord())
            ->operation('edit')
            ->components([
                Hidden::make('expected_snapshot')->dehydrated()->nullable()->string(),
                Hidden::make('test_results_mode')->dehydrated()->default('full')->string(),
                Placeholder::make('autosave_saving')
                    ->hiddenLabel()
                    ->content(__('Сохраняем изменения…'))
                    ->extraAttributes(['wire:loading' => ''])
                    ->columnSpanFull(),
                MedicalMeasurementForm::section(),
                Placeholder::make('session_lifecycle')
                    ->hiddenLabel()
                    ->content(fn (): string => $this->lifecycleSummary())
                    ->columnSpanFull(),
                Section::make(__('ИИ-помощник сеанса'))
                    ->description(__('Подготовьте фактический черновик из данных текущего сеанса и доступной истории. AI не меняет подтверждённые данные и ничего не отправляет клиенту.'))
                    ->visible(fn (): bool => $this->canUseClinicalSessionAi())
                    ->schema([
                        Placeholder::make('session_ai_status')
                            ->label(__('Состояние'))
                            ->content(fn (): string => $this->sessionAiStatus())
                            ->columnSpanFull(),
                        Placeholder::make('session_ai_versions')
                            ->label(__('Версии'))
                            ->content(fn (): string => $this->sessionAiVersions())
                            ->columnSpanFull(),
                        Placeholder::make('session_ai_sources')
                            ->label(__('Использованные источники'))
                            ->content(fn (): string => $this->sessionAiSources())
                            ->columnSpanFull(),
                        Placeholder::make('session_ai_target_availability')
                            ->label(__('Что можно перенести'))
                            ->content(fn (): string => $this->sessionAiTargetAvailability())
                            ->columnSpanFull(),
                        Actions::make([
                            $this->prepareClinicalSessionAiAction(),
                            $this->openClinicalSessionAiDraftAction(),
                            $this->rejectClinicalSessionAiDraftAction(),
                        ])->columnSpanFull(),
                        Placeholder::make('session_ai_history')
                            ->label(__('История решений'))
                            ->content(fn (): string => $this->sessionAiHistory())
                            ->columnSpanFull(),
                    ])
                    ->extraAttributes(fn (): array => ($this->sessionAiRunInProgress() || $this->postureAiRunInProgress())
                        ? ['wire:poll.5s' => 'refreshClinicalSessionAiPanel']
                        : [])
                    ->columnSpanFull(),
                Section::make(__('ИИ-разбор медицинского документа'))
                    ->description(__('Выберите уже загруженное МРТ, УЗИ, выписку или другой поддерживаемый медицинский файл. AI извлекает сведения с указанием источника; диагнозы и поля сеанса автоматически не меняются.'))
                    ->visible(fn (): bool => $this->canUseClinicalSessionAi())
                    ->schema([
                        Placeholder::make('clinical_document_ai_status')
                            ->label(__('Состояние'))
                            ->content(fn (): string => $this->clinicalDocumentAiPanelData()['status'] ?? __('Разбор документа недоступен.'))
                            ->columnSpanFull(),
                        Placeholder::make('clinical_document_ai_document')
                            ->label(__('Выбранный документ'))
                            ->content(fn (): string => (string) ($this->clinicalDocumentAiPanelData()['document'] ?? __('Документ ещё не выбран.')))
                            ->columnSpanFull(),
                        Actions::make([
                            $this->analyzeClinicalDocumentAction(),
                            $this->openClinicalDocumentAiDraftAction(),
                            $this->rejectClinicalDocumentAiDraftAction(),
                        ])->columnSpanFull(),
                        View::make('filament.resources.clients.session-document-ai-panel')
                            ->columnSpanFull(),
                    ])
                    ->extraAttributes(fn (): array => ($this->sessionAiRunInProgress()
                        || $this->clinicalDocumentAiRunInProgress()
                        || $this->postureAiRunInProgress())
                        ? ['wire:poll.5s' => 'refreshClinicalSessionAiPanel']
                        : [])
                    ->columnSpanFull(),
                Section::make(__('ИИ-анализ осанки'))
                    ->description(__('Выберите отдельные три фото для «До» или «После». AI показывает только наблюдения по изображениям; тест №2 и подтверждённые поля сеанса остаются отдельными.'))
                    ->visible(fn (): bool => $this->canUsePostureAi())
                    ->schema([
                        Placeholder::make('posture_ai_before_status')
                            ->label(__('До сеанса'))
                            ->content(fn (): string => $this->postureAiStatus(MedicalSessionAttachmentGallery::Before, $this->latestPostureAiRun(MedicalSessionAttachmentGallery::Before)))
                            ->columnSpanFull(),
                        Actions::make([
                            $this->analyzePostureAction(MedicalSessionAttachmentGallery::Before),
                            $this->openPostureAiDraftAction(MedicalSessionAttachmentGallery::Before),
                            $this->rejectPostureAiDraftAction(MedicalSessionAttachmentGallery::Before),
                        ])->columnSpanFull(),
                        Placeholder::make('posture_ai_after_status')
                            ->label(__('После сеанса'))
                            ->content(fn (): string => $this->postureAiStatus(MedicalSessionAttachmentGallery::After, $this->latestPostureAiRun(MedicalSessionAttachmentGallery::After)))
                            ->columnSpanFull(),
                        Actions::make([
                            $this->analyzePostureAction(MedicalSessionAttachmentGallery::After),
                            $this->openPostureAiDraftAction(MedicalSessionAttachmentGallery::After),
                            $this->rejectPostureAiDraftAction(MedicalSessionAttachmentGallery::After),
                        ])->columnSpanFull(),
                        View::make('filament.resources.clients.session-posture-ai-panel')
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Маркер безопасности'))
                    ->schema([
                        Placeholder::make('medical_safety_marker')
                            ->hiddenLabel()
                            ->content(fn (): string => (string) ($this->sessionSafetyMarkerText() ?? ''))
                            ->extraAttributes(['class' => 'rounded-lg border border-danger-300 bg-danger-50 p-4 font-semibold text-danger-700'])
                            ->columnSpanFull(),
                    ])
                    ->visible(fn (): bool => $this->sessionSafetyMarkerText() !== null)
                    ->columnSpanFull(),
                Section::make(__('1. Жалобы (боли)'))
                    ->schema([
                        Repeater::make('pains')
                            ->label(__('Боли'))
                            ->schema([
                                Hidden::make('lineage_key')->dehydrated()->nullable(),
                                MedicalComplaintSelect::make(),
                                Textarea::make('name')->label(__('Название или описание боли'))->rows(2)->maxLength(1000)->live(onBlur: true),
                                Select::make('frequency_mode')->label(__('Частота'))->options([
                                    'unspecified' => __('Не указана'),
                                    'permanent' => __('Постоянно'),
                                    'count' => __('Количество раз за период'),
                                ])->default('unspecified')->live(),
                                TextInput::make('frequency_count')->label(__('Количество'))->integer()->minValue(1)->live(onBlur: true)->visible(fn (Get $get): bool => $get('frequency_mode') === 'count')->required(fn (Get $get): bool => $get('frequency_mode') === 'count'),
                                Select::make('frequency_period_unit')->label(__('Период'))->options(fn (Get $get): array => app(MedicalFrequencyPeriodCatalog::class)->optionsForSelection(app(OrganizationContext::class)->id(), $get('frequency_period_unit')))->visible(fn (Get $get): bool => $get('frequency_mode') === 'count')->required(fn (Get $get): bool => $get('frequency_mode') === 'count')->searchable()->live(),
                                CheckboxList::make('time_of_day')->label(__('Время суток'))->options([
                                    'all' => __('Весь день'),
                                    'morning' => __('Утро'),
                                    'day' => __('День'),
                                    'evening' => __('Вечер'),
                                    'night' => __('Ночь'),
                                ])->columns(2)->default(['all'])->live(),
                                Hidden::make('before_score')->dehydrated()->nullable(),
                                Hidden::make('after_score')->dehydrated()->nullable(),
                                Hidden::make('state')->dehydrated()->default('active'),
                                Placeholder::make('complaint_state')
                                    ->hiddenLabel()
                                    ->content(fn (Get $get): string => match ((string) $get('state')) {
                                        'resolved' => __('Жалоба снята. При необходимости нажмите «Вернулась».', []),
                                        'returned' => __('Жалоба вернулась.', []),
                                        default => $get('needs_confirmation') ? __('Из анкеты, уточнить.', []) : '',
                                    })
                                    ->extraAttributes(fn (Get $get): array => [
                                        'class' => in_array($get('state'), ['resolved', 'returned'], true)
                                            ? 'text-gray-500 opacity-70'
                                            : 'text-amber-700',
                                    ])
                                    ->visible(fn (Get $get): bool => $get('state') === 'resolved' || $get('state') === 'returned' || (bool) $get('needs_confirmation')),
                                Toggle::make('needs_confirmation')
                                    ->label(__('Из анкеты, уточнить'))
                                    ->helperText(__('Снимите отметку после подтверждения или исправления жалобы.'))
                                    ->default(false)
                                    ->live(),
                                Slider::make('before_score_ui')
                                    ->label(__('До сеанса'))
                                    ->range(minValue: 0, maxValue: 10)
                                    ->step(1)
                                    ->default(0)
                                    ->nullable()
                                    ->dehydrated(false)
                                    ->live()
                                    ->afterStateUpdated(static function (Set $set, mixed $state): void {
                                        $set('before_score', is_numeric($state) ? (int) $state : null);
                                    })
                                    ->helperText(__('0 — нет боли · 10 — максимальная боль')),
                                Placeholder::make('before_score_display')
                                    ->label(__('Текущее значение до сеанса'))
                                    ->content(fn (Get $get): string => self::scoreDisplay($get('before_score'))),
                                Actions::make([
                                    Action::make('setBeforeZero')
                                        ->label(__('Указать 0'))
                                        ->icon('heroicon-o-check')
                                        ->color('gray')
                                        ->action(static function (Set $set): void {
                                            $set('before_score', 0);
                                            $set('before_score_ui', 0);
                                        })
                                        ->visible(fn (Get $get): bool => $get('before_score') === null),
                                    Action::make('clearBeforeScore')
                                        ->label(__('Без оценки'))
                                        ->icon('heroicon-o-x-mark')
                                        ->color('gray')
                                        ->action(static function (Set $set): void {
                                            $set('before_score_ui', 0);
                                            $set('before_score', null);
                                        })
                                        ->visible(fn (Get $get): bool => $get('before_score') !== null),
                                ])->columnSpanFull(),
                                Slider::make('after_score_ui')
                                    ->label(__('После сеанса'))
                                    ->range(minValue: 0, maxValue: 10)
                                    ->step(1)
                                    ->default(0)
                                    ->nullable()
                                    ->dehydrated(false)
                                    ->live()
                                    ->afterStateUpdated(static function (Set $set, mixed $state): void {
                                        $set('after_score', is_numeric($state) ? (int) $state : null);
                                    })
                                    ->helperText(__('0 — нет боли · 10 — максимальная боль')),
                                Placeholder::make('after_score_display')
                                    ->label(__('Текущее значение после сеанса'))
                                    ->content(fn (Get $get): string => self::scoreDisplay($get('after_score'))),
                                Actions::make([
                                    Action::make('setAfterZero')
                                        ->label(__('Указать 0'))
                                        ->icon('heroicon-o-check')
                                        ->color('gray')
                                        ->action(static function (Set $set): void {
                                            $set('after_score', 0);
                                            $set('after_score_ui', 0);
                                        })
                                        ->visible(fn (Get $get): bool => $get('after_score') === null),
                                    Action::make('clearAfterScore')
                                        ->label(__('Без оценки'))
                                        ->icon('heroicon-o-x-mark')
                                        ->color('gray')
                                        ->action(static function (Set $set): void {
                                            $set('after_score_ui', 0);
                                            $set('after_score', null);
                                        })
                                        ->visible(fn (Get $get): bool => $get('after_score') !== null),
                                ])->columnSpanFull(),
                                Placeholder::make('previous_after_score')
                                    ->label(__('После предыдущего сеанса'))
                                    ->content(fn (Get $get): string => self::scoreDisplay(self::previousAfterScore($get)))
                                    ->extraAttributes(['class' => 'text-gray-500']),
                                Actions::make([
                                    Action::make('returnComplaint')
                                        ->label(__('Вернулась'))
                                        ->icon('heroicon-o-arrow-path')
                                        ->color('warning')
                                        ->action(static function (Set $set): void {
                                            $set('state', 'returned');
                                        })
                                        ->visible(fn (Get $get): bool => $get('state') === 'resolved'),
                                ])->columnSpanFull(),
                                Select::make('tag_ids')
                                    ->label(__('Категория проблемы'))
                                    ->options($problemTagOptions)
                                    ->multiple()
                                    ->searchable()
                                    ->live()
                                    ->helperText(fn (Get $get): string => self::problemTagHelperText($get('tag_ids')))
                                    ->hintAction(self::problemTagConfigurationAction()),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->reorderable()
                            ->collapsible()
                            ->itemLabel(fn (array $state): string => (string) ($state['name'] ?? __('Новая боль')))
                            ->addActionLabel(__('+ Жалоба'))
                            ->extraItemActions([SessionForm::addTimeOfDayAction()])
                            ->columnSpanFull(),
                        Textarea::make('pain')->label(__('Особые жалобы'))->rows(3)->placeholder(__('Что ещё важно учесть специалисту'))->live(onBlur: true),
                    ])->columnSpanFull(),
                Section::make(__('2. Кинезиологические и мануальные тесты'))
                    ->schema([
                        Placeholder::make('test_catalog_empty')
                            ->content(__('Каталог клинических тестов пока пуст. Настройте его перед заполнением протокола.'))
                            ->visible(fn (): bool => app(MedicalClinicalCatalog::class)->testOptions(app(OrganizationContext::class)->id()) === [] && $this->session()->testResults()->doesntExist())
                            ->columnSpanFull(),
                        Actions::make([
                            Action::make('configureClinicalCatalog')
                                ->label(__('Настроить каталог тестов'))
                                ->url(MedicalClinicalCatalogConfiguration::getUrl())
                                ->visible(fn (): bool => app(MedicalClinicalCatalog::class)->testOptions(app(OrganizationContext::class)->id()) === [] && MedicalClinicalCatalogConfiguration::canAccess()),
                        ])->columnSpanFull(),
                        ClinicalTestProtocol::counters(),
                        ClinicalTestProtocol::suggestedTest(fn () => app(SuggestSpecializedTest::class)->suggestions(
                            actor: $this->actor(),
                            session: $this->session(),
                            client: $this->parentClient(),
                        )),
                        ClinicalTestProtocol::addTest(),
                        ClinicalTestProtocol::field(),
                        Hidden::make('causes_manual_override')->default(false)->dehydrated(),
                        Placeholder::make('derived_causes')
                            ->label(__('Причины по результатам тестов'))
                            ->content(fn (Get $get): string => self::causeNames(self::derivedCauseIds($get)))
                            ->visible(fn (Get $get): bool => $get('causes_manual_override') !== true)
                            ->columnSpanFull(),
                        Actions::make([
                            Action::make('editCausesManually')
                                ->label(__('Изменить список вручную'))
                                ->icon('heroicon-o-pencil-square')
                                ->action(static function (Set $set): void {
                                    $set('causes_manual_override', true);
                                })
                                ->visible(fn (Get $get): bool => $get('causes_manual_override') !== true),
                            Action::make('useTestCauses')
                                ->label(__('Вернуться к причинам из тестов'))
                                ->icon('heroicon-o-arrow-uturn-left')
                                ->color('gray')
                                ->action(static function (Get $get, Set $set): void {
                                    $set('cause_ids', self::derivedCauseIds($get));
                                    $set('causes_manual_override', false);
                                })
                                ->visible(fn (Get $get): bool => $get('causes_manual_override') === true),
                        ])->columnSpanFull(),
                        Select::make('cause_ids')
                            ->label(__('Причины сеанса'))
                            ->options(fn (Get $get): array => app(MedicalClinicalCatalog::class)->causeOptionsForSelection(app(OrganizationContext::class)->id(), (array) $get('cause_ids')))
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(static fn (Set $set): mixed => $set('causes_manual_override', true))
                            ->visible(fn (Get $get): bool => $get('causes_manual_override') === true)
                            ->columnSpanFull(),
                        Hidden::make('tests')->dehydrated()->nullable(),
                        Hidden::make('observations')->dehydrated()->nullable(),
                    ])->columnSpanFull(),
                Section::make(__('3. Первопричина нарушений и причины нарушений'))
                    ->description(__('Частота тега показывает повторяемость отметки по тестам, но сама по себе не является медицинской первопричиной.'))
                    ->schema([
                        $this->priorityTagSelection(),
                        Repeater::make('root_causes')
                            ->label(__('Первопричина нарушений'))
                            ->schema([
                                Select::make('cause_id')->label(__('Причина из сеанса'))->options(fn (Get $get): array => $this->rootCauseOptions($get))->searchable()->nullable()->live(),
                                Select::make('tag_id')
                                    ->label(__('Подтверждённый тег специалистом'))
                                    ->options(fn (Get $get): array => $this->priorityTagOptions($get, (int) $get('tag_id')))
                                    ->searchable()
                                    ->nullable()
                                    ->live()
                                    ->helperText(__('Тег и причина из медицинского справочника сохраняются раздельно.')),
                                Toggle::make('is_primary')
                                    ->label(__('Главная причина'))
                                    ->default(false)
                                    ->visible(fn (Get $get): bool => (int) $get('tag_id') < 1)
                                    ->live(),
                                Select::make('status')
                                    ->label(__('Статус по клиенту'))
                                    ->options(['новая' => __('Новая'), 'в работе' => __('В работе'), 'устранена' => __('Устранена')])
                                    ->default('новая')
                                    ->required(),
                                TextInput::make('region')->label(__('Регион'))->maxLength(255),
                                Select::make('influences')
                                    ->label(__('На это влияет'))
                                    ->options(fn (Get $get): array => $this->rootCauseOptions($get))
                                    ->multiple()
                                    ->searchable()
                                    ->nullable()
                                    ->live(),
                                Textarea::make('free_text')->label(__('Дополнительное описание'))->rows(2)->maxLength(MedicalSessionFieldLimits::MaxTextLength)->live(onBlur: true),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->maxItems(20)
                            ->reorderable()
                            ->addActionLabel(__('Добавить первопричину'))
                            ->columnSpanFull(),
                        Hidden::make('root_cause_hypothesis')->dehydrated()->nullable(),
                        Placeholder::make('legacy_root_cause_hypothesis')
                            ->label(__('Старая гипотеза первопричины (только для истории)'))
                            ->content(fn (Get $get): string => filled($get('root_cause_hypothesis'))
                                ? (string) $get('root_cause_hypothesis')
                                : __('Нет сохранённого значения'))
                            ->columnSpanFull(),
                        Placeholder::make('root_cause_ai_version')
                            ->label(__('Версия ИИ'))
                            ->content(__('Автоматический перенос выключен. Безопасный фактический черновик доступен в блоке «ИИ-помощник сеанса».'))
                            ->columnSpanFull(),
                        Actions::make([
                            Action::make('fillRootCauseStage2')
                                ->label(__('Заполнить с ИИ'))
                                ->icon('heroicon-o-sparkles')
                                ->disabled()
                                ->tooltip(__('Подготовьте фактический черновик в блоке «ИИ-помощник сеанса».')),
                        ])->columnSpanFull(),
                    ])->columnSpanFull(),
                Section::make(__('4. Пошаговый протокол сеанса'))
                    ->schema([
                        Repeater::make('protocol_steps')
                            ->label(__('Шаги протокола'))
                            ->schema([
                                Hidden::make('lineage_key')->dehydrated()->nullable(),
                                Textarea::make('text')->label(__('Текст шага'))->rows(2)->required()->maxLength(10000)->live(onBlur: true),
                            ])
                            ->defaultItems(0)
                            ->reorderable()
                            ->collapsible()
                            ->addActionLabel(__('Добавить шаг'))
                            ->itemLabel(fn (array $state, ?int $index): string => 'Шаг '.((int) ($index ?? 0) + 1).(filled($state['text'] ?? null) ? ': '.(string) $state['text'] : ''))
                            ->columnSpanFull(),
                        Hidden::make('protocol')
                            ->dehydrated()
                            ->nullable()
                            ->hintAction(Action::make('fillProtocol')
                                ->label(__('Заполнить с ИИ'))
                                ->icon('heroicon-o-sparkles')
                                ->disabled()
                                ->tooltip(__('Протокол останется выключен до утверждения клинического алгоритма.'))),
                        Placeholder::make('protocol_legacy_hint')->label(__('Историческое поле протокола'))->content(__('Старый монолитный текст сохранён для истории. Новые шаги сохраняются отдельно.'))->columnSpanFull(),
                        Placeholder::make('protocol_ai_hint')->label(__('Версия ИИ'))->content(__('Автоматическое заполнение протокола выключено до утверждения клинического алгоритма.'))->columnSpanFull(),
                        Actions::make([
                            Action::make('fillProtocolStage2')
                                ->label(__('Заполнить с ИИ'))
                                ->icon('heroicon-o-sparkles')
                                ->disabled()
                                ->tooltip(__('Протокол останется выключен до утверждения клинического алгоритма.')),
                        ])->columnSpanFull(),
                    ])->collapsible()->columnSpanFull(),
                Section::make(__('5. Субъективные ощущения клиента после сеанса'))
                    ->schema([
                        Textarea::make('subjective_feelings')->label(__('Субъективные ощущения клиента после сеанса'))->hiddenLabel()->rows(4)->placeholder(__('Что клиент почувствовал после сеанса'))->live(onBlur: true),
                    ])->collapsible()->columnSpanFull(),
                Section::make(__('6. Визуальные изменения в осанке после сеанса'))
                    ->schema([
                        Textarea::make('visual_posture_diagnostics')->label(__('Визуальные изменения в осанке после сеанса'))->hiddenLabel()->rows(4)->placeholder(__('Изменения линии плеч, таза и позвоночника'))->live(onBlur: true),
                    ])->collapsible()->columnSpanFull(),
                Section::make(__('7. Результат после сеанса'))
                    ->schema([
                        Textarea::make('result')
                            ->label(__('Результат после сеанса'))
                            ->hiddenLabel()
                            ->rows(4)
                            ->placeholder(__('Итог, который специалист вводит вручную'))
                            ->live(onBlur: true)
                            ->hintAction($this->collectResultFormAction()),
                        Placeholder::make('result_ai_version')
                            ->label(__('Сбор результата'))
                            ->content(__('Собирается только из сохранённых данных сеанса, без ИИ. Ручной текст заменяется только после явного подтверждения.'))
                            ->columnSpanFull(),
                    ])->collapsible()->columnSpanFull(),
                Section::make(__('8. Заметки терапевта'))
                    ->schema([
                        Textarea::make('therapist_notes')->label(__('Заметки терапевта'))->hiddenLabel()->rows(4)->placeholder(__('Внутренние заметки специалиста. Клиент их не увидит.'))->live(onBlur: true),
                    ])->collapsible()->columnSpanFull(),
                Section::make(__('9. Эффективность проведённого сеанса'))
                    ->schema([
                        Placeholder::make('effectiveness_stage1b')
                            ->label(__('Показатели эффективности'))
                            ->hiddenLabel()
                            ->content(fn (): string => $this->effectivenessSummary())
                            ->columnSpanFull(),
                    ])->collapsible()->columnSpanFull(),
                Section::make(__('10. Рекомендации эксперта'))
                    ->schema([
                        Placeholder::make('recommendations_stage1b')
                            ->label(__('Состояние отправки'))
                            ->content(fn (): string => $this->recommendationStatus()),
                        Actions::make([
                            $this->editRecommendationAction(true),
                            $this->sendRecommendationAction(true),
                        ]),
                    ])->collapsible()->columnSpanFull(),
                Section::make(__('Фото до / после'))
                    ->schema([
                        Placeholder::make('session_photos_hint')
                            ->label(__('Подсказка по фотографиям'))
                            ->hiddenLabel()
                            ->content(__('Добавьте фотографии в нужную галерею. Файлы сохраняются в приватном хранилище.'))
                            ->columnSpanFull(),
                        Actions::make([
                            $this->uploadPhotoFormAction(MedicalSessionAttachmentGallery::Before),
                            $this->uploadPhotoFormAction(MedicalSessionAttachmentGallery::After),
                        ])->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Исторические значения'))
                    ->schema([
                        Placeholder::make('session_history_fields')
                            ->label(__('История полей'))
                            ->hiddenLabel()
                            ->content(__('Старые поля остаются доступными в истории и не показываются как активные поля новой формы.')),
                    ])->columnSpanFull(),
            ]);
    }

    protected function afterFill(): void
    {
        $this->autosaveReady = true;
    }

    /** @return array<string, mixed> */
    public function clinicalTestEditorState(int $testId): array
    {
        return ClinicalTestProtocol::editorStateFor(
            $this->actor(),
            $this->session(),
            $this->parentClient(),
            $testId,
        );
    }

    #[On('clinical-test-editor-save')]
    public function saveClinicalTestEditor(int $sessionId, int $testId, array $data, array $rawData = []): void
    {
        if ($sessionId !== (int) $this->session()->getKey() || $testId < 1) {
            return;
        }

        $testResult = $this->clinicalTestEditorState($testId);
        if ($testResult === []) {
            Notification::make()
                ->danger()
                ->title(__('Тест не сохранён'))
                ->body(__('Не удалось прочитать тест. Обновите страницу и повторите действие.'))
                ->send();

            return;
        }

        $updatedItem = ClinicalTestProtocol::mergeEditorState($testResult, $data, $rawData);
        if (! $this->persistClinicalTestResult($updatedItem, $testId)) {
            return;
        }

        $this->partiallyRenderSchemaComponent('form.clinical-test-results-map');
        Notification::make()->success()->title(__('Тест сохранён в сеансе'))->send();
        $this->unmountAction(cancelParentActions: false);
    }

    public function persistClinicalTestResult(array $updatedItem, int $testId): bool
    {
        if ($testId < 1 || ! $this->autosaveReady || $this->autosaveInProgress) {
            return false;
        }

        $formData = $this->clinicalTestFormData();
        $replaced = false;
        foreach ($formData['test_results'] as $key => $row) {
            if (is_array($row) && (int) ($row['test_id'] ?? 0) === $testId) {
                $formData['test_results'][$key] = $updatedItem;
                $replaced = true;
                break;
            }
        }
        if (! $replaced) {
            $formData['test_results'][] = $updatedItem;
        }
        $formData['test_results_mode'] = 'full';

        return $this->persistClinicalTestResults(
            formData: $formData,
            retryTestId: $testId,
        );
    }

    /** @return array<string, mixed> */
    private function clinicalTestFormData(): array
    {
        $decrypted = app(GetSession::class)->handle($this->actor(), $this->session(), $this->parentClient());
        if (! $decrypted instanceof MedicalSessionData) {
            return is_array($this->data) ? $this->data : [];
        }

        $testResults = ClinicalTestProtocol::stateFor(array_map(static fn ($test): array => [
            'test_id' => $test->testId,
            'before_value_id' => $test->beforeValueId,
            'after_value_id' => $test->afterValueId,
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
        ], $decrypted->testResults), app(MedicalSessionTestHistoryReader::class)->previousForClient($this->parentClient(), $this->session()->occurred_at, (int) $this->session()->getKey()));
        $data = is_array($this->data) ? $this->data : [];
        $data['test_results'] = $testResults;
        $data['test_results_mode'] = 'full';

        return SessionForm::withStableLineageKeys($data);
    }

    public function updatedData(mixed $value, string $key): void
    {
        if (str_starts_with($key, 'test_results')) {
            return;
        }

        if (! $this->autosaveReady || $this->autosaveInProgress || $key === 'expected_snapshot') {
            return;
        }

        $this->persistClinicalTestResults($key, $value);
    }

    /** @param array<string, mixed>|null $formData */
    public function persistClinicalTestResults(?string $changedKey = null, mixed $changedValue = null, ?array $formData = null, ?int $retryTestId = null): bool
    {
        if (! $this->autosaveReady || $this->autosaveInProgress) {
            return false;
        }

        $explicitFormData = $formData !== null;
        if (! $explicitFormData && ($this->data['test_results_mode'] ?? null) === 'summary') {
            $summaryResults = is_array($this->data['test_results'] ?? null) ? $this->data['test_results'] : [];
            $formData = $this->clinicalTestFormData();
            $formData['test_results'] = $this->mergeSummaryTestResults(
                is_array($formData['test_results'] ?? null) ? $formData['test_results'] : [],
                $summaryResults,
            );
        }

        $state = $formData ?? $this->data;
        $this->data = SessionForm::withStableLineageKeys(is_array($state) ? $state : []);
        $this->autosaveInProgress = true;
        try {
            if ($formData === null) {
                $this->save(false, false);
            } else {
                $this->handleRecordUpdate($this->getRecord(), $this->data);
            }
            Notification::make()->success()->title(__('Изменения сохранены'))->send();
            return true;
        } catch (ValidationException $exception) {
            $retryResult = ! $explicitFormData
                ? $this->retryAutosaveAfterSnapshotConflict($exception, $changedKey, $changedValue)
                : null;
            if ($retryResult !== null) {
                return $retryResult;
            }

            if ($explicitFormData && $this->refreshSnapshotForModalRetry($exception, $this->data, $retryTestId)) {
                Notification::make()
                    ->danger()
                    ->title(__('Изменения не сохранены'))
                    ->body(__('Сеанс изменился в другой вкладке, поэтому данные не сохранены. Введённые значения остались в форме. Проверьте актуальные данные и нажмите «Сохранить тест» ещё раз.'))
                    ->persistent()
                    ->send();

                return false;
            }

            $this->compactClinicalTestStateAfterFailure();
            $body = $this->isSnapshotConflict($exception)
                ? __('Сеанс изменился в другой вкладке, поэтому данные не сохранены. Введённые значения остались в форме. Обновите страницу, сравните актуальные данные и повторите сохранение.')
                : (string) collect($exception->errors())->flatten()->first();
            Notification::make()->danger()->title(__('Изменения не сохранены'))->body($body)->send();
            return false;
        } catch (Throwable $exception) {
            $this->compactClinicalTestStateAfterFailure();
            $mapped = $this->unexpectedAutosaveFailure($exception, $this->data, [
                'organization_id' => app(OrganizationContext::class)->id(),
                'actor_user_id' => $this->actor()->getKey(),
                'entity_id' => (int) $this->session()->getKey(),
            ]);
            Notification::make()->danger()->title(__('Изменения не сохранены'))->body((string) collect($mapped->errors())->flatten()->first())->send();
            return false;
        } finally {
            $this->autosaveInProgress = false;
        }
    }

    private function compactClinicalTestStateAfterFailure(): void
    {
        if (! is_array($this->data['test_results'] ?? null)
            || ClinicalTestProtocol::isSummaryState($this->data['test_results'])) {
            return;
        }

        $this->data['test_results'] = ClinicalTestProtocol::summaryStateFor($this->data['test_results']);
        $this->data['test_results_mode'] = 'summary';
    }

    /**
     * @param  array<int, mixed>  $fullResults
     * @param  array<int, mixed>  $summaryResults
     * @return list<array<string, mixed>>
     */
    private function mergeSummaryTestResults(array $fullResults, array $summaryResults): array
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
                $current = ClinicalTestProtocol::stateFor([['test_id' => $testId]])[0] ?? $summary;
            }

            foreach (['before_value_id', 'after_value_id', 'cause_ids', 'review_again', 'previous_after', 'priority', 'priority_regions'] as $key) {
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

    private function refreshSnapshotForModalRetry(ValidationException $exception, array $formData, ?int $retryTestId): bool
    {
        if (! $this->isSnapshotConflict($exception)) {
            return false;
        }

        $fresh = MedicalSession::query()
            ->where('organization_id', $this->session()->organization_id)
            ->whereKey($this->session()->getKey())
            ->first();
        if ($fresh === null) {
            return false;
        }

        $this->record = $fresh;
        $this->form->model($fresh);
        $freshData = SessionForm::withStableLineageKeys($this->mutateFormDataBeforeFill([]));
        $this->data = $freshData;
        $this->form->fill($freshData);
        $this->data['expected_snapshot'] = app(MedicalSessionSnapshotHasher::class)->forSession($fresh);
        return true;
    }

    private function retryAutosaveAfterSnapshotConflict(
        ValidationException $exception,
        ?string $changedKey,
        mixed $changedValue,
    ): ?bool {
        if (! $this->isSnapshotConflict($exception) || $changedKey === null) {
            return null;
        }

        $fresh = MedicalSession::query()
            ->where('organization_id', $this->session()->organization_id)
            ->whereKey($this->session()->getKey())
            ->first();
        if ($fresh === null) {
            return null;
        }

        $this->record = $fresh;
        $this->form->model($fresh);
        $freshData = SessionForm::withStableLineageKeys($this->mutateFormDataBeforeFill([]));
        if ($changedKey !== null) {
            data_set($freshData, $changedKey, $changedValue);
        }
        $this->data = $freshData;
        $this->form->fill($freshData);
        $this->data['expected_snapshot'] = app(MedicalSessionSnapshotHasher::class)->forSession($fresh);

        try {
            $this->save(false, false);
            Notification::make()->success()->title(__('Изменения сохранены'))->send();
        } catch (ValidationException $retryException) {
            Notification::make()->danger()->title(__('Изменения не сохранены'))->body((string) collect($retryException->errors())->flatten()->first())->send();
            return false;
        } catch (Throwable $retryException) {
            $mapped = $this->unexpectedAutosaveFailure($retryException, $this->data, [
                'organization_id' => app(OrganizationContext::class)->id(),
                'actor_user_id' => $this->actor()->getKey(),
                'entity_id' => (int) $this->session()->getKey(),
            ]);
            Notification::make()->danger()->title(__('Изменения не сохранены'))->body((string) collect($mapped->errors())->flatten()->first())->send();
            return false;
        }

        return true;
    }

    private function isSnapshotConflict(ValidationException $exception): bool
    {
        return collect($exception->errors())
            ->flatten()
            ->contains(static fn (mixed $message): bool => is_string($message)
                && str_contains($message, 'Медицинский сеанс изменился в другой вкладке.'));
    }

    private function uploadPhotoFormAction(MedicalSessionAttachmentGallery $gallery): Action
    {
        $label = $gallery === MedicalSessionAttachmentGallery::Before
            ? __('Загрузить фото до сеанса')
            : __('Загрузить фото после сеанса');

        return Action::make('uploadForm'.ucfirst($gallery->value).'Photo')
            ->label($label)
            ->icon('heroicon-o-arrow-up-tray')
            ->schema([
                FileUpload::make('file')
                    ->label(__('Фото'))
                    ->acceptedFileTypes(SupportedImageTypes::acceptedMimeTypes())
                    ->mimeTypeMap(SupportedImageTypes::mimeTypeMap())
                    ->extraInputAttributes(['accept' => SupportedImageTypes::browserAccept()])
                    ->helperText(__('Загрузите фотографию или изображение.'))
                    ->maxSize((int) ceil((int) config('medical.attachment_max_bytes', 20_971_520) / 1024))
                    ->storeFiles(false)
                    ->required(),
                Select::make('plane')
                    ->label(__('Направление'))
                    ->options(collect(MedicalSessionAttachmentPlane::cases())->mapWithKeys(
                        static fn (MedicalSessionAttachmentPlane $plane): array => [$plane->value => $plane->label()],
                    )->all())
                    ->required(),
            ])
            ->modalSubmitActionLabel(__('Загрузить'))
            ->action(function (Action $action, array $data) use ($gallery): void {
                $file = $data['file'] ?? null;
                abort_unless($file instanceof UploadedFile, 422);
                try {
                    app(UploadSessionPhoto::class)->handle(
                        $this->actor(),
                        $this->session(),
                        $this->parentClient(),
                        $file,
                        $gallery,
                        MedicalSessionAttachmentPlane::from((string) $data['plane']),
                    );
                    Notification::make()->success()->title(__('Фото загружено в галерею'))->send();
                } catch (ValidationException $exception) {
                    $mapped = FormValidationFeedback::forAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped);
                    throw $mapped;
                } catch (Throwable $exception) {
                    $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped);
                    throw $mapped;
                }
            })
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord())
                && app(AttachmentAuthorization::class)->allowsUpload($this->actor(), $this->parentClient()));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();
        $actor = $this->actor();
        $parent = $this->parentClient();

        if (! $record instanceof MedicalSession) {
            return parent::mutateFormDataBeforeFill($data);
        }

        $decrypted = app(GetSession::class)->handle($actor, $record, $parent);

        if (! $decrypted instanceof MedicalSessionData) {
            abort(403);
        }

        $testResults = ClinicalTestProtocol::summaryStateFor(array_map(static fn ($test): array => [
            'test_id' => $test->testId,
            'before_value_id' => $test->beforeValueId,
            'after_value_id' => $test->afterValueId,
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
        ], $decrypted->testResults), app(MedicalSessionTestHistoryReader::class)->previousForClient($parent, $record->occurred_at, (int) $record->getKey()));
        $currentTagIds = array_values(array_map(
            static fn (array $item): int => (int) $item['tag_id'],
            app(AggregateMedicalSessionCauses::class)->tags($testResults),
        ));
        $priorityTagIds = array_values(array_filter(array_map(
            static fn ($cause): int => (int) ($cause->tagId ?? 0),
            $decrypted->rootCauses,
        ), static fn (int $id): bool => $id > 0 && in_array($id, $currentTagIds, true)));

        return [
            'pain' => $decrypted->pain,
            'tests' => $decrypted->tests,
            'observations' => $decrypted->observations,
            'subjective_feelings' => $decrypted->subjectiveFeelings,
            'visual_posture_diagnostics' => $decrypted->visualPostureDiagnostics,
            'measurements' => $decrypted->measurements,
            'root_cause_hypothesis' => $decrypted->rootCauseHypothesis,
            'protocol' => $decrypted->protocol,
            'result' => $decrypted->result,
            'therapist_notes' => $decrypted->therapistNotes,
            'protocol_steps' => $decrypted->protocolSteps,
            'status' => $decrypted->status,
            'pains' => array_map(static function ($pain): array {
                $data = $pain->toArray();
                $data['before_score_ui'] = self::scoreUiValue($data['before_score'] ?? null);
                $data['after_score_ui'] = self::scoreUiValue($data['after_score'] ?? null);

                return $data;
            }, $decrypted->pains),
            'test_results' => $testResults,
            'test_results_mode' => 'summary',
            'root_causes' => array_map(static fn ($cause): array => [
                'cause_id' => $cause->causeId,
                'tag_id' => $cause->tagId,
                'free_text' => $cause->freeText,
                'is_primary' => $cause->isPrimary,
                'influences' => $cause->influences,
                'status' => $cause->status,
                'region' => $cause->region,
            ], $decrypted->rootCauses),
            'priority_tag_ids' => $priorityTagIds,
            'cause_ids' => array_map(static fn (array $cause): int => $cause['id'], $decrypted->causes),
            'causes_manual_override' => $decrypted->causesManualOverride,
            'expected_snapshot' => app(MedicalSessionSnapshotHasher::class)->forSession($record),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = $this->actor();
        $parent = $this->parentClient();
        $formState = $data;

        if (! $record instanceof MedicalSession) {
            return parent::handleRecordUpdate($record, $data);
        }

        $data = SessionForm::withStableLineageKeys($data);
        $this->data = $data;

        try {
            $command = UpdateSessionCommand::fromArray(self::normalizeClinical($data));
        } catch (ValidationException $exception) {
            throw $this->formValidationFailure($exception, $formState);
        }

        try {
            $updated = app(UpdateSession::class)->handle($actor, $record, $command, $parent);
            $fresh = MedicalSession::query()
                ->where('organization_id', $updated->organizationId)
                ->where('id', $updated->id)
                ->firstOrFail();
            $this->record = $fresh;
            $this->data['expected_snapshot'] = app(MedicalSessionSnapshotHasher::class)->forSession($fresh);
            if (ClinicalTestProtocol::isSummaryState($data['test_results'] ?? null) === false
                && is_array($data['test_results'] ?? null)) {
                $this->data['test_results'] = ClinicalTestProtocol::summaryStateFor($data['test_results']);
                $this->data['test_results_mode'] = 'summary';
            }

            return $fresh;
        } catch (ValidationException $exception) {
            if ($this->autosaveInProgress && $this->isSnapshotConflict($exception)) {
                throw $exception;
            }

            throw $this->formValidationFailure($exception, $formState);
        } catch (Throwable $exception) {
            if ($this->autosaveInProgress) {
                throw $this->unexpectedAutosaveFailure($exception, $formState, [
                    'organization_id' => app(OrganizationContext::class)->id(),
                    'actor_user_id' => $actor->getKey(),
                    'entity_id' => (int) $record->getKey(),
                ]);
            }

            throw $this->unexpectedFormFailure($exception, $formState);
        }
    }

    protected function getRedirectUrl(): ?string
    {
        $parent = $this->getParentRecord();

        return ClientResource::getUrl('sessions', ['record' => $parent], shouldGuessMissingParameters: true);
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return __('Сеанс обновлён');
    }

    private function actor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /** @return array<int, string> */
    private function rootCauseOptions(Get $get): array
    {
        $testResults = $get('../../test_results');
        $summary = app(AggregateMedicalSessionCauses::class)->handle(is_array($testResults) ? $testResults : []);
        $causeIds = array_column($summary, 'cause_id');
        $summaryByCause = collect($summary)->keyBy('cause_id');
        $selectedCauseIds = $get('../../cause_ids');
        if (is_array($selectedCauseIds)) {
            $causeIds = array_values(array_unique([...$causeIds, ...array_map(static fn (mixed $id): int => (int) $id, $selectedCauseIds)]));
        }
        $currentCauseId = (int) $get('cause_id');
        if ($currentCauseId > 0) {
            $causeIds[] = $currentCauseId;
        }

        $catalog = app(MedicalClinicalCatalog::class);
        $organizationId = app(OrganizationContext::class)->id();
        $selectedIds = array_values(array_unique($causeIds));
        $options = $catalog->causeOptions($organizationId);
        $selectedOptions = $catalog->causeOptionsForSelection($organizationId, $selectedIds);
        $options = array_replace($options, array_intersect_key($selectedOptions, array_flip($selectedIds)));
        foreach ($options as $causeId => $label) {
            $summaryItem = $summaryByCause->get((int) $causeId);
            if (is_array($summaryItem)) {
                $label .= __(' · в тестах: :count', ['count' => $summaryItem['test_count']]);
                if ($summaryItem['is_primary'] === true) {
                    $label .= __(' · главная в тесте');
                }
                $options[$causeId] = $label;
            }
        }

        return $options;
    }

    private function priorityTagSelection(): Section
    {
        return Section::make(__('Приоритетная зона'))
            ->description(__('Выберите один или два главных тега специалиста. Сначала показаны теги, которые встречаются в большем числе тестов.'))
            ->schema([
                Placeholder::make('priority_tags_semantics')
                    ->hiddenLabel()
                    ->content(__('Счётчик: один раз на уникальный тест в этом сохранённом сеансе. Повторная отметка в строках, фазах, сохранениях и открытиях формы не увеличивает число.'))
                    ->extraAttributes(['class' => 'text-gray-600'])
                    ->columnSpanFull(),
                ToggleButtons::make('priority_tag_ids')
                    ->label(__('Главные теги специалиста'))
                    ->options(fn (Get $get): array => $this->priorityTagOptions($get))
                    ->multiple()
                    ->grouped()
                    ->inline()
                    ->live()
                    ->extraAttributes(['class' => 'c2-priority-tag-group'])
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                        $ids = self::positiveIds($state);
                        if (count($ids) > 2) {
                            $ids = array_slice($ids, 0, 2);
                            $set('priority_tag_ids', $ids);
                            Notification::make()
                                ->warning()
                                ->title(__('Можно выбрать не более двух главных тегов'))
                                ->send();
                        }
                        $this->syncPriorityTagRoots($get, $set, $ids);
                    })
                    ->visible(fn (Get $get): bool => $this->priorityTagOptions($get) !== [])
                    ->columnSpanFull(),
                Placeholder::make('priority_tags_empty')
                    ->hiddenLabel()
                    ->content(__('Отмеченные теги появятся здесь после заполнения тестов.'))
                    ->visible(fn (Get $get): bool => $this->priorityTagOptions($get) === [])
                    ->columnSpanFull(),
            ])
            ->collapsible()
            ->collapsed(false)
            ->columnSpanFull();
    }

    /** @return array<int, string> */
    private function priorityTagOptions(Get $get, ?int $currentId = null): array
    {
        $testResults = $get('test_results');
        if (! is_array($testResults)) {
            $testResults = $get('../../test_results');
        }
        $summary = app(AggregateMedicalSessionCauses::class)->tags(is_array($testResults) ? $testResults : []);
        $ids = array_values(array_unique(array_map(
            static fn (array $item): int => (int) $item['tag_id'],
            $summary,
        )));
        if ($currentId !== null && $currentId > 0) {
            $ids[] = $currentId;
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        $labels = app(MedicalClinicalCatalog::class)->problemTagOptionsForIds(
            app(OrganizationContext::class)->id(),
            $ids,
        );
        $options = [];
        foreach ($summary as $item) {
            $tagId = (int) $item['tag_id'];
            if (! isset($labels[$tagId])) {
                continue;
            }
            $options[$tagId] = $labels[$tagId].__(' · в тестах: :count', ['count' => $item['test_count']]);
        }
        if ($currentId !== null && $currentId > 0 && isset($labels[$currentId]) && ! isset($options[$currentId])) {
            $options[$currentId] = $labels[$currentId];
        }

        return $options;
    }

    /** @param list<int> $selectedIds */
    private function syncPriorityTagRoots(Get $get, Set $set, array $selectedIds): void
    {
        $roots = $get('root_causes');
        $roots = is_array($roots) ? array_values(array_filter($roots, 'is_array')) : [];
        $testResults = $get('test_results');
        if (! is_array($testResults)) {
            $testResults = $get('../../test_results');
        }
        $currentTagIds = array_values(array_map(
            static fn (array $item): int => (int) $item['tag_id'],
            app(AggregateMedicalSessionCauses::class)->tags(is_array($testResults) ? $testResults : []),
        ));
        $existingByTag = [];
        $withoutTags = [];
        $historicalTagRoots = [];
        foreach ($roots as $root) {
            $tagId = (int) ($root['tag_id'] ?? 0);
            if ($tagId > 0) {
                if (in_array($tagId, $currentTagIds, true)) {
                    $existingByTag[$tagId] = $root;
                } else {
                    $historicalTagRoots[] = $root;
                }
            } else {
                $withoutTags[] = $root;
            }
        }
        $withoutTags = [...$withoutTags, ...$historicalTagRoots];
        foreach ($selectedIds as $tagId) {
            $withoutTags[] = $existingByTag[$tagId] ?? [
                'cause_id' => null,
                'tag_id' => $tagId,
                'free_text' => null,
                'is_primary' => false,
                'status' => 'новая',
                'region' => null,
                'influences' => [],
            ];
        }

        $set('root_causes', $withoutTags);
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

    private function parentClient(): Client
    {
        $parent = $this->getParentRecord();

        if (! $parent instanceof Client) {
            abort(404);
        }

        return $parent;
    }

    private function lifecycleSummary(): string
    {
        $session = $this->session();
        $status = $session->status->value === 'completed' ? __('Завершён') : __('Черновик');
        if ($session->edited_at === null) {
            return __('Статус: :status', ['status' => $status]);
        }

        return __('Статус: :status · изменено :date', [
            'status' => $status,
            'date' => $session->edited_at->copy()->setTimezone(app(OrganizationContext::class)->defaultTimezone())->format('d.m.Y H:i'),
        ]);
    }

    /** @return array<int, string> */
    private function bookingOptions(string $search = ''): array
    {
        $query = $this->bookingQuery();
        $normalized = trim($search);
        if (ctype_digit($normalized)) {
            $query->whereKey((int) $normalized);
        } elseif ($normalized !== '') {
            try {
                $query->whereDate('starts_at', Carbon::parse($normalized));
            } catch (Throwable) {
                $query->whereKey(0);
            }
        }

        return $query
            ->orderByDesc('starts_at')
            ->limit(50)
            ->with('service:id,name')
            ->get(['id', 'starts_at', 'service_id'])
            ->mapWithKeys(static fn (Booking $booking): array => [
                $booking->getKey() => self::bookingPresentation($booking),
            ])
            ->all();
    }

    private function bookingLabel(mixed $value): ?string
    {
        if (! is_scalar($value) || ! is_numeric($value)) {
            return null;
        }

        $booking = $this->bookingQuery()
            ->with('service:id,name')
            ->whereKey((int) $value)
            ->first(['id', 'starts_at', 'service_id']);

        return $booking instanceof Booking ? self::bookingPresentation($booking) : null;
    }

    /** @return Builder<Booking> */
    private function bookingQuery(): Builder
    {
        $session = $this->session();
        $client = $this->parentClient();
        $organizationId = app(OrganizationContext::class)->id();

        return Booking::query()
            ->where('organization_id', $organizationId)
            ->where('specialist_id', $session->specialist_id)
            ->where(fn (Builder $query): Builder => $query
                ->whereHas('patientProfile', fn (Builder $patients): Builder => $patients
                    ->where('organization_id', $organizationId)
                    ->where('clinical_client_id', $client->getKey()))
                ->orWhere(fn (Builder $legacy): Builder => $legacy
                    ->whereNull('patient_profile_id')
                    ->where('client_id', $client->getKey())));
    }

    private static function bookingPresentation(Booking $booking): string
    {
        $service = trim($booking->service->name);
        $date = Carbon::parse((string) $booking->getAttribute('starts_at'), 'UTC')
            ->setTimezone(app(OrganizationContext::class)->defaultTimezone())
            ->format('d.m.Y H:i');

        return $service === '' ? $date : $date.' — '.$service;
    }

    private function suggestSessionPainTagsAction(): Action
    {
        return Action::make('suggestSessionPainTags')
            ->label(__('Предложить категории боли с ИИ'))
            ->icon('heroicon-o-sparkles')
            ->schema([
                Select::make('pain_id')
                    ->label(__('Боль сеанса'))
                    ->options(fn (): array => $this->sessionPainOptions())
                    ->searchable()
                    ->preload()
                    ->required(),
            ])
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()))
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()))
            ->action(function (Action $action, array $data): void {
                try {
                    $pain = $this->sessionPain((int) ($data['pain_id'] ?? 0));
                    $sourceText = $this->sessionPainName($pain);
                    if ($sourceText === null) {
                        Notification::make()->warning()->title(__('Не удалось прочитать боль'))->send();

                        return;
                    }

                    $options = app(MedicalProblemTagCatalog::class)->options(app(OrganizationContext::class)->id());
                    $result = app(SuggestAnalyticsTags::class)->handle(
                        actor: $this->actor(),
                        taxonomy: 'complaints',
                        sourceType: 'medical_session_pain',
                        sourceId: (int) $pain->getKey(),
                        clientId: (int) $pain->client_id,
                        sourceText: $sourceText,
                        availableTags: array_map(
                            static fn (int|string $id, string $label): array => ['id' => (int) $id, 'label' => $label],
                            array_keys($options),
                            array_values($options),
                        ),
                        force: true,
                    );
                    $labels = collect($result->suggestions)->pluck('label')->implode(', ');
                    if ($labels !== '') {
                        Notification::make()->success()->title(__('Предложения категорий готовы'))->body($labels)->send();

                        return;
                    }

                    Notification::make()->warning()->title(__('Предложения категорий недоступны'))->body(__('Настройте prompt классификатора или добавьте категории проблем.'))->send();
                } catch (ValidationException $exception) {
                    $mapped = FormValidationFeedback::forAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped, __('Не удалось выполнить действие. Попробуйте ещё раз.'));
                    throw $mapped;
                } catch (Throwable $exception) {
                    $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped);
                    throw $mapped;
                }
            });
    }

    private function acceptSessionPainTagsAction(): Action
    {
        return Action::make('acceptSessionPainTags')
            ->label(__('Принять категории боли'))
            ->icon('heroicon-o-check-circle')
            ->schema([
                Select::make('pain_id')
                    ->label(__('Боль сеанса'))
                    ->options(fn (): array => $this->sessionPainOptionsWithSuggestions())
                    ->searchable()
                    ->preload()
                    ->live()
                    ->afterStateUpdated(function (Set $set, mixed $state): void {
                        $run = $this->latestSessionPainClassificationRun((int) $state);
                        $set('tag_ids', $this->classificationSuggestionIds($run));
                    })
                    ->required(),
                Select::make('tag_ids')
                    ->label(__('Категории проблемы'))
                    ->options(fn (Get $get): array => app(MedicalProblemTagCatalog::class)->optionsForSelection(app(OrganizationContext::class)->id(), (array) $get('tag_ids')))
                    ->multiple()
                    ->searchable()
                    ->preload(),
            ])
            ->visible(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()) && $this->sessionPainWithSuggestionsExists())
            ->authorize(fn (): bool => MedicalSessionResource::canEdit($this->getRecord()))
            ->action(function (Action $action, array $data): void {
                try {
                    $painId = (int) ($data['pain_id'] ?? 0);
                    $run = $this->latestSessionPainClassificationRun($painId);
                    abort_unless($run instanceof AnalyticsClassificationRun, 422);
                    app(AcceptAnalyticsClassification::class)->handle(
                        actor: $this->actor(),
                        runId: (int) $run->getKey(),
                        themeIds: is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [],
                    );
                    Notification::make()->success()->title(__('Категории боли сохранены'))->send();
                } catch (ValidationException $exception) {
                    $mapped = FormValidationFeedback::forAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped, __('Не удалось выполнить действие. Попробуйте ещё раз.'));
                    throw $mapped;
                } catch (Throwable $exception) {
                    $mapped = FormValidationFeedback::unexpectedForAction($exception, $action);
                    FormValidationFeedback::notifyValidation($mapped);
                    throw $mapped;
                }
            });
    }

    /** @return array<int, string> */
    private function sessionPainOptions(): array
    {
        $data = app(GetSession::class)->handle($this->actor(), $this->session(), $this->parentClient());

        return collect($data === null ? [] : $data->pains)
            ->mapWithKeys(static fn (MedicalPainData $pain): array => [(int) $pain->id => $pain->name])
            ->all();
    }

    /** @return array<int, string> */
    private function sessionPainOptionsWithSuggestions(): array
    {
        $painIds = AnalyticsClassificationRun::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('taxonomy', 'complaints')
            ->where('source_type', 'medical_session_pain')
            ->where('status', ClassificationRunStatus::NeedsReview)
            ->pluck('source_id');

        return collect($this->sessionPainOptions())
            ->filter(static fn (string $name, int|string $id): bool => $painIds->contains((int) $id))
            ->all();
    }

    private function sessionPainWithSuggestionsExists(): bool
    {
        return $this->sessionPainOptionsWithSuggestions() !== [];
    }

    private function sessionPain(int $painId): MedicalSessionPain
    {
        return MedicalSessionPain::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('client_id', $this->parentClient()->getKey())
            ->where('medical_session_id', $this->session()->getKey())
            ->whereKey($painId)
            ->firstOrFail();
    }

    private function sessionPainName(MedicalSessionPain $pain): ?string
    {
        $painData = collect($this->sessionPainOptions())
            ->get((int) $pain->getKey());

        return is_string($painData) && trim($painData) !== '' ? $painData : null;
    }

    private function latestSessionPainClassificationRun(int $painId): ?AnalyticsClassificationRun
    {
        $this->sessionPain($painId);

        return AnalyticsClassificationRun::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('taxonomy', 'complaints')
            ->where('source_type', 'medical_session_pain')
            ->where('source_id', $painId)
            ->where('status', ClassificationRunStatus::NeedsReview)
            ->latest('id')
            ->first();
    }

    /** @return list<int> */
    private function classificationSuggestionIds(?AnalyticsClassificationRun $run): array
    {
        if (! $run instanceof AnalyticsClassificationRun || ! is_array($run->suggestions)) {
            return [];
        }

        return array_map(
            static fn (mixed $id): int => (int) $id,
            array_column($run->suggestions, 'id'),
        );
    }

    private function session(): MedicalSession
    {
        $session = $this->getRecord();
        abort_unless($session instanceof MedicalSession, 404);

        return $session;
    }

    private static function scoreDisplay(mixed $value): string
    {
        return is_numeric($value) && (int) $value >= 0 && (int) $value <= 10
            ? __(':value / 10', ['value' => (int) $value])
            : __('Без оценки');
    }

    private static function previousAfterScore(Get $get): mixed
    {
        $state = $get('');

        return is_array($state) ? ($state['previous_after_score'] ?? null) : null;
    }

    /** @return list<int> */
    private static function derivedCauseIds(Get $get): array
    {
        $testResults = $get('test_results');

        return array_column(
            app(AggregateMedicalSessionCauses::class)->handle(is_array($testResults) ? $testResults : []),
            'cause_id',
        );
    }

    /** @param list<int> $causeIds */
    private static function causeNames(array $causeIds): string
    {
        if ($causeIds === []) {
            return __('Причины по результатам тестов пока не выбраны.');
        }

        $options = app(MedicalClinicalCatalog::class)->causeOptionsForSelection(
            app(OrganizationContext::class)->id(),
            $causeIds,
        );

        return implode(', ', array_values(array_intersect_key($options, array_flip($causeIds))));
    }

    /** @return array<int, string> */
    private static function problemTagOptions(mixed $selectedIds): array
    {
        return app(MedicalProblemTagCatalog::class)->optionsForSelection(
            app(OrganizationContext::class)->id(),
            is_array($selectedIds) ? $selectedIds : [],
        );
    }

    private static function problemTagHelperText(mixed $selectedIds): string
    {
        return self::problemTagOptions($selectedIds) === []
            ? __('Категории проблем ещё не настроены.')
            : __('Выберите одну или несколько категорий для статистики.');
    }

    private static function problemTagConfigurationAction(): Action
    {
        return Action::make('configureProblemCategories')
            ->label(__('Настроить категории'))
            ->url(MedicalClinicalCatalogConfiguration::getUrl())
            ->visible(fn (): bool => self::problemTagOptions([]) === [] && MedicalClinicalCatalogConfiguration::canAccess());
    }

    private static function scoreUiValue(mixed $value): int
    {
        return is_numeric($value) && (int) $value >= 0 && (int) $value <= 10 ? (int) $value : 0;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function normalizeClinical(array $data): array
    {
        unset($data['pain_vas']);
        $fields = [
            'pain',
            'tests',
            'observations',
            'subjective_feelings',
            'visual_posture_diagnostics',
            'measurements',
            'root_cause_hypothesis',
            'protocol',
            'result',
            'pains',
            'test_results',
            'root_causes',
            'cause_ids',
            'causes_manual_override',
            'therapist_notes',
            'protocol_steps',
        ];

        $normalized = [];

        foreach ($fields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            if ($field === 'test_results' && ($data['test_results_mode'] ?? null) === 'summary') {
                continue;
            }

            $value = $data[$field];
            $normalized[$field] = is_string($value) && trim($value) === '' ? null : $value;
        }

        if (array_key_exists('expected_snapshot', $data)) {
            $normalized['expected_snapshot'] = $data['expected_snapshot'];
        }

        return $normalized;
    }

}
