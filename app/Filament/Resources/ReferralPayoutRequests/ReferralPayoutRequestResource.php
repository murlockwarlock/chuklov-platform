<?php

namespace App\Filament\Resources\ReferralPayoutRequests;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\ReferralPayoutRequests\Pages\ListReferralPayoutRequests;
use App\Filament\Resources\ReferralPayoutRequests\Pages\ViewReferralPayoutRequest;
use App\Filament\Support\CrmEntityLinks;
use App\Filament\Support\CrmLabel;
use App\Filament\Support\LocalizedResource;
use App\Models\User;
use App\Modules\Finance\Application\FinanceAuthorization;
use App\Modules\Finance\Domain\Enums\CurrencyCode;
use App\Modules\Finance\Domain\ValueObjects\Money;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Referrals\Application\TransitionReferralPayoutRequest;
use App\Modules\Referrals\Domain\Enums\ReferralPartnerStatus;
use App\Modules\Referrals\Domain\Enums\ReferralPayoutRequestStatus;
use App\Modules\Referrals\Domain\Models\ReferralPayoutRequest;
use App\Modules\Referrals\Domain\Models\ReferralPayoutRequestEvent;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** @extends LocalizedResource<ReferralPayoutRequest> */
final class ReferralPayoutRequestResource extends LocalizedResource
{
    protected static ?string $model = ReferralPayoutRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Запросы выплат';

    protected static string|\UnitEnum|null $navigationGroup = 'Финансы';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'запрос выплаты';

    protected static ?string $pluralModelLabel = 'запросы выплат';

