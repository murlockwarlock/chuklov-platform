<?php

namespace App\Filament\Resources\Specialists;

use App\Filament\Resources\Specialists\Pages\CreateSpecialist;
use App\Filament\Resources\Specialists\Pages\EditSpecialist;
use App\Filament\Resources\Specialists\Pages\ListSpecialists;
use App\Filament\Resources\Specialists\Pages\ViewSpecialist;
use App\Filament\Resources\Specialists\Schemas\SpecialistForm;
use App\Filament\Resources\Specialists\Tables\SpecialistsTable;
use App\Filament\Support\CrmEntityLinks;
use App\Filament\Support\LocalizedResource;
use App\Filament\Support\TimezoneOptions;
use App\Models\User;
use App\Modules\Identity\Application\ProfileReferenceData;
use App\Modules\Identity\Application\VerifiedChannelIdentity;
use App\Modules\Identity\Domain\Enums\ChannelIdentityStatus;
use App\Modules\Identity\Domain\Models\OrganizationChannelIdentity;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Specialists\Application\SpecialistImageUrlResolver;
use App\Modules\Specialists\Domain\Models\Specialist;
use App\Modules\Specialists\Domain\ValueObjects\SpecialistExperience;
use BackedEnum;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

class SpecialistResource extends LocalizedResource
{
    protected static ?string $model = Specialist::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?string $navigationLabel = 'Специалисты';

    protected static string|\UnitEnum|null $navigationGroup = 'Команда и услуги';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'специалист';

    protected static ?string $pluralModelLabel = 'специалисты';

    protected static ?string $breadcrumb = 'Специалисты';

    protected static ?string $recordTitleAttribute = 'display_name';

