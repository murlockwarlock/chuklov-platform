<?php

namespace App\Filament\Resources\AiProviders\RelationManagers;

use App\Filament\Support\CrmLabel;
use App\Filament\Support\LocalizedRelationManager;
use App\Models\User;
use App\Modules\AI\Application\Actions\CreateAndActivateModelRelease;
use App\Modules\AI\Application\Actions\CreateModelConfiguration;
use App\Modules\AI\Application\Actions\SetAiModelEnabled;
use App\Modules\AI\Domain\Enums\AiCapability;
use App\Modules\AI\Domain\Enums\AiModelModality;
use App\Modules\AI\Domain\Enums\ModelLifecycleStatus;
use App\Modules\AI\Domain\Models\AiModelConfiguration;
use App\Modules\AI\Domain\Models\AiProviderConfiguration;
use App\Modules\AI\Domain\Registry\AiModelCatalog;
use App\Modules\AI\Domain\Registry\AiModelDefinition;
use App\Modules\AI\Domain\Registry\AiProviderCatalog;
use App\Modules\AI\Domain\ValueObjects\AiMoney;
use App\Modules\AI\Domain\ValueObjects\AiPricingSnapshot;
use App\Modules\AI\Infrastructure\ModelDiscovery\AiModelDiscoveryService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class ModelsRelationManager extends LocalizedRelationManager
{
    protected static string $relationship = 'models';

    protected static ?string $title = 'Модели провайдера';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedRectangleStack;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof AiProviderConfiguration
            && ! AiProviderCatalog::isSpecialized($ownerRecord->provider_name)
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function form(Schema $schema): Schema
    {
        /** @var AiProviderConfiguration $provider */
        $provider = $this->getOwnerRecord();

        return $schema
            ->components([
                Select::make('model_selection')
                    ->label(__('Модель'))
                    ->helperText(__('Для каждой модели указано, принимает ли она текст, изображения и PDF/документы.'))
                    ->options(fn (?AiModelConfiguration $record): array => AiModelCatalog::optionsForProvider(
                        $provider->provider_name,
                        $record?->model_name,
                        null,
                        self::discoveredDefinitions($provider, $record),
                    ))
                    ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): string => $record === null
                        ? (string) ($state ?? '')
                        : self::selection($provider, $record->model_name, $record))
                    ->afterStateUpdated(function (Set $set, Get $get, mixed $state, ?AiModelConfiguration $record) use ($provider): void {
                        $definition = self::definition($provider, $state, $record);
                        if ($definition !== null) {
                            if (blank($get('display_name'))) {
                                $set('display_name', $definition->displayName);
                            }

                            $set('model_modalities', []);
                            if ($definition->pricing !== null) {
                                self::fillCatalogPricing($set, $definition);
                            } else {
                                self::clearPricingFields($set);
                            }
                        } elseif ($state === AiModelCatalog::CUSTOM_MODEL) {
                            self::clearCatalogPricing($set);
                        }
                    })
                    ->live()
                    ->native(false)
                    ->searchable()
                    ->optionsLimit(250)
                    ->placeholder(__('Выберите модель или ручной вариант'))
                    ->validationMessages([
                        'in' => __('Выберите модель из списка. Если её нет в каталоге, выберите «Другая модель / Указать вручную».'),
                    ])
                    ->required(fn (Get $get): bool => blank($get('model_name'))),
                TextInput::make('model_name')
                    ->label(__('Название модели в API'))
                    ->helperText(__('Расширенный режим: используйте только для новой, частной или нестандартной модели.'))
                    ->visible(fn (Get $get): bool => self::isCustomSelection($get('model_selection')))
                    ->required(fn (Get $get): bool => self::isCustomSelection($get('model_selection')))
                    ->dehydratedWhenHidden()
                    ->maxLength(120),
                TextInput::make('display_name')
                    ->label(__('Название в CRM'))
                    ->helperText(__('Так модель будет называться в рабочих настройках Chuklov.'))
                    ->required()
                    ->maxLength(120),
                Select::make('failover_priority')
                    ->label(__('Порядок использования'))
                    ->options(fn (?AiModelConfiguration $record): array => self::failoverOptions($record?->failover_priority))
                    ->helperText(__('Первая модель используется обычно, следующие подключаются при сбое.'))
                    ->default(1)
                    ->native(false)
                    ->validationMessages([
                        'in' => __('Выберите порядок использования от 1 до 10.'),
                    ])
                    ->required(),
                Placeholder::make('supported_inputs')
                    ->label(__('Что модель принимает'))
                    ->content(fn (Get $get, ?AiModelConfiguration $record): string => self::supportedInputs($provider, $get('model_selection'), $record))
                    ->helperText(__('Это реальные форматы входа выбранной модели. Раздел «Задачи Chuklov» ниже не добавляет модели поддержку PDF или изображений.'))
                    ->columnSpanFull(),
                CheckboxList::make('capabilities')
                    ->label(__('Задачи Chuklov'))
                    ->options(self::capabilityOptions())
                    ->formatStateUsing(fn (mixed $state): array => array_values(array_intersect(
                        (array) $state,
                        array_keys(self::capabilityOptions()),
                    )))
                    ->helperText(__('Выберите рабочие сценарии для маршрутизации запросов. Это не список форматов файлов и не подтверждение поддержки PDF.'))
                    ->validationMessages([
                        'in' => __('Выберите задачи из списка.'),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Placeholder::make('capability_compatibility')
                    ->label(__('Проверка выбора'))
                    ->content(fn (Get $get, ?AiModelConfiguration $record): string => self::capabilityCompatibility($provider, $get, $record))
                    ->columnSpanFull(),
                Placeholder::make('pricing_source')
                    ->label(__('Стоимость'))
                    ->content(fn (Get $get, ?AiModelConfiguration $record): string => self::pricingSource($provider, $get('model_selection'), $record))
                    ->columnSpanFull(),
                TextInput::make('input_cost_per_million')
                    ->label(__('Входные данные'))
                    ->prefix('$')
                    ->suffix(__('за 1 млн токенов'))
                    ->helperText(__('Заполняется автоматически, если стоимость есть в каталоге.'))
                    ->inputMode('decimal')
                    ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): string => self::moneyState($state, $record, 'input'))
                    ->nullable()
                    ->regex('/^(0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/'),
                TextInput::make('output_cost_per_million')
                    ->label(__('Ответ модели'))
                    ->prefix('$')
                    ->suffix(__('за 1 млн токенов'))
                    ->helperText(__('Если стоимость неизвестна, она не считается нулевой — настройте её ниже.'))
                    ->inputMode('decimal')
                    ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): string => self::moneyState($state, $record, 'output'))
                    ->nullable()
                    ->regex('/^(0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/'),
                Toggle::make('is_enabled')
                    ->label(__('Модель включена'))
                    ->default(false),
                Section::make(__('Расширенные настройки стоимости и входных данных'))
                    ->description(__('Для каталожных моделей типы входа указаны выше. Для ручной модели отметьте только форматы, которые реально принимает выбранная модель.'))
                    ->collapsed()
                    ->schema([
                        Placeholder::make('provider_input_limit')
                            ->label(__('Ограничения адаптера провайдера'))
                            ->content(fn (): string => self::providerInputLimit($provider))
                            ->helperText(__('Это верхняя граница для ручной модели. Конкретная модель может поддерживать меньше — проверьте её документацию.'))
                            ->visible(fn (Get $get): bool => self::isCustomSelection($get('model_selection')))
                            ->columnSpanFull(),
                        TextInput::make('cache_read_input_cost_per_million')
                            ->label(__('Чтение из кеша'))
                            ->prefix('$')
                            ->suffix('/ '.__('за 1 млн токенов'))
                            ->inputMode('decimal')
                            ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): string => self::moneyState($state, $record, 'cache_read'))
                            ->nullable()
                            ->regex('/^(0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/'),
                        TextInput::make('cache_write_input_cost_per_million')
                            ->label(__('Запись в кеш'))
                            ->prefix('$')
                            ->suffix('/ '.__('за 1 млн токенов'))
                            ->inputMode('decimal')
                            ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): string => self::moneyState($state, $record, 'cache_write'))
                            ->nullable()
                            ->regex('/^(0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/'),
                        TextInput::make('reasoning_cost_per_million')
                            ->label(__('Дополнительное рассуждение'))
                            ->prefix('$')
                            ->suffix('/ '.__('за 1 млн токенов'))
                            ->inputMode('decimal')
                            ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): string => self::moneyState($state, $record, 'reasoning'))
                            ->nullable()
                            ->regex('/^(0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/'),
                        Toggle::make('fixed_request_cost_applicable')
                            ->label(__('Есть фиксированная стоимость запроса'))
                            ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): bool => $record === null
                                ? (bool) $state
                                : $record->getPricingSnapshot()->fixedRequestCostApplicable)
                            ->default(false),
                        TextInput::make('fixed_request_cost_minor_units')
                            ->label(__('Фиксированная стоимость запроса'))
                            ->prefix('$')
                            ->inputMode('decimal')
                            ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): string => self::moneyState($state, $record, 'fixed'))
                            ->nullable()
                            ->regex('/^(0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/'),
                        TextInput::make('unsupported_meters')
                            ->label(__('Другие списания'))
                            ->helperText(__('Перечислите через запятую то, что нельзя посчитать в этой настройке. Такую модель нельзя активировать до уточнения стоимости.'))
                            ->placeholder(__('например: дополнительная обработка изображений'))
                            ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): string => $record === null
                                ? (string) ($state ?? '')
                                : implode(', ', $record->getPricingSnapshot()->unsupportedMeters)),
                        CheckboxList::make('model_modalities')
                            ->label(__('Типы входных данных ручной модели'))
                            ->options(collect(AiModelModality::cases())->mapWithKeys(fn (AiModelModality $modality): array => [$modality->value => (string) (CrmLabel::enum($modality) ?? $modality->value)])->all())
                            ->formatStateUsing(fn (mixed $state, ?AiModelConfiguration $record): array => $record === null
                                ? (is_array($state) ? $state : [])
                                : array_values(array_intersect(
                                    $record->capabilities,
                                    array_map(fn (AiModelModality $modality): string => $modality->value, AiModelModality::cases()),
                                )))
                            ->visible(fn (Get $get): bool => self::isCustomSelection($get('model_selection')))
                            ->helperText(__('Для модели из каталога эти возможности определяются автоматически. Для ручной модели сначала проверьте документацию провайдера.'))
                            ->validationMessages([
                                'in' => __('Выберите тип входных данных из списка.'),
                            ])
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('display_name')->label(__('Название'))->sortable(),
                TextColumn::make('model_name')
                    ->label(__('Имя модели'))
                    ->formatStateUsing(function (string $state): string {
                        $provider = $this->getOwnerRecord();
                        if (! $provider instanceof AiProviderConfiguration) {
                            return $state;
                        }

                        $definition = AiModelCatalog::find($provider->provider_name, $state);

                        return $definition instanceof AiModelDefinition ? $definition->displayName : $state;
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('failover_priority')
                    ->label(__('Порядок'))
                    ->formatStateUsing(fn (mixed $state): string => self::failoverLabel((int) $state))
                    ->sortable(),
                TextColumn::make('lifecycle_status')
                    ->label(__('Состояние'))
                    ->formatStateUsing(fn ($state) => $state instanceof ModelLifecycleStatus ? CrmLabel::enum($state) : (string) $state),
                TextColumn::make('is_enabled')->label(__('Статус'))->formatStateUsing(fn ($state) => $state ? 'Включена' : 'Отключена'),
                TextColumn::make('pricing_snapshot')
                    ->label(__('Стоимость'))
                    ->state(function (AiModelConfiguration $record): string {
                        $pricing = $record->getPricingSnapshot();
                        $provider = $this->getOwnerRecord();

                        if ($provider instanceof AiProviderConfiguration
                            && AiModelCatalog::pricingIsStale(
                                $provider->provider_name,
                                $record->model_name,
                                $pricing,
                            )) {
                            return __('Стоимость модели обновилась');
                        }

                        if ($pricing->pricingSource === AiPricingSnapshot::SOURCE_UNKNOWN) {
                            return __('Стоимость не задана');
                        }

                        return '$'.AiMoney::displayDecimalFromRateUnits($pricing->inputRatePerMillionUnits())
                            .' / $'.AiMoney::displayDecimalFromRateUnits($pricing->outputRatePerMillionUnits());
                    }),
            ])
            ->filters([
                SelectFilter::make('is_enabled')
                    ->label(__('Статус'))
                    ->options([
                        '1' => __('Включённые'),
                        '0' => __('Отключённые'),
                    ]),
            ])
            ->emptyStateHeading(__('Моделей пока нет'))
            ->emptyStateDescription(__('Выберите одну или несколько моделей. Первая используется как основная, остальные — как резервные.'))
            ->headerActions([
                CreateAction::make()
                    ->label(__('Добавить модель'))
                    ->using(function (array $data): AiModelConfiguration {
                        $actor = Auth::user();
                        if (! $actor instanceof User) {
                            throw new \LogicException('Authenticated user required.');
                        }
                        /** @var AiProviderConfiguration $provider */
                        $provider = $this->getOwnerRecord();

                        return app(CreateModelConfiguration::class)->handle($actor, $provider, $data);
                    }),
            ])
            ->recordActions([
                Action::make('refresh_pricing')
                    ->label(__('Применить актуальную стоимость'))
                    ->color('warning')
                    ->visible(function (AiModelConfiguration $record): bool {
                        $provider = $this->getOwnerRecord();
                        if (! $provider instanceof AiProviderConfiguration) {
                            return false;
                        }

                        $definition = AiModelCatalog::find($provider->provider_name, $record->model_name);

                        return $definition !== null
                            && $definition->pricing !== null
                            && AiModelCatalog::pricingIsStale(
                                $provider->provider_name,
                                $record->model_name,
                                $record->getPricingSnapshot(),
                            );
                    })
                    ->requiresConfirmation()
                    ->action(function (
                        AiModelConfiguration $record,
                        CreateAndActivateModelRelease $releaseAction,
                    ): void {
                        $actor = Auth::user();
                        if (! $actor instanceof User) {
                            throw new \LogicException('Authenticated user required.');
                        }

                        $releaseAction->handle($actor, $record, [
                            'model_selection' => $record->model_name,
                            'is_enabled' => $record->is_enabled,
                        ]);

                        Notification::make()
                            ->title(__('Актуальная стоимость применена'))
                            ->success()
                            ->send();
                    }),
                Action::make('disable')
                    ->label(__('Отключить модель'))
                    ->icon(Heroicon::OutlinedPause)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading(__('Отключить модель?'))
                    ->modalDescription(__('Модель перестанет использоваться для новых запросов. Настройки, версии и история запусков сохранятся.'))
                    ->visible(fn (AiModelConfiguration $record): bool => $record->is_enabled)
                    ->action(fn (AiModelConfiguration $record): AiModelConfiguration => self::setEnabled($record, false)),
                Action::make('enable')
                    ->label(__('Включить модель'))
                    ->icon(Heroicon::OutlinedPlay)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading(__('Включить модель?'))
                    ->modalDescription(__('Модель снова сможет использоваться для новых запросов. Настройки, версии и история запусков сохранятся.'))
                    ->visible(fn (AiModelConfiguration $record): bool => ! $record->is_enabled)
                    ->action(fn (AiModelConfiguration $record): AiModelConfiguration => self::setEnabled($record, true)),
                EditAction::make()
                    ->using(function (AiModelConfiguration $record, array $data): AiModelConfiguration {
                        $actor = Auth::user();
                        if (! $actor instanceof User) {
                            throw new \LogicException('Authenticated user required.');
                        }

                        app(CreateAndActivateModelRelease::class)->handle($actor, $record, $data);

                        return $record->fresh() ?? $record;
                    }),
            ]);
    }

    private static function setEnabled(AiModelConfiguration $record, bool $enabled): AiModelConfiguration
    {
        $actor = Auth::user();
        if (! $actor instanceof User) {
            throw new \LogicException('Authenticated user required.');
        }

        return app(SetAiModelEnabled::class)->handle($actor, $record, $enabled);
    }

    /** @return array<int, string> */
    private static function failoverOptions(?int $currentPriority = null): array
    {
        $priorities = range(1, 10);
        if ($currentPriority !== null && $currentPriority > 10) {
            $priorities[] = $currentPriority;
        }

        return array_combine($priorities, array_map(
            static fn (int $priority): string => self::failoverLabel($priority),
            $priorities,
        ));
    }

    private static function failoverLabel(int $priority): string
    {
        return $priority === 1
            ? __('1 — Основная')
            : __('Резервная :number', ['number' => $priority - 1]);
    }

    /** @return array<string, string> */
    private static function capabilityOptions(): array
    {
        return collect(AiCapability::cases())
            ->mapWithKeys(fn (AiCapability $capability): array => [$capability->value => (string) (CrmLabel::enum($capability) ?? $capability->value)])
            ->all();
    }

    private static function isCustomSelection(mixed $selection): bool
    {
        return $selection === AiModelCatalog::CUSTOM_MODEL || $selection === null || $selection === '';
    }

    private static function definition(
        AiProviderConfiguration $provider,
        mixed $selection,
        ?AiModelConfiguration $record = null,
    ): ?AiModelDefinition {
        try {
            $definition = app(AiModelDiscoveryService::class)->definitionFor($provider, $selection);
            if ($definition !== null) {
                return $definition;
            }
        } catch (\InvalidArgumentException) {
        }

        return self::persistedDefinition($provider, $selection, $record);
    }

    /** @return list<AiModelDefinition> */
    private static function discoveredDefinitions(
        AiProviderConfiguration $provider,
        ?AiModelConfiguration $record = null,
    ): array {
        try {
            $definitions = app(AiModelDiscoveryService::class)->definitionsFor($provider);
        } catch (\Throwable) {
            $definitions = [];
        }

        $persisted = self::persistedDefinition($provider, $record?->model_name, $record);
        if ($persisted !== null && ! collect($definitions)->contains(
            static fn (AiModelDefinition $definition): bool => $definition->modelName === $persisted->modelName,
        )) {
            $definitions[] = $persisted;
        }

        return $definitions;
    }

    private static function selection(
        AiProviderConfiguration $provider,
        string $model,
        ?AiModelConfiguration $record = null,
    ): string {
        return self::definition($provider, $model, $record) instanceof AiModelDefinition
            ? $model
            : AiModelCatalog::CUSTOM_MODEL;
    }

    private static function supportedInputs(
        AiProviderConfiguration $provider,
        mixed $selection,
        ?AiModelConfiguration $record,
    ): string {
        $definition = self::definition($provider, $selection, $record);
        if ($definition === null && $record !== null) {
            $definition = AiModelCatalog::find($provider->provider_name, $record->model_name);
        }

        if ($definition === null) {
            return __('Ручная модель: поддержка входных данных не подтверждена. Проверьте документацию провайдера и укажите форматы в дополнительных настройках.');
        }

        $modalities = array_map(
            static fn (AiModelModality $modality): string => $modality->value,
            $definition->modalities,
        );

        return __('Текст: :text · Изображения: :images · PDF/документы: :documents', [
            'text' => in_array('text_generation', $definition->supportedCapabilities, true) ? __('есть') : __('нет'),
            'images' => in_array(AiModelModality::ImageInput->value, $modalities, true) ? __('есть') : __('нет'),
            'documents' => in_array(AiModelModality::DocumentInput->value, $modalities, true) ? __('есть') : __('нет'),
        ]);
    }

    private static function capabilityCompatibility(
        AiProviderConfiguration $provider,
        Get $get,
        ?AiModelConfiguration $record,
    ): string {
        $definition = self::definition($provider, $get('model_selection'), $record);
        if ($definition === null) {
            return __('Для ручной модели задачи не подтверждают поддержку файлов. Сначала укажите реальные типы входных данных в дополнительных настройках.');
        }

        $selectedCapabilities = (array) $get('capabilities');
        $modalities = array_map(
            static fn (AiModelModality $modality): string => $modality->value,
            $definition->modalities,
        );
        $warnings = [];

        if (in_array(AiCapability::ClinicalDocumentExtraction->value, $selectedCapabilities, true)
            && ! in_array(AiModelModality::DocumentInput->value, $modalities, true)) {
            $warnings[] = __('Извлечение клинических документов выбрано, но эта модель не принимает PDF/документы напрямую.');
        }

        if (in_array(AiCapability::PostureAnalysis->value, $selectedCapabilities, true)
            && ! in_array(AiModelModality::ImageInput->value, $modalities, true)) {
            $warnings[] = __('Анализ фото выбран, но эта модель не принимает изображения напрямую.');
        }

        return $warnings === []
            ? __('Выбор задач не расширяет список входных форматов модели. Для этой модели несовместимость с выбранными задачами не обнаружена.')
            : implode(' ', $warnings).' '.__('Выберите модель с нужной поддержкой входных данных.');
    }

    private static function providerInputLimit(AiProviderConfiguration $provider): string
    {
        $modalities = AiProviderCatalog::modalities($provider->provider_name);
        $labels = [];

        if (in_array(AiModelModality::ImageInput->value, $modalities, true)) {
            $labels[] = __('изображения');
        }

        if (in_array(AiModelModality::DocumentInput->value, $modalities, true)) {
            $labels[] = __('PDF/документы');
        }

        return $labels === []
            ? __('Только текстовые входы.')
            : __('Текст и :modalities.', ['modalities' => implode(', ', $labels)]);
    }

    private static function pricingSource(
        AiProviderConfiguration $provider,
        mixed $selection,
        ?AiModelConfiguration $record,
    ): string {
        $definition = self::definition($provider, $selection, $record);
        if ($record !== null
            && AiModelCatalog::pricingIsStale(
                $provider->provider_name,
                $record->model_name,
                $record->getPricingSnapshot(),
            )) {
            return __('Стоимость модели обновилась. Примените актуальный тариф.');
        }

        if ($definition !== null) {
            return AiModelCatalog::pricingText($definition->pricing);
        }

        if ($record !== null) {
            $pricing = $record->getPricingSnapshot();

            return match ($pricing->pricingSource) {
                AiPricingSnapshot::SOURCE_CATALOG => __('Стоимость загружена из каталога'),
                AiPricingSnapshot::SOURCE_MANUAL => __('Стоимость задана вручную'),
                default => __('Стоимость не задана'),
            };
        }

        return __('Стоимость не задана');
    }

    private static function persistedDefinition(
        AiProviderConfiguration $provider,
        mixed $selection,
        ?AiModelConfiguration $record,
    ): ?AiModelDefinition {
        if (! $record instanceof AiModelConfiguration
            || ! is_string($selection)
            || trim($selection) === ''
            || trim($selection) !== $record->model_name) {
            return null;
        }

        $pricing = $record->getPricingSnapshot();
        if ($pricing->pricingSource !== AiPricingSnapshot::SOURCE_CATALOG
            || ! AiModelCatalog::isImmutableDiscoveredPricing($provider->provider_name, $pricing)
            || AiModelCatalog::find($provider->provider_name, $record->model_name) !== null) {
            return null;
        }

        $modalities = array_values(array_intersect(
            $record->capabilities,
            array_map(
                static fn (AiModelModality $modality): string => $modality->value,
                AiModelModality::cases(),
            ),
        ));

        return AiModelDefinition::fromArray([
            'provider' => $provider->provider_name,
            'model' => $record->model_name,
            'display_name' => $record->display_name,
            'family' => __('Сохранённая модель'),
            'summary' => __('Модель сохранена из подключённого каталога; её текущая запись провайдера временно недоступна.'),
            'positioning' => __('Ранее обнаруженная'),
            'supported_capabilities' => ['text_generation'],
            'modalities' => $modalities,
            'pricing' => $pricing->toArray(),
            'lifecycle' => 'active',
            'catalog_source' => $pricing->catalogSource,
            'pricing_as_of' => $pricing->catalogPricingAsOf,
        ]);
    }

    private static function fillCatalogPricing(Set $set, AiModelDefinition $definition): void
    {
        $pricing = $definition->pricing;
        if ($pricing === null) {
            return;
        }

        $set('input_cost_per_million', AiMoney::displayDecimalFromRateUnits($pricing->inputRatePerMillionUnits()));
        $set('output_cost_per_million', AiMoney::displayDecimalFromRateUnits($pricing->outputRatePerMillionUnits()));
        $set('cache_read_input_cost_per_million', self::decimalOrNull($pricing->cacheReadRatePerMillionUnits()));
        $set('cache_write_input_cost_per_million', self::decimalOrNull($pricing->cacheWriteRatePerMillionUnits()));
        $set('reasoning_cost_per_million', self::decimalOrNull($pricing->reasoningRatePerMillionUnits()));
        $set('fixed_request_cost_applicable', $pricing->fixedRequestCostApplicable);
        $set('fixed_request_cost_minor_units', self::decimalOrNull($pricing->fixedRequestRateUnits()));
        $set('unsupported_meters', implode(', ', $pricing->unsupportedMeters));
    }

    private static function clearPricingFields(Set $set): void
    {
        foreach ([
            'input_cost_per_million',
            'output_cost_per_million',
            'cache_read_input_cost_per_million',
            'cache_write_input_cost_per_million',
            'reasoning_cost_per_million',
            'fixed_request_cost_minor_units',
            'unsupported_meters',
        ] as $field) {
            $set($field, null);
        }

        $set('fixed_request_cost_applicable', false);
    }

    private static function clearCatalogPricing(Set $set): void
    {
        foreach ([
            'model_name',
            'input_cost_per_million',
            'output_cost_per_million',
            'cache_read_input_cost_per_million',
            'cache_write_input_cost_per_million',
            'reasoning_cost_per_million',
            'fixed_request_cost_minor_units',
            'unsupported_meters',
        ] as $field) {
            $set($field, null);
        }

        $set('fixed_request_cost_applicable', false);
        $set('model_modalities', []);
    }

    private static function decimalOrNull(?int $rateUnits): ?string
    {
        return $rateUnits === null ? null : AiMoney::displayDecimalFromRateUnits($rateUnits);
    }

    private static function moneyState(mixed $state, ?AiModelConfiguration $record, string $field): string
    {
        if ($record !== null) {
            $pricing = $record->getPricingSnapshot();
            if ($pricing->pricingSource === AiPricingSnapshot::SOURCE_UNKNOWN) {
                return '';
            }

            $rateUnits = match ($field) {
                'input' => $pricing->inputRatePerMillionUnits(),
                'output' => $pricing->outputRatePerMillionUnits(),
                'cache_read' => $pricing->cacheReadRatePerMillionUnits(),
                'cache_write' => $pricing->cacheWriteRatePerMillionUnits(),
                'reasoning' => $pricing->reasoningRatePerMillionUnits(),
                'fixed' => $pricing->fixedRequestRateUnits(),
                default => null,
            };

            return self::decimalOrNull($rateUnits) ?? '';
        }

        return $state === null || $state === '' ? '' : (string) $state;
    }
}
