<?php

namespace App\Filament\Resources\ReferralRelationships;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\ReferralRelationships\Pages\ListReferralRelationships;
use App\Filament\Support\CrmEntityLinks;
use App\Filament\Support\LocalizedResource;
use App\Models\User;
use App\Modules\Attribution\Application\AttributionSourcePresentation;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Referrals\Application\ListReferralRelationshipsForCrm;
use App\Modules\Referrals\Domain\Enums\ReferralEstablishmentMethod;
use App\Modules\Referrals\Domain\Models\ReferralRelationship;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** @extends LocalizedResource<ReferralRelationship> */
final class ReferralRelationshipResource extends LocalizedResource
{
    protected static ?string $model = ReferralRelationship::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShare;

    protected static ?string $navigationLabel = 'Приглашения клиентов';

    protected static string|\UnitEnum|null $navigationGroup = 'Клиенты';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'приглашение клиента';

    protected static ?string $pluralModelLabel = 'приглашения клиентов';

    public static function canAccess(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(OrganizationAuthorizer::class)->allows(
            $actor,
            app(OrganizationContext::class)->organization(),
            OrganizationPermission::ViewClients,
        );
    }

    public static function canCreate(): bool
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
            ->stackedOnMobile()
            ->description(__('Кто пригласил клиента и как была зафиксирована рекомендация.'))
            ->columns([
                TextColumn::make('referrer.full_name')
                    ->label(__('Кто пригласил'))
                    ->searchable()
                    ->wrap()
                    ->url(fn (ReferralRelationship $record): ?string => CrmEntityLinks::clientUrl($record->referrer, $canViewClients))
                    ->color(fn (ReferralRelationship $record): ?string => CrmEntityLinks::clientUrl($record->referrer, $canViewClients) === null ? null : 'primary')
                    ->disabledClick(fn (ReferralRelationship $record): bool => CrmEntityLinks::clientUrl($record->referrer, $canViewClients) === null),
                TextColumn::make('referred.full_name')
                    ->label(__('Кого пригласил'))
                    ->searchable()
                    ->wrap()
                    ->url(fn (ReferralRelationship $record): ?string => CrmEntityLinks::clientUrl($record->referred, $canViewClients))
                    ->color(fn (ReferralRelationship $record): ?string => CrmEntityLinks::clientUrl($record->referred, $canViewClients) === null ? null : 'primary')
                    ->disabledClick(fn (ReferralRelationship $record): bool => CrmEntityLinks::clientUrl($record->referred, $canViewClients) === null)
                    ->description(fn (ReferralRelationship $record): string => self::establishmentMethodLabel($record->establishment_method)),
                TextColumn::make('establishment_method')
                    ->label(__('Как зафиксировано'))
                    ->formatStateUsing(fn (ReferralEstablishmentMethod|string $state): string => self::establishmentMethodLabel($state))
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('referred.attribution.source')
                    ->label(__('Источник'))
                    ->placeholder(__('Не указан'))
                    ->formatStateUsing(fn (mixed $state): string => AttributionSourcePresentation::label(is_string($state) ? $state : null))
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('registered_at')->label(__('Регистрация'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('commercial_evidence_count')
                    ->label(__('Финансовый результат'))
                    ->state(fn (ReferralRelationship $record): string => (int) ($record->commercial_evidence_count ?? 0) > 0 ? __('Оплата зафиксирована') : __('Пока нет'))
                    ->badge()
                    ->color(fn (string $state): string => $state === __('Оплата зафиксирована') ? 'success' : 'gray'),
                TextColumn::make('commercial_evidence_max_observed_at')
                    ->label(__('Дата зафиксированной оплаты'))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('registered_at', 'desc')
            ->paginated([10, 25, 50]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    /** @return Builder<ReferralRelationship> */
    public static function getEloquentQuery(): Builder
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return app(ListReferralRelationshipsForCrm::class)->query($actor);
    }

    public static function getRecordTitle(?Model $record): string
    {
        if (! $record instanceof ReferralRelationship) {
            return __('Приглашение клиента');
        }

        $referred = $record->getRelation('referred');

        return $referred instanceof Client
            ? trim((string) ($referred->full_name ?? '')) ?: __('Приглашение клиента')
            : __('Приглашение клиента');
    }

    private static function establishmentMethodLabel(ReferralEstablishmentMethod|string $state): string
    {
        return match ($state instanceof ReferralEstablishmentMethod ? $state->value : $state) {
            ReferralEstablishmentMethod::AutomaticReferralLink->value => __('Автоматическая ссылка'),
            ReferralEstablishmentMethod::ManualCrm->value => __('Назначено в CRM'),
            default => __('Неизвестно'),
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReferralRelationships::route('/'),
        ];
    }
}