    public static function form(Schema $schema): Schema
    {
        return SpecialistForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Профиль специалиста'))
                    ->description(__('Основная информация, контакты, расписание и внутренний доступ специалиста.'))
                    ->schema([
                        ImageEntry::make('profile_image_path')
                            ->label(__('Фото'))
                            ->getStateUsing(fn (Specialist $record): ?string => app(SpecialistImageUrlResolver::class)->resolve($record))
                            ->imageSize(160)
                            ->circular()
                            ->columnSpan(1),
                        TextEntry::make('display_name')
                            ->label(__('Имя и фамилия'))
                            ->weight('bold'),
                        TextEntry::make('specialization')
                            ->label(__('Специализация'))
                            ->placeholder(__('Не указана')),
                        TextEntry::make('practices_since_year')
                            ->label(__('Опыт работы'))
                            ->getStateUsing(fn (Specialist $record): ?string => SpecialistExperience::fromYear($record->practices_since_year)?->label(app()->getLocale()))
                            ->placeholder(__('Не указан')),
                        TextEntry::make('qualification')
                            ->label(__('Квалификация и регалии'))
                            ->placeholder(__('Не заполнено'))
                            ->columnSpanFull(),
                        TextEntry::make('bio')
                            ->label(__('О специалисте'))
                            ->placeholder(__('Не заполнено'))
                            ->columnSpanFull(),
                        TextEntry::make('country')
                            ->label(__('Страна'))
                            ->getStateUsing(fn (Specialist $record): ?string => self::countryLabel($record))
                            ->placeholder(__('Не указана')),
                        TextEntry::make('city')
                            ->label(__('Город'))
                            ->placeholder(__('Не указан')),
                        TextEntry::make('phone')
                            ->label(__('Телефон'))
                            ->placeholder(__('Не указан'))
                            ->visible(fn (): bool => self::canManageInternalContacts()),
                        TextEntry::make('email')
                            ->label(__('Email'))
                            ->placeholder(__('Не указан'))
                            ->visible(fn (): bool => self::canManageInternalContacts()),
                        TextEntry::make('telegram')
                            ->label(__('Telegram'))
                            ->placeholder(__('Не указан'))
                            ->visible(fn (): bool => self::canManageInternalContacts()),
                        TextEntry::make('instagram')
                            ->label(__('Instagram'))
                            ->placeholder(__('Не указан'))
                            ->visible(fn (): bool => self::canManageInternalContacts()),
                        TextEntry::make('id')
                            ->label(__('Служебный Telegram'))
                            ->formatStateUsing(fn (Specialist $record): string => self::telegramStatusLabel($record))
                            ->url(fn (Specialist $record): ?string => ($username = self::verifiedTelegramUsername($record)) === null
                                ? null
                                : 'https://t.me/'.$username)
                            ->visible(fn (): bool => self::canManageInternalContacts()),
                        TextEntry::make('timezone')
                            ->label(__('Часовой пояс специалиста'))
                            ->formatStateUsing(fn (?string $state): string => self::timezoneLabel($state)),
                        TextEntry::make('viewer_timezone')
                            ->label(__('Часовой пояс CRM'))
                            ->formatStateUsing(fn (?string $state): string => self::timezoneLabel($state, __('Часовой пояс организации'))),
                        TextEntry::make('working_hours_count')
                            ->label(__('Рабочих интервалов'))
                            ->formatStateUsing(fn (?int $state): string => $state === null ? __('Нет данных') : (string) $state),
                        TextEntry::make('specialist_service_assignments_count')
                            ->label(__('Назначенных услуг'))
                            ->formatStateUsing(fn (?int $state): string => $state === null ? __('Нет данных') : (string) $state),
                        TextEntry::make('is_active')
                            ->label(__('Статус'))
                            ->formatStateUsing(fn (bool $state): string => $state ? __('Да · Доступен для новых записей') : __('Нет · Скрыт из новых записей')),
                        TextEntry::make('staffUser.name')
                            ->label(__('Аккаунт CRM'))
                            ->placeholder(__('Не привязан'))
                            ->url(fn (Specialist $record): ?string => $record->staff_user_id === null
                                ? null
                                : CrmEntityLinks::specialistUrl($record))
                            ->color(fn (Specialist $record): ?string => $record->staff_user_id === null
                                ? null
                                : (CrmEntityLinks::specialistUrl($record) === null ? null : 'primary')),
                        TextEntry::make('staffUser.email')
                            ->label(__('Email сотрудника'))
                            ->placeholder(__('Не указан'))
                            ->visible(fn (): bool => self::canManageInternalContacts()),
                        TextEntry::make('notifications_enabled')
                            ->label(__('Уведомления специалисту'))
                            ->formatStateUsing(fn (bool $state): string => $state ? __('Включены') : __('Выключены')),
                        TextEntry::make('bookings_count')
                            ->label(__('Всего записей'))
                            ->formatStateUsing(fn (?int $state): string => $state === null ? __('Нет данных') : (string) $state),
                        TextEntry::make('created_at')->label(__('Создано'))->dateTime('d.m.Y H:i'),
                        TextEntry::make('updated_at')->label(__('Изменено'))->dateTime('d.m.Y H:i'),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return SpecialistsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->with(['staffUser', 'telegramNotificationIdentity'])
            ->withCount(['workingHours', 'specialistServiceAssignments', 'bookings']);
    }

    private static function canManageInternalContacts(): bool
    {
        $actor = auth()->user();
        if (! $actor instanceof User) {
            return false;
        }

        try {
            return app(OrganizationAuthorizer::class)->allows(
                $actor,
                app(OrganizationContext::class)->organization(),
                OrganizationPermission::ManageSpecialists,
            );
        } catch (LogicException) {
            return false;
        }
    }

    private static function timezoneLabel(?string $timezone, string $fallback = 'Часовой пояс организации'): string
    {
        return $timezone === null || $timezone === ''
            ? __($fallback)
            : TimezoneOptions::display($timezone);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSpecialists::route('/'),
            'create' => CreateSpecialist::route('/create'),
            'view' => ViewSpecialist::route('/{record}'),
            'edit' => EditSpecialist::route('/{record}/edit'),
        ];
    }

    private static function telegramStatusLabel(Specialist $record): string
    {
        $identity = self::verifiedTelegramIdentity($record);

        if ($identity === null) {
            return __('Не подключён');
        }

        $username = VerifiedChannelIdentity::normalizeUsername($identity->external_username);

        return __('Подключён').($username === null ? '' : ' · @'.$username);
    }

    private static function verifiedTelegramUsername(Specialist $record): ?string
    {
        return VerifiedChannelIdentity::normalizeUsername(self::verifiedTelegramIdentity($record)?->external_username);
    }

    private static function verifiedTelegramIdentity(Specialist $record): ?OrganizationChannelIdentity
    {
        if ($record->staff_user_id === null) {
            return null;
        }

        return OrganizationChannelIdentity::query()
            ->where('organization_id', $record->organization_id)
            ->where('user_id', $record->staff_user_id)
            ->where('channel', 'telegram')
            ->where('verification_status', ChannelIdentityStatus::Verified->value)
            ->first(['verification_status', 'external_username']);
    }

    private static function hasText(?string $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private static function countryLabel(Specialist $record): ?string
    {
        if (! self::hasText($record->country)) {
            return null;
        }

        return app(ProfileReferenceData::class)->countryName((string) $record->country, app()->getLocale())
            ?? $record->country;
    }
}
