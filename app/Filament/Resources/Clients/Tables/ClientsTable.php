<?php

namespace App\Filament\Resources\Clients\Tables;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\CrmEntityLinks;
use App\Filament\Support\TimezoneOptions;
use App\Models\User;
use App\Modules\Analytics\Application\ClientSegmentQuery;
use App\Modules\Analytics\Domain\Enums\ClientSegment;
use App\Modules\Identity\Application\ClientAvatarPresentation;
use App\Modules\Identity\Application\ClientSearch;
use App\Modules\Identity\Domain\Models\Client;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ClientsTable
{
    public static function configure(Table $table): Table
    {
        $canViewClients = ClientResource::canViewAny();

        return $table
            ->stackedOnMobile()
            ->searchable()
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByDesc('created_at')
                ->orderByDesc('id'))
            ->searchPlaceholder(__('Имя, email, телефон или ID клиента'))
            ->searchUsing(function (Builder $query, string $search): void {
                app(ClientSearch::class)->apply($query, $search);
            })
            ->columns([
                ImageColumn::make('avatarProfile.attachment')
                    ->label(__('Фото'))
                    ->getStateUsing(function (Client $record): ?string {
                        $actor = auth()->user();

                        return $actor instanceof User
                            ? app(ClientAvatarPresentation::class)->forCrm($actor, $record)['url']
                            : null;
                    })
                    ->defaultImageUrl(fn (Client $record): string => app(ClientAvatarPresentation::class)->fallbackDataUri($record))
                    ->alt(fn (Client $record): string => (string) ($record->full_name ?: __('Клиент')))
                    ->imageSize(40)
                    ->width('4.5rem')
                    ->circular(),
                TextColumn::make('id')
                    ->label('ID')
                    ->formatStateUsing(fn (int|string $state): string => '#'.$state)
                    ->fontFamily('mono')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('full_name')
                    ->label(__('Имя'))
                    ->sortable()
                    ->grow()
                    ->limit(40)
                    ->url(fn (Client $record): ?string => CrmEntityLinks::clientUrl($record, $canViewClients))
                    ->color(fn (Client $record): ?string => CrmEntityLinks::clientUrl($record, $canViewClients) === null ? null : 'primary')
                    ->disabledClick(fn (Client $record): bool => CrmEntityLinks::clientUrl($record, $canViewClients) === null),
                TextColumn::make('phone')
                    ->label(__('Телефон'))
                    ->fontFamily('mono')
                    ->placeholder('—')
                    ->limit(24)
                    ->visibleFrom('xl')
                    ->width('8rem'),
                TextColumn::make('email')
                    ->label('Email')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('channel_identities_count')
                    ->label(__('Способы связи'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('timezone')
                    ->label(__('Часовой пояс'))
                    ->formatStateUsing(fn (?string $state): string => TimezoneOptions::label($state))
                    ->sortable()
                    ->visibleFrom('2xl')
                    ->width('9rem'),
                TextColumn::make('language')
                    ->label(__('Язык'))
                    ->formatStateUsing(fn (string $state): string => $state === 'ru' ? __('Русский') : __('Английский'))
                    ->sortable()
                    ->toggleable()
                    ->visibleFrom('2xl')
                    ->width('6rem'),
                IconColumn::make('activeBookingRestriction')
                    ->label(__('Запись'))
                    ->boolean()
                    ->state(fn (Client $record): bool => $record->activeBookingRestriction === null)
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-x-circle')
                    ->trueColor('success')
                    ->falseColor('danger')
                    ->width('5rem')
                    ->tooltip(fn (Client $record): string => $record->activeBookingRestriction === null
                        ? __('Запись разрешена')
                        : __('Запись ограничена: :reason', ['reason' => $record->activeBookingRestriction->reason])),
                TextColumn::make('blacklist_status')
                    ->label(__('Чёрный список'))
                    ->state(fn (Client $record): string => $record->activeBlacklistRestriction === null
                        ? __('Нет')
                        : __('Да'))
                    ->badge()
                    ->color(fn (Client $record): string => $record->activeBlacklistRestriction === null ? 'gray' : 'danger')
                    ->description(fn (Client $record): ?string => $record->activeBlacklistRestriction?->reason)
                    ->width('8rem')
                    ->limit(24),
            ])
            ->filters([
                SelectFilter::make('segment')
                    ->label(__('Категория'))
                    ->options(ClientSegment::labels())
                    ->query(fn (Builder $query, array $data): Builder => app(ClientSegmentQuery::class)->apply($query, $data['value'] ?? null)),
                TernaryFilter::make('activeBookingRestriction')
                    ->label(__('Самостоятельная запись'))
                    ->placeholder(__('Все клиенты'))
                    ->trueLabel(__('Только разрешённые'))
                    ->falseLabel(__('Только с ограничениями'))
                    ->queries(
                        true: fn ($query) => $query->whereDoesntHave('activeBookingRestriction'),
                        false: fn ($query) => $query->whereHas('activeBookingRestriction'),
                    ),
                TernaryFilter::make('activeBlacklistRestriction')
                    ->label(__('Чёрный список'))
                    ->placeholder(__('Все клиенты'))
                    ->trueLabel(__('В чёрном списке'))
                    ->falseLabel(__('Не в чёрном списке'))
                    ->queries(
                        true: fn ($query) => $query->whereHas('activeBlacklistRestriction'),
                        false: fn ($query) => $query->whereDoesntHave('activeBlacklistRestriction'),
                    ),
            ])
            ->emptyStateHeading(__('Клиентов пока нет'))
            ->emptyStateDescription(__('Добавьте клиента вручную или он появится автоматически после первой записи.'))
            ->recordActions([
                ViewAction::make()
                    ->label(__('Открыть'))
                    ->icon(Heroicon::OutlinedEye)
                    ->iconButton()
                    ->tooltip(__('Открыть клиента')),
                EditAction::make()
                    ->label(__('Редактировать'))
                    ->icon(Heroicon::OutlinedPencil)
                    ->iconButton()
                    ->tooltip(__('Редактировать клиента')),
            ]);
    }
}
