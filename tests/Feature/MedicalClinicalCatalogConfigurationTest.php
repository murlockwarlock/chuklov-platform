<?php

namespace Tests\Feature;

use App\Filament\Pages\MedicalClinicalCatalogConfiguration;
use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Models\User;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Sessions\Application\ImportMedicalClinicalCatalogCsv;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalStage1BCatalogPreset;
use App\Modules\Sessions\Application\SaveMedicalClinicalCatalog;
use App\Modules\Sessions\Domain\Enums\MedicalTestType;
use App\Modules\Sessions\Domain\Models\MedicalCauseDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestCauseLink;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestValue;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class MedicalClinicalCatalogConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_configure_tests_values_and_causes_and_session_options_use_them(): void
    {
        [$organization, $admin] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        Livewire::actingAs($admin)
            ->test(MedicalClinicalCatalogConfiguration::class)
            ->assertActionExists('importCsv')
            ->fillForm([
                'tests' => [[
                    'key' => 'synthetic_balance',
                    'name' => 'Синтетический баланс',
                    'section' => 'Синтетика',
                    'is_active' => true,
                    'sort_order' => 1,
                    'values' => [
                        ['key' => 'normal', 'label' => 'Норма', 'is_abnormal' => false, 'is_active' => true, 'sort_order' => 1],
                        ['key' => 'abnormal', 'label' => 'Отклонение', 'is_abnormal' => true, 'is_active' => true, 'sort_order' => 2],
                    ],
                ]],
                'causes' => [[
                    'name' => 'Синтетическая причина',
                    'group_name' => 'QA',
                    'is_active' => true,
                    'sort_order' => 1,
                ]],
                'problem_tags' => [[
                    'name' => 'Синтетическая категория',
                    'group_name' => 'QA',
                    'is_global' => true,
                    'direction_key' => 'mechanical',
                    'is_active' => true,
                    'sort_order' => 1,
                ]],
            ])
            ->call('save')
            ->assertNotified('Каталог сохранён');

        $test = MedicalTestDefinition::query()->where('organization_id', $organization->getKey())->sole();
        self::assertSame('Синтетический баланс', $test->name);
        self::assertSame(2, MedicalTestValue::query()->where('medical_test_definition_id', $test->getKey())->count());
        self::assertSame('Синтетическая причина', MedicalCauseDefinition::query()->where('organization_id', $organization->getKey())->sole()->name);
        $savedTag = MedicalProblemTag::query()->where('organization_id', $organization->getKey())->sole();
        self::assertSame('Синтетическая категория', $savedTag->name);
        self::assertTrue((bool) $savedTag->is_global);
        self::assertSame('mechanical', $savedTag->direction_key);

        $reloaded = Livewire::actingAs($admin)->test(MedicalClinicalCatalogConfiguration::class);
        $state = $reloaded->instance()->data;
        $tests = array_values(is_array($state['tests'] ?? null) ? $state['tests'] : []);
        $causes = array_values(is_array($state['causes'] ?? null) ? $state['causes'] : []);
        $problemTags = array_values(is_array($state['problem_tags'] ?? null) ? $state['problem_tags'] : []);
        self::assertSame('Синтетический баланс', $tests[0]['name'] ?? null);
        $values = array_values(is_array($tests[0]['values'] ?? null) ? $tests[0]['values'] : []);
        $abnormal = collect($values)->firstWhere('label', 'Отклонение');
        self::assertTrue((bool) ($abnormal['is_abnormal'] ?? false));
        self::assertSame('Синтетическая причина', $causes[0]['name'] ?? null);
        self::assertSame('Синтетическая категория', $problemTags[0]['name'] ?? null);
    }

    public function test_selected_test_suggestion_is_saved_when_catalog_form_is_submitted(): void
    {
        [$organization, $admin] = $this->fixture();
        $tag = MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Тонкий план',
            'group_name' => 'Первый шейный позвонок',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $problemTagState = [[
            'id' => $tag->getKey(),
            'name' => $tag->name,
            'group_name' => $tag->group_name,
            'is_active' => true,
            'sort_order' => $tag->sort_order,
        ]];
        foreach (MedicalStage1BCatalogPreset::c1ProblemTagDirectory() as $directoryTag) {
            if ($directoryTag['name'] === $tag->name) {
                continue;
            }
            $problemTagState[] = ['id' => null, ...$directoryTag, 'is_active' => true];
        }
        $definitions = MedicalStage1BCatalogPreset::definitions();
        $sourceDefinitionIndex = array_search('medical_test_006', array_column($definitions, 'key'), true);
        if (! is_int($sourceDefinitionIndex)) {
            self::fail('The source test is missing from the catalog preset.');
        }
        $definitions[$sourceDefinitionIndex]['configuration']['tone_options']['hypotone'] = 'Гипотонус';
        foreach ($definitions[$sourceDefinitionIndex]['configuration']['rows'] as $rowIndex => $row) {
            $definitions[$sourceDefinitionIndex]['configuration']['rows'][$rowIndex]['tone_options']['hypotone'] = 'Гипотонус';
        }
        $definitions[$sourceDefinitionIndex]['configuration']['rules']['hypotonia_criterion'] = 'hypotone';

        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            $definitions,
            [],
            $problemTagState,
            [],
        );
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)->test(MedicalClinicalCatalogConfiguration::class);
        $state = $component->instance()->data;
        $tests = array_values(is_array($state['tests'] ?? null) ? $state['tests'] : []);
        $source = collect($tests)->firstWhere('key', 'medical_test_006');
        $target = collect($tests)->firstWhere('key', 'medical_test_030');
        self::assertIsArray($source);
        self::assertIsArray($target);
        $sourceIndex = array_search('medical_test_006', array_column($tests, 'key'), true);
        if (! is_int($sourceIndex)) {
            self::fail('The source test is missing from the catalog form state.');
        }
        $source = $tests[$sourceIndex];
        $requiredRows = collect(is_array($source['rows'] ?? null) ? $source['rows'] : [])
            ->map(static fn (array $row): string => 'medical_test_006|'.(string) ($row['key'] ?? ''))
            ->filter(static fn (string $key): bool => ! str_ends_with($key, '|'))
            ->values()
            ->all();
        $target['specialized_test_suggestion'] = [
            'enabled' => true,
            'energy_source_test_key' => 'medical_test_036',
            'energy_phase' => 'before',
            'energy_threshold' => 500,
            'hypotonia_source_test_keys' => ['medical_test_006'],
            'hypotonia_required_row_keys' => $requiredRows,
            'hypotonia_phase' => 'before',
            'problem_tag_id' => $tag->getKey(),
        ];

        $component
            ->fillForm([
                'tests' => $tests,
                'selected_test_key' => 'medical_test_030',
                'selected_test' => $target,
                'problem_tags' => $problemTagState,
            ])
            ->call('save')
            ->assertNotified('Каталог сохранён');

        $saved = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_030')
            ->sole();
        self::assertSame(
            $tag->getKey(),
            $saved->catalogConfiguration()['specialized_test_suggestion']['problem_tag_id'] ?? null,
        );
        self::assertTrue((bool) ($saved->catalogConfiguration()['specialized_test_suggestion']['enabled'] ?? false));
    }

    public function test_manager_can_prepare_the_stage_1b_preset_without_removing_existing_tests(): void
    {
        [$organization, $admin] = $this->fixture();
        $legacy = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'legacy_test',
            'name' => 'Существующий тест',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $legacy->getKey(),
            'key' => 'normal',
            'label' => 'Норма',
            'is_abnormal' => false,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $this->resolveFilamentContext($admin, $organization);

        Livewire::actingAs($admin)
            ->test(MedicalClinicalCatalogConfiguration::class)
            ->assertActionExists('prepareStage1BCatalog')
            ->callAction('prepareStage1BCatalog');

        self::assertCount(37, MedicalTestDefinition::query()->where('organization_id', $organization->getKey())->whereNotNull('test_type')->get());
        self::assertTrue(MedicalTestDefinition::query()->where('organization_id', $organization->getKey())->where('key', 'legacy_test')->where('is_active', true)->exists());
        self::assertSame([
            '35', '1', '5', '6', '2', '3', '4', '7', '9.1', '36',
        ], app(MedicalClinicalCatalog::class)->defaultSessionSelection((int) $organization->getKey()));
    }

    public function test_catalog_form_does_not_turn_omitted_row_defaults_off(): void
    {
        [$organization, $admin] = $this->fixture();
        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            MedicalStage1BCatalogPreset::definitions(),
            [],
            $this->c1ProblemTags(),
        );
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)->test(MedicalClinicalCatalogConfiguration::class);
        $tests = array_values($component->instance()->data['tests'] ?? []);
        $t1 = collect($tests)->firstWhere('key', 'medical_test_001');
        $t5 = collect($tests)->firstWhere('key', 'medical_test_009');

        self::assertTrue((bool) ($t1['rows'][0]['index_enabled'] ?? false));
        self::assertFalse((bool) ($t5['subtests'][0]['rows'][0]['index_enabled'] ?? true));
        self::assertTrue((bool) ($t1['rows'][0]['angle_enabled'] ?? false));
    }

    public function test_catalog_save_preserves_stage1b_index_rules_without_detail_changes(): void
    {
        [$organization, $admin] = $this->fixture();
        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            MedicalStage1BCatalogPreset::definitions(),
            [],
            $this->c1ProblemTags(),
        );
        $this->resolveFilamentContext($admin, $organization);

        Livewire::actingAs($admin)
            ->test(MedicalClinicalCatalogConfiguration::class)
            ->call('save')
            ->assertNotified('Каталог сохранён');

        $test = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_001')
            ->sole();

        self::assertSame([1, 2, 3], $test->catalogConfiguration()['rules']['index_violation'] ?? null);
    }

    public function test_catalog_save_replaces_existing_test_6_tone_options_instead_of_merging_the_old_list(): void
    {
        [$organization, $admin] = $this->fixture();
        $definitions = MedicalStage1BCatalogPreset::definitions();
        $testIndex = array_search('medical_test_006', array_column($definitions, 'key'), true);
        if (! is_int($testIndex)) {
            self::fail('The source test is missing from the catalog preset.');
        }

        $definitions[$testIndex]['configuration']['tone_options'] = array_map(
            static fn (int $index): string => $index % 2 === 0 ? 'Норма' : 'Слабость',
            range(0, 71),
        );

        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            $definitions,
            [],
            $this->c1ProblemTags(),
        );
        $this->resolveFilamentContext($admin, $organization);
        $component = Livewire::actingAs($admin)->test(MedicalClinicalCatalogConfiguration::class);
        $state = $component->instance()->data;
        $tests = array_values(is_array($state['tests'] ?? null) ? $state['tests'] : []);
        $test = collect($tests)->firstWhere('key', 'medical_test_006');
        self::assertIsArray($test);
        $test['tone_options'] = ['Норма', 'Слабость'];
        $component
            ->fillForm([
                'tests' => $tests,
                'selected_test_key' => 'medical_test_006',
                'selected_test' => $test,
                'problem_tags' => $this->c1ProblemTags(),
            ])
            ->call('save')
            ->assertNotified('Каталог сохранён');

        $test = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_006')
            ->sole();

        self::assertSame(
            ['normal' => 'Норма', 'weakness' => 'Слабость'],
            $test->catalogConfiguration()['tone_options'] ?? null,
        );
    }

    public function test_catalog_save_keeps_crm_sort_order_instead_of_promoting_test_35(): void
    {
        [$organization, $admin] = $this->fixture();
        $definitions = MedicalStage1BCatalogPreset::definitions();
        $firstIndex = array_search('medical_test_001', array_column($definitions, 'key'), true);
        $directionIndex = array_search('medical_test_035', array_column($definitions, 'key'), true);
        self::assertIsInt($firstIndex);
        self::assertIsInt($directionIndex);

        $definitions[$firstIndex]['sort_order'] = 1;
        $definitions[$directionIndex]['sort_order'] = 99;
        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            $definitions,
            [],
            $this->c1ProblemTags(),
        );

        app(OrganizationContext::class)->set($organization);
        $rows = app(MedicalClinicalCatalog::class)->catalogRows((int) $organization->getKey());

        self::assertSame('medical_test_001', $rows->first()?->key);
        self::assertSame(99, (int) MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_035')
            ->value('sort_order'));
    }

    public function test_catalog_save_removes_deleted_specialized_suggestion_rows(): void
    {
        [$organization, $admin] = $this->fixture();
        $definitions = array_values(array_filter(
            MedicalStage1BCatalogPreset::definitions(),
            static fn (array $definition): bool => in_array(
                $definition['key'] ?? null,
                ['medical_test_031', 'medical_test_035', 'medical_test_036'],
                true,
            ),
        ));
        foreach ($definitions as $index => $definition) {
            if (in_array($definition['key'] ?? null, ['medical_test_031', 'medical_test_036'], true)) {
                $definitions[$index]['configuration'] = [
                    'version' => 1,
                    'rows' => [],
                    'feelings' => [],
                    'subtests' => [],
                    'rules' => [],
                ];
            }
        }
        $approvedSuggestions = array_values(array_filter(
            MedicalStage1BCatalogPreset::specializedTestSuggestions(),
            static fn (array $suggestion): bool => in_array(
                $suggestion['key'] ?? null,
                ['direction_energetic_to_medical_test_031', 'direction_energetic_to_medical_test_036'],
                true,
            ),
        ));
        $test35Index = array_search('medical_test_035', array_column($definitions, 'key'), true);
        if (! is_int($test35Index)) {
            self::fail('Test 35 is missing from the reduced catalog fixture.');
        }
        $definitions[$test35Index]['configuration']['specialized_test_suggestions'] = $approvedSuggestions;
        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            $definitions,
            [],
            $this->c1ProblemTags(),
        );
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)->test(MedicalClinicalCatalogConfiguration::class);
        $state = $component->instance()->data;
        $tests = is_array($state['tests'] ?? null) ? $state['tests'] : [];
        $testIndex = null;
        foreach ($tests as $index => $testRow) {
            if (is_array($testRow) && ($testRow['key'] ?? null) === 'medical_test_035') {
                $testIndex = $index;
                break;
            }
        }
        if ($testIndex === null) {
            self::fail('Test 35 is missing from the catalog form state.');
        }
        $test = $tests[$testIndex];
        $test['specialized_test_suggestions'] = [
            [
                'key' => 'suggestion_keep',
                'enabled' => true,
                'condition_type' => 'test_35_direction',
                'source_test_key' => 'medical_test_035',
                'source_scope_key' => null,
                'target_test_key' => 'medical_test_031',
                'direction_key' => 'energetic',
                'tag_ids' => [],
                'violation_type_key' => null,
            ],
            [
                'key' => 'suggestion_delete',
                'enabled' => true,
                'condition_type' => 'test_35_direction',
                'source_test_key' => 'medical_test_035',
                'source_scope_key' => null,
                'target_test_key' => 'medical_test_036',
                'direction_key' => 'energetic',
                'tag_ids' => [],
                'violation_type_key' => null,
            ],
        ];
        $tests[$testIndex] = $test;
        $selectedTest = $test;
        $selectedTest['specialized_test_suggestions'] = [$test['specialized_test_suggestions'][0]];
        $component
            ->fillForm([
                'tests' => $tests,
                'selected_test_key' => 'medical_test_035',
                'selected_test' => $selectedTest,
                'problem_tags' => $this->c1ProblemTags(),
            ])
            ->call('save')
            ->assertNotified('Каталог сохранён');

        $saved = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_035')
            ->sole();
        self::assertSame(
            ['suggestion_keep'],
            collect($saved->catalogConfiguration()['specialized_test_suggestions'] ?? [])
                ->pluck('key')
                ->values()
                ->all(),
        );
    }

    public function test_manager_can_import_tests_causes_and_problem_tags_from_human_labelled_csv(): void
    {
        [$organization, $admin] = $this->fixture();

        $testRows = app(ImportMedicalClinicalCatalogCsv::class)->handle(
            $admin,
            UploadedFile::fake()->createWithContent('tests.csv', implode("\n", [
                'Название теста;Раздел;Значение;Нарушение;Активен;Порядок теста;Порядок значения',
                'Баланс;Статика;Норма;нет;да;1;1',
                'Баланс;Статика;Отклонение;да;да;1;2',
            ])),
            'tests',
        );
        $causeRows = app(ImportMedicalClinicalCatalogCsv::class)->handle(
            $admin,
            UploadedFile::fake()->createWithContent('causes.csv', "Название;Группа;Активна;Порядок\nМышечный дисбаланс;QA;да;1\n"),
            'causes',
        );
        $tagRows = app(ImportMedicalClinicalCatalogCsv::class)->handle(
            $admin,
            UploadedFile::fake()->createWithContent('tags.csv', "Название;Группа;Активна;Порядок;Направление;Глобальный\nПоясница;QA;да;1;Механические;да\n"),
            'problem_tags',
        );

        self::assertSame(2, $testRows);
        self::assertSame(1, $causeRows);
        self::assertSame(1, $tagRows);
        $test = MedicalTestDefinition::query()->where('organization_id', $organization->getKey())->sole();
        self::assertSame('Баланс', $test->name);
        self::assertSame(2, $test->values()->count());
        self::assertTrue((bool) $test->values()->where('label', 'Отклонение')->value('is_abnormal'));
        self::assertSame('Мышечный дисбаланс', MedicalCauseDefinition::query()->where('organization_id', $organization->getKey())->sole()->name);
        $tag = MedicalProblemTag::query()->where('organization_id', $organization->getKey())->sole();
        self::assertSame('Поясница', $tag->name);
        self::assertTrue((bool) $tag->is_global);
        self::assertSame('mechanical', $tag->direction_key);

        $testKey = $test->key;
        app(ImportMedicalClinicalCatalogCsv::class)->handle(
            $admin,
            UploadedFile::fake()->createWithContent('tests.csv', "Название теста;Значение\nБаланс;Норма\nБаланс;Отклонение\n"),
            'tests',
        );
        self::assertSame($testKey, $test->refresh()->key);
    }

    public function test_problem_tag_import_preserves_stage_1b_configuration_and_accepts_missing_direction(): void
    {
        [$organization, $admin] = $this->fixture();
        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            MedicalStage1BCatalogPreset::definitions(),
            [],
            $this->c1ProblemTags(),
        );

        $rows = app(ImportMedicalClinicalCatalogCsv::class)->handle(
            $admin,
            UploadedFile::fake()->createWithContent(
                'tags.csv',
                "Название категории;Группа;Активна;Порядок;Направление;Глобальный\nСтопы;Общие наблюдения;да;120;;да\n",
            ),
            'problem_tags',
        );

        self::assertSame(1, $rows);
        $test35 = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_035')
            ->sole();
        self::assertSame('T5', $test35->type()?->value);
        self::assertCount(6, $test35->catalogConfiguration()['rows'] ?? []);

        $tag = MedicalProblemTag::query()
            ->where('organization_id', $organization->getKey())
            ->where('name', 'Стопы')
            ->sole();
        self::assertTrue((bool) $tag->is_global);
        self::assertNull($tag->direction_key);
    }

    public function test_problem_tag_import_applies_multiple_bindings_idempotently_and_exposes_touch_options(): void
    {
        [$organization, $admin] = $this->fixture();
        $rootTest = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_001',
            'name' => 'Тест с категориями',
            'test_type' => 'T5',
            'catalog_config' => [
                'version' => 1,
                'tag_source' => 'problem_tags',
                'rows' => [[
                    'key' => 'root_row',
                    'label' => 'Основная строка',
                    'input_mode' => 'finding_list',
                    'tag_selection_enabled' => true,
                ]],
                'subtests' => [[
                    'key' => '001.1',
                    'label' => 'Подтест',
                    'rows' => [[
                        'key' => 'nested_row',
                        'label' => 'Строка подтеста',
                        'input_mode' => 'finding_list',
                        'tag_selection_enabled' => true,
                    ]],
                ]],
            ],
            'catalog_set' => 'specialized',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $otherTest = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_002',
            'name' => 'Другой тест',
            'test_type' => 'T5',
            'catalog_config' => ['version' => 1, 'rows' => []],
            'catalog_set' => 'specialized',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $csv = "Название категории;Группа;Активна;Порядок;Направление;Глобальный;Привязки\n".
            "Сущности;Внутренняя методика;да;1;Биохимические;да;1//|1//root_row|1/001.1/nested_row|2//\n";
        $file = UploadedFile::fake()->createWithContent('tags.csv', $csv);

        app(ImportMedicalClinicalCatalogCsv::class)->handle($admin, $file, 'problem_tags');
        app(ImportMedicalClinicalCatalogCsv::class)->handle($admin, UploadedFile::fake()->createWithContent('tags.csv', $csv), 'problem_tags');

        $tag = MedicalProblemTag::query()->where('organization_id', $organization->getKey())->sole();
        self::assertTrue((bool) $tag->is_global);
        self::assertSame('biochemical', $tag->direction_key);
        $configuration = $rootTest->refresh()->catalogConfiguration();
        self::assertSame([
            ['tag_id' => $tag->getKey(), 'scope_key' => null],
            ['tag_id' => $tag->getKey(), 'scope_key' => 'root_row'],
            ['tag_id' => $tag->getKey(), 'scope_key' => 'nested_row'],
        ], $configuration['tag_bindings'] ?? null);
        self::assertSame([$tag->getKey()], $configuration['tag_ids'] ?? null);
        self::assertCount(3, $configuration['tag_bindings'] ?? []);

        $state = ClinicalTestProtocol::stateFor([
            ['test_id' => $rootTest->getKey()],
            ['test_id' => $otherTest->getKey()],
        ]);
        self::assertSame([$tag->name], array_values($state[0]['structured']['before']['rows'][0]['tag_options'] ?? []));
        self::assertSame([$tag->name], array_values($state[0]['structured']['before']['subtests'][0]['rows'][0]['tag_options'] ?? []));
    }

    public function test_problem_tag_import_allows_an_additional_test_34_binding_on_repeat(): void
    {
        [$organization, $admin] = $this->fixture();
        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            MedicalStage1BCatalogPreset::definitions(),
            [],
            $this->c1ProblemTags(),
        );

        $csv = "Название категории;Группа;Активна;Порядок;Направление;Глобальный;Привязки\n"
            .'Дополнительная категория теста 34;Дополнительные наблюдения;да;120;Механические;да;34//'."\n";
        $file = UploadedFile::fake()->createWithContent('tags.csv', $csv);

        app(ImportMedicalClinicalCatalogCsv::class)->handle($admin, $file, 'problem_tags');
        app(ImportMedicalClinicalCatalogCsv::class)->handle(
            $admin,
            UploadedFile::fake()->createWithContent('tags-repeat.csv', $csv),
            'problem_tags',
        );

        $tag = MedicalProblemTag::query()
            ->where('organization_id', $organization->getKey())
            ->where('name', 'Дополнительная категория теста 34')
            ->sole();
        $configuration = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_034')
            ->sole()
            ->catalogConfiguration();

        self::assertContains($tag->getKey(), $configuration['tag_ids'] ?? []);
        self::assertSame([
            ['tag_id' => $tag->getKey(), 'scope_key' => null],
        ], array_values(array_filter(
            $configuration['tag_bindings'] ?? [],
            static fn (array $binding): bool => (int) ($binding['tag_id'] ?? 0) === (int) $tag->getKey(),
        )));
    }

    public function test_problem_tag_import_from_csv_reports_physical_row_after_empty_rows(): void
    {
        [$organization, $admin] = $this->fixture();
        MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_001',
            'name' => 'Тест для импорта',
            'test_type' => 'T5',
            'catalog_config' => ['version' => 1, 'rows' => []],
            'catalog_set' => 'specialized',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $csv = "Название категории;Группа;Активна;Порядок;Направление;Глобальный;Привязки\n".
            "\n".
            "\n".
            "Категория с ошибкой;Методика;да;1;Механические;нет;1//missing_row\n";

        try {
            app(ImportMedicalClinicalCatalogCsv::class)->handle(
                $admin,
                UploadedFile::fake()->createWithContent('tags.csv', $csv),
                'problem_tags',
            );
            self::fail('Invalid tag binding must roll back the import.');
        } catch (ValidationException $exception) {
            $message = implode(' ', $exception->errors()['file'] ?? []);
            self::assertStringContainsString('Строка 4', $message);
            self::assertStringContainsString('missing_row', $message);
            self::assertSame(1, substr_count($message, 'Строка 4'));
        }

        self::assertDatabaseMissing('medical_problem_tags', [
            'organization_id' => $organization->getKey(),
            'name' => 'Категория с ошибкой',
        ]);
    }

    public function test_problem_tag_import_accepts_the_tag_workbook_name_header(): void
    {
        [$organization, $admin] = $this->fixture();
        MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_001',
            'name' => 'Тест для импорта',
            'test_type' => 'T5',
            'catalog_config' => ['version' => 1, 'rows' => []],
            'catalog_set' => 'specialized',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        app(ImportMedicalClinicalCatalogCsv::class)->handle(
            $admin,
            UploadedFile::fake()->createWithContent(
                'tags.csv',
                "Название причины;Группа;Активна;Порядок;Привязки;Направление;Глобальный\n".
                "Импортированный тег;Методика;да;1;1//;Механические;да\n",
            ),
            'problem_tags',
        );

        $tag = MedicalProblemTag::query()
            ->where('organization_id', $organization->getKey())
            ->where('name', 'Импортированный тег')
            ->sole();

        self::assertTrue((bool) $tag->is_global);
        self::assertSame('mechanical', $tag->direction_key);
        self::assertSame([
            ['tag_id' => $tag->getKey(), 'scope_key' => null],
        ], MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_001')
            ->sole()
            ->catalogConfiguration()['tag_bindings'] ?? []);
    }

    public function test_problem_tag_import_from_xlsx_reports_physical_row_after_empty_rows(): void
    {
        [$organization, $admin] = $this->fixture();
        MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_001',
            'name' => 'Тест для импорта',
            'test_type' => 'T5',
            'catalog_config' => ['version' => 1, 'rows' => []],
            'catalog_set' => 'specialized',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $path = tempnam(sys_get_temp_dir(), 'medical-tag-bindings-');
        self::assertIsString($path);

        try {
            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->fromArray([
                ['Название категории', 'Группа', 'Активна', 'Порядок', 'Направление', 'Глобальный', 'Привязки'],
            ]);
            $sheet->fromArray([
                ['Категория с ошибкой', 'Методика', 'да', 1, 'Механические', 'нет', '1//missing_row'],
            ], null, 'A4');
            (new Xlsx($spreadsheet))->save($path);

            try {
                app(ImportMedicalClinicalCatalogCsv::class)->handle(
                    $admin,
                    new UploadedFile($path, 'tags.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', UPLOAD_ERR_OK, true),
                    'problem_tags',
                );
                self::fail('Invalid tag binding must roll back the import.');
            } catch (ValidationException $exception) {
                $message = implode(' ', $exception->errors()['file'] ?? []);
                self::assertStringContainsString('Строка 4', $message);
                self::assertStringContainsString('missing_row', $message);
                self::assertSame(1, substr_count($message, 'Строка 4'));
            }
        } finally {
            unlink($path);
        }

        self::assertDatabaseMissing('medical_problem_tags', [
            'organization_id' => $organization->getKey(),
            'name' => 'Категория с ошибкой',
        ]);
    }

    public function test_problem_tag_import_from_xlsx_rolls_back_on_invalid_binding_with_row_number(): void
    {
        [$organization, $admin] = $this->fixture();
        $test = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_001',
            'name' => 'Тест для импорта',
            'test_type' => 'T5',
            'catalog_config' => ['version' => 1, 'rows' => [['key' => 'known_row', 'label' => 'Известная строка']]],
            'catalog_set' => 'specialized',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $path = tempnam(sys_get_temp_dir(), 'medical-tag-bindings-');
        self::assertIsString($path);

        try {
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getActiveSheet()->fromArray([
                ['Название категории', 'Группа', 'Активна', 'Порядок', 'Направление', 'Глобальный', 'Привязки'],
                ['Категория с ошибкой', 'Методика', 'да', 1, 'Механические', 'нет', '1//missing_row'],
            ]);
            (new Xlsx($spreadsheet))->save($path);

            try {
                app(ImportMedicalClinicalCatalogCsv::class)->handle(
                    $admin,
                    new UploadedFile($path, 'tags.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', UPLOAD_ERR_OK, true),
                    'problem_tags',
                );
                self::fail('Invalid tag binding must roll back the import.');
            } catch (ValidationException $exception) {
                $message = implode(' ', $exception->errors()['file'] ?? []);
                self::assertStringContainsString('Строка 2', $message);
                self::assertStringContainsString('missing_row', $message);
                self::assertSame(1, substr_count($message, 'Строка 2'));
            }
        } finally {
            unlink($path);
        }

        self::assertDatabaseMissing('medical_problem_tags', [
            'organization_id' => $organization->getKey(),
            'name' => 'Категория с ошибкой',
        ]);
        self::assertSame([], $test->refresh()->catalogConfiguration()['tag_bindings'] ?? []);
    }

    public function test_editor_hides_inactive_catalog_rows_while_history_keeps_them(): void
    {
        [$organization, $admin] = $this->fixture();
        MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'archived_test',
            'name' => 'Архивный тест',
            'is_active' => false,
            'sort_order' => 1,
        ]);
        MedicalCauseDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Архивная причина',
            'is_active' => false,
            'sort_order' => 1,
        ]);
        MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Архивная категория',
            'is_active' => false,
            'sort_order' => 1,
        ]);

        $component = Livewire::actingAs($admin)->test(MedicalClinicalCatalogConfiguration::class);
        $data = $component->instance()->data;

        self::assertIsArray($data);
        self::assertFalse(collect($data['tests'] ?? [])->contains('name', 'Архивный тест'));
        self::assertFalse(collect($data['causes'] ?? [])->contains('name', 'Архивная причина'));
        self::assertFalse(collect($data['problem_tags'] ?? [])->contains('name', 'Архивная категория'));
    }

    public function test_manager_can_show_and_reactivate_archived_causes_from_the_catalog(): void
    {
        [$organization, $admin] = $this->fixture();
        MedicalCauseDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Архивная причина для восстановления',
            'is_active' => false,
            'sort_order' => 1,
        ]);
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)->test(MedicalClinicalCatalogConfiguration::class);
        self::assertFalse(collect($component->instance()->data['causes'] ?? [])->contains('name', 'Архивная причина для восстановления'));

        $component->call('toggleArchivedCauses');
        self::assertTrue(collect($component->instance()->data['causes'] ?? [])->contains('name', 'Архивная причина для восстановления'));

        $component->call('toggleArchivedCauses');
        self::assertFalse(collect($component->instance()->data['causes'] ?? [])->contains('name', 'Архивная причина для восстановления'));

        $component->fillForm([
            'causes' => [[
                'id' => MedicalCauseDefinition::query()->where('organization_id', $organization->getKey())->value('id'),
                'name' => 'Архивная причина для восстановления',
                'is_active' => true,
                'sort_order' => 1,
            ]],
        ])->call('save')->assertNotified('Каталог сохранён');

        self::assertTrue(MedicalCauseDefinition::query()->where('organization_id', $organization->getKey())->where('name', 'Архивная причина для восстановления')->value('is_active'));
    }

    public function test_archived_directory_toggles_preserve_unsaved_rows_until_save(): void
    {
        [$organization, $admin] = $this->fixture();
        MedicalCauseDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Архивная причина для черновика',
            'is_active' => false,
            'sort_order' => 1,
        ]);
        MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Архивная категория для черновика',
            'is_active' => false,
            'sort_order' => 1,
        ]);
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)->test(MedicalClinicalCatalogConfiguration::class)
            ->fillForm([
                'causes' => [[
                    'id' => null,
                    'name' => 'Несохранённая причина',
                    'group_name' => 'QA',
                    'synonyms' => null,
                    'tooltip' => null,
                    'moderation_status' => MedicalCauseDefinition::MODERATION_ACTIVE,
                    'is_active' => true,
                    'sort_order' => 99,
                ]],
                'problem_tags' => [[
                    'id' => null,
                    'name' => 'Несохранённая категория',
                    'group_name' => 'QA',
                    'is_global' => false,
                    'direction_key' => null,
                    'is_active' => true,
                    'sort_order' => 99,
                ]],
            ]);

        $component->call('toggleArchivedCauses');
        self::assertTrue(collect($component->instance()->data['causes'] ?? [])->contains('name', 'Несохранённая причина'));
        self::assertTrue(collect($component->instance()->data['causes'] ?? [])->contains('name', 'Архивная причина для черновика'));

        $component->call('toggleArchivedProblemTags');
        self::assertTrue(collect($component->instance()->data['problem_tags'] ?? [])->contains('name', 'Несохранённая категория'));
        self::assertTrue(collect($component->instance()->data['problem_tags'] ?? [])->contains('name', 'Архивная категория для черновика'));

        $component->call('toggleArchivedCauses');
        self::assertTrue(collect($component->instance()->data['causes'] ?? [])->contains('name', 'Несохранённая причина'));
        self::assertFalse(collect($component->instance()->data['causes'] ?? [])->contains('name', 'Архивная причина для черновика'));

        $component->call('save')->assertNotified('Каталог сохранён');

        self::assertTrue(MedicalCauseDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('name', 'Несохранённая причина')
            ->where('is_active', true)
            ->exists());
        self::assertTrue(MedicalProblemTag::query()
            ->where('organization_id', $organization->getKey())
            ->where('name', 'Несохранённая категория')
            ->where('is_active', true)
            ->exists());
    }

    public function test_staff_cannot_invoke_archived_directory_toggles(): void
    {
        [$organization] = $this->fixture();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        $this->resolveFilamentContext($staff, $organization);
        self::assertSame(OrganizationRole::Staff, $staff->membershipFor($organization)?->role);
        self::assertFalse(MedicalClinicalCatalogConfiguration::canAccess());

        foreach (['toggleArchivedCauses', 'toggleArchivedProblemTags'] as $method) {
            try {
                (new MedicalClinicalCatalogConfiguration)->{$method}();
                self::fail('Staff must not invoke '.$method.'.');
            } catch (HttpException $exception) {
                self::assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_manager_can_import_the_same_catalog_contract_from_xlsx(): void
    {
        [$organization, $admin] = $this->fixture();
        $path = tempnam(sys_get_temp_dir(), 'medical-catalog-');
        self::assertIsString($path);

        try {
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getActiveSheet()->fromArray([
                ['Название теста', 'Раздел', 'Значение', 'Нарушение', 'Активен', 'Порядок теста', 'Порядок значения'],
                ['Синтетический тест', 'Баланс', 'Норма', 'нет', 'да', 1, 1],
                ['Синтетический тест', 'Баланс', 'Отклонение', 'да', 'да', 1, 2],
            ]);
            (new Xlsx($spreadsheet))->save($path);

            $rows = app(ImportMedicalClinicalCatalogCsv::class)->handle(
                $admin,
                new UploadedFile($path, 'tests.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', UPLOAD_ERR_OK, true),
                'tests',
            );

            self::assertSame(2, $rows);
            $test = MedicalTestDefinition::query()->where('organization_id', $organization->getKey())->sole();
            self::assertSame(2, $test->values()->count());
            self::assertTrue((bool) $test->values()->where('label', 'Отклонение')->value('is_abnormal'));
        } finally {
            unlink($path);
        }
    }

    public function test_manager_can_import_problem_tag_direction_and_global_from_xlsx(): void
    {
        [$organization, $admin] = $this->fixture();
        $path = tempnam(sys_get_temp_dir(), 'medical-tags-');
        self::assertIsString($path);

        try {
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getActiveSheet()->fromArray([
                ['Название категории', 'Группа', 'Активна', 'Порядок', 'Направление', 'Глобальный'],
                ['Стопы', 'Общие наблюдения', 'да', 1, 'Энергетические', 'да'],
            ]);
            (new Xlsx($spreadsheet))->save($path);

            $rows = app(ImportMedicalClinicalCatalogCsv::class)->handle(
                $admin,
                new UploadedFile($path, 'tags.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', UPLOAD_ERR_OK, true),
                'problem_tags',
            );

            self::assertSame(1, $rows);
            $tag = MedicalProblemTag::query()->where('organization_id', $organization->getKey())->sole();
            self::assertTrue((bool) $tag->is_global);
            self::assertSame('energetic', $tag->direction_key);
        } finally {
            unlink($path);
        }
    }

    public function test_import_rolls_back_catalog_and_bindings_when_a_late_binding_is_invalid(): void
    {
        [$organization, $admin] = $this->fixture();
        $test = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_099',
            'name' => 'Проверка диапазона',
            'test_type' => MedicalTestType::T1->value,
            'catalog_config' => ['rows' => [['key' => 'range_row', 'label' => 'Диапазон']]],
            'is_active' => true,
            'sort_order' => 1,
        ]);
        MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $test->getKey(),
            'key' => 'normal',
            'label' => 'Норма',
            'is_abnormal' => false,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        try {
            app(ImportMedicalClinicalCatalogCsv::class)->handle(
                $admin,
                UploadedFile::fake()->createWithContent('causes.csv', implode("\n", [
                    'Название причины;Привязки',
                    'Причина диапазона;099//range_row',
                    'Причина равновесия;099//missing_row',
                ])),
                'causes',
            );
            self::fail('An invalid late binding must fail the complete import.');
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->implode(' ');
            self::assertStringContainsString('Строка 3', $message);
            self::assertStringContainsString('missing_row', $message);
        }

        self::assertDatabaseMissing('medical_cause_definitions', [
            'organization_id' => $organization->getKey(),
            'name' => 'Причина диапазона',
        ]);
        self::assertDatabaseMissing('medical_cause_definitions', [
            'organization_id' => $organization->getKey(),
            'name' => 'Причина равновесия',
        ]);
        self::assertDatabaseMissing('medical_test_cause_links', [
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $test->getKey(),
        ]);
        self::assertSame(0, MedicalTestCauseLink::query()->where('organization_id', $organization->getKey())->count());
    }

    public function test_protocol_lists_large_active_catalog_and_keeps_historical_inactive_tests(): void
    {
        [$organization] = $this->fixture();
        $tests = [];
        for ($index = 1; $index <= 60; $index++) {
            $test = MedicalTestDefinition::query()->create([
                'organization_id' => $organization->getKey(),
                'key' => 'synthetic_test_'.$index,
                'name' => 'Синтетический тест '.$index,
                'section' => $index <= 30 ? 'Раздел A' : 'Раздел B',
                'is_active' => true,
                'sort_order' => $index,
            ]);
            $normal = MedicalTestValue::query()->create([
                'organization_id' => $organization->getKey(),
                'medical_test_definition_id' => $test->getKey(),
                'key' => 'normal_'.$index,
                'label' => 'Норма',
                'is_abnormal' => false,
                'is_active' => true,
                'sort_order' => 1,
            ]);
            $abnormal = MedicalTestValue::query()->create([
                'organization_id' => $organization->getKey(),
                'medical_test_definition_id' => $test->getKey(),
                'key' => 'abnormal_'.$index,
                'label' => 'Отклонение',
                'is_abnormal' => true,
                'is_active' => true,
                'sort_order' => 2,
            ]);
            $tests[] = [$test, $normal, $abnormal];
        }

        app(OrganizationContext::class)->set($organization);
        $rows = app(MedicalClinicalCatalog::class)->testProtocolRows((int) $organization->getKey());
        self::assertCount(60, $rows);
        self::assertSame('Синтетический тест 1', $rows->first()->name);

        $selectedRows = app(MedicalClinicalCatalog::class)->testProtocolRows((int) $organization->getKey(), [
            (int) $tests[0][0]->getKey(),
            (int) $tests[1][0]->getKey(),
        ]);
        self::assertCount(2, $selectedRows);
        self::assertSame([
            'Синтетический тест 1',
            'Синтетический тест 2',
        ], $selectedRows->pluck('name')->all());

        $counts = app(MedicalClinicalCatalog::class)->abnormalCounts((int) $organization->getKey(), [
            ['test_id' => $tests[0][0]->getKey(), 'before_value_id' => $tests[0][2]->getKey(), 'after_value_id' => $tests[0][1]->getKey()],
            ['test_id' => $tests[1][0]->getKey(), 'before_value_id' => $tests[1][1]->getKey(), 'after_value_id' => $tests[1][2]->getKey()],
        ]);
        self::assertSame(['before' => 1, 'after' => 1], $counts);

        $tests[0][0]->forceFill(['is_active' => false])->save();
        $state = ClinicalTestProtocol::stateFor([
            ['test_id' => $tests[0][0]->getKey(), 'before_value_id' => $tests[0][2]->getKey(), 'after_value_id' => null, 'cause_ids' => []],
        ]);
        self::assertSame($tests[0][0]->getKey(), $state[0]['test_id']);
        self::assertSame($tests[0][2]->getKey(), $state[0]['before_value_id']);
    }

    public function test_specialized_suggestion_test_options_use_stable_catalog_keys(): void
    {
        [$organization] = $this->fixture();
        $source = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_035',
            'name' => 'Тест по запросу нарушений',
            'section' => 'Основные тесты',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $target = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_008',
            'name' => 'Миозональный тест',
            'section' => 'Специализированные тесты',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        app(OrganizationContext::class)->set($organization);
        $options = app(MedicalClinicalCatalog::class)->testKeyOptions((int) $organization->getKey());

        self::assertSame('Основные тесты: Тест по запросу нарушений', $options[$source->key] ?? null);
        self::assertSame('Специализированные тесты: Миозональный тест', $options[$target->key] ?? null);
        self::assertArrayNotHasKey((string) $source->getKey(), $options);
        self::assertArrayNotHasKey((string) $target->getKey(), $options);
    }

    public function test_exact_problem_tag_options_are_not_limited_or_filled_with_unrelated_tags(): void
    {
        [$organization] = $this->fixture();
        $tags = collect(range(1, 55))->map(fn (int $number): MedicalProblemTag => MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Тег справочника '.$number,
            'is_active' => true,
            'sort_order' => $number,
        ]));
        $requested = [$tags[52]->getKey(), $tags[54]->getKey()];

        $options = app(MedicalClinicalCatalog::class)->problemTagOptionsForIds(
            (int) $organization->getKey(),
            $requested,
        );

        self::assertCount(2, $options);
        self::assertSame($requested, array_values(array_intersect($requested, array_map('intval', array_keys($options)))));
        self::assertSame('Тег справочника 53', $options[$requested[0]]);
        self::assertSame('Тег справочника 55', $options[$requested[1]]);
    }

    /** @return array{Organization, User} */
    private function fixture(): array
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        app(OrganizationContext::class)->set($organization);

        return [$organization, $admin];
    }

    /** @return list<array<string, mixed>> */
    private function c1ProblemTags(): array
    {
        return array_map(
            static fn (array $tag): array => ['id' => null, ...$tag, 'is_active' => true],
            MedicalStage1BCatalogPreset::c1ProblemTagDirectory(),
        );
    }

    private function resolveFilamentContext(User $user, Organization $organization): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config()->set('tenancy.default_organization_id', $organization->getKey());
        app(OrganizationContext::class)->set($organization);
    }
}
