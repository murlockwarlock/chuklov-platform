<?php

namespace App\Filament\Resources\Services\Schemas;

use App\Filament\Support\ScheduleImpactPreview;
use App\Models\User;
use App\Modules\Finance\Application\CurrencyConfigurationService;
use App\Modules\Finance\Application\FinanceAuthorization;
use App\Modules\Finance\Domain\Services\CurrencyCatalog;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Services\Application\ServiceCategoryCatalog;
use App\Modules\Services\Application\ServiceImageUrlResolver;
use App\Modules\Services\Domain\Enums\CatalogItemType;
use App\Modules\Services\Domain\Enums\ServicePaymentRequirement;
use App\Modules\Services\Domain\Models\Service;
use App\Rules\HttpsImageUrl;
use App\Rules\MajorUnitPrice;
use App\Rules\ServicePriceCurrencyPair;
use App\Support\Images\SupportedImageTypes;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Image as SchemaImage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class ServiceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Hidden::make('expected_snapshot')->dehydrated()->nullable()->string(),
                Section::make(__('Основное'))
                    ->schema([
                        TextInput::make('name')
                            ->label(__('Название'))
                            ->required()
                            ->maxLength(160),
                        Select::make('catalog_type')
                            ->label(__('Тип предложения'))
                            ->options(fn (?Service $record): array => self::catalogTypeOptions($record))
                            ->required()
                            ->default(CatalogItemType::Service->value)
                            ->live(),
                        Select::make('category')
                            ->label(__('Категория'))
                            ->options(function (?Service $record): array {
                                $options = app(ServiceCategoryCatalog::class)->options(app(OrganizationContext::class)->organization());
                                $current = is_string($record?->category) ? trim($record->category) : '';
                                if ($current !== '' && ! isset($options[$current])) {
                                    $options[$current] = $current;
                                }

                                return $options;
                            })
                            ->searchable()
                            ->nullable()
                            ->helperText(__('Список категорий ведётся администратором в «Категории услуг».')),
                        Toggle::make('is_active')
                            ->label(fn (Get $get): string => self::activeLabel($get('catalog_type')))
                            ->required()
                            ->default(true),
                        Toggle::make('requires_medical_profile')->label(__('Требуется медицинская анкета'))->default(true),
                        Textarea::make('summary')
                            ->label(__('Краткое описание'))
                            ->required()
                            ->maxLength(500)
                            ->rows(3)
                            ->helperText(__('Короткий текст для карточки услуги, обычно 1–3 предложения. Для нового абзаца или пункта списка нажмите Enter.'))
                            ->columnSpanFull(),
                        Textarea::make('description_ru')
                            ->label(__('Полное описание'))
                            ->maxLength(10000)
                            ->rows(8)
                            ->helperText(__('Подробное описание услуги для клиента. Нажмите Enter между абзацами и пунктами списка. Здесь можно указать показания, формат консультации, что входит в услугу и другую полезную информацию.'))
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make(__('Приём'))
                    ->visible(fn (Get $get): bool => self::isCatalogType($get('catalog_type'), CatalogItemType::Service))
                    ->dehydratedWhenHidden(fn (?Service $record): bool => $record instanceof Service)
                    ->schema([
                        TextInput::make('duration_minutes')
                            ->label(__('Длительность (минуты)'))
                            ->integer()
                            ->minValue(1)
                            ->maxValue(65535),
                        TextInput::make('buffer_minutes')
                            ->label(__('Перерыв после приёма, минут'))
                            ->integer()
                            ->default(0)
                            ->minValue(0)
                            ->maxValue(65535)
                            ->helperText(__('Это время блокируется после завершения услуги перед следующей записью.')),
                        TextInput::make('buffer_office_minutes')->label(__('Перерыв — кабинет, минут'))->integer()->nullable()->minValue(0)->maxValue(65535),
                        TextInput::make('buffer_home_minutes')->label(__('Перерыв — выезд, минут'))->integer()->nullable()->minValue(0)->maxValue(65535),
                        TextInput::make('buffer_online_minutes')->label(__('Перерыв — онлайн, минут'))->integer()->nullable()->minValue(0)->maxValue(65535),
                        CheckboxList::make('formats')
                            ->options([
                                'office' => __('В клинике'),
                                'home' => __('Выезд на дом'),
                                'online' => __('Онлайн'),
                            ])
                            ->label(__('Доступные форматы визита'))
                            ->columns(3)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make(__('Цена'))
                    ->schema([
                        TextInput::make('price')
                            ->label(__('Цена'))
                            ->placeholder(__('15000 или 15000.50'))
                            ->inputMode('decimal')
                            ->maxLength(32)
                            ->helperText(fn (Get $get): ?string => self::isCatalogType(
                                $get('catalog_type'),
                                CatalogItemType::GiftCertificate,
                            ) ? self::giftCertificatePriceHelperText() : null)
                            ->rules(fn (Get $get): array => [
                                new MajorUnitPrice(self::nullableString($get('price_currency'))),
                            ]),
                        Select::make('price_currency')
                            ->label(__('Валюта'))
                            ->options(fn (): array => self::priceCurrencyOptions())
                            ->searchable()
                            ->live()
                            ->rules(fn (Get $get): array => [
                                new ServicePriceCurrencyPair($get('price')),
                            ]),
                        KeyValue::make('price_matrix')
                            ->label(__('Фиксированные цены по валютам'))
                            ->helperText(__('Необязательно. Если цена для валюты не указана, используется настроенный курс.'))
                            ->keyLabel(__('Валюта'))
                            ->valueLabel(__('Цена'))
                            ->keyPlaceholder('RUB')
                            ->valuePlaceholder('10000.00')
                            ->columnSpanFull(),
                        Select::make('payment_requirement')
                            ->label(__('Когда клиент оплачивает'))
                            ->options([
                                ServicePaymentRequirement::Postpay->value => __('После сеанса'),
                                ServicePaymentRequirement::PrepayFull->value => __('Полная предоплата'),
                            ])
                            ->visible(fn (Get $get): bool => self::isCatalogType($get('catalog_type'), CatalogItemType::Service))
                            ->required(fn (Get $get): bool => self::isCatalogType($get('catalog_type'), CatalogItemType::Service))
                            ->default(ServicePaymentRequirement::Postpay->value),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make(__('Онлайн-оплата'))
                    ->visible(fn (): bool => self::canViewFinance())
                    ->schema([
                        Toggle::make('lava_enabled')
                            ->label(__('Принимать оплату через Lava'))
                            ->helperText(__('Включайте после сохранения API-ключа Lava в разделе «Финансы».'))
                            ->live()
                            ->default(false)
                            ->disabled(fn (): bool => ! self::canManageFinance()),
                        Placeholder::make('lava_currency')
                            ->label(__('Валюта'))
                            ->content(fn (Get $get): string => self::currencyLabel($get('price_currency'))),
                        TextInput::make('lava_offer_id')
                            ->label(__('Offer ID в Lava'))
                            ->helperText(fn (Get $get): string => self::lavaOfferHelperText($get('catalog_type')))
                            ->maxLength(180)
                            ->uuid()
                            ->required(fn (Get $get): bool => (bool) $get('lava_enabled'))
                            ->visible(fn (Get $get): bool => (bool) $get('lava_enabled'))
                            ->disabled(fn (): bool => ! self::canManageFinance()),
                        Repeater::make('lava_offers')
                            ->label(__('Дополнительные предложения Lava'))
                            ->helperText(__('Добавьте отдельный Offer ID для каждой дополнительной валюты из фиксированной матрицы цены.'))
                            ->schema([
                                Select::make('currency')
                                    ->label(__('Валюта'))
                                    ->options(fn (): array => self::priceCurrencyOptions())
                                    ->required()
                                    ->searchable(),
                                TextInput::make('offer_id')
                                    ->label(__('Offer ID в Lava'))
                                    ->uuid()
                                    ->required(),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel(__('Добавить валюту'))
                            ->visible(fn (Get $get): bool => (bool) $get('lava_enabled'))
                            ->disabled(fn (): bool => ! self::canManageFinance())
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make(__('Изображение'))
                    ->schema([
                        FileUpload::make('service_image')
                            ->label(__('Загрузить изображение'))
                            ->image()
                            ->acceptedFileTypes(SupportedImageTypes::acceptedMimeTypes())
                            ->mimeTypeMap(SupportedImageTypes::mimeTypeMap())
                            ->extraInputAttributes(['accept' => SupportedImageTypes::browserAccept()])
                            ->maxSize(self::imageUploadKilobytes())
                            ->storeFiles(false)
                            ->validationMessages([
                                'mimetypes' => __('Не удалось прочитать изображение. Попробуйте другой файл.'),
                                'max' => __('Изображение должно быть размером до 15 МБ.'),
                            ])
                            ->helperText(__('Загрузите фотографию или изображение размером до 15 МБ.'))
                            ->columnSpanFull(),
                        SchemaImage::make(
                            fn (?Service $record): string => self::imagePreviewUrl($record) ?? '',
                            fn (?Service $record): string => self::imageAlt($record),
                        )
                            ->imageHeight('16rem')
                            ->imageWidth('24rem')
                            ->extraAttributes(['class' => 'max-w-full rounded-xl object-contain'])
                            ->visible(fn (?Service $record, Get $get): bool => self::imagePreviewUrl($record) !== null && ! (bool) $get('remove_image'))
                            ->columnSpanFull(),
                        Placeholder::make('current_image_status')
                            ->label(__('Текущее изображение'))
                            ->content(fn (?Service $record): string => self::imageStatus($record))
                            ->visible(fn (?Service $record, Get $get): bool => self::hasImage($record) && ! (bool) $get('remove_image'))
                            ->columnSpanFull(),
                        TextInput::make('external_image_url')
                            ->label(__('Ссылка на изображение'))
                            ->helperText(__('Укажите ссылку на изображение, если не загружаете файл.'))
                            ->maxLength(2048)
                            ->rules([new HttpsImageUrl])
                            ->columnSpanFull(),
                        Toggle::make('remove_image')
                            ->label(__('Удалить текущее изображение'))
                            ->visible(fn (?Service $record): bool => $record instanceof Service
                                && (self::hasValue($record->getAttribute('image_path'))
                                    || self::hasValue($record->getAttribute('external_image_url')))),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make(__('Дополнительно / локализация'))
                    ->schema([
                        TextInput::make('name_ru')
                            ->label(__('Название на русском'))
                            ->maxLength(160),
                        TextInput::make('name_en')
                            ->label(__('Название на английском'))
                            ->maxLength(160),
                        Textarea::make('description_en')
                            ->label(__('Полное описание на английском'))
                            ->maxLength(10000)
                            ->rows(3)
                            ->helperText(__('Нажмите Enter между абзацами и пунктами списка.')),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->collapsed(),

                ...ScheduleImpactPreview::components(),
            ]);
    }

    /** @return array<string, string> */
    private static function priceCurrencyOptions(): array
    {
        $catalog = app(CurrencyCatalog::class);

        try {
            $allowed = app(CurrencyConfigurationService::class)->allowedCurrencies(app(OrganizationContext::class)->id());

            if ($allowed !== []) {
                return collect($allowed)->mapWithKeys(fn ($currency): array => [
                    $currency->value => $catalog->definition($currency)->name,
                ])->all();
            }
        } catch (\Throwable) {
        }

        return $catalog->options();
    }

    /** @return array<string, string> */
    private static function catalogTypeOptions(?Service $record): array
    {
        $options = [
            CatalogItemType::Service->value => __('Услуга'),
            CatalogItemType::PhysicalProduct->value => __('Физический товар'),
            CatalogItemType::OnlineProduct->value => __('Онлайн-товар'),
            CatalogItemType::GiftCertificate->value => __('Подарочный сертификат'),
        ];

        return $options;
    }

    private static function isCatalogType(mixed $value, CatalogItemType $expected): bool
    {
        if ($value instanceof CatalogItemType) {
            return $value === $expected;
        }

        return is_string($value) && CatalogItemType::tryFrom($value) === $expected;
    }

    private static function activeLabel(mixed $catalogType): string
    {
        return match (self::catalogType($catalogType)) {
            CatalogItemType::OnlineProduct, CatalogItemType::PhysicalProduct, CatalogItemType::GiftCertificate => __('Показывать клиентам'),
            default => __('Доступна для записи'),
        };
    }

    private static function giftCertificatePriceHelperText(): string
    {
        return __('Цена сертификата одновременно является его номиналом.');
    }

    private static function catalogType(mixed $value): ?CatalogItemType
    {
        if ($value instanceof CatalogItemType) {
            return $value;
        }

        return is_string($value) ? CatalogItemType::tryFrom($value) : null;
    }

    private static function lavaOfferHelperText(mixed $catalogType): string
    {
        $subject = self::isCatalogType($catalogType, CatalogItemType::OnlineProduct)
            ? __('этот товар')
            : (self::isCatalogType($catalogType, CatalogItemType::GiftCertificate)
                ? __('этот сертификат')
                : (self::isCatalogType($catalogType, CatalogItemType::Service) ? __('эту услугу') : __('это предложение')));

        return __('ID предложения из кабинета Lava. Он связывает ').$subject.__(' с предложением, созданным в Lava.');
    }

    private static function imageUploadKilobytes(): int
    {
        $bytes = max(1, (int) config('service_media.max_bytes', 15_728_640));

        return intdiv($bytes + 1023, 1024);
    }

    private static function hasValue(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private static function hasImage(?Service $record): bool
    {
        return $record instanceof Service
            && (self::hasValue($record->getAttribute('image_path'))
                || self::hasValue($record->getAttribute('external_image_url')));
    }

    private static function imagePreviewUrl(?Service $record): ?string
    {
        if (! $record instanceof Service) {
            return null;
        }

        return app(ServiceImageUrlResolver::class)->resolve($record);
    }

    private static function imageAlt(?Service $record): string
    {
        if (! $record instanceof Service) {
            return __('Изображение услуги');
        }

        $name = trim((string) $record->getAttribute('name'));

        return $name !== '' ? $name : __('Изображение услуги');
    }

    private static function imageStatus(?Service $record): string
    {
        if (! $record instanceof Service) {
            return __('Изображение не добавлено.');
        }

        $kind = self::hasValue($record->getAttribute('image_path'))
            ? __('Загруженный файл')
            : __('Внешняя ссылка');

        return __(':kind. Новая загрузка или ссылка заменит текущее изображение после сохранения.', ['kind' => $kind]);
    }

    private static function nullableString(mixed $value): ?string
    {
        return self::hasValue($value) ? trim((string) $value) : null;
    }

    private static function canViewFinance(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(FinanceAuthorization::class)->allowsView($actor);
    }

    private static function canManageFinance(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(FinanceAuthorization::class)->allowsManage($actor);
    }

    private static function currencyLabel(mixed $currency): string
    {
        if (! is_string($currency) || trim($currency) === '') {
            return __('Сначала укажите валюту цены.');
        }

        try {
            $code = app(CurrencyCatalog::class)->code($currency);

            return app(CurrencyCatalog::class)->definition($code)->name.' ('.$code->value.')';
        } catch (\InvalidArgumentException) {
            return __('Валюта цены указана неверно.');
        }
    }
}
