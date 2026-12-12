<?php

namespace App\Filament\Resources\Clients\RelationManagers;

use App\Filament\Resources\Clients\Resources\Sessions\MedicalSessionResource;
use App\Filament\Support\ClinicalAiPresentation;
use App\Filament\Support\ClinicalAiResultAction;
use App\Filament\Support\CrmLabel;
use App\Filament\Support\LocalizedRelationManager;
use App\Models\User;
use App\Modules\AI\Application\Actions\ReviewAiRun;
use App\Modules\AI\Application\Actions\StartClinicalCourseReport;
use App\Modules\AI\Application\Actions\StartClinicalDocumentAnalysis;
use App\Modules\AI\Application\Actions\StartClinicalSynthesis;
use App\Modules\AI\Application\Actions\StartPostureAnalysis;
use App\Modules\AI\Application\Services\ReadClinicalAiClientSummary;
use App\Modules\AI\Domain\Enums\AiCapability;
use App\Modules\AI\Domain\Enums\AiRunStatus;
use App\Modules\AI\Domain\Enums\ClinicalSynthesizerWorkflow;
use App\Modules\AI\Domain\Enums\HumanReviewDecision;
use App\Modules\AI\Domain\Enums\HumanReviewReasonCode;
use App\Modules\AI\Domain\Enums\HumanReviewStatus;
use App\Modules\AI\Domain\Models\AiRun;
use App\Modules\Attachments\Domain\Enums\AttachmentType;
use App\Modules\Attachments\Domain\Models\MedicalAttachment;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\View\View;
use Throwable;

final class ClientClinicalAiRelationManager extends LocalizedRelationManager
{
    protected static string $relationship = 'aiRuns';

    protected static ?string $title = 'Клинический AI';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $actor = auth()->user();
        if (! $actor instanceof User || ! $ownerRecord instanceof Client) {
            return false;
        }

        $organization = app(OrganizationContext::class)->organization();
        $authorizer = app(OrganizationAuthorizer::class);

