<?php

namespace App\Filament\Pages;

use App\Filament\Support\FormValidationFeedback;
use App\Filament\Support\LocalizedPage;
use App\Models\User;
use App\Modules\MedicalProfiles\Domain\Models\MedicalComplaintDefinition;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Sessions\Application\ApplyMedicalCauseToTests;
use App\Modules\Sessions\Application\ImportMedicalClinicalCatalogCsv;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalStage1BCatalogPreset;
use App\Modules\Sessions\Application\MergeMedicalCauses;
use App\Modules\Sessions\Application\SaveMedicalClinicalCatalog;
use App\Modules\Sessions\Domain\Enums\MedicalTestType;
use App\Modules\Sessions\Domain\Models\MedicalCauseDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestValue;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;
use UnitEnum;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** @property-read Schema $form */
final class MedicalClinicalCatalogConfiguration extends LocalizedPage
{
    protected static ?string $title = 'Клинические тесты и справочники';

    protected static ?string $navigationLabel = 'Клинические тесты и справочники';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Настройки';

    protected static ?int $navigationSort = 36;

    /** @var array<string, mixed>|null */
    public ?array $data = null;

    /** @var array<int|string, string> */
    public array $causeOptions = [];

    public ?string $selectedTestKey = null;

    public bool $showArchivedCauses = false;

    public bool $showArchivedProblemTags = false;

    /** @var array<string, string>|null */
    private static ?array $specializedSuggestionTestOptions = null;

    protected string $view = 'filament.pages.medical-clinical-catalog-configuration';

    public static function canAccess(): bool
    {
        $actor = Auth::user();
        if (! $actor instanceof User) {
            return false;
        }
        try {
            return app(OrganizationAuthorizer::class)->allows($actor, app(OrganizationContext::class)->organization(), OrganizationPermission::ManageSettings);
        } catch (LogicException) {
            return false;
        }
    }

    public function mount(): void
    {
        $this->refreshCatalog();
    }