    public static function canAccess(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(FinanceAuthorization::class)->allowsView($actor);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        $canViewClients = ClientResource::canViewAny();

        return $table
            ->poll(fn (HasTable $livewire): ?string => $livewire instanceof ListReferralPayoutRequests
                && $livewire->shouldPollStatus() ? '5s' : null)
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('beneficiary.full_name')
                    ->label(__('Партнёр / клиент'))
                    ->searchable()
                    ->wrap()
                    ->url(fn (ReferralPayoutRequest $record): ?string => CrmEntityLinks::clientUrl($record->beneficiary, $canViewClients))
                    ->color(fn (ReferralPayoutRequest $record): ?string => CrmEntityLinks::clientUrl($record->beneficiary, $canViewClients) === null ? null : 'primary')
                    ->disabledClick(fn (ReferralPayoutRequest $record): bool => CrmEntityLinks::clientUrl($record->beneficiary, $canViewClients) === null),
                TextColumn::make('amount_minor')
                    ->label(__('Сумма'))
                    ->formatStateUsing(fn (mixed $state, ReferralPayoutRequest $record): string => self::amount($record))
                    ->sortable(),
                TextColumn::make('currency')->label(__('Валюта'))->badge(),
                TextColumn::make('requested_at')
                    ->label(__('Запрошено'))
                    ->dateTime('d.m.Y H:i')
                    ->timezone(fn (): string => app(OrganizationContext::class)->defaultTimezone())
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Статус'))
                    ->formatStateUsing(fn (mixed $state): string => self::statusLabel($state))
                    ->badge()
                    ->color(fn (mixed $state): string => self::statusColor($state)),
            ])
            ->recordActions([
                Action::make('open')
                    ->label(__('Открыть'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (ReferralPayoutRequest $record): string => self::getUrl('view', ['record' => $record])),
                Action::make('approve')
                    ->label(__('Одобрить'))
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (ReferralPayoutRequest $record): bool => self::canManage() && self::status($record) === ReferralPayoutRequestStatus::Requested)
                    ->action(function (ReferralPayoutRequest $record): void {
                        $actor = auth()->user();
                        abort_unless($actor instanceof User, 403);
                        app(TransitionReferralPayoutRequest::class)->handle(
                            request: $record,
                            target: ReferralPayoutRequestStatus::Approved,
                            actor: $actor,
                            idempotencyKey: 'crm-approve',
                        );
                    }),
                Action::make('reject')
                    ->label(__('Отклонить'))
                    ->color('danger')
                    ->schema([
                        Textarea::make('reason')->label(__('Причина отклонения'))->required()->maxLength(2000),
                    ])
                    ->visible(fn (ReferralPayoutRequest $record): bool => self::canManage() && in_array(self::status($record), [ReferralPayoutRequestStatus::Requested, ReferralPayoutRequestStatus::Approved], true))
                    ->action(function (ReferralPayoutRequest $record, array $data): void {
                        $actor = auth()->user();
                        abort_unless($actor instanceof User, 403);
                        app(TransitionReferralPayoutRequest::class)->handle(
                            request: $record,
                            target: ReferralPayoutRequestStatus::Rejected,
                            actor: $actor,
                            idempotencyKey: 'crm-reject-'.sha1((string) ($data['reason'] ?? '')),
                            reason: (string) ($data['reason'] ?? ''),
                        );
                    }),
                Action::make('paid')
                    ->label(__('Отметить как выплаченную'))
                    ->color('primary')
                    ->schema([
                        TextInput::make('payment_reference')->label(__('Платёжная пометка или ссылка'))->maxLength(180),
                        Textarea::make('payment_note')->label(__('Комментарий о ручной выплате'))->maxLength(2000),
                    ])
                    ->visible(fn (ReferralPayoutRequest $record): bool => self::canManage() && self::status($record) === ReferralPayoutRequestStatus::Approved)
                    ->action(function (ReferralPayoutRequest $record, array $data): void {
                        $actor = auth()->user();
                        abort_unless($actor instanceof User, 403);
                        app(TransitionReferralPayoutRequest::class)->handle(
                            request: $record,
                            target: ReferralPayoutRequestStatus::Paid,
                            actor: $actor,
                            idempotencyKey: 'crm-paid-'.sha1((string) ($data['payment_reference'] ?? '').'|'.(string) ($data['payment_note'] ?? '')),
                            paymentNote: isset($data['payment_note']) ? (string) $data['payment_note'] : null,
                            paymentReference: isset($data['payment_reference']) ? (string) $data['payment_reference'] : null,
                        );
                    }),
            ])
            ->defaultSort('requested_at', 'desc')
            ->paginated([10, 25, 50]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Запрос на выплату'))
                ->schema([
                    TextEntry::make('beneficiary.full_name')
                        ->label(__('Партнёр'))
                        ->wrap()
                        ->url(fn (ReferralPayoutRequest $record): ?string => CrmEntityLinks::clientUrl($record->beneficiary))
                        ->color(fn (ReferralPayoutRequest $record): ?string => CrmEntityLinks::clientUrl($record->beneficiary) === null ? null : 'primary'),
                    TextEntry::make('beneficiary.referralPartnerProfile.status')
                        ->label(__('Статус партнёра'))
                        ->formatStateUsing(fn (mixed $state): string => self::partnerStatusLabel($state))
                        ->badge(),
                    TextEntry::make('amount_minor')
                        ->label(__('Сумма'))
                        ->formatStateUsing(fn (mixed $state, ReferralPayoutRequest $record): string => self::amount($record)),
                    TextEntry::make('currency')->label(__('Валюта'))->badge(),
                    TextEntry::make('status')
                        ->label(__('Статус'))
                        ->formatStateUsing(fn (mixed $state): string => self::statusLabel($state))
                        ->badge()
                        ->color(fn (mixed $state): string => self::statusColor($state)),
                    TextEntry::make('requested_at')
                        ->label(__('Запрошено'))
                        ->dateTime('d.m.Y H:i')
                        ->timezone(fn (): string => app(OrganizationContext::class)->defaultTimezone()),
                    TextEntry::make('processed_at')
                        ->label(__('Обработано'))
                        ->state(fn (ReferralPayoutRequest $record): ?string => self::processedAt($record)?->format('d.m.Y H:i'))
                        ->placeholder(__('Ещё не обработан')),
                    TextEntry::make('reason')
                        ->label(__('Причина или платёжная пометка'))
                        ->state(fn (ReferralPayoutRequest $record): string => self::reason($record))
                        ->placeholder('—')
                        ->wrap()
                        ->columnSpanFull(),
                ])
                ->columns(2),
            Section::make(__('Доступные действия'))
                ->schema([
                    TextEntry::make('next_step')
                        ->label(__('Что можно сделать'))
                        ->state(fn (ReferralPayoutRequest $record): string => self::nextStep($record))
                        ->wrap()
                        ->columnSpanFull(),
                ])
                ->compact()
                ->columnSpanFull(),
            Section::make(__('История переходов'))
                ->schema([
                    RepeatableEntry::make('status_history')
                        ->hiddenLabel()
                        ->schema([
                            TextEntry::make('transition')->label(__('Изменение'))->weight('semibold')->wrap(),
                            TextEntry::make('actor')->label(__('Кто изменил'))->wrap(),
                            TextEntry::make('occurred_at')->label(__('Когда'))->wrap(),
                            TextEntry::make('details')->label(__('Причина / платёж'))->wrap(),
                        ])
                        ->columns(2)
                        ->state(fn (ReferralPayoutRequest $record): array => self::statusHistory($record))
                        ->placeholder(__('История пока не записана'))
                        ->columnSpanFull(),
                ])
                ->compact()
                ->columnSpanFull(),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->with(['beneficiary.referralPartnerProfile', 'events.actor']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReferralPayoutRequests::route('/'),
            'view' => ViewReferralPayoutRequest::route('/{record}'),
        ];
    }

    private static function canManage(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(FinanceAuthorization::class)->allowsManage($actor);
    }

    private static function amount(ReferralPayoutRequest $record): string
    {
        try {
            $currency = CurrencyCode::from((string) $record->getRawOriginal('currency'));

            return Money::ofMinor($record->amount_minor, $currency)->toDecimalString().' '.$currency->value;
        } catch (\Throwable) {
            return '—';
        }
    }

    private static function status(ReferralPayoutRequest $record): ?ReferralPayoutRequestStatus
    {
        return ReferralPayoutRequestStatus::tryFrom((string) $record->getRawOriginal('status'));
    }

    private static function statusLabel(mixed $state): string
    {
        $status = $state instanceof ReferralPayoutRequestStatus ? $state : ReferralPayoutRequestStatus::tryFrom((string) $state);

        return CrmLabel::enum($status) ?? __('Неизвестно');
    }

    private static function statusColor(mixed $state): string
    {
        $status = $state instanceof ReferralPayoutRequestStatus ? $state : ReferralPayoutRequestStatus::tryFrom((string) $state);

        return match ($status) {
            ReferralPayoutRequestStatus::Paid => 'success',
            ReferralPayoutRequestStatus::Rejected, ReferralPayoutRequestStatus::Cancelled => 'danger',
            ReferralPayoutRequestStatus::Approved => 'warning',
            default => 'gray',
        };
    }

    private static function partnerStatusLabel(mixed $state): string
    {
        if ($state instanceof ReferralPartnerStatus) {
            return CrmLabel::enum($state) ?? __('Не является партнёром');
        }

        return CrmLabel::enum(ReferralPartnerStatus::tryFrom((string) $state)) ?? __('Не является партнёром');
    }

    private static function processedAt(ReferralPayoutRequest $record): ?Carbon
    {
        return match (self::status($record)) {
            ReferralPayoutRequestStatus::Paid => $record->paid_at,
            ReferralPayoutRequestStatus::Rejected => $record->rejected_at,
            ReferralPayoutRequestStatus::Cancelled => $record->cancelled_at,
            ReferralPayoutRequestStatus::Approved => $record->approved_at,
            default => null,
        };
    }

    private static function reason(ReferralPayoutRequest $record): string
    {
        $parts = array_filter([
            $record->rejection_reason,
            $record->payment_note,
            $record->payment_reference === null ? null : __('Платёж: :reference', ['reference' => $record->payment_reference]),
        ], static fn (mixed $value): bool => is_string($value) && trim($value) !== '');

        return $parts === [] ? '—' : implode("\n", $parts);
    }

    private static function nextStep(ReferralPayoutRequest $record): string
    {
        return match (self::status($record)) {
            ReferralPayoutRequestStatus::Requested => __('Одобрить — заявка перейдёт в «Одобрена». Или отклонить с обязательной причиной.'),
            ReferralPayoutRequestStatus::Approved => __('Отметить как выплаченную — зафиксирует ручную выплату и завершит заявку.'),
            ReferralPayoutRequestStatus::Paid,
            ReferralPayoutRequestStatus::Rejected,
            ReferralPayoutRequestStatus::Cancelled => __('Действия недоступны: заявка завершена.'),
            default => __('Проверьте текущий статус заявки.'),
        };
    }

    /** @return list<array<string, string>> */
    private static function statusHistory(ReferralPayoutRequest $record): array
    {
        $items = $record->events
            ->sortBy('occurred_at')
            ->map(function (ReferralPayoutRequestEvent $event): array {
                $from = self::statusLabel($event->from_status);
                $to = self::statusLabel($event->to_status);
                $eventActor = $event->actor;
                $actor = $eventActor === null
                    ? ($event->actor_type === 'client' ? (string) __('Партнёр') : (string) __('Сотрудник удалён'))
                    : $eventActor->name;
                $details = implode("\n", array_filter([
                    $event->reason,
                    $event->payment_note,
                    $event->payment_reference === null ? null : __('Платёж: :reference', ['reference' => $event->payment_reference]),
                ], static fn (mixed $value): bool => is_string($value) && trim($value) !== ''));

                return [
                    'transition' => (string) ($event->from_status === null
                        ? __('Создана: :status', ['status' => $to])
                        : __(':from → :to', ['from' => $from, 'to' => $to])),
                    'actor' => $actor,
                    'occurred_at' => $event->occurred_at->format('d.m.Y H:i'),
                    'details' => $details === '' ? '—' : $details,
                ];
            })
            ->values()
            ->all();

        /** @var list<array<string, string>> $items */
        return $items;
    }
}