        return $authorizer->allows($actor, $organization, OrganizationPermission::ViewClients)
            && $authorizer->allows($actor, $organization, OrganizationPermission::ViewAiRuns)
            && (int) $ownerRecord->organization_id === (int) $organization->getKey();
    }

    public function table(Table $table): Table
    {
        $actor = auth()->user();
        $client = $this->getOwnerRecord();

        abort_unless($actor instanceof User, 403);
        abort_unless($client instanceof Client, 404);
        $organization = app(OrganizationContext::class)->organization();
        $canReviewAiProposals = app(OrganizationAuthorizer::class)->allows(
            $actor,
            $organization,
            OrganizationPermission::ReviewAiProposals,
        );

        return $table
            ->heading(__('Клинический AI'))
            ->description(fn (): ?View => self::clinicalAiSummary($actor, $client))
            ->poll(fn (): ?string => $this->shouldPoll() ? '5s' : null)
            ->stackedOnMobile()
            ->modifyQueryUsing(function (Builder $query) use ($client): Builder {
                $table = (new AiRun)->getTable();

                return $query
                    ->where("{$table}.organization_id", app(OrganizationContext::class)->id())
                    ->where("{$table}.client_id", $client->getKey())
                    ->whereIn("{$table}.capability", [
                        AiCapability::ClinicalDocumentExtraction,
                        AiCapability::PostureAnalysis,
                        AiCapability::ClinicalSynthesizer,
                    ])
                    ->where(function (Builder $query) use ($table): void {
                        $query
                            ->where("{$table}.capability", '!=', AiCapability::ClinicalSynthesizer->value)
                            ->orWhere(function (Builder $clinicalQuery) use ($table): void {
                                $clinicalQuery
                                    ->where("{$table}.capability", AiCapability::ClinicalSynthesizer->value)
                                    ->where("{$table}.workflow_key", '!=', ClinicalSynthesizerWorkflow::SessionDraft->value);
                            });
                    })
                    ->where(function (Builder $query) use ($table): void {
                        $query
                            ->where("{$table}.capability", '!=', AiCapability::PostureAnalysis->value)
                            ->orWhere("{$table}.workflow_key", 'posture_analysis');
                    });
            })
            ->columns([
                TextColumn::make('capability')
                    ->label(__('Анализ'))
                    ->state(fn (AiRun $record): string => ClinicalAiPresentation::capability($record->capability, $record->workflow_key))
                    ->wrap(),
                TextColumn::make('status')
                    ->label(__('Состояние'))
                    ->badge()
                    ->wrap()
                    ->color(fn (AiRunStatus|string $state): string => self::statusColor($state))
                    ->formatStateUsing(fn (AiRunStatus|string $state): string => ClinicalAiPresentation::status($state)),
                TextColumn::make('human_review_status')
                    ->label(__('Проверка специалиста'))
                    ->badge()
                    ->color(fn (HumanReviewStatus|string $state): string => ClinicalAiPresentation::reviewColor($state))
                    ->formatStateUsing(fn (HumanReviewStatus|string $state): string => ClinicalAiPresentation::review($state))
                    ->wrap(),
                TextColumn::make('error_category')
                    ->label(__('Причина ошибки'))
                    ->state(fn (AiRun $record): ?string => CrmLabel::enum($record->error_category))
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('md'),
                TextColumn::make('created_at')
                    ->label(__('Запущен'))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('finished_at')
                    ->label(__('Завершён'))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('—')
                    ->visibleFrom('md'),
            ])
            ->headerActions([
                Action::make('postureAnalysis')
                    ->label(__('Анализ осанки'))
                    ->icon('heroicon-o-camera')
                    ->schema([
                        Placeholder::make('posture_instructions')
                            ->label(__('Три обязательных фото'))
                            ->content(__('Выберите одно фото спереди, одно сбоку и одно сзади. Анализ начнётся только после заполнения всех трёх полей.')),
                        Select::make('front')
                            ->label(__('Спереди'))
                            ->options(fn (): array => self::postureOptions($client))
                            ->searchable()
                            ->required(),
                        Select::make('side')
                            ->label(__('Сбоку'))
                            ->options(fn (): array => self::postureOptions($client))
                            ->searchable()
                            ->required(),
                        Select::make('back')
                            ->label(__('Сзади'))
                            ->options(fn (): array => self::postureOptions($client))
                            ->searchable()
                            ->required(),
                    ])
                    ->action(function (array $data) use ($actor, $client): void {
                        try {
                            app(StartPostureAnalysis::class)->handle(
                                actor: $actor,
                                client: $client,
                                attachmentIds: [
                                    'front' => (int) $data['front'],
                                    'side' => (int) $data['side'],
                                    'back' => (int) $data['back'],
                                ],
                            );
                            self::success(__('Анализ осанки запущен.'));
                        } catch (Throwable $exception) {
                            self::failure($exception);
                        }
                    }),
                Action::make('sessionPreparation')
                    ->label(__('Подготовка к сеансу'))
                    ->icon('heroicon-o-sparkles')
                    ->color('primary')
                    ->schema([
                        Select::make('medical_session_id')
                            ->label(__('Сеанс'))
                            ->options(fn (): array => self::sessionPreparationOptions($client))
                            ->searchable()
                            ->native(false)
                            ->required(),
                        Placeholder::make('session_preparation_hint')
                            ->label(__('Что будет сделано'))
                            ->content(__('Откроется существующая карточка сеанса. AI использует только доступные факты и проверенные источники этого клиента.')),
                    ])
                    ->modalHeading(__('Подготовка специалиста к сеансу'))
                    ->modalSubmitActionLabel(__('Открыть сеанс'))
                    ->action(function (array $data) use ($actor, $client): void {
                        try {
                            $session = self::sessionForPreparation($client, (int) ($data['medical_session_id'] ?? 0));
                            if (! $session instanceof MedicalSession || ! MedicalSessionResource::canEdit($session)) {
                                throw new \InvalidArgumentException('Выбранный сеанс недоступен.');
                            }

                            app(StartClinicalSynthesis::class)->handleSession($actor, $client, $session);
                            self::success(__('Карточка сеанса открывается. Подготовка с ИИ доступна в ней.'));
                            $this->redirect(MedicalSessionResource::getUrl('edit', [
                                'client' => $client->getKey(),
                                'record' => $session,
                            ]));
                        } catch (Throwable $exception) {
                            self::failure($exception);
                        }
                    }),
                Action::make('clinicalSynthesis')
                    ->label(__('Клиническое резюме'))
                    ->icon('heroicon-o-document-text')
                    ->requiresConfirmation()
                    ->modalDescription(fn (): string => self::sourceAvailability($actor, $client))
                    ->action(function () use ($actor, $client): void {
                        try {
                            app(StartClinicalSynthesis::class)->handle($actor, $client);
                            self::success(__('Клиническое резюме создаётся.'));
                        } catch (Throwable $exception) {
                            self::failure($exception);
                        }
                    }),
                Action::make('clinicalCourseReport')
                    ->label(__('Итоговый отчёт курса'))
                    ->icon('heroicon-o-clipboard-document-list')
                    ->schema([
                        DatePicker::make('course_start_date')
                            ->label(__('Начало курса'))
                            ->format('Y-m-d')
                            ->displayFormat('d.m.Y')
                            ->native(false)
                            ->maxDate(CarbonImmutable::now(app(OrganizationContext::class)->defaultTimezone())->toDateString())
                            ->required(),
                        Placeholder::make('course_period_hint')
                            ->label(__('Период отчёта'))
                            ->content(__('Конец курса будет зафиксирован на момент формирования отчёта.')),
                    ])
                    ->modalHeading(__('Сформировать итоговый отчёт курса'))
                    ->modalSubmitActionLabel(__('Сформировать отчёт'))
                    ->action(function (array $data) use ($actor, $client): void {
                        try {
                            app(StartClinicalCourseReport::class)->handle(
                                actor: $actor,
                                client: $client,
                                courseStartDate: (string) ($data['course_start_date'] ?? ''),
                            );
                            self::success(__('Итоговый отчёт курса создаётся.'));
                        } catch (Throwable $exception) {
                            self::failure($exception);
                        }
                    }),
            ])
            ->recordActions([
                ClinicalAiResultAction::make(
                    name: 'openResult',
                    actor: $actor,
                    client: $client,
                    resolveRun: static fn (Model $record): ?AiRun => $record instanceof AiRun ? $record : null,
                )
                    ->visible(fn (AiRun $record): bool => $record->status === AiRunStatus::Succeeded
                        && ClinicalAiResultAction::canView($record)),
                ActionGroup::make([
                    Action::make('acceptReview')
                        ->label(__('Проверено'))
                        ->color('success')
                        ->visible(fn (AiRun $record): bool => $canReviewAiProposals
                            && $record->status === AiRunStatus::Succeeded
                            && $record->human_review_status === HumanReviewStatus::PendingReview
                            && ClinicalAiResultAction::canView($record))
                        ->requiresConfirmation()
                        ->action(function (AiRun $record) use ($actor): void {
                            app(ReviewAiRun::class)->handle(
                                actor: $actor,
                                runId: $record->id,
                                decision: HumanReviewDecision::Accepted,
                                safeReasonCode: HumanReviewReasonCode::SpecialistConfirmed->value,
                            );
                            $this->resetTable();
                            self::success(__('Результат подтверждён специалистом.'));
                        }),
                    Action::make('rejectReview')
                        ->label(__('Отклонить'))
                        ->color('danger')
                        ->visible(fn (AiRun $record): bool => $canReviewAiProposals
                            && $record->status === AiRunStatus::Succeeded
                            && $record->human_review_status === HumanReviewStatus::PendingReview)
                        ->schema([
                            Select::make('reason_code')
                                ->label(__('Причина'))
                                ->options(collect(HumanReviewReasonCode::cases())->mapWithKeys(fn (HumanReviewReasonCode $code): array => [$code->value => CrmLabel::enum($code)]))
                                ->required(),
                            Textarea::make('notes')->label(__('Заметка специалиста'))->rows(3),
                        ])
                        ->action(function (AiRun $record, array $data) use ($actor): void {
                            app(ReviewAiRun::class)->handle(
                                actor: $actor,
                                runId: $record->id,
                                decision: HumanReviewDecision::Rejected,
                                safeReasonCode: (string) $data['reason_code'],
                                notes: isset($data['notes']) ? (string) $data['notes'] : null,
                            );
                            $this->resetTable();
                            self::failureNotification(__('Результат отклонён специалистом.'));
                        }),
                    Action::make('rerun')
                        ->label(__('Повторить анализ'))
                        ->icon('heroicon-o-arrow-path')
                        ->visible(fn (AiRun $record): bool => $record->status->isTerminal())
                        ->schema(fn (AiRun $record): array => $record->workflow_key === ClinicalSynthesizerWorkflow::CourseReport->value
                            ? [
                                DatePicker::make('course_start_date')
                                    ->label(__('Начало курса'))
                                    ->format('Y-m-d')
                                    ->displayFormat('d.m.Y')
                                    ->native(false)
                                    ->maxDate(CarbonImmutable::now(app(OrganizationContext::class)->defaultTimezone())->toDateString())
                                    ->required(),
                            ]
                            : [])
                        ->requiresConfirmation()
                        ->action(function (AiRun $record, array $data) use ($actor, $client): void {
                            try {
                                if ($record->workflow_key === ClinicalSynthesizerWorkflow::CourseReport->value) {
                                    app(StartClinicalCourseReport::class)->handle(
                                        actor: $actor,
                                        client: $client,
                                        courseStartDate: (string) ($data['course_start_date'] ?? ''),
                                        rerun: true,
                                    );
                                } else {
                                    self::rerun($record, $actor, $client);
                                }
                                self::success(__('Новый запуск создан. Предыдущий результат сохранён в истории.'));
                            } catch (Throwable $exception) {
                                self::failure($exception);
                            }
                        }),
                ])
                    ->label(__('Действия'))
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->button()
                    ->color('gray')
                    ->size('sm'),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25])
            ->emptyStateHeading(__('Анализы ещё не запускались'))
            ->emptyStateDescription(__('Запустите анализ документа, выберите три фото осанки, подготовьте клиническое резюме или итоговый отчёт курса.'));
    }

    private function shouldPoll(): bool
    {
        $client = $this->getOwnerRecord();
        if (! $client instanceof Client) {
            return false;
        }

        return AiRun::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('client_id', $client->getKey())
            ->whereIn('capability', [
                AiCapability::ClinicalDocumentExtraction,
                AiCapability::PostureAnalysis,
                AiCapability::ClinicalSynthesizer,
            ])
            ->where(function (Builder $query): void {
                $query
                    ->where('capability', '!=', AiCapability::ClinicalSynthesizer->value)
                    ->orWhere(function (Builder $clinicalQuery): void {
                        $clinicalQuery
                            ->where('capability', AiCapability::ClinicalSynthesizer->value)
                            ->where('workflow_key', '!=', ClinicalSynthesizerWorkflow::SessionDraft->value);
                    });
            })
            ->where(function (Builder $query): void {
                $query
                    ->where('capability', '!=', AiCapability::PostureAnalysis->value)
                    ->orWhere('workflow_key', 'posture_analysis');
            })
            ->whereIn('status', [AiRunStatus::Preparing, AiRunStatus::Queued, AiRunStatus::Running])
            ->exists();
    }

    private static function clinicalAiSummary(User $actor, Client $client): ?View
    {
        $summary = app(ReadClinicalAiClientSummary::class)->handle($actor, $client);

        return $summary === null
            ? null
            : view('filament.resources.clients.clinical-ai-summary', ['summary' => $summary]);
    }

    /** @return array<int, string> */
    private static function sessionPreparationOptions(Client $client): array
    {
        return MedicalSession::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('client_id', $client->getKey())
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(25)
            ->get(['id', 'occurred_at', 'status'])
            ->mapWithKeys(static fn (MedicalSession $session): array => [
                (int) $session->getKey() => __('Сеанс #:id · :date · :status', [
                    'id' => $session->getKey(),
                    'date' => $session->occurred_at->format('d.m.Y H:i'),
                    'status' => $session->status->label(),
                ]),
            ])
            ->all();
    }

    private static function sessionForPreparation(Client $client, int $sessionId): ?MedicalSession
    {
        return MedicalSession::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('client_id', $client->getKey())
            ->whereKey($sessionId)
            ->first();
    }

    /** @return array<int, string> */
    private static function postureOptions(Client $client): array
    {
        return MedicalAttachment::query()
            ->where('organization_id', $client->organization_id)
            ->where('client_id', $client->getKey())
            ->where('attachment_type', AttachmentType::PosturePhoto)
            ->whereNull('evaluation_fixture_key')
            ->orderByDesc('created_at')
            ->get(['id', 'original_filename'])
            ->mapWithKeys(static fn (MedicalAttachment $attachment): array => [
                (int) $attachment->getKey() => (string) $attachment->original_filename,
            ])
            ->all();
    }

    private static function sourceAvailability(User $actor, Client $client): string
    {
        return app(ReadClinicalAiClientSummary::class)->readinessDescription($actor, $client);
    }

    private static function rerun(AiRun $record, User $actor, Client $client): void
    {
        $references = collect((array) $record->input_references);
        if ($record->capability === AiCapability::ClinicalDocumentExtraction) {
            $reference = $references->firstWhere('type', 'medical_attachment');
            if (! is_array($reference) || ! isset($reference['id'])) {
                throw new \InvalidArgumentException(__('Исходный медицинский документ недоступен для повторного анализа.'));
            }

            $attachmentId = (int) $reference['id'];
            $attachment = MedicalAttachment::query()
                ->where('organization_id', $client->organization_id)
                ->where('client_id', $client->getKey())
                ->whereKey($attachmentId)
                ->firstOrFail();
            app(StartClinicalDocumentAnalysis::class)->handle($actor, $attachment, true);

            return;
        }

        if ($record->capability === AiCapability::PostureAnalysis) {
            $ids = $references
                ->filter(fn (array $reference): bool => ($reference['type'] ?? null) === 'medical_attachment')
                ->mapWithKeys(fn (array $reference): array => [(string) ($reference['role'] ?? '') => (int) $reference['id']])
                ->all();
            app(StartPostureAnalysis::class)->handle($actor, $client, $ids, true);

            return;
        }

        app(StartClinicalSynthesis::class)->handle($actor, $client, true);
    }

    private static function statusColor(AiRunStatus|string $status): string
    {
        $status = $status instanceof AiRunStatus ? $status->value : (string) $status;

        return match ($status) {
            'succeeded' => 'success',
            'running' => 'info',
            'queued', 'preparing' => 'gray',
            'invalid_output' => 'warning',
            'failed', 'timed_out', 'cancelled' => 'danger',
            default => 'gray',
        };
    }

    private static function success(string $message): void
    {
        Notification::make()->title($message)->success()->send();
    }

    private static function failure(Throwable $exception): void
    {
        Notification::make()
            ->title(ClinicalAiPresentation::failure(null, $exception))
            ->danger()
            ->send();
    }

    private static function failureNotification(string $message): void
    {
        Notification::make()->title($message)->danger()->send();
    }
}