    /** @param array<string, mixed>|null $draftState */
    private function refreshCatalog(?array $draftState = null): void
    {
        $organizationId = app(OrganizationContext::class)->id();
        $catalog = app(MedicalClinicalCatalog::class);
        $this->causeOptions = $catalog->allCauseOptions($organizationId);
        $tests = $catalog->catalogRows($organizationId)
            ->map(fn (MedicalTestDefinition $test): array => self::testFormState($test))
            ->all();
        $causes = MedicalCauseDefinition::query()
            ->where('organization_id', $organizationId)
            ->when(! $this->showArchivedCauses, static fn ($query) => $query->where('is_active', true))
            ->whereNull('merged_into_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (MedicalCauseDefinition $cause): array => [
                'id' => $cause->getKey(),
                'name' => $cause->name,
                'group_name' => $cause->group_name,
                'synonyms' => is_array($cause->synonyms) ? implode("\n", $cause->synonyms) : null,
                'tooltip' => $cause->tooltip,
                'moderation_status' => $cause->moderation_status,
                'is_active' => $cause->is_active,
                'sort_order' => $cause->sort_order,
            ])->all();
        $problemTags = MedicalProblemTag::query()
            ->where('organization_id', $organizationId)
            ->when(! $this->showArchivedProblemTags, static fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (MedicalProblemTag $tag): array => [
                'id' => $tag->getKey(),
                'name' => $tag->name,
                'group_name' => $tag->group_name,
                'is_global' => (bool) $tag->is_global,
                'direction_key' => $tag->direction_key,
                'is_active' => $tag->is_active,
                'sort_order' => $tag->sort_order,
            ])->all();
        $complaints = MedicalComplaintDefinition::query()
            ->where('organization_id', $organizationId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (MedicalComplaintDefinition $complaint): array => [
                'id' => $complaint->getKey(),
                'name' => $complaint->name,
                'group_name' => $complaint->group_name,
                'synonyms' => self::synonymsText($complaint),
                'is_active' => $complaint->is_active,
                'sort_order' => $complaint->sort_order,
            ])->all();
        $selected = collect($tests)->first(fn (array $test): bool => ($test['key'] ?? null) === $this->selectedTestKey);
        $selected ??= $tests[0] ?? null;
        $catalogState = $this->applyCatalogDraft([
            'tests' => $tests,
            'selected_test_key' => is_array($selected) ? (string) ($selected['key'] ?? '') : null,
            'selected_test' => $selected,
            'causes' => $causes,
            'problem_tags' => $problemTags,
            'complaints' => $complaints,
        ], $draftState);
        $this->selectedTestKey = filled($catalogState['selected_test_key'] ?? null)
            ? (string) $catalogState['selected_test_key']
            : null;
        $this->form->fill($catalogState);
    }

    public function toggleArchivedCauses(): void
    {
        abort_unless(self::canAccess(), 403);
        $draftState = $this->formStateForRefresh();
        $this->showArchivedCauses = ! $this->showArchivedCauses;
        $this->refreshCatalog($draftState);
    }

    public function toggleArchivedProblemTags(): void
    {
        abort_unless(self::canAccess(), 403);
        $draftState = $this->formStateForRefresh();
        $this->showArchivedProblemTags = ! $this->showArchivedProblemTags;
        $this->refreshCatalog($draftState);
    }

    /** @param array<string, mixed> $catalogState
     *  @param array<string, mixed>|null $draftState
     *  @return array<string, mixed>
     */
    private function applyCatalogDraft(array $catalogState, ?array $draftState): array
    {
        if ($draftState === null) {
            return $catalogState;
        }

        foreach (['tests', 'selected_test_key', 'selected_test', 'complaints'] as $key) {
            if (array_key_exists($key, $draftState)) {
                $catalogState[$key] = $draftState[$key];
            }
        }

        $catalogState['causes'] = self::mergeDirectoryRows(
            is_array($draftState['causes'] ?? null) ? $draftState['causes'] : [],
            is_array($catalogState['causes'] ?? null) ? $catalogState['causes'] : [],
            $this->showArchivedCauses,
        );
        $catalogState['problem_tags'] = self::mergeDirectoryRows(
            is_array($draftState['problem_tags'] ?? null) ? $draftState['problem_tags'] : [],
            is_array($catalogState['problem_tags'] ?? null) ? $catalogState['problem_tags'] : [],
            $this->showArchivedProblemTags,
        );

        return $catalogState;
    }

    /** @return array<string, mixed>|null */
    private function formStateForRefresh(): ?array
    {
        $rawState = $this->form->getRawState();
        $state = $rawState instanceof Arrayable ? $rawState->toArray() : $rawState;
        return is_array($state) ? $state : null;
    }

    /** @param array<int|string, mixed> $draftRows
     *  @param array<int|string, mixed> $currentRows
     *  @return list<array<string, mixed>>
     */
    private static function mergeDirectoryRows(array $draftRows, array $currentRows, bool $includeInactive): array
    {
        $draftById = [];
        $draftNewRows = [];
        $draftNewByKey = [];
        $draftNewByFingerprint = [];

        foreach ($draftRows as $key => $row) {
            if (! is_array($row)) {
                continue;
            }
            if (filled($row['id'] ?? null)) {
                $draftById[(string) $row['id']] = $row;
                continue;
            }

            $draftIndex = count($draftNewRows);
            $draftNewRows[] = $row;
            $draftNewByKey[(string) $key] = $draftIndex;
            $draftNewByFingerprint[self::directoryRowFingerprint($row)] ??= $draftIndex;
        }

        $result = [];
        $seenIds = [];
        $matchedNewRows = [];
        $currentNewIndex = 0;

        foreach ($currentRows as $key => $row) {
            if (! is_array($row)) {
                continue;
            }

            if (filled($row['id'] ?? null)) {
                $id = (string) $row['id'];
                $result[] = array_replace($row, $draftById[$id] ?? []);
                $seenIds[$id] = true;
                continue;
            }

            $fingerprint = self::directoryRowFingerprint($row);
            $draftIndex = $draftNewByKey[(string) $key]
                ?? $draftNewByFingerprint[$fingerprint]
                ?? (isset($draftNewRows[$currentNewIndex]) ? $currentNewIndex : null);
            $currentNewIndex++;
            if (is_int($draftIndex) && isset($draftNewRows[$draftIndex])) {
                $result[] = array_replace($row, $draftNewRows[$draftIndex]);
                $matchedNewRows[$draftIndex] = true;
            } else {
                $result[] = $row;
            }
        }

        foreach ($draftById as $id => $row) {
            if (isset($seenIds[$id])) {
                continue;
            }
            if ($includeInactive || (bool) ($row['is_active'] ?? true)) {
                $result[] = $row;
            }
        }

        foreach ($draftNewRows as $index => $row) {
            if (! isset($matchedNewRows[$index])) {
                $result[] = $row;
            }
        }

        return array_values($result);
    }

    /** @param array<string, mixed> $row */
    private static function directoryRowFingerprint(array $row): string
    {
        return json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: serialize($row);
    }

    public function form(Schema $schema): Schema
    {
        return $this->compactForm($schema);
    }

    private function compactForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->testCatalogSection(),
                ...$this->directorySections(),
            ])
            ->statePath('data');
    }

    private function testCatalogSection(): Section
    {
        return Section::make(__('Тесты'))
            ->description(__('Настройте список тестов и откройте одну карточку для подробной настройки строк, позиций, причин и правил. Одновременное редактирование всех карточек не требуется.'))
            ->schema([
                Placeholder::make('tests_empty')
                    ->label(__('Каталог пока пуст'))
                    ->content(__('Добавьте первый тест кнопкой «Добавить тест». После сохранения он станет доступен в новом медицинском сеансе.'))
                    ->visible(fn (Get $get): bool => ! is_array($get('tests')) || $get('tests') === [])
                    ->columnSpanFull(),
                Repeater::make('tests')
                    ->label(__('Список тестов'))
                    ->helperText(__('Выберите тест ниже, чтобы открыть его подробную настройку. Перемещайте карточки кнопками или перетаскиванием; числовой порядок вводить не нужно.'))
                    ->schema([
                        Hidden::make('key')->default(fn (): string => 'test_'.Str::lower(Str::random(12))),
                        TextInput::make('name')->label(__('Название теста'))->live(onBlur: true)->required()->maxLength(255),
                        TextInput::make('display_code')->label(__('Постоянный код'))->readOnly(),
                        TextInput::make('section')->label(__('Раздел'))->maxLength(255),
                        Select::make('test_type')
                            ->label(__('Тип клинической формы'))
                            ->options(fn (): array => app(MedicalClinicalCatalog::class)->testTypeOptions())
                            ->searchable()
                            ->nullable(),
                        Select::make('catalog_set')
                            ->label(__('Набор'))
                            ->options(fn (): array => app(MedicalClinicalCatalog::class)->catalogSetOptions())
                            ->searchable()
                            ->nullable(),
                        Toggle::make('default_in_session')
                            ->label(__('В наборе по умолчанию'))
                            ->visible(fn (Get $get): bool => ($get('catalog_set') ?? null) === 'main')
                            ->default(false),
                        Toggle::make('is_active')->label(__('Активен'))->default(true),
                        Hidden::make('sort_order')->dehydrated(true),
                        Hidden::make('values')->dehydrated(true),
                    ])
                    ->columns(2)
                    ->defaultItems(0)
                    ->reorderable()
                    ->reorderableWithButtons()
                    ->collapsible()
                    ->collapsed()
                    ->itemLabel(fn (array $state): string => self::testCatalogItemLabel($state))
                    ->addActionLabel(__('Добавить тест'))
                    ->columnSpanFull(),
                Select::make('selected_test_key')
                    ->label(__('Открыть тест для настройки'))
                    ->options(fn (Get $get): array => self::testEditorOptions($get('tests')))
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (?string $state): void {
                        $this->selectTest($state);
                    })
                    ->helperText(__('В карточке теста доступны строки, подтесты, допустимые значения, причины и правила.'))
                    ->visible(fn (Get $get): bool => self::testEditorOptions($get('tests')) !== [])
                    ->columnSpanFull(),
                Section::make(__('Настройка выбранного теста'))
                    ->description(__('Сохраняйте только подтверждённые медицинские значения. Пустая норма оставляет автоматический расчёт выключенным.'))
                    ->schema($this->selectedTestSchema())
                    ->visible(fn (Get $get): bool => filled($get('selected_test_key')))
                    ->collapsible()
                    ->collapsed(false)
                    ->columnSpanFull(),
            ])
            ->columnSpanFull();
    }

    /** @return list<Section> */
    private function directorySections(): array
    {
        return [
            Section::make(__('Причины нарушений'))
                ->description(__('Причины из этого списка доступны специалисту для ручной корректировки в медицинском сеансе после выявленного нарушения. Отключённые и скрытые причины сохраняются в истории.'))
                ->schema([
                    Placeholder::make('causes_empty')
                        ->label(__('Справочник пока пуст'))
                        ->content(__('Добавьте первую причину кнопкой «Добавить причину».'))
                        ->visible(fn (Get $get): bool => ! is_array($get('causes')) || $get('causes') === [])
                        ->columnSpanFull(),
                    Repeater::make('causes')
                        ->label(__('Причины нарушений'))
                        ->helperText(__('Синонимы используются для поиска. Статус «На модерации» не разрешает выбор в сеансе; «Скрыта» сохраняет историю.'))
                        ->schema([
                            Hidden::make('id')->dehydrated()->nullable(),
                            TextInput::make('name')->label(__('Название причины'))->live(onBlur: true)->required()->maxLength(255),
                            TextInput::make('group_name')->label(__('Группа'))->maxLength(255),
                            Textarea::make('synonyms')->label(__('Синонимы'))->rows(2)->placeholder(__('По одному синониму в строке'))->maxLength(4000),
                            Textarea::make('tooltip')->label(__('Подсказка'))->rows(2)->placeholder(__('Короткая подсказка для поиска специалистом'))->maxLength(4000),
                            Select::make('moderation_status')
                                ->label(__('Статус модерации'))
                                ->options([
                                    MedicalCauseDefinition::MODERATION_ACTIVE => __('Активна'),
                                    MedicalCauseDefinition::MODERATION_PENDING => __('На модерации'),
                                    MedicalCauseDefinition::MODERATION_HIDDEN => __('Скрыта'),
                                ])
                                ->default(MedicalCauseDefinition::MODERATION_ACTIVE),
                            Toggle::make('is_active')->label(__('Активна'))->default(true),
                            Hidden::make('sort_order')->dehydrated(true),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->reorderable()
                        ->reorderableWithButtons()
                        ->collapsible()
                        ->collapsed()
                        ->itemLabel(fn (array $state): string => self::catalogCauseItemLabel($state))
                        ->addActionLabel(__('Добавить причину'))
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
            Section::make(__('Категории проблем'))
                ->description(__('Категории используются для классификации жалоб и статистики боли. Они не заменяют свободный текст жалобы.'))
                ->schema([
                    Placeholder::make('problem_tags_empty')
                        ->label(__('Категории пока не настроены'))
                        ->content(__('Добавьте первую категорию кнопкой «Добавить категорию».'))
                        ->visible(fn (Get $get): bool => ! is_array($get('problem_tags')) || $get('problem_tags') === [])
                        ->columnSpanFull(),
                    Repeater::make('problem_tags')
                        ->label(__('Категории проблем'))
                        ->schema([
                            Hidden::make('id')->dehydrated()->nullable(),
                            TextInput::make('name')->label(__('Название категории'))->live(onBlur: true)->required()->maxLength(255),
                            TextInput::make('group_name')->label(__('Группа'))->maxLength(255),
                            Toggle::make('is_global')
                                ->label(__('Глобальный'))
                                ->helperText(__('Доступен во всех тестах специалиста.'))
                                ->default(false),
                            Select::make('direction_key')
                                ->label(__('Направление теста 35'))
                                ->options(MedicalStage1BCatalogPreset::violationDirections())
                                ->searchable()
                                ->nullable()
                                ->helperText(__('Оставьте пустым до сопоставления заказчиком.')),
                            Toggle::make('is_active')->label(__('Активна'))->default(true),
                            Hidden::make('sort_order')->dehydrated(true),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->reorderable()
                        ->reorderableWithButtons()
                        ->collapsible()
                        ->collapsed()
                        ->itemLabel(fn (array $state): string => self::catalogItemLabel($state['name'] ?? null, $state['is_active'] ?? true))
                        ->addActionLabel(__('Добавить категорию'))
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
            Section::make(__('Жалобы'))
                ->description(__('Это единый справочник для клиентской анкеты и карточки сеанса. Отключённые жалобы остаются читаемыми в истории.'))
                ->schema([
                    Placeholder::make('complaints_empty')
                        ->label(__('Справочник пока пуст'))
                        ->content(__('Добавьте первую жалобу кнопкой «Добавить жалобу».'))
                        ->visible(fn (Get $get): bool => ! is_array($get('complaints')) || $get('complaints') === [])
                        ->columnSpanFull(),
                    Repeater::make('complaints')
                        ->label(__('Жалобы'))
                        ->schema([
                            Hidden::make('id')->dehydrated()->nullable(),
                            TextInput::make('name')->label(__('Название жалобы'))->live(onBlur: true)->required()->maxLength(255),
                            TextInput::make('group_name')->label(__('Группа'))->maxLength(255),
                            Textarea::make('synonyms')->label(__('Синонимы'))->rows(2)->placeholder(__('По одному синониму в строке'))->maxLength(2000),
                            Toggle::make('is_active')->label(__('Активна'))->default(true),
                            Hidden::make('sort_order')->dehydrated(true),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->reorderable()
                        ->reorderableWithButtons()
                        ->collapsible()
                        ->collapsed()
                        ->itemLabel(fn (array $state): string => self::catalogItemLabel($state['name'] ?? null, $state['is_active'] ?? true))
                        ->addActionLabel(__('Добавить жалобу'))
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
        ];
    }

    /** @return list<Component> */
    private function selectedTestSchema(): array
    {
        $path = static fn (string $field): string => 'selected_test.'.$field;

        return [
            Hidden::make($path('key'))->dehydrated(true),
            TextInput::make($path('display_code'))
                ->label(__('Постоянный код'))
                ->helperText(__('Код закрепляется за тестом и не пересчитывается при перестановке. Для основного теста используйте О1, для специализированного С1.'))
                ->maxLength(32),
            Hidden::make($path('general_index_enabled'))->dehydrated(true),
            Hidden::make($path('record_mode'))->dehydrated(true),
            Hidden::make($path('entity_tor_options'))->dehydrated(true),
            Hidden::make($path('tag_source'))->dehydrated(true),
            Hidden::make($path('hypothesis_enabled'))->dehydrated(true),
            Hidden::make($path('staff_medication_note_enabled'))->dehydrated(true),
            TextInput::make($path('name'))->label(__('Название теста'))->required()->maxLength(255),
            TextInput::make($path('section'))->label(__('Раздел'))->maxLength(255),
            Select::make($path('test_type'))
                ->label(__('Тип клинической формы'))
                ->options(fn (): array => app(MedicalClinicalCatalog::class)->testTypeOptions())
                ->searchable()
                ->nullable(),
            Select::make($path('catalog_set'))
                ->label(__('Набор'))
                ->options(fn (): array => app(MedicalClinicalCatalog::class)->catalogSetOptions())
                ->searchable()
                ->nullable(),
            Select::make($path('cause_ids'))
                ->label(__('Разрешённые причины'))
                ->options(fn (): array => $this->causeOptions)
                ->multiple()
                ->searchable()
                ->helperText(__('Пустой список допустим, если причины ещё не настроены.')),
            Section::make(__('Настройки новых тестов'))
                ->description(__('Здесь указаны понятные условия, которые увидит специалист. Неполная настройка не включается в работе.'))
                ->schema([
                    Placeholder::make($path('c1_contract_status'))
                        ->label(__('Состояние настройки'))
                        ->content(fn (Get $get): string => self::c1ContractStatus(
                            (string) $get($path('key')),
                            [
                                'rows' => $get($path('rows')),
                                'tag_ids' => $get($path('tag_ids')),
                                'entity_location_options' => $get($path('entity_location_options')),
                                'entity_type_options' => $get($path('entity_type_options')),
                            ],
                        ))
                        ->columnSpanFull(),
                    TagsInput::make($path('entity_location_options'))
                        ->label(__('Места для записи сущности'))
                        ->placeholder(__('Добавьте место'))
                        ->helperText(__('Используйте утверждённые места: чакры 1–7 и тонкие тела.'))
                        ->visible(fn (Get $get): bool => $get($path('key')) === 'medical_test_033')
                        ->columnSpanFull(),
                    TagsInput::make($path('entity_type_options'))
                        ->label(__('Виды сущностей'))
                        ->placeholder(__('Добавьте вид'))
                        ->helperText(__('Этот внутренний справочник можно менять в CRM.'))
                        ->visible(fn (Get $get): bool => $get($path('key')) === 'medical_test_033')
                        ->columnSpanFull(),
                    Select::make($path('tag_ids'))
                        ->label(fn (Get $get): string => $get($path('key')) === 'medical_test_034'
                            ? __('Категории первого шейного позвонка')
                            : __('Связанные теги теста'))
                        ->options(fn (Get $get): array => self::testProblemTagOptions(
                            (string) $get($path('key')),
                            (array) $get($path('tag_ids')),
                        ))
                        ->multiple()
                        ->searchable()
                        ->helperText(fn (Get $get): string => $get($path('key')) === 'medical_test_034'
                            ? __('Выберите категории из существующего справочника.')
                            : __('Глобальные теги доступны автоматически; здесь задаются теги, связанные именно с этим тестом.'))
                        ->visible(fn (Get $get): bool => filled($get($path('key'))))
                        ->columnSpanFull(),
                    Placeholder::make($path('violation_directions_summary'))
                        ->label(__('Направления теста'))
                        ->content(__('Механические, висцеральные, психосоматика, биохимические, энергетические и информационные. Специалист отметит до и после сеанса и выберет одну или две гипотезы.'))
                        ->visible(fn (Get $get): bool => $get($path('key')) === 'medical_test_035')
                        ->columnSpanFull(),
                    Repeater::make($path('specialized_test_suggestions'))
                        ->label(__('Подсказки между тестами'))
                        ->helperText(__('Подсказка только показывает специалисту следующий тест по сохранённому условию. Тест не добавляется автоматически, не является диагнозом и не видна клиенту.'))
                        ->schema([
                            Hidden::make('key')->default(fn (): string => 'suggestion_'.Str::lower(Str::random(12))),
                            Toggle::make('enabled')->label(__('Включить подсказку'))->default(true),
                            Select::make('condition_type')
                                ->label(__('Условие'))
                                ->options(self::specializedSuggestionConditionOptions())
                                ->required()
                                ->live(),
                            Select::make('source_test_key')
                                ->label(__('Исходный тест'))
                                ->options(fn (): array => app(MedicalClinicalCatalog::class)->testKeyOptions(app(OrganizationContext::class)->id()))
                                ->searchable()
                                ->required()
                                ->live(),
                            Select::make('source_scope_key')
                                ->label(__('Область исходного теста'))
                                ->options(fn (Get $get): array => self::suggestionScopeOptions((string) $get('source_test_key')))
                                ->searchable()
                                ->nullable()
                                ->visible(fn (Get $get): bool => in_array($get('condition_type'), ['nested_tag', 'entity_records'], true)),
                            Select::make('direction_key')
                                ->label(__('Направление теста 35'))
                                ->options(MedicalStage1BCatalogPreset::violationDirections())
                                ->searchable()
                                ->nullable()
                                ->visible(fn (Get $get): bool => in_array($get('condition_type'), ['test_35_direction', 'test_35_direction_tag'], true)),
                            Select::make('tag_ids')
                                ->label(__('Теги условия'))
                                ->options(fn (): array => app(MedicalClinicalCatalog::class)->problemTagDirectoryOptions(app(OrganizationContext::class)->id()))
                                ->multiple()
                                ->searchable()
                                ->visible(fn (Get $get): bool => in_array($get('condition_type'), ['test_tag', 'nested_tag', 'test_35_direction_tag'], true))
                                ->helperText(__('Выбирайте только согласованные теги из справочника.')),
                            Select::make('violation_type_key')
                                ->label(__('Тип нарушения'))
                                ->options(['mechanical' => 'Механическое', 'informational' => 'Информационное'])
                                ->nullable()
                                ->visible(fn (Get $get): bool => $get('condition_type') === 'violation_type'),
                            Select::make('target_test_key')
                                ->label(__('Предлагать тест'))
                                ->options(fn (): array => app(MedicalClinicalCatalog::class)->testKeyOptions(app(OrganizationContext::class)->id()))
                                ->searchable()
                                ->required(),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->reorderable()
                        ->reorderableWithButtons()
                        ->collapsible()
                        ->collapsed()
                        ->itemLabel(fn (array $state): string => self::specializedSuggestionItemLabel($state))
                        ->addActionLabel(__('Добавить подсказку'))
                        ->visible(fn (Get $get): bool => $get($path('key')) === 'medical_test_035')
                        ->columnSpanFull(),
                    Placeholder::make($path('wave_categories_summary'))
                        ->label(__('Категории волнового теста'))
                        ->content(__('Доступны 23 категории с отметками «Да» или «Нет». Запись о препаратах остаётся внутренней и не создаёт назначения.'))
                        ->visible(fn (Get $get): bool => $get($path('key')) === 'medical_test_038')
                        ->columnSpanFull(),
                ])
                ->columns(2)
                ->collapsible()
                ->collapsed(false)
                ->visible(fn (Get $get): bool => in_array($get($path('key')), ['medical_test_033', 'medical_test_034', 'medical_test_035', 'medical_test_038'], true))
                ->columnSpanFull(),
            Toggle::make($path('default_in_session'))
                ->label(__('В наборе по умолчанию'))
                ->visible(fn (Get $get): bool => ($get($path('catalog_set')) ?? null) === 'main')
                ->default(false),
            Toggle::make($path('is_active'))->label(__('Активен'))->default(true),
            Hidden::make($path('sort_order'))->dehydrated(true),
            Section::make(__('Строки теста'))
                ->description(__('Строки описывают то, что специалист заполняет до и после сеанса.'))
                ->schema([
                    Repeater::make($path('rows'))
                        ->label(__('Строки'))
                        ->schema($this->catalogRowSchema('row'))
                        ->defaultItems(0)
                        ->reorderable()
                        ->reorderableWithButtons()
                        ->collapsible()
                        ->collapsed()
                        ->itemLabel(fn (array $state): string => self::catalogItemLabel($state['label'] ?? null, true))
                        ->addActionLabel(__('Добавить строку'))
                        ->columnSpanFull(),
                ])
                ->collapsible()
                ->collapsed()
                ->columnSpanFull(),
            Repeater::make($path('feelings'))
                ->label(__('Чувства и дополнительные находки'))
                ->schema($this->catalogRowSchema('feeling'))
                ->defaultItems(0)
                ->reorderable()
                ->reorderableWithButtons()
                ->collapsible()
                ->collapsed()
                ->addActionLabel(__('Добавить строку'))
                ->columnSpanFull(),
            Section::make(__('Подтесты'))
                ->description(__('Используйте подтесты, когда один номер содержит несколько самостоятельных частей, например 31.1, 31.2 и 31.3.'))
                ->schema([
                    Repeater::make($path('subtests'))
                        ->label(__('Подтесты'))
                        ->schema([
                            TextInput::make('key')->label(__('Обозначение подтеста'))->required()->maxLength(160),
                            TextInput::make('display_code')
                                ->label(__('Постоянный код подтеста'))
                                ->helperText(__('Например, С23.1. Код не меняется при перестановке.'))
                                ->maxLength(32),
                            TextInput::make('label')->label(__('Название подтеста'))->required()->maxLength(255),
                            Select::make('type')->label(__('Тип формы подтеста'))->options(fn (): array => app(MedicalClinicalCatalog::class)->testTypeOptions())->nullable()->searchable(),
                            Select::make('cause_ids')->label(__('Разрешённые причины'))->options(fn (): array => $this->causeOptions)->multiple()->searchable(),
                            Toggle::make('index_enabled')->label(__('Показывать индекс 0–3'))->default(true),
                            TagsInput::make('choices')->label(__('Допустимые варианты'))->placeholder(__('Добавьте вариант')),
                            TextInput::make('range.min')->label(__('Минимальное значение'))->numeric()->nullable(),
                            TextInput::make('range.max')->label(__('Максимальное значение'))->numeric()->nullable(),
                            Toggle::make('energy_enabled')->label(__('Показывать энергетическое значение'))->default(false),
                            TagsInput::make('method_options')->label(__('Допустимые методы'))->placeholder(__('Добавьте вариант метода')),
                            Repeater::make('rows')->label(__('Строки подтеста'))->schema($this->catalogRowSchema('subtest_row'))->defaultItems(0)->reorderable()->reorderableWithButtons()->collapsible()->collapsed()->addActionLabel(__('Добавить строку подтеста'))->columnSpanFull(),
                            Repeater::make('provoking_points')->label(__('Провоцирующие точки'))->schema($this->catalogRowSchema('provoking_point'))->defaultItems(0)->reorderable()->reorderableWithButtons()->collapsible()->collapsed()->addActionLabel(__('Добавить провоцирующую точку'))->columnSpanFull(),
                            Repeater::make('feelings')->label(__('Чувства и находки'))->schema($this->catalogRowSchema('feeling'))->defaultItems(0)->reorderable()->reorderableWithButtons()->collapsible()->collapsed()->addActionLabel(__('Добавить строку'))->columnSpanFull(),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->reorderable()
                        ->reorderableWithButtons()
                        ->collapsible()
                        ->collapsed()
                        ->itemLabel(fn (array $state): string => self::catalogItemLabel($state['label'] ?? $state['key'] ?? null, true))
                        ->addActionLabel(__('Добавить подтест'))
                        ->columnSpanFull(),
                    Select::make($path('default_subtests'))
                        ->label(__('Подтесты по умолчанию'))
                        ->options(fn (Get $get): array => self::subtestOptions($get($path('subtests'))))
                        ->multiple()
                        ->searchable()
                        ->helperText(__('Оставьте пустым, если по умолчанию добавляется весь тест.'))
                        ->columnSpanFull(),
                ])
                ->collapsible()
                ->collapsed()
                ->columnSpanFull(),
            Section::make(__('Правила и подсказки'))
                ->schema([
                    Hidden::make($path('rules.evaluation_enabled'))->dehydrated(true),
                    CheckboxList::make($path('rules.index_violation'))->label(__('Индексы, считающиеся нарушением'))->options([0 => '0 · норма', 1 => '1', 2 => '2', 3 => '3'])->columns(4),
                    Toggle::make($path('index_enabled'))->label(__('Показывать общий индекс 0–3'))->default(true),
                    TextInput::make($path('rules.energy_threshold'))->label(__('Порог энергетического показателя'))->numeric()->nullable(),
                    TextInput::make($path('rules.critical_energy_threshold'))
                        ->label(__('Критический порог энергетического показателя'))
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(1000)
                        ->nullable(),
                    TextInput::make($path('rules.critical_energy_warning'))
                        ->label(__('Текст критического предупреждения'))
                        ->maxLength(255)
                        ->nullable(),
                    Select::make($path('rules.normal_tor_direction'))->label(__('Нормальное направление тор-поля'))->options(['R' => 'Правая сторона', 'L' => 'Левая сторона'])->nullable(),
                    Toggle::make($path('rules.chakra_violation'))->label(__('Отмеченная чакра считается нарушением')),
                    Toggle::make($path('rules.broken_transition_count'))->label(__('Считать повторяющиеся переходы')),
                    Toggle::make($path('rules.ankle_sides'))->label(__('Для голеностопа указывать стороны')),
                    Toggle::make($path('rules.forward_bend_without_side'))->label(__('Для наклона поясницы не указывать сторону')),
                    TextInput::make($path('rules.myozonal_max_regions'))->label(__('Максимум зон миозонального теста'))->numeric()->minValue(1)->maxValue(6)->nullable(),
                    Toggle::make($path('rules.classification_enabled'))->label(__('Разрешить автоматическую классификацию'))->helperText(__('Оставьте выключенным, пока норма не подтверждена владельцем.')),
                    TagsInput::make($path('measurement_units'))->label(__('Единицы замера'))->placeholder(__('Добавьте единицу, например cm или degree')),
                    TagsInput::make($path('movement_phases'))->label(__('Фазы движения'))->placeholder(__('Добавьте фазу движения')),
                    TagsInput::make($path('priority_options'))->label(__('Варианты приоритета'))->placeholder(__('Добавьте вариант')),
                    TagsInput::make($path('movement_options'))->label(__('Движения провокации'))->placeholder(__('Добавьте вариант движения')),
                    TagsInput::make($path('tone_options'))->label(__('Варианты тонуса'))->placeholder(__('Добавьте вариант тонуса'))->live(),
                    Select::make($path('rules.hypotonia_criterion'))
                        ->label(__('Отдельное значение гипотонуса'))
                        ->options(fn (Get $get): array => self::toneCriterionOptions(
                            $get($path('tone_options')),
                            $get($path('rows')),
                            $get($path('subtests')),
                        ))
                        ->searchable()
                        ->live()
                        ->nullable()
                        ->helperText(__('Выбирайте только значение, которое методика отдельно подтверждает как гипотонус. Общие нарушения тонуса не подходят.'))
                        ->visible(fn (Get $get): bool => self::toneCriterionOptions(
                            $get($path('tone_options')),
                            $get($path('rows')),
                            $get($path('subtests')),
                        ) !== []),
                    TagsInput::make($path('finding_options'))->label(__('Варианты находки'))->placeholder(__('Добавьте вариант находки')),
                    TagsInput::make($path('answer_options'))->label(__('Варианты ответа'))->placeholder(__('Добавьте вариант ответа')),
                    TagsInput::make($path('violation_types'))->label(__('Типы нарушения'))->placeholder(__('Добавьте тип нарушения')),
                    Repeater::make($path('rules.allowed_sequences'))
                        ->label(__('Допустимые последовательности'))
                        ->schema([Select::make('values')->label(__('Варианты последовательности'))->options(['L' => 'Левая сторона', 'R' => 'Правая сторона'])->multiple()->required()])
                        ->defaultItems(0)
                        ->reorderable()
                        ->reorderableWithButtons()
                        ->addActionLabel(__('Добавить последовательность'))
                        ->columnSpanFull(),
                    Textarea::make($path('help_text'))->label(__('Подсказка для специалиста'))->rows(2)->maxLength(2000)->columnSpanFull(),
                    Textarea::make($path('safety_marker_text'))->label(__('Предупреждение по безопасности'))->rows(2)->maxLength(2000)->columnSpanFull(),
                    Textarea::make($path('knowledge.technique'))->label(__('Знания: техника выполнения'))->rows(3)->maxLength(10000)->helperText(__('Хранится в каталоге CRM, клиентам не показывается.'))->columnSpanFull(),
                    Textarea::make($path('knowledge.norms'))->label(__('Знания: нормы'))->rows(3)->maxLength(10000)->helperText(__('Не включает классификацию без подтверждённого правила.'))->columnSpanFull(),
                    Textarea::make($path('knowledge.interpretation'))->label(__('Знания: интерпретации'))->rows(3)->maxLength(10000)->helperText(__('ИИ на этапе 1 не запускается.'))->columnSpanFull(),
                ])
                ->columns(2)
                ->collapsible()
                ->collapsed()
                ->columnSpanFull(),
            Section::make(__('Предложение теста 30 по утверждённому правилу'))
                ->description(__('Правило остаётся выключенным, пока в CRM не подтверждены все условия. Оно только показывает предложение специалисту и не изменяет результаты сеанса.'))
                ->visible(fn (Get $get): bool => $get($path('key')) === 'medical_test_030')
                ->schema([
                    Placeholder::make($path('specialized_test_suggestion_status'))
                        ->label(__('Состояние правила'))
                        ->content(fn (Get $get): string => self::suggestionStatus($get($path('specialized_test_suggestion'))))
                        ->extraAttributes(['class' => 'text-gray-600'])
                        ->columnSpanFull(),
                    Toggle::make($path('specialized_test_suggestion.enabled'))
                        ->label(__('Показывать предложение специалисту'))
                        ->helperText(__('Включение доступно только для полного контракта с подтверждёнными источниками и обязательными областями.')),
                    Select::make($path('specialized_test_suggestion.energy_source_test_key'))
                        ->label(__('Источник низкого энергопотенциала'))
                        ->options(fn (): array => self::suggestionTestOptions([MedicalTestType::T12]))
                        ->searchable()
                        ->live()
                        ->nullable(),
                    Select::make($path('specialized_test_suggestion.energy_phase'))
                        ->label(__('Когда учитывать энергопотенциал'))
                        ->options(['before' => __('До сеанса'), 'after' => __('После сеанса')])
                        ->live()
                        ->nullable(),
                    TextInput::make($path('specialized_test_suggestion.energy_threshold'))
                        ->label(__('Порог низкого энергопотенциала'))
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(1000)
                        ->nullable(),
                    Select::make($path('specialized_test_suggestion.hypotonia_source_test_keys'))
                        ->label(__('Источники данных о гипотонусе'))
                        ->options(fn (): array => self::suggestionTestOptions([MedicalTestType::T1, MedicalTestType::T8]))
                        ->multiple()
                        ->searchable()
                        ->live()
                        ->nullable(),
                    Select::make($path('specialized_test_suggestion.hypotonia_required_row_keys'))
                        ->label(__('Обязательные области гипотонуса'))
                        ->options(fn (Get $get): array => self::suggestionRowOptions($get($path('specialized_test_suggestion.hypotonia_source_test_keys'))))
                        ->multiple()
                        ->searchable()
                        ->helperText(__('Выберите каждую область, указанную в подтверждённой методике. Без полного списка правило не включится.'))
                        ->nullable(),
                    Select::make($path('specialized_test_suggestion.hypotonia_phase'))
                        ->label(__('Когда учитывать данные о гипотонусе'))
                        ->options(['before' => __('До сеанса'), 'after' => __('После сеанса')])
                        ->live()
                        ->nullable(),
                    Select::make($path('specialized_test_suggestion.problem_tag_id'))
                        ->label(__('Категория жалобы'))
                        ->options(fn (): array => self::suggestionProblemTagOptions())
                        ->searchable()
                        ->live()
                        ->nullable()
                        ->helperText(__('Выберите существующую активную категорию из справочника.')),
                ])
                ->columns(2)
                ->collapsible()
                ->collapsed(false)
                ->columnSpanFull(),
            Repeater::make($path('values'))
                ->label(__('Допустимые значения'))
                ->helperText(__('Добавьте варианты, которые специалист сможет выбрать для этого теста.'))
                ->schema([
                    Hidden::make('key')->default(fn (): string => 'value_'.Str::lower(Str::random(12))),
                    TextInput::make('label')->label(__('Название значения'))->required()->maxLength(255),
                    Select::make('value_type')->label(__('Тип значения'))->options(fn (): array => app(MedicalClinicalCatalog::class)->valueTypeOptions())->nullable(),
                    Toggle::make('is_abnormal')->label(__('Считать нарушением')),
                    Toggle::make('is_active')->label(__('Активно'))->default(true),
                    Hidden::make('sort_order')->dehydrated(true),
                ])
                ->columns(2)
                ->defaultItems(0)
                ->reorderable()
                ->reorderableWithButtons()
                ->collapsible()
                ->collapsed()
                ->itemLabel(fn (array $state): string => self::catalogItemLabel($state['label'] ?? null, $state['is_active'] ?? true))
                ->addActionLabel(__('Добавить значение'))
                ->columnSpanFull(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function testEditorOptions(mixed $tests): array
    {
        if (! is_array($tests)) {
            return [];
        }

        $typeLabels = app(MedicalClinicalCatalog::class)->testTypeOptions();
        $options = [];
        foreach ($tests as $test) {
            if (! is_array($test) || ! filled($test['key'] ?? null)) {
                continue;
            }
            $label = trim((string) ($test['name'] ?? ''));
            if ($label === '') {
                $label = __('Новый тест');
            }
            if (filled($test['display_code'] ?? null)) {
                $label = trim((string) $test['display_code']).' · '.$label;
            }
            $type = trim((string) ($test['test_type'] ?? $test['type'] ?? ''));
            if ($type !== '' && isset($typeLabels[$type])) {
                $label .= ' · '.$typeLabels[$type];
            }
            $options[(string) $test['key']] = $label;
        }

        return $options;
    }

    /** @return array<string,string> */
    private static function specializedSuggestionConditionOptions(): array
    {
        return [
            'test_35_direction' => __('Отмечено направление теста 35'),
            'test_35_direction_tag' => __('Направление 35 и отмеченный тег'),
            'test_tag' => __('Отмечен тег в тесте'),
            'nested_tag' => __('Отмечен тег в строке или фазе'),
            'entity_records' => __('Сохранена запись сущности'),
            'violation_type' => __('Выбран тип нарушения'),
        ];
    }

    /** @param array<string, mixed> $state */
    private static function specializedSuggestionItemLabel(array $state): string
    {
        $condition = self::specializedSuggestionConditionOptions()[(string) ($state['condition_type'] ?? '')] ?? __('Новая подсказка');
        $direction = MedicalStage1BCatalogPreset::violationDirections()[(string) ($state['direction_key'] ?? '')] ?? null;
        $testOptions = self::$specializedSuggestionTestOptions ??= app(MedicalClinicalCatalog::class)->testKeyOptions(app(OrganizationContext::class)->id());
        $source = $testOptions[(string) ($state['source_test_key'] ?? '')] ?? null;
        $target = $testOptions[(string) ($state['target_test_key'] ?? '')] ?? null;
        $details = array_filter([
            $condition,
            filled($direction) ? __('Направление: :direction', ['direction' => $direction]) : null,
            filled($source) ? __('Исходный тест: :test', ['test' => $source]) : null,
            filled($target) ? __('Предлагать: :test', ['test' => $target]) : null,
        ]);

        return implode(' · ', $details);
    }

    /** @return array<string,string> */
    private static function suggestionScopeOptions(string $testKey): array
    {
        $options = ['' => __('Весь тест')];
        $test = MedicalTestDefinition::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('key', trim($testKey))
            ->first();
        if (! $test instanceof MedicalTestDefinition) {
            return $options;
        }
        $configuration = $test->catalogConfiguration();
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            $subtestKey = trim((string) ($subtest['key'] ?? ''));
            $subtestLabel = trim((string) ($subtest['label'] ?? $subtestKey));
            if ($subtestKey === '') {
                continue;
            }
            $options[$subtestKey] = $subtestKey.' · '.$subtestLabel;
            foreach (['rows', 'feelings', 'provoking_points'] as $field) {
                foreach (is_array($subtest[$field] ?? null) ? $subtest[$field] : [] as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $rowKey = trim((string) ($row['key'] ?? ''));
                    if ($rowKey !== '') {
                        $options[$rowKey] = $subtestKey.' · '.trim((string) ($row['label'] ?? $rowKey));
                    }
                }
            }
        }
        foreach (['rows', 'feelings'] as $field) {
            foreach (is_array($configuration[$field] ?? null) ? $configuration[$field] : [] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $rowKey = trim((string) ($row['key'] ?? ''));
                if ($rowKey !== '') {
                    $options[$rowKey] = trim((string) ($row['label'] ?? $rowKey));
                }
            }
        }

        return $options;
    }

    public function selectTest(?string $key): void
    {
        $state = $this->form->getState();
        $tests = $this->testsForSave($state, $this->editorKey($state));
        $selected = collect($tests)->first(fn (array $test): bool => ($test['key'] ?? null) === $key);
        $this->selectedTestKey = $key;
        $this->form->fill([
            ...$state,
            'tests' => $tests,
            'selected_test_key' => $key,
            'selected_test' => $selected,
        ]);
    }

    /** @param array<string, mixed> $state */
    private function editorKey(array $state): ?string
    {
        $selected = $state['selected_test'] ?? null;
        if (is_array($selected) && filled($selected['key'] ?? null)) {
            return (string) $selected['key'];
        }

        return $this->selectedTestKey;
    }

    /** @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    private function testsForSave(array $state, ?string $editorKey = null): array
    {
        $stored = is_array($this->data['tests'] ?? null) ? $this->data['tests'] : [];
        $submitted = is_array($state['tests'] ?? null) ? $state['tests'] : $stored;
        $storedByKey = [];
        foreach ($stored as $storedTest) {
            if (is_array($storedTest) && filled($storedTest['key'] ?? null)) {
                $storedByKey[(string) $storedTest['key']] = $storedTest;
            }
        }
        $submittedKeys = collect($submitted)
            ->filter(static fn (mixed $test): bool => is_array($test) && filled($test['key'] ?? null))
            ->map(static fn (array $test): string => (string) $test['key'])
            ->merge(array_keys($storedByKey))
            ->unique()
            ->values();
        $persistedDefinitions = MedicalTestDefinition::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->whereIn('key', $submittedKeys->all())
            ->with('values')
            ->get()
            ->keyBy('key');
        $byKey = [];
        foreach ($submitted as $test) {
            if (! is_array($test) || ! filled($test['key'] ?? null)) {
                continue;
            }
            $key = (string) $test['key'];
            if (blank($test['test_type'] ?? null) && (! is_array($test['values'] ?? null) || $test['values'] === [])) {
                $persisted = $persistedDefinitions->get($key);
                if ($persisted instanceof MedicalTestDefinition) {
                    $test['values'] = $persisted->values->map(static fn (MedicalTestValue $value): array => [
                        'key' => $value->key,
                        'label' => $value->label,
                        'value_type' => $value->value_type,
                        'is_abnormal' => (bool) $value->is_abnormal,
                        'is_active' => (bool) $value->is_active,
                        'sort_order' => $value->sort_order,
                    ])->all();
                }
            }
            $byKey[$key] = $this->mergeTestFormState($storedByKey[$key] ?? [], $test);
        }
        if ($editorKey !== null && $editorKey !== '' && is_array($state['selected_test'] ?? null)) {
            $byKey[$editorKey] = $this->mergeTestFormState($byKey[$editorKey] ?? [], $state['selected_test']);
        }

        return array_values($byKey);
    }

    /** @param array<string,mixed> $existing
     * @param array<string,mixed> $incoming
     * @return array<string,mixed>
     */
    private function mergeTestFormState(array $existing, array $incoming): array
    {
        $merged = array_replace_recursive($existing, $incoming);
        if (array_key_exists('specialized_test_suggestions', $incoming) && is_array($incoming['specialized_test_suggestions'])) {
            $merged['specialized_test_suggestions'] = array_values($incoming['specialized_test_suggestions']);
        }
        if (array_key_exists('tone_options', $incoming) && is_array($incoming['tone_options'])) {
            $merged['tone_options'] = array_values($incoming['tone_options']);
        }

        return $merged;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getFormContentComponent()]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('medical-clinical-catalog-form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')->label(__('Сохранить каталог'))->submit('save'),
                ]),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toggleArchivedCauses')
                ->label(fn (): string => $this->showArchivedCauses ? __('Скрыть отключённые причины') : __('Показать отключённые причины'))
                ->icon(fn (): string => $this->showArchivedCauses ? 'heroicon-o-eye-slash' : 'heroicon-o-archive-box')
                ->color('gray')
                ->authorize(fn (): bool => self::canAccess())
                ->action('toggleArchivedCauses'),
            Action::make('toggleArchivedProblemTags')
                ->label(fn (): string => $this->showArchivedProblemTags ? __('Скрыть отключённые категории') : __('Показать отключённые категории'))
                ->icon(fn (): string => $this->showArchivedProblemTags ? 'heroicon-o-eye-slash' : 'heroicon-o-archive-box')
                ->color('gray')
                ->authorize(fn (): bool => self::canAccess())
                ->action('toggleArchivedProblemTags'),
            Action::make('downloadProblemTagsTemplate')
                ->label(__('Скачать шаблон категорий'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->authorize(fn (): bool => self::canAccess())
                ->action(function (): StreamedResponse {
                    $content = "\xEF\xBB\xBFНазвание категории;Группа;Активна;Порядок;Направление;Глобальный;Привязки\n"
                        .'Пример заполнения;Пример группы;да;10;Механические;нет;1//|2//|34//'."\n";

                    return response()->streamDownload(
                        static function () use ($content): void {
                            echo $content;
                        },
                        'medical-cause-tags-import.csv',
                        ['Content-Type' => 'text/csv; charset=UTF-8'],
                    );
                }),
            Action::make('prepareStage1BCatalog')
                ->label(__('Подготовить каталог Stage 1B'))
                ->icon('heroicon-o-beaker')
                ->color('gray')
                ->authorize(fn (): bool => self::canAccess())
                ->requiresConfirmation()
                ->modalHeading(__('Подготовить каталог Stage 1B'))
                ->modalDescription(__('Будет добавлен исходный настраиваемый набор тестов. Тест 32 не используется. Существующие тесты, причины и история сохранятся.'))
                ->visible(fn (): bool => self::canAccess() && ! $this->hasStage1BTests())
                ->action(function (): void {
                    $actor = Auth::user();
                    if (! $actor instanceof User) {
                        abort(403);
                    }

                    $state = $this->form->getState();
                    $currentTests = $this->testsForSave($state, $this->selectedTestKey);
                    $currentByKey = [];
                    foreach ($currentTests as $test) {
                        if (filled($test['key'] ?? null)) {
                            $currentByKey[(string) $test['key']] = $test;
                        }
                    }
                    foreach (MedicalStage1BCatalogPreset::definitions() as $definition) {
                        $currentByKey[(string) $definition['key']] = $definition;
                    }

                    $currentCauses = is_array($state['causes'] ?? null) ? $state['causes'] : [];
                    $causeNames = collect($currentCauses)
                        ->filter('is_array')
                        ->map(static fn (array $cause): string => trim((string) ($cause['name'] ?? '')))
                        ->filter()
                        ->all();
                    foreach (MedicalStage1BCatalogPreset::c1CauseDirectory() as $cause) {
                        if (in_array($cause['name'], $causeNames, true)) {
                            continue;
                        }
                        $currentCauses[] = [
                            'id' => null,
                            ...$cause,
                            'synonyms' => null,
                            'tooltip' => null,
                            'moderation_status' => MedicalCauseDefinition::MODERATION_ACTIVE,
                            'is_active' => true,
                        ];
                    }
                    $currentTags = is_array($state['problem_tags'] ?? null) ? $state['problem_tags'] : [];
                    $tagNames = collect($currentTags)
                        ->filter('is_array')
                        ->map(static fn (array $tag): string => trim((string) ($tag['name'] ?? '')))
                        ->filter()
                        ->all();
                    foreach (MedicalStage1BCatalogPreset::c1ProblemTagDirectory() as $tag) {
                        if (in_array($tag['name'], $tagNames, true)) {
                            continue;
                        }
                        $currentTags[] = [
                            'id' => null,
                            ...$tag,
                            'is_active' => true,
                        ];
                    }

                    app(SaveMedicalClinicalCatalog::class)->handle(
                        $actor,
                        array_values($currentByKey),
                        $currentCauses,
                        $currentTags,
                        is_array($state['complaints'] ?? null) ? $state['complaints'] : [],
                    );
                    $this->mount();
                    Notification::make()->success()->title(__('Каталог Stage 1B подготовлен'))->send();
                }),
            Action::make('applyCauseToTests')
                ->label(__('Применить причину к…'))
                ->icon('heroicon-o-link')
                ->color('gray')
                ->authorize(fn (): bool => self::canAccess())
                ->form([
                    Select::make('cause_id')
                        ->label(__('Причина'))
                        ->options(fn (): array => $this->causeDirectoryOptions(onlySelectable: true))
                        ->searchable()
                        ->required(),
                    Select::make('test_ids')
                        ->label(__('Тесты'))
                        ->options(fn (): array => app(MedicalClinicalCatalog::class)->testOptions(app(OrganizationContext::class)->id()))
                        ->multiple()
                        ->searchable()
                        ->required()
                        ->helperText(__('Связь добавится к тестам на верхнем уровне. Для отдельной строки настройте причины в карточке теста.')),
                ])
                ->action(function (array $data): void {
                    $actor = Auth::user();
                    if (! $actor instanceof User) {
                        abort(403);
                    }

                    try {
                        app(ApplyMedicalCauseToTests::class)->handle(
                            $actor,
                            (int) ($data['cause_id'] ?? 0),
                            is_array($data['test_ids'] ?? null) ? $data['test_ids'] : [],
                        );
                        $this->mount();
                        Notification::make()->success()->title(__('Причина применена к выбранным тестам'))->send();
                    } catch (ValidationException $exception) {
                        $message = collect($exception->errors())->flatten()->first();
                        Notification::make()->danger()->title(is_string($message) ? $message : __('Не удалось применить причину.'))->send();
                    }
                }),
            Action::make('mergeCauses')
                ->label(__('Объединить причины'))
                ->icon('heroicon-o-arrows-pointing-in')
                ->color('gray')
                ->authorize(fn (): bool => self::canAccess())
                ->requiresConfirmation()
                ->modalHeading(__('Объединить причины'))
                ->modalDescription(__('Исторические связи будут перенесены на выбранную основную причину. Отменить объединение через интерфейс нельзя.'))
                ->form([
                    Select::make('source_id')
                        ->label(__('Причина для объединения'))
                        ->options(fn (): array => $this->causeDirectoryOptions())
                        ->searchable()
                        ->required(),
                    Select::make('target_id')
                        ->label(__('Сохранить как'))
                        ->options(fn (): array => $this->causeDirectoryOptions())
                        ->searchable()
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $actor = Auth::user();
                    if (! $actor instanceof User) {
                        abort(403);
                    }

                    try {
                        app(MergeMedicalCauses::class)->handle($actor, (int) ($data['source_id'] ?? 0), (int) ($data['target_id'] ?? 0));
                        $this->mount();
                        Notification::make()->success()->title(__('Причины объединены, история сохранена'))->send();
                    } catch (ValidationException $exception) {
                        $message = collect($exception->errors())->flatten()->first();
                        Notification::make()->danger()->title(is_string($message) ? $message : __('Не удалось объединить причины.'))->send();
                    }
                }),
            Action::make('importCsv')
                ->label(__('Импортировать CSV/XLSX'))
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->authorize(fn (): bool => self::canAccess())
                ->form([
                    Select::make('section')
                        ->label(__('Раздел каталога'))
                        ->options([
                            'tests' => __('Тесты и значения'),
                            'causes' => __('Причины нарушений'),
                            'problem_tags' => __('Категории проблем'),
                        ])
                        ->required(),
                    FileUpload::make('file')
                        ->label(__('CSV/XLSX-файл'))
                        ->helperText(__('Тесты: «Название теста», «Раздел», «Значение», «Нарушение», «Активен», «Порядок теста», «Порядок значения». Причины и категории: «Название», «Группа», «Активна», «Порядок», необязательно «Привязки», «Направление», «Глобальный». Пример привязки: 1//|2//|34//. Формат привязки: тест/подтест/строка. До 2 МБ.'))
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(2048)
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $actor = Auth::user();
                    $file = $data['file'] ?? null;
                    if (! $actor instanceof User || ! $file instanceof UploadedFile) {
                        abort(422);
                    }

                    try {
                        $rows = app(ImportMedicalClinicalCatalogCsv::class)->handle($actor, $file, (string) ($data['section'] ?? ''));
                        $this->mount();
                        Notification::make()->success()->title(__('Файл каталога импортирован'))->body(__('Импортировано строк: :count', ['count' => $rows]))->send();
                    } catch (ValidationException $exception) {
                        $message = collect($exception->errors())->flatten()->first();
                        Notification::make()->danger()->title(is_string($message) ? $message : __('Проверьте файл каталога.'))->send();
                    } catch (Throwable) {
                        Notification::make()->danger()->title(__('Файл каталога не удалось импортировать.'))->send();
                    }
                }),
        ];
    }

    public function save(): void
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        $state = $this->form->getState();
        try {
            app(SaveMedicalClinicalCatalog::class)->handle(
                $actor,
                self::withTestOrder($this->testsForSave($state, $this->editorKey($state))),
                self::withOrder(is_array($state['causes'] ?? null) ? $state['causes'] : []),
                self::withOrder(is_array($state['problem_tags'] ?? null) ? $state['problem_tags'] : []),
                self::withOrder(is_array($state['complaints'] ?? null) ? $state['complaints'] : []),
            );
        } catch (ValidationException $exception) {
            $aliases = [];
            foreach (array_keys($exception->errors()) as $field) {
                $prefix = 'tests.specialized_test_suggestion.';
                if (str_starts_with($field, $prefix)) {
                    $aliases[$field] = 'selected_test.specialized_test_suggestion.'.substr($field, strlen($prefix));
                }
                if (preg_match('/^tests\.medical_test_(033|034|035|038)\.(.+)$/', $field, $matches) === 1
                    && (string) ($state['selected_test']['key'] ?? $this->selectedTestKey) === 'medical_test_'.$matches[1]) {
                    $aliases[$field] = 'selected_test.'.$matches[2];
                }
            }
            $mapped = FormValidationFeedback::forForm($exception, aliases: $aliases);
            $this->form->fill($state);
            FormValidationFeedback::notifyValidation($mapped);
            throw $mapped;
        }
        $this->refreshCatalog();
        Notification::make()->success()->title(__('Каталог сохранён'))->send();
    }

    private function hasStage1BTests(): bool
    {
        $tests = is_array($this->data['tests'] ?? null) ? $this->data['tests'] : [];

        return collect($tests)->contains(static fn (mixed $test): bool => is_array($test) && filled($test['test_type'] ?? null));
    }

    /** @return list<Component> */
    private function catalogRowSchema(string $prefix): array
    {
        return [
            Hidden::make('key')->default(fn (): string => $prefix.'_'.Str::lower(Str::random(10))),
            Hidden::make('finding_enabled')->dehydrated(true),
            Hidden::make('answer_enabled')->dehydrated(true),
            Hidden::make('tag_selection_enabled')->dehydrated(true),
            TextInput::make('label')->label(__('Название строки'))->required()->maxLength(255),
            Select::make('side')
                ->label(__('Сторона'))
                ->options(['R' => 'Правая сторона', 'L' => 'Левая сторона'])
                ->nullable(),
            Select::make('input_mode')
                ->label(__('Способ ответа'))
                ->options([
                    'index' => __('Индекс'),
                    'tone' => __('Тонус'),
                    'traction' => __('Вытяжение'),
                    'finding' => __('Находка'),
                    'finding_list' => __('Список находок'),
                    'yesno' => __('Да или нет'),
                    'pain_point' => __('Болевая точка'),
                    'mobility' => __('Подвижность и угол'),
                    'visual' => __('Визуальное отклонение'),
                    'energy_chakra' => __('Энергетическая отметка'),
                    'measurement' => __('Замер: число, единица и фаза'),
                    'violation_type' => __('Тип нарушения'),
                ])
                ->nullable(),
            TagsInput::make('choices')
                ->label(__('Допустимые варианты'))
                ->placeholder(__('Добавьте вариант')),
            TagsInput::make('deviation_options')
                ->label(__('Варианты отклонения'))
                ->placeholder(__('Добавьте вариант')),
            TagsInput::make('unit_options')
                ->label(__('Единицы замера строки'))
                ->placeholder(__('Например, cm или degree')),
            TagsInput::make('phase_options')
                ->label(__('Фазы движения строки'))
                ->placeholder(__('Например, flexion или extension')),
            Toggle::make('angle_enabled')
                ->label(__('Показывать угол'))
                ->default(true),
            Toggle::make('index_enabled')->label(__('Показывать индекс 0–3'))->default(true),
            Select::make('cause_ids')
                ->label(__('Разрешённые причины'))
                ->options(fn (): array => $this->causeOptions)
                ->multiple()
                ->searchable()
                ->helperText(__('Пустой список допустим, если причины ещё не настроены.')),
            Hidden::make('sort_order')->dehydrated(true),
        ];
    }

    /** @return array<string, string> */
    private static function subtestOptions(mixed $subtests): array
    {
        if (! is_array($subtests)) {
            return [];
        }

        $options = [];
        foreach ($subtests as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            $key = trim((string) ($subtest['key'] ?? ''));
            $label = trim((string) ($subtest['label'] ?? ''));
            if ($key !== '' && $label !== '') {
                $code = trim((string) ($subtest['display_code'] ?? ''));
                $options[$key] = ($code !== '' ? $code.' · ' : '').$key.' · '.$label;
            }
        }

        return $options;
    }

    /** @return array<string, mixed> */
    private static function testFormState(MedicalTestDefinition $test): array
    {
        $configuration = $test->catalogConfiguration();
        $links = [];
        foreach ($test->causeLinks as $link) {
            $scope = $link->scope_key === null ? '__root' : (string) $link->scope_key;
            $links[$scope][] = (int) $link->medical_cause_definition_id;
        }

        $testType = $test->type();
        $defaultIndexEnabled = self::defaultIndexEnabled($testType);
        $rows = self::rowsForForm($configuration['rows'] ?? [], $links, $defaultIndexEnabled);
        $feelings = self::rowsForForm($configuration['feelings'] ?? [], $links, $defaultIndexEnabled);
        $subtests = [];
        foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
            if (! is_array($subtest)) {
                continue;
            }
            $key = trim((string) ($subtest['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $subtestType = MedicalTestType::tryFrom(strtoupper(trim((string) ($subtest['type'] ?? '')))) ?? $testType;
            $subtest['cause_ids'] = array_values(array_unique($links[$key] ?? []));
            $subtest['rows'] = self::rowsForForm($subtest['rows'] ?? [], $links, self::defaultIndexEnabled($subtestType));
            $subtest['feelings'] = self::rowsForForm($subtest['feelings'] ?? [], $links, self::defaultIndexEnabled($subtestType));
            $subtest['provoking_points'] = self::rowsForForm($subtest['provoking_points'] ?? [], $links, self::defaultIndexEnabled($subtestType));
            $subtests[] = $subtest;
        }

        $rules = is_array($configuration['rules'] ?? null) ? $configuration['rules'] : [];
        $allowedSequences = [];
        foreach (is_array($rules['allowed_sequences'] ?? null) ? $rules['allowed_sequences'] : [] as $sequence) {
            $values = is_array($sequence) && array_key_exists('values', $sequence) ? $sequence['values'] : $sequence;
            $allowedSequences[] = ['values' => is_array($values) ? array_values($values) : []];
        }
        $rules['allowed_sequences'] = $allowedSequences;

        return [
            'key' => $test->key,
            'display_code' => $test->display_code,
            'name' => $test->name,
            'section' => $test->section,
            'test_type' => $test->test_type,
            'catalog_set' => $test->catalog_set,
            'default_in_session' => (bool) $test->default_in_session,
            'is_active' => (bool) $test->is_active,
            'sort_order' => $test->sort_order,
            'cause_ids' => array_values(array_unique($links['__root'] ?? [])),
            'rows' => $rows,
            'feelings' => $feelings,
            'subtests' => $subtests,
            'index_enabled' => array_key_exists('index_enabled', $configuration) ? (bool) $configuration['index_enabled'] : true,
            'general_index_enabled' => array_key_exists('general_index_enabled', $configuration) ? (bool) $configuration['general_index_enabled'] : true,
            'record_mode' => $configuration['record_mode'] ?? null,
            'entity_tor_options' => is_array($configuration['entity_tor_options'] ?? null) ? $configuration['entity_tor_options'] : [],
            'tag_source' => $configuration['tag_source'] ?? null,
            'hypothesis_enabled' => (bool) ($configuration['hypothesis_enabled'] ?? false),
            'staff_medication_note_enabled' => (bool) ($configuration['staff_medication_note_enabled'] ?? false),
            'priority_options' => is_array($configuration['priority_options'] ?? null) ? array_values($configuration['priority_options']) : [],
            'movement_options' => is_array($configuration['movement_options'] ?? null) ? array_values($configuration['movement_options']) : [],
            'tone_options' => is_array($configuration['tone_options'] ?? null) ? array_values($configuration['tone_options']) : [],
            'finding_options' => is_array($configuration['finding_options'] ?? null) ? array_values($configuration['finding_options']) : [],
            'answer_options' => is_array($configuration['answer_options'] ?? null) ? array_values($configuration['answer_options']) : [],
            'measurement_units' => is_array($configuration['measurement_units'] ?? null) ? array_values($configuration['measurement_units']) : [],
            'movement_phases' => is_array($configuration['movement_phases'] ?? null) ? array_values($configuration['movement_phases']) : [],
            'violation_types' => is_array($configuration['violation_types'] ?? null) ? array_values($configuration['violation_types']) : [],
            'default_subtests' => is_array($configuration['default_subtests'] ?? null) ? array_values($configuration['default_subtests']) : [],
            'entity_location_options' => is_array($configuration['entity_location_options'] ?? null) ? array_values($configuration['entity_location_options']) : [],
            'entity_type_options' => is_array($configuration['entity_type_options'] ?? null) ? array_values($configuration['entity_type_options']) : [],
            'tag_ids' => self::firstCervicalTagIds($configuration),
            'tag_names' => is_array($configuration['tag_names'] ?? null) ? array_values($configuration['tag_names']) : [],
            'specialized_test_suggestions' => is_array($configuration['specialized_test_suggestions'] ?? null) ? array_values($configuration['specialized_test_suggestions']) : [],
            'rules' => $rules,
            'specialized_test_suggestion' => self::suggestionFormState($configuration['specialized_test_suggestion'] ?? null),
            'help_text' => $configuration['help_text'] ?? ($configuration['tooltip'] ?? null),
            'safety_marker_text' => $configuration['safety_marker_text'] ?? null,
            'knowledge' => [
                'technique' => $configuration['knowledge']['technique'] ?? null,
                'norms' => is_array($configuration['knowledge']['norms'] ?? null)
                    ? implode("\n", array_map('strval', $configuration['knowledge']['norms']))
                    : ($configuration['knowledge']['norms'] ?? null),
                'interpretation' => $configuration['knowledge']['interpretation'] ?? null,
            ],
            'values' => $test->values->map(static fn (MedicalTestValue $value): array => [
                'key' => $value->key,
                'label' => $value->label,
                'value_type' => $value->value_type,
                'is_abnormal' => (bool) $value->is_abnormal,
                'is_active' => (bool) $value->is_active,
                'sort_order' => $value->sort_order,
            ])->all(),
        ];
    }

    private static function c1ContractStatus(string $key, mixed $selectedTest): string
    {
        if (! is_array($selectedTest)) {
            return __('Выберите тест для просмотра настройки.');
        }

        $configuration = $selectedTest;
        $rows = is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [];
        $rowKeys = [];
        foreach ($rows as $row) {
            if (is_array($row) && filled($row['key'] ?? null)) {
                $rowKeys[] = (string) $row['key'];
            }
        }

        return match ($key) {
            'medical_test_033' => self::c1EntityStatus($configuration),
            'medical_test_034' => self::firstCervicalTagIds($configuration) !== []
                && MedicalProblemTag::query()
                    ->where('organization_id', app(OrganizationContext::class)->id())
                    ->whereIn('id', self::firstCervicalTagIds($configuration))
                    ->count() === count(MedicalStage1BCatalogPreset::firstCervicalTags())
                ? __('Готово: выбраны категории существующего справочника.')
                : __('Не готово: выберите все категории теста из справочника.'),
            'medical_test_035' => array_diff(array_keys(MedicalStage1BCatalogPreset::violationDirections()), $rowKeys) === []
                && count(array_intersect(array_keys(MedicalStage1BCatalogPreset::violationDirections()), $rowKeys)) === 6
                && count($rowKeys) === 6
                ? __('Готово: шесть направлений доступны до и после сеанса.')
                : __('Не готово: должны быть настроены шесть направлений.'),
            'medical_test_038' => array_diff(array_keys(MedicalStage1BCatalogPreset::waveCategories()), $rowKeys) === []
                && count(array_intersect(array_keys(MedicalStage1BCatalogPreset::waveCategories()), $rowKeys)) === 23
                && count($rowKeys) === 23
                ? __('Готово: 23 категории доступны с ответом «Да» или «Нет».')
                : __('Не готово: должны быть настроены все 23 категории.'),
            default => '',
        };
    }

    /** @param array<string,mixed> $configuration */
    private static function c1EntityStatus(array $configuration): string
    {
        $locations = is_array($configuration['entity_location_options'] ?? null) ? $configuration['entity_location_options'] : [];
        $types = is_array($configuration['entity_type_options'] ?? null) ? $configuration['entity_type_options'] : [];

        $expectedLocations = [
            'Чакра 1',
            'Чакра 2',
            'Чакра 3',
            'Чакра 4',
            'Чакра 5',
            'Чакра 6',
            'Чакра 7',
            'Тонкие тела',
        ];

        return array_diff($expectedLocations, $locations) === [] && $types !== []
            ? __('Готово: места и виды сущностей доступны специалисту.')
            : __('Не готово: добавьте места и хотя бы один вид сущности.');
    }

    /** @param array<string, mixed> $configuration
     * @return list<int>
     */
    private static function firstCervicalTagIds(array $configuration): array
    {
        $ids = is_array($configuration['tag_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('intval', $configuration['tag_ids']), static fn (int $id): bool => $id > 0)))
            : [];
        if ($ids !== []) {
            return $ids;
        }

        $names = is_array($configuration['tag_names'] ?? null)
            ? array_values(array_filter(array_map('strval', $configuration['tag_names'])))
            : [];
        if ($names === []) {
            return [];
        }

        return MedicalProblemTag::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->whereIn('name', $names)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /** @return array<string,string> */
    private static function c1ProblemTagOptions(): array
    {
        return MedicalProblemTag::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('is_active', true)
            ->where('group_name', 'Первый шейный позвонок')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->mapWithKeys(static fn (MedicalProblemTag $tag): array => [(int) $tag->getKey() => (string) $tag->name])
            ->all();
    }

    /** @param list<int>|array<int, mixed> $selectedIds */
    private static function testProblemTagOptions(string $testKey, array $selectedIds = []): array
    {
        if ($testKey === 'medical_test_034') {
            $selectedOptions = app(MedicalClinicalCatalog::class)->problemTagDirectoryOptions(
                app(OrganizationContext::class)->id(),
                $selectedIds,
            );

            return array_replace(
                self::c1ProblemTagOptions(),
                array_intersect_key($selectedOptions, array_flip(array_map('intval', $selectedIds))),
            );
        }

        return app(MedicalClinicalCatalog::class)->problemTagDirectoryOptions(
            app(OrganizationContext::class)->id(),
            $selectedIds,
        );
    }

    /** @param list<MedicalTestType> $types
     * @return array<string, string>
     */
    private static function suggestionTestOptions(array $types): array
    {
        return app(MedicalClinicalCatalog::class)->catalogRows(app(OrganizationContext::class)->id())
            ->filter(static fn (MedicalTestDefinition $test): bool => in_array($test->type(), $types, true))
            ->mapWithKeys(static fn (MedicalTestDefinition $test): array => [
                (string) $test->key => filled($test->section) ? $test->section.': '.$test->name : (string) $test->name,
            ])
            ->all();
    }

    /** @return array<string, string> */
    private static function suggestionRowOptions(mixed $sourceKeys): array
    {
        if (! is_array($sourceKeys)) {
            return [];
        }
        $sourceKeys = array_values(array_unique(array_filter(
            array_map(static fn (mixed $key): string => trim((string) $key), $sourceKeys),
            static fn (string $key): bool => $key !== '',
        )));
        if ($sourceKeys === []) {
            return [];
        }

        $tests = MedicalTestDefinition::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('is_active', true)
            ->whereIn('key', $sourceKeys)
            ->get()
            ->keyBy('key');
        $options = [];
        foreach ($sourceKeys as $sourceKey) {
            $test = $tests->get($sourceKey);
            if (! $test instanceof MedicalTestDefinition) {
                continue;
            }
            $configuration = $test->catalogConfiguration();
            foreach (is_array($configuration['rows'] ?? null) ? $configuration['rows'] : [] as $row) {
                if (! is_array($row) || trim((string) ($row['key'] ?? '')) === '') {
                    continue;
                }
                $rowKey = trim((string) $row['key']);
                $label = trim((string) ($row['label'] ?? $row['name'] ?? $rowKey));
                $options[$sourceKey.'|'.$rowKey] = $test->name.' · '.$label;
            }
            foreach (is_array($configuration['subtests'] ?? null) ? $configuration['subtests'] : [] as $subtest) {
                if (! is_array($subtest)) {
                    continue;
                }
                $subtestKey = trim((string) ($subtest['key'] ?? ''));
                $subtestLabel = trim((string) ($subtest['label'] ?? $subtestKey));
                if ($subtestKey === '') {
                    continue;
                }
                foreach (['rows', 'provoking_points'] as $rowGroup) {
                    foreach (is_array($subtest[$rowGroup] ?? null) ? $subtest[$rowGroup] : [] as $row) {
                        if (! is_array($row) || trim((string) ($row['key'] ?? '')) === '') {
                            continue;
                        }
                        $rowKey = trim((string) $row['key']);
                        $label = trim((string) ($row['label'] ?? $row['name'] ?? $rowKey));
                        $options[$sourceKey.'|'.$subtestKey.'.'.$rowKey] = $test->name.' · '.$subtestLabel.' · '.$label;
                    }
                }
            }
        }

        return $options;
    }

    private static function suggestionStatus(mixed $value): string
    {
        $value = is_array($value) ? $value : [];
        $missing = [];
        if (! filled($value['energy_source_test_key'] ?? null)) {
            $missing[] = 'источник низкого энергопотенциала';
        }
        if (! in_array($value['energy_phase'] ?? null, ['before', 'after'], true)) {
            $missing[] = 'фаза энергопотенциала';
        }
        if (! is_numeric($value['energy_threshold'] ?? null)) {
            $missing[] = 'порог низкого энергопотенциала';
        }
        $sourceKeys = is_array($value['hypotonia_source_test_keys'] ?? null)
            ? array_values(array_filter($value['hypotonia_source_test_keys'], static fn (mixed $key): bool => is_string($key) && trim($key) !== ''))
            : [];
        if ($sourceKeys === []) {
            $missing[] = 'источник данных о гипотонусе';
        }
        if (! in_array($value['hypotonia_phase'] ?? null, ['before', 'after'], true)) {
            $missing[] = 'фаза гипотонуса';
        }
        $required = [];
        foreach (is_array($value['hypotonia_required_row_keys'] ?? null) ? $value['hypotonia_required_row_keys'] : [] as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            $parts = explode('|', trim($entry), 2);
            if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
                $required[trim($parts[0])][] = trim($parts[1]);
            }
        }
        foreach ($sourceKeys as $sourceKey) {
            if (($required[$sourceKey] ?? []) === []) {
                $missing[] = 'все обязательные области гипотонуса';
                break;
            }
        }
        if (! filled($value['problem_tag_id'] ?? null)) {
            $missing[] = 'категория жалобы';
        } elseif (! MedicalProblemTag::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->whereKey((int) $value['problem_tag_id'])
            ->where('is_active', true)
            ->exists()) {
            $missing[] = 'доступная категория жалобы';
        }

        $sourceDefinitions = MedicalTestDefinition::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('is_active', true)
            ->whereIn('key', $sourceKeys)
            ->get();
        if ($sourceDefinitions->count() !== count(array_unique($sourceKeys))) {
            $missing[] = 'доступные источники данных о гипотонусе';
        }
        foreach ($sourceDefinitions as $definition) {
            $configuration = $definition->catalogConfiguration();
            $rules = is_array($configuration['rules'] ?? null) ? $configuration['rules'] : [];
            $criterion = is_string($rules['hypotonia_criterion'] ?? null)
                ? mb_strtolower(trim($rules['hypotonia_criterion']), 'UTF-8')
                : '';
            $availableCriteria = self::toneCriterionOptions(
                $configuration['tone_options'] ?? null,
                $configuration['rows'] ?? null,
                $configuration['subtests'] ?? null,
            );
            $availableCriteria = array_map(static fn (string $value): string => mb_strtolower($value, 'UTF-8'), array_keys($availableCriteria));
            if ($criterion === '' || ! in_array($criterion, $availableCriteria, true)) {
                $missing[] = 'подтверждённое условие гипотонуса для «'.$definition->name.'»';
            }
        }

        if ($missing !== []) {
            $prefix = ($value['enabled'] ?? false) === true ? __('Нельзя включить.') : __('Пока выключено.');

            return $prefix.' '.__('Не хватает: :items.', ['items' => implode(', ', array_values(array_unique($missing)))]);
        }
        if (($value['enabled'] ?? false) !== true) {
            return __('Условия заполнены. Правило выключено и не будет показываться специалисту, пока его не включат.');
        }

        return __('Контракт заполнен. После сохранения сервер проверит соответствие источников, обязательных областей и сохранённых результатов методике.');
    }

    /** @return array<string, string> */
    private static function toneCriterionOptions(mixed $toneOptions, mixed $rows, mixed $subtests): array
    {
        $options = [];
        $add = static function (mixed $values) use (&$options): void {
            if (! is_array($values)) {
                return;
            }
            foreach ($values as $key => $label) {
                $value = is_int($key) ? trim((string) $label) : trim((string) $key);
                $display = self::toneCriterionLabel($value, is_int($key) ? (string) $label : (string) $label);
                if ($value !== '' && $display !== null && ! in_array($display, $options, true)) {
                    $options[$value] = $display;
                }
            }
        };
        $pending = [];
        foreach ([$rows, $subtests] as $items) {
            if (is_array($items)) {
                foreach ($items as $item) {
                    $pending[] = $item;
                }
            }
        }
        while ($pending !== []) {
            $item = array_pop($pending);
            if (! is_array($item)) {
                continue;
            }
            $add($item['tone_options'] ?? null);
            foreach (['rows', 'subtests'] as $group) {
                if (! is_array($item[$group] ?? null)) {
                    continue;
                }
                foreach ($item[$group] as $child) {
                    $pending[] = $child;
                }
            }
        }
        $add($toneOptions);

        return $options;
    }

    private static function toneCriterionLabel(string $value, string $label): ?string
    {
        return match (mb_strtolower($value, 'UTF-8')) {
            'normal', 'норма' => __('Норма'),
            'hypotone', 'гипотонус' => __('Гипотонус'),
            'hypertone', 'гипертонус' => __('Гипертонус'),
            'weakness', 'слабость' => __('Слабость'),
            default => trim($label) !== '' && trim($label) !== $value ? trim($label) : null,
        };
    }

    /** @return array<int, string> */
    private static function suggestionProblemTagOptions(): array
    {
        return MedicalProblemTag::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'group_name'])
            ->mapWithKeys(static fn (MedicalProblemTag $tag): array => [
                (int) $tag->getKey() => filled($tag->group_name) ? $tag->group_name.': '.$tag->name : (string) $tag->name,
            ])
            ->all();
    }

    /** @return array<string, mixed> */
    private static function suggestionFormState(mixed $value): array
    {
        $value = is_array($value) ? $value : [];

        return [
            'enabled' => (bool) ($value['enabled'] ?? false),
            'energy_source_test_key' => $value['energy_source_test_key'] ?? null,
            'energy_phase' => $value['energy_phase'] ?? null,
            'energy_threshold' => $value['energy_threshold'] ?? null,
            'hypotonia_source_test_keys' => is_array($value['hypotonia_source_test_keys'] ?? null)
                ? array_values($value['hypotonia_source_test_keys'])
                : [],
            'hypotonia_required_row_keys' => is_array($value['hypotonia_required_row_keys'] ?? null)
                ? array_values($value['hypotonia_required_row_keys'])
                : [],
            'hypotonia_phase' => $value['hypotonia_phase'] ?? null,
            'problem_tag_id' => $value['problem_tag_id'] ?? null,
        ];
    }

    /**
     * @param  array<string, list<int>>  $links
     * @return list<array<string, mixed>>
     */
    private static function rowsForForm(mixed $rawRows, array $links, bool $defaultIndexEnabled = true): array
    {
        if (! is_array($rawRows)) {
            return [];
        }

        $rows = [];
        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = trim((string) ($row['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $row['cause_ids'] = array_values(array_unique($links[$key] ?? []));
            if (! array_key_exists('index_enabled', $row)) {
                $row['index_enabled'] = $defaultIndexEnabled;
            }
            if (! array_key_exists('angle_enabled', $row)) {
                $row['angle_enabled'] = true;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private static function defaultIndexEnabled(?MedicalTestType $type): bool
    {
        return ! in_array($type, [MedicalTestType::T5, MedicalTestType::T11, MedicalTestType::T12], true);
    }

    private static function catalogItemLabel(mixed $value, mixed $isActive): string
    {
        $label = trim((string) $value);
        $label = $label !== '' ? $label : __('Новый элемент');

        return $label.' · '.((bool) $isActive ? __('Активен') : __('Отключён'));
    }

    /** @param array<string, mixed> $state */
    private static function testCatalogItemLabel(array $state): string
    {
        $label = trim((string) ($state['name'] ?? ''));
        $label = $label !== '' ? $label : __('Новый тест');
        if (filled($state['display_code'] ?? null)) {
            $label = trim((string) $state['display_code']).' · '.$label;
        }

        return $label.' · '.((bool) ($state['is_active'] ?? true) ? __('Активен') : __('Отключён'));
    }

    /** @return array<int, string> */
    private function causeDirectoryOptions(bool $onlySelectable = false): array
    {
        return MedicalCauseDefinition::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->whereNull('merged_into_id')
            ->when($onlySelectable, static fn ($query) => $query
                ->where('is_active', true)
                ->where('moderation_status', MedicalCauseDefinition::MODERATION_ACTIVE))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'group_name', 'moderation_status', 'is_active'])
            ->mapWithKeys(static function (MedicalCauseDefinition $cause): array {
                $label = filled($cause->group_name) ? $cause->group_name.': '.$cause->name : $cause->name;
                $status = match ($cause->moderation_status) {
                    MedicalCauseDefinition::MODERATION_PENDING => __('на модерации'),
                    MedicalCauseDefinition::MODERATION_HIDDEN => __('скрыта'),
                    default => $cause->is_active ? __('активна') : __('отключена'),
                };

                return [(int) $cause->getKey() => $label.' · '.$status];
            })
            ->all();
    }

    /** @param array<string, mixed> $state */
    private static function catalogCauseItemLabel(array $state): string
    {
        $label = trim((string) ($state['name'] ?? ''));
        $label = $label !== '' ? $label : __('Новая причина');
        $status = match ((string) ($state['moderation_status'] ?? MedicalCauseDefinition::MODERATION_ACTIVE)) {
            MedicalCauseDefinition::MODERATION_PENDING => __('на модерации'),
            MedicalCauseDefinition::MODERATION_HIDDEN => __('скрыта'),
            default => (bool) ($state['is_active'] ?? true) ? __('активна') : __('отключена'),
        };

        return $label.' · '.$status;
    }

    private static function synonymsText(MedicalComplaintDefinition $complaint): ?string
    {
        $synonyms = $complaint->getAttribute('synonyms');

        return is_array($synonyms) ? implode("\n", array_map('strval', $synonyms)) : null;
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @return list<mixed>
     */
    private static function withTestOrder(array $rows): array
    {
        return array_map(static function (mixed $row, int|string $index): mixed {
            if (! is_array($row)) {
                return $row;
            }

            $row['sort_order'] = $index;
            $row['values'] = self::withOrder(is_array($row['values'] ?? null) ? $row['values'] : []);
            $row['rows'] = self::withOrder(is_array($row['rows'] ?? null) ? $row['rows'] : []);
            $row['feelings'] = self::withOrder(is_array($row['feelings'] ?? null) ? $row['feelings'] : []);
            $subtests = is_array($row['subtests'] ?? null) ? array_values($row['subtests']) : [];
            $row['subtests'] = array_map(static function (mixed $subtest, int|string $subtestIndex): mixed {
                if (! is_array($subtest)) {
                    return $subtest;
                }

                $subtest['sort_order'] = $subtestIndex;
                $subtest['rows'] = self::withOrder(is_array($subtest['rows'] ?? null) ? $subtest['rows'] : []);
                $subtest['provoking_points'] = self::withOrder(is_array($subtest['provoking_points'] ?? null) ? $subtest['provoking_points'] : []);
                $subtest['feelings'] = self::withOrder(is_array($subtest['feelings'] ?? null) ? $subtest['feelings'] : []);

                return $subtest;
            }, $subtests, array_keys($subtests));

            return $row;
        }, $rows, array_keys($rows));
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @return list<mixed>
     */
    private static function withOrder(array $rows): array
    {
        return array_map(static function (mixed $row, int|string $index): mixed {
            if (is_array($row)) {
                $row['sort_order'] = $index;
            }

            return $row;
        }, $rows, array_keys($rows));
    }
}
