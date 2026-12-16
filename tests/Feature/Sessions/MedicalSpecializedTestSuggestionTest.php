<?php

namespace Tests\Feature\Sessions;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Sessions\Application\CreateSession;
use App\Modules\Sessions\Application\DTOs\CreateSessionCommand;
use App\Modules\Sessions\Application\DTOs\MedicalSpecializedTestSuggestionData;
use App\Modules\Sessions\Application\MedicalTest18SafetyMarker;
use App\Modules\Sessions\Application\SaveMedicalClinicalCatalog;
use App\Modules\Sessions\Application\SuggestSpecializedTest;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Specialists\Domain\Models\Specialist;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class MedicalSpecializedTestSuggestionTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_approved_contract_does_not_use_the_energy_test_proposal(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tag = $this->tag($organization);
        $target = $this->definition($organization, 'medical_test_030', 'Тонкий план', 'T11', [
            'rows' => [],
            'rules' => [],
        ], 'specialized');
        $energy = $this->definition($organization, 'medical_test_036', 'Энергопотенциал', 'T12', [
            'range' => ['min' => 0, 'max' => 1000],
            'rules' => ['energy_threshold' => 500],
        ], 'main');
        $hypotonia = $this->hypotoniaDefinition($organization);
        $session = $this->createSession($admin, $client, $specialist, $energy, $hypotonia, $tag, 100);

        self::assertNull(app(SuggestSpecializedTest::class)->handle($admin, $session, $client));
        self::assertDatabaseMissing('medical_session_test_results', [
            'medical_session_id' => $session->getKey(),
            'medical_test_definition_id' => $target->getKey(),
        ]);
    }

    public function test_complete_configured_conditions_suggest_test_30_without_mutating_results(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tag = $this->tag($organization);
        $target = $this->definition($organization, 'medical_test_030', 'Тонкий план', 'T11', [
            'rows' => [],
            'rules' => [],
            'specialized_test_suggestion' => [
                'enabled' => true,
                'energy_source_test_key' => 'medical_test_036',
                'energy_phase' => 'after',
                'energy_threshold' => 600,
                'hypotonia_source_test_keys' => ['medical_test_010'],
                'hypotonia_required_row_keys' => ['medical_test_010|neck', 'medical_test_010|thoracic'],
                'hypotonia_phase' => 'after',
                'problem_tag_id' => $tag->getKey(),
            ],
        ], 'specialized');
        $energy = $this->definition($organization, 'medical_test_036', 'Энергопотенциал', 'T12', [
            'range' => ['min' => 0, 'max' => 1000],
            'rules' => ['energy_threshold' => 500],
        ], 'main');
        $hypotonia = $this->hypotoniaDefinition($organization);
        $session = $this->createSession($admin, $client, $specialist, $energy, $hypotonia, $tag, 100);
        $resultCount = $session->testResults()->count();

        $tag->update(['name' => 'Категория для сохранённых жалоб']);

        $suggestion = app(SuggestSpecializedTest::class)->handle($admin, $session, $client);

        self::assertInstanceOf(MedicalSpecializedTestSuggestionData::class, $suggestion);
        self::assertSame((int) $target->getKey(), $suggestion->targetTestId);
        self::assertSame(100, $suggestion->energyValue);
        self::assertSame(600, $suggestion->energyThreshold);
        self::assertSame(['Тест вытяжения сидя'], $suggestion->hypotoniaSourceNames);
        self::assertSame('Категория для сохранённых жалоб', $suggestion->problemTagName);
        self::assertSame($resultCount, $session->fresh()->testResults()->count());
        self::assertDatabaseMissing('medical_session_test_results', [
            'medical_session_id' => $session->getKey(),
            'medical_test_definition_id' => $target->getKey(),
        ]);
    }

    public function test_missing_required_hypotonia_row_does_not_activate_the_rule(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tag = $this->tag($organization);
        $target = $this->configuredTarget($organization, $tag);
        $energy = $this->energyDefinition($organization);
        $hypotonia = $this->hypotoniaDefinition($organization);
        $session = $this->createSession($admin, $client, $specialist, $energy, $hypotonia, $tag, 100, true, false);

        self::assertNull(app(SuggestSpecializedTest::class)->handle($admin, $session, $client));
        self::assertDatabaseMissing('medical_session_test_results', [
            'medical_session_id' => $session->getKey(),
            'medical_test_definition_id' => $target->getKey(),
        ]);
    }

    public function test_incompatible_method_version_does_not_activate_the_rule(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tag = $this->tag($organization);
        $target = $this->configuredTarget($organization, $tag);
        $energy = $this->energyDefinition($organization);
        $hypotonia = $this->hypotoniaDefinition($organization);
        $session = $this->createSession($admin, $client, $specialist, $energy, $hypotonia, $tag, 100);

        $configuration = $hypotonia->catalogConfiguration();
        $configuration['version'] = 2;
        $hypotonia->update(['catalog_config' => $configuration]);

        self::assertNull(app(SuggestSpecializedTest::class)->handle($admin, $session, $client));
    }

    public function test_other_tone_violation_without_explicit_hypotonia_criterion_does_not_suggest_test_30(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tag = $this->tag($organization);
        $target = $this->configuredTarget($organization, $tag);
        $energy = $this->energyDefinition($organization);
        $otherTone = $this->definition($organization, 'medical_test_010', 'Тест с другим нарушением тонуса', 'T8', [
            'tone_options' => ['normal', 'слабость', 'гипотонус'],
            'rows' => [
                ['key' => 'neck', 'label' => 'ШОП', 'input_mode' => 'tone', 'tone_options' => ['normal', 'слабость', 'гипотонус']],
                ['key' => 'thoracic', 'label' => 'ГОП', 'input_mode' => 'tone', 'tone_options' => ['normal', 'слабость', 'гипотонус']],
            ],
            'rules' => ['tone_violation' => ['слабость']],
        ], 'specialized');
        $session = $this->createSession($admin, $client, $specialist, $energy, $otherTone, $tag, 100, true, true, 'слабость');

        self::assertNull(app(SuggestSpecializedTest::class)->handle($admin, $session, $client));
        self::assertDatabaseMissing('medical_session_test_results', [
            'medical_session_id' => $session->getKey(),
            'medical_test_definition_id' => $target->getKey(),
        ]);
    }

    public function test_marked_test_35_directions_return_multiple_configured_suggestions_and_skip_added_targets(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $targetMechanical = $this->definition($organization, 'medical_test_008', 'Миозональный тест', 'T4', ['rows' => []], 'specialized');
        $targetVisceral = $this->definition($organization, 'medical_test_026', 'Блуждающий нерв', 'T11', ['rows' => []], 'specialized');
        $direction = $this->definition($organization, 'medical_test_035', 'Тест по запросу нарушений', 'T5', [
            'rows' => [
                ['key' => 'mechanical', 'label' => 'Механические', 'input_mode' => 'yesno', 'answer_options' => ['no' => 'Нет', 'yes' => 'Да']],
                ['key' => 'visceral', 'label' => 'Висцеральные', 'input_mode' => 'yesno', 'answer_options' => ['no' => 'Нет', 'yes' => 'Да']],
            ],
            'specialized_test_suggestions' => [
                [
                    'key' => 'mechanical_to_008',
                    'enabled' => true,
                    'condition_type' => 'test_35_direction',
                    'source_test_key' => 'medical_test_035',
                    'target_test_key' => 'medical_test_008',
                    'direction_key' => 'mechanical',
                ],
                [
                    'key' => 'visceral_to_026',
                    'enabled' => true,
                    'condition_type' => 'test_35_direction',
                    'source_test_key' => 'medical_test_035',
                    'target_test_key' => 'medical_test_026',
                    'direction_key' => 'visceral',
                ],
                [
                    'key' => 'visceral_to_008_duplicate',
                    'enabled' => true,
                    'condition_type' => 'test_35_direction',
                    'source_test_key' => 'medical_test_035',
                    'target_test_key' => 'medical_test_008',
                    'direction_key' => 'visceral',
                ],
            ],
        ], 'main');
        $session = $this->sessionWithResults($admin, $client, $specialist, [
            ['test_id' => $direction->getKey(), 'structured' => [
                'before' => ['rows' => [
                    ['key' => 'mechanical', 'answer' => 'yes'],
                    ['key' => 'visceral', 'answer' => 'yes'],
                ]],
            ]],
        ]);

        $suggestions = app(SuggestSpecializedTest::class)->suggestions($admin, $session, $client);
        self::assertSame([$targetMechanical->getKey(), $targetVisceral->getKey()], array_map(
            static fn (MedicalSpecializedTestSuggestionData $suggestion): int => $suggestion->targetTestId,
            $suggestions,
        ));

        $sessionWithAddedTarget = $this->sessionWithResults($admin, $client, $specialist, [
            ['test_id' => $direction->getKey(), 'structured' => [
                'before' => ['rows' => [
                    ['key' => 'mechanical', 'answer' => 'yes'],
                    ['key' => 'visceral', 'answer' => 'yes'],
                ]],
            ]],
            ['test_id' => $targetMechanical->getKey(), 'structured' => []],
        ]);
        $remaining = app(SuggestSpecializedTest::class)->suggestions($admin, $sessionWithAddedTarget, $client);
        self::assertSame([$targetVisceral->getKey()], array_map(
            static fn (MedicalSpecializedTestSuggestionData $suggestion): int => $suggestion->targetTestId,
            $remaining,
        ));

        $unmet = $this->sessionWithResults($admin, $client, $specialist, [
            ['test_id' => $direction->getKey(), 'structured' => [
                'before' => ['rows' => [['key' => 'mechanical', 'answer' => 'no']]],
            ]],
        ]);
        self::assertSame([], app(SuggestSpecializedTest::class)->suggestions($admin, $unmet, $client));
    }

    public function test_tag_and_nested_tag_conditions_use_current_session_marks_and_do_not_use_text_names(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tag = $this->tag($organization);
        $target = $this->definition($organization, 'medical_test_033', 'Сущности', 'T11', ['rows' => []], 'specialized');
        $source = $this->definition($organization, 'medical_test_030', 'Тонкий план', 'T11', [
            'rows' => [],
            'tag_source' => 'problem_tags',
            'tag_ids' => [$tag->getKey()],
        ], 'specialized');
        $direction = $this->definition($organization, 'medical_test_035', 'Тест по запросу нарушений', 'T5', [
            'rows' => [],
            'specialized_test_suggestions' => [[
                'key' => 'thin_plane_tag_to_entities',
                'enabled' => true,
                'condition_type' => 'test_tag',
                'source_test_key' => 'medical_test_030',
                'target_test_key' => 'medical_test_033',
                'tag_ids' => [$tag->getKey()],
            ]],
        ], 'main');
        $session = $this->sessionWithResults($admin, $client, $specialist, [[
            'test_id' => $source->getKey(),
            'structured' => ['tag_ids' => [$tag->getKey()]],
        ]]);
        $suggestions = app(SuggestSpecializedTest::class)->suggestions($admin, $session, $client);
        self::assertCount(1, $suggestions);
        self::assertSame((int) $target->getKey(), $suggestions[0]->targetTestId);

        $source->update(['name' => 'Переименованный источник']);
        self::assertCount(1, app(SuggestSpecializedTest::class)->suggestions($admin, $session, $client));
        $direction->update(['catalog_config' => [
            'version' => 1,
            'rows' => [],
            'specialized_test_suggestions' => [[
                'key' => 'chakra_tag_to_entities',
                'enabled' => true,
                'condition_type' => 'nested_tag',
                'source_test_key' => 'medical_test_031',
                'source_scope_key' => '31.2',
                'target_test_key' => 'medical_test_033',
                'tag_ids' => [$tag->getKey()],
            ]],
        ]]);
        $chakra = $this->definition($organization, 'medical_test_031', 'Энергоструктуры', 'T12', [
            'subtests' => [[
                'key' => '31.2',
                'label' => 'Чакры',
                'type' => 'T12',
                'rows' => [['key' => 'chakra_1', 'label' => 'Чакра 1', 'tag_selection_enabled' => true]],
            ]],
            'tag_source' => 'problem_tags',
            'tag_ids' => [$tag->getKey()],
        ], 'main');
        $nestedSession = $this->sessionWithResults($admin, $client, $specialist, [[
            'test_id' => $chakra->getKey(),
            'structured' => [
                'before' => [
                    'subtests' => [[
                        'key' => '31.2',
                        'rows' => [['key' => 'chakra_1', 'tag_keys' => [$tag->getKey()]]],
                    ]],
                ],
            ],
        ]]);
        $nestedSuggestions = app(SuggestSpecializedTest::class)->suggestions($admin, $nestedSession, $client);
        self::assertCount(1, $nestedSuggestions);
        self::assertSame((int) $target->getKey(), $nestedSuggestions[0]->targetTestId);
    }

    public function test_server_rejects_enabled_contract_without_explicit_required_rows(): void
    {
        [$organization, $admin] = $this->fixture();
        $tag = $this->tag($organization);
        $target = $this->definition($organization, 'medical_test_030', 'Тонкий план', 'T11', [
            'rows' => [],
            'rules' => [],
            'specialized_test_suggestion' => [
                'enabled' => true,
                'energy_source_test_key' => 'medical_test_036',
                'energy_phase' => 'after',
                'energy_threshold' => 600,
                'hypotonia_source_test_keys' => ['medical_test_010'],
                'hypotonia_phase' => 'after',
                'problem_tag_id' => $tag->getKey(),
            ],
        ], 'specialized');
        $this->energyDefinition($organization);
        $this->hypotoniaDefinition($organization);

        try {
            app(SaveMedicalClinicalCatalog::class)->handle(
                $admin,
                [$this->catalogPayload($target)],
                [],
                [['id' => $tag->getKey(), 'name' => $tag->name, 'is_active' => true, 'sort_order' => 1]],
                [],
            );
            self::fail('An enabled contract without required rows must be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('tests.specialized_test_suggestion.hypotonia_required_row_keys', $exception->errors());
        }

        self::assertTrue((bool) ($target->refresh()->catalogConfiguration()['specialized_test_suggestion']['enabled'] ?? false));
    }

    public function test_partial_hypotonia_and_active_test18_marker_fail_closed(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tag = $this->tag($organization);
        $this->definition($organization, 'medical_test_030', 'Тонкий план', 'T11', [
            'rows' => [],
            'rules' => [],
            'specialized_test_suggestion' => [
                'enabled' => true,
                'energy_source_test_key' => 'medical_test_036',
                'energy_phase' => 'after',
                'energy_threshold' => 600,
                'hypotonia_source_test_keys' => ['medical_test_010'],
                'hypotonia_required_row_keys' => ['medical_test_010|neck', 'medical_test_010|thoracic'],
                'hypotonia_phase' => 'after',
                'problem_tag_id' => $tag->getKey(),
            ],
        ], 'specialized');
        $energy = $this->definition($organization, 'medical_test_036', 'Энергопотенциал', 'T12', [
            'range' => ['min' => 0, 'max' => 1000],
            'rules' => [],
        ], 'main');
        $hypotonia = $this->hypotoniaDefinition($organization);
        $session = $this->createSession($admin, $client, $specialist, $energy, $hypotonia, $tag, 100, false);

        self::assertNull(app(SuggestSpecializedTest::class)->handle($admin, $session, $client));

        $completeSession = $this->createSession($admin, $client, $specialist, $energy, $hypotonia, $tag, 100);
        app(MedicalTest18SafetyMarker::class)->handle($admin, $completeSession, true);

        self::assertNull(app(SuggestSpecializedTest::class)->handle($admin, $completeSession, $client));
    }

    /** @return array{Organization, User, Client, Specialist} */
    private function fixture(): array
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        $client = Client::factory()->forOrganization($organization)->create();
        $specialist = Specialist::factory()->forOrganization($organization)->create();
        app(OrganizationContext::class)->set($organization);

        return [$organization, $admin, $client, $specialist];
    }

    private function tag(Organization $organization): MedicalProblemTag
    {
        return MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Тонкий план',
            'group_name' => 'Категория проблемы',
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    /** @param array<string, mixed> $configuration */
    private function definition(
        Organization $organization,
        string $key,
        string $name,
        string $type,
        array $configuration,
        string $set,
    ): MedicalTestDefinition {
        return MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => $key,
            'name' => $name,
            'section' => $set === 'main' ? 'Основные тесты' : 'Специализированные тесты',
            'test_type' => $type,
            'catalog_config' => [
                'version' => 1,
                'general_index_enabled' => true,
                ...$configuration,
            ],
            'catalog_set' => $set,
            'default_in_session' => false,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    private function configuredTarget(Organization $organization, MedicalProblemTag $tag): MedicalTestDefinition
    {
        return $this->definition($organization, 'medical_test_030', 'Тонкий план', 'T11', [
            'rows' => [],
            'rules' => [],
            'specialized_test_suggestion' => [
                'enabled' => true,
                'energy_source_test_key' => 'medical_test_036',
                'energy_phase' => 'after',
                'energy_threshold' => 600,
                'hypotonia_source_test_keys' => ['medical_test_010'],
                'hypotonia_required_row_keys' => ['medical_test_010|neck', 'medical_test_010|thoracic'],
                'hypotonia_phase' => 'after',
                'problem_tag_id' => $tag->getKey(),
            ],
        ], 'specialized');
    }

    private function energyDefinition(Organization $organization): MedicalTestDefinition
    {
        return $this->definition($organization, 'medical_test_036', 'Энергопотенциал', 'T12', [
            'range' => ['min' => 0, 'max' => 1000],
            'rules' => ['energy_threshold' => 500],
        ], 'main');
    }

    private function hypotoniaDefinition(Organization $organization): MedicalTestDefinition
    {
        return $this->definition($organization, 'medical_test_010', 'Тест вытяжения сидя', 'T8', [
            'rows' => [
                ['key' => 'neck', 'label' => 'ШОП', 'input_mode' => 'traction', 'tone_options' => ['normal', 'hypotone', 'гипотонус']],
                ['key' => 'thoracic', 'label' => 'ГОП', 'input_mode' => 'traction', 'tone_options' => ['normal', 'hypotone', 'гипотонус']],
            ],
            'tone_options' => ['normal', 'hypotone', 'гипотонус'],
            'rules' => ['index_violation' => [1, 2, 3], 'tone_violation' => ['hypotone', 'гипотонус'], 'hypotonia_criterion' => 'гипотонус'],
        ], 'specialized');
    }

    private function createSession(
        User $admin,
        Client $client,
        Specialist $specialist,
        MedicalTestDefinition $energy,
        MedicalTestDefinition $hypotonia,
        MedicalProblemTag $tag,
        int $energyValue,
        bool $allHypotone = true,
        bool $includeThoracic = true,
        string $tone = 'гипотонус',
    ): MedicalSession {
        $rows = [['key' => 'neck', 'tone' => $allHypotone ? $tone : 'normal']];
        if ($includeThoracic) {
            $rows[] = ['key' => 'thoracic', 'tone' => $tone];
        }
        $data = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::now(),
            pains: [[
                'name' => 'Демонстрационная жалоба',
                'frequency_mode' => 'unspecified',
                'time_of_day' => ['all'],
                'tag_ids' => [(int) $tag->getKey()],
            ]],
            testResults: [
                [
                    'test_id' => $energy->getKey(),
                    'structured' => ['after' => ['energy' => $energyValue]],
                ],
                [
                    'test_id' => $hypotonia->getKey(),
                    'structured' => ['after' => ['rows' => $rows]],
                ],
            ],
        ));

        return MedicalSession::query()->findOrFail($data->id);
    }

    /** @param list<array<string,mixed>> $testResults */
    private function sessionWithResults(User $admin, Client $client, Specialist $specialist, array $testResults): MedicalSession
    {
        $data = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::now(),
            testResults: $testResults,
        ));

        return MedicalSession::query()->findOrFail($data->id);
    }

    /** @return array<string, mixed> */
    private function catalogPayload(MedicalTestDefinition $definition): array
    {
        return [
            'key' => $definition->key,
            'name' => $definition->name,
            'section' => $definition->section,
            'test_type' => $definition->test_type,
            'catalog_set' => $definition->catalog_set,
            'is_active' => true,
            'sort_order' => $definition->sort_order,
            'catalog_config' => $definition->catalogConfiguration(),
            'values' => [
                ['key' => 'normal', 'label' => 'Норма', 'is_abnormal' => false, 'is_active' => true, 'sort_order' => 0],
            ],
        ];
    }
}
