<?php

namespace Tests\Feature\Sessions;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\ClientPortal\Application\ClientPortalContext;
use App\Modules\ClientPortal\Application\ListClientHealthOverview;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationFeature;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Sessions\Application\CreateSession;
use App\Modules\Sessions\Application\DTOs\CreateSessionCommand;
use App\Modules\Sessions\Application\GetSession;
use App\Modules\Sessions\Application\MedicalStage1BCatalogPreset;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\SaveMedicalClinicalCatalog;
use App\Modules\Sessions\Application\UpdateSession;
use App\Modules\Sessions\Application\DTOs\UpdateSessionCommand;
use App\Modules\Sessions\Domain\Models\MedicalCauseDefinition;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestCauseLink;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestValue;
use App\Modules\Specialists\Domain\Models\Specialist;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class MedicalC1TestsRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_test_35_is_first_main_test_without_reordering_other_tests_or_history(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $firstLegacy = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'legacy_main_first',
            'name' => 'Существующий основной тест 1',
            'section' => 'Основные тесты',
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 0,
        ]);
        $secondLegacy = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'legacy_main_second',
            'name' => 'Существующий основной тест 2',
            'section' => 'Основные тесты',
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 0,
        ]);
        $value = MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $firstLegacy->getKey(),
            'key' => 'normal',
            'label' => 'Норма',
            'is_abnormal' => false,
            'is_active' => true,
            'sort_order' => 0,
        ]);
        $secondValue = MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $secondLegacy->getKey(),
            'key' => 'normal',
            'label' => 'Норма',
            'is_abnormal' => false,
            'is_active' => true,
            'sort_order' => 0,
        ]);
        $historical = $this->createSession($admin, $client, $specialist, [[
            'test_id' => $firstLegacy->getKey(),
            'before_value_id' => $value->getKey(),
        ]]);
        $test35 = $this->presetDefinition('medical_test_035');
        $specializedSuggestionTargets = $this->specializedSuggestionTargetDefinitions();
        $problemTags = collect(MedicalStage1BCatalogPreset::firstCervicalTags())
            ->values()
            ->map(static fn (string $name, int $index): array => [
                'name' => $name,
                'group_name' => 'Первый шейный позвонок',
                'is_active' => true,
                'sort_order' => $index + 1,
            ])
            ->all();

        app(SaveMedicalClinicalCatalog::class)->handle($admin, [
            $test35,
            [
                'key' => $firstLegacy->key,
                'name' => $firstLegacy->name,
                'section' => $firstLegacy->section,
                'is_active' => true,
                'sort_order' => 0,
                'values' => [[
                    'key' => $value->key,
                    'label' => $value->label,
                    'is_abnormal' => false,
                    'is_active' => true,
                    'sort_order' => 0,
                ]],
            ],
            [
                'key' => $secondLegacy->key,
                'name' => $secondLegacy->name,
                'section' => $secondLegacy->section,
                'is_active' => true,
                'sort_order' => 0,
                'values' => [[
                    'key' => $secondValue->key,
                    'label' => $secondValue->label,
                    'is_abnormal' => false,
                    'is_active' => true,
                    'sort_order' => 0,
                ]],
            ],
            ...$specializedSuggestionTargets,
            ],
        [], $problemTags);

        self::assertSame([
            'medical_test_035',
            'legacy_main_first',
            'legacy_main_second',
        ], MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('catalog_set', 'main')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('key')
            ->all());
        self::assertSame([
            'medical_test_035',
            'legacy_main_first',
            'legacy_main_second',
        ], collect(app(MedicalClinicalCatalog::class)->defaultSessionTestIds((int) $organization->getKey()))
            ->map(static fn (int $id): string => (string) MedicalTestDefinition::query()->whereKey($id)->value('key'))
            ->all());
        self::assertDatabaseHas('medical_session_test_results', [
            'medical_session_id' => $historical->id,
            'medical_test_definition_id' => $firstLegacy->getKey(),
            'before_value_id' => $value->getKey(),
        ]);
    }

    public function test_test_35_preserves_six_directions_before_after_and_one_or_two_hypotheses_after_reload(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $definition = $this->definition($organization, 'medical_test_035');
        $directionKeys = array_keys(MedicalStage1BCatalogPreset::violationDirections());

        $beforeRows = array_map(
            static fn (string $key, int $index): array => ['key' => $key, 'answer' => $index < 2 ? 'yes' : 'no'],
            $directionKeys,
            array_keys($directionKeys),
        );
        $afterRows = array_map(
            static fn (string $key, int $index): array => ['key' => $key, 'answer' => $index === 1 ? 'yes' : 'no'],
            $directionKeys,
            array_keys($directionKeys),
        );

        $created = $this->createSession($admin, $client, $specialist, [[
            'test_id' => $definition->getKey(),
            'structured' => [
                'before' => ['rows' => $beforeRows],
                'after' => ['rows' => $afterRows],
                'hypothesis_keys' => ['mechanical', 'visceral'],
            ],
        ]]);

        $raw = DB::table('medical_session_test_results')->where('medical_session_id', $created->id)->sole();
        self::assertStringNotContainsString('mechanical', (string) $raw->structured_payload);
        self::assertSame(2, (int) $raw->before_violation_count);
        self::assertSame(1, (int) $raw->after_violation_count);

        $reloaded = $this->reload($admin, $client, $created->id);
        $payload = $reloaded->testResults[0]->structuredPayload;

        self::assertCount(6, $payload['before']['rows']);
        self::assertCount(6, $payload['after']['rows']);
        self::assertSame(['mechanical', 'visceral'], $payload['hypothesis_keys']);
        self::assertSame(2, $reloaded->testResults[0]->beforeViolationCount);
        self::assertSame(1, $reloaded->testResults[0]->afterViolationCount);
    }

    public function test_test_33_preserves_structured_entity_records_directories_causes_and_before_after(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $definition = $this->definition($organization, 'medical_test_033');
        self::assertSame(
            ['Демоны', 'Бесы', 'Лярвы', 'Неприкаянные души'],
            $definition->catalogConfiguration()['entity_type_options'],
        );
        $cause = MedicalCauseDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Психические травмы детства',
            'group_name' => 'Сущности',
            'is_active' => true,
            'moderation_status' => MedicalCauseDefinition::MODERATION_ACTIVE,
            'sort_order' => 1,
        ]);
        MedicalTestCauseLink::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $definition->getKey(),
            'medical_cause_definition_id' => $cause->getKey(),
            'scope_key' => null,
            'is_active' => true,
        ]);

        $created = $this->createSession($admin, $client, $specialist, [[
            'test_id' => $definition->getKey(),
            'structured' => [
                'before' => ['entity_records' => [[
                    'location' => 'Чакра 3',
                    'entity_type' => 'Демоны',
                    'quantity' => 2,
                    'tor_rotation' => 'R',
                    'cause_ids' => [$cause->getKey()],
                    'cause_note' => 'Внутренняя запись специалиста',
                ]]],
                'after' => ['entity_records' => [[
                    'location' => 'Тонкие тела',
                    'entity_type' => 'Демоны',
                    'quantity' => 1,
                    'tor_rotation' => 'L',
                ]]],
            ],
        ]]);

        $raw = DB::table('medical_session_test_results')->where('medical_session_id', $created->id)->sole();
        self::assertStringNotContainsString('Демон', (string) $raw->structured_payload);

        $reloaded = $this->reload($admin, $client, $created->id);
        $payload = $reloaded->testResults[0]->structuredPayload;

        self::assertSame('Чакра 3', $payload['before']['entity_records'][0]['location']);
        self::assertSame(2, $payload['before']['entity_records'][0]['quantity']);
        self::assertSame([$cause->getKey()], $payload['before']['entity_records'][0]['cause_ids']);
        self::assertSame('Тонкие тела', $payload['after']['entity_records'][0]['location']);
        self::assertSame(0, $reloaded->testResults[0]->beforeViolationCount);
        self::assertSame(0, $reloaded->testResults[0]->afterViolationCount);

        app(ClientPortalContext::class)->set($client);
        $portalOverview = app(ListClientHealthOverview::class)->handle();
        self::assertArrayNotHasKey('test_results', $portalOverview['history'][0]);
        self::assertStringNotContainsString('Демон', json_encode($portalOverview, JSON_THROW_ON_ERROR));
    }

    public function test_test_34_uses_only_configured_problem_tags_and_preserves_the_index_after_reload(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tags = collect(MedicalStage1BCatalogPreset::firstCervicalTags())
            ->values()
            ->map(static fn (string $name, int $index): MedicalProblemTag => MedicalProblemTag::query()->create([
                'organization_id' => $organization->getKey(),
                'name' => $name,
                'group_name' => 'Первый шейный позвонок',
                'is_active' => true,
                'sort_order' => $index + 1,
            ]));

        $definition = $this->presetDefinition('medical_test_034');
        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            [$definition],
            [],
            $tags->map(static fn (MedicalProblemTag $tag): array => [
                'id' => $tag->getKey(),
                'name' => $tag->name,
                'group_name' => $tag->group_name,
                'is_active' => true,
                'sort_order' => $tag->sort_order,
            ])->all(),
        );
        $definition = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_034')
            ->sole();
        $tagIds = $tags->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        self::assertSame($tagIds, $definition->catalogConfiguration()['tag_ids'] ?? null);
        $foreignTag = MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Другая категория',
            'group_name' => 'Другой раздел',
            'is_active' => true,
            'sort_order' => 100,
        ]);
        try {
            $this->createSession($admin, $client, $specialist, [[
                'test_id' => $definition->getKey(),
                'structured' => [
                    'before' => ['rows' => [['key' => 'c1_tags', 'tag_keys' => [$foreignTag->getKey()]]]],
                ],
            ]]);
            self::fail('A tag outside the Test 34 contract must be rejected.');
        } catch (ValidationException) {
            self::assertTrue(true);
        }
        $created = $this->createSession($admin, $client, $specialist, [[
            'test_id' => $definition->getKey(),
            'structured' => [
                'general_index' => ['before' => 3, 'after' => 0],
                'before' => ['rows' => [['key' => 'c1_tags', 'tag_keys' => [$tagIds[0], $tagIds[1]]]]],
                'after' => ['rows' => [['key' => 'c1_tags', 'tag_keys' => [$tagIds[2]]]]],
            ],
        ]]);

        $raw = DB::table('medical_session_test_results')->where('medical_session_id', $created->id)->sole();
        self::assertStringNotContainsString('Основание черепа', (string) $raw->structured_payload);

        $reloaded = $this->reload($admin, $client, $created->id);
        $payload = $reloaded->testResults[0]->structuredPayload;

        self::assertSame([$tagIds[0], $tagIds[1]], $payload['before']['rows'][0]['tag_keys']);
        self::assertSame([$tagIds[2]], $payload['after']['rows'][0]['tag_keys']);
        self::assertSame(3, $payload['general_index']['before']);
        self::assertSame(0, $payload['general_index']['after']);
        self::assertSame(1, $reloaded->testResults[0]->beforeViolationCount);
        self::assertSame(0, $reloaded->testResults[0]->afterViolationCount);

        $tags[0]->update(['name' => 'Основание черепа, обновлено']);
        $tags[1]->update(['is_active' => false]);
        self::assertSame(
            'Основание черепа, обновлено',
            app(MedicalClinicalCatalog::class)->problemTagIdOptions((int) $organization->getKey(), [], [$tagIds[0]])[$tagIds[0]] ?? null,
        );

        app(UpdateSession::class)->handle(
            $admin,
            MedicalSession::query()->findOrFail($created->id),
            new UpdateSessionCommand(
                pain: null,
                tests: null,
                observations: null,
                rootCauseHypothesis: null,
                protocol: null,
                result: null,
                testResults: [[
                    'test_id' => $definition->getKey(),
                    'structured' => $payload,
                ]],
                testResultsProvided: true,
            ),
            $client,
        );

        $edited = $this->reload($admin, $client, $created->id);
        self::assertSame($tagIds[0], $edited->testResults[0]->structuredPayload['before']['rows'][0]['tag_keys'][0]);
        self::assertSame($tagIds[1], $edited->testResults[0]->structuredPayload['before']['rows'][0]['tag_keys'][1]);
    }

    public function test_test_38_keeps_all_23_answers_and_staff_note_without_automatic_interpretation(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $definition = $this->definition($organization, 'medical_test_038');
        $categoryKeys = array_keys(MedicalStage1BCatalogPreset::waveCategories());
        $beforeRows = array_map(static fn (string $key): array => ['key' => $key, 'answer' => 'no'], $categoryKeys);
        $afterRows = array_map(
            static fn (string $key, int $index): array => ['key' => $key, 'answer' => $index === 0 ? 'yes' : 'no'],
            $categoryKeys,
            array_keys($categoryKeys),
        );

        $created = $this->createSession($admin, $client, $specialist, [[
            'test_id' => $definition->getKey(),
            'structured' => [
                'before' => ['rows' => $beforeRows],
                'after' => ['rows' => $afterRows],
                'staff_medication_note' => 'Внутренняя запись специалиста о препаратах',
            ],
        ]]);

        $raw = DB::table('medical_session_test_results')->where('medical_session_id', $created->id)->sole();
        self::assertStringNotContainsString('препаратах', (string) $raw->structured_payload);
        self::assertSame(0, (int) $raw->before_violation_count);
        self::assertSame(0, (int) $raw->after_violation_count);

        $reloaded = $this->reload($admin, $client, $created->id);
        $payload = $reloaded->testResults[0]->structuredPayload;

        self::assertCount(23, $payload['before']['rows']);
        self::assertCount(23, $payload['after']['rows']);
        self::assertSame('Внутренняя запись специалиста о препаратах', $payload['staff_medication_note']);
        self::assertSame(0, $payload['evaluation']['before']);
        self::assertSame(0, $payload['evaluation']['after']);
        self::assertTrue($payload['evaluation']['fail_closed']);
        self::assertArrayNotHasKey('recommendation', $payload);
        self::assertArrayNotHasKey('prescription', $payload);

        app(ClientPortalContext::class)->set($client);
        $portalOverview = app(ListClientHealthOverview::class)->handle();
        self::assertArrayNotHasKey('test_results', $portalOverview['history'][0]);
        self::assertStringNotContainsString('Внутренняя запись специалиста о препаратах', json_encode($portalOverview, JSON_THROW_ON_ERROR));
    }

    public function test_active_c1_test_cannot_be_saved_with_an_incomplete_contract(): void
    {
        [$organization, $admin] = $this->fixture();
        $definition = $this->presetDefinition('medical_test_035');
        $definition['configuration']['rows'] = array_slice($definition['configuration']['rows'], 0, 5);

        $this->expectException(ValidationException::class);
        app(SaveMedicalClinicalCatalog::class)->handle($admin, [$definition], []);
    }

    private function definition(Organization $organization, string $key): MedicalTestDefinition
    {
        $definition = $this->presetDefinition($key);

        return MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => $definition['key'],
            'name' => $definition['name'],
            'section' => $definition['section'],
            'test_type' => $definition['type'],
            'catalog_config' => $definition['configuration'],
            'catalog_set' => $definition['set'],
            'default_in_session' => $definition['is_default'],
            'is_active' => true,
            'sort_order' => $definition['sort_order'],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function specializedSuggestionTargetDefinitions(): array
    {
        $targetKeys = collect(MedicalStage1BCatalogPreset::specializedTestSuggestions())
            ->filter(static fn (array $suggestion): bool => ($suggestion['enabled'] ?? false) === true)
            ->pluck('target_test_key')
            ->filter(static fn (mixed $key): bool => is_string($key) && $key !== '')
            ->unique()
            ->values();

        $definitions = [];
        foreach ($targetKeys as $index => $targetKey) {
            $definition = $this->presetDefinition((string) $targetKey);
            $definitions[] = [
                'key' => $definition['key'],
                'name' => $definition['name'],
                'section' => 'Специализированные тесты',
                'type' => $definition['type'],
                'set' => 'specialized',
                'is_default' => false,
                'sort_order' => 1000 + (int) $index,
                'configuration' => $definition['configuration'],
                'values' => $definition['values'],
                'is_active' => true,
            ];
        }

        return $definitions;
    }

    /** @return array<string, mixed> */
    private function presetDefinition(string $key): array
    {
        foreach (MedicalStage1BCatalogPreset::definitions() as $definition) {
            if (($definition['key'] ?? null) === $key) {
                return $definition;
            }
        }

        self::fail('The requested C-1 catalog definition is missing.');
    }

    /** @param array<int, mixed> $testResults */
    private function createSession(User $admin, Client $client, Specialist $specialist, array $testResults): \App\Modules\Sessions\Application\DTOs\MedicalSessionData
    {
        return app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-13 14:00:00', 'UTC'),
            testResults: $testResults,
        ));
    }

    private function reload(User $admin, Client $client, int $sessionId): \App\Modules\Sessions\Application\DTOs\MedicalSessionData
    {
        $result = app(GetSession::class)->handle($admin, MedicalSession::findOrFail($sessionId), $client);
        self::assertNotNull($result);

        return $result;
    }

    /** @return array{Organization, User, Client, Specialist} */
    private function fixture(): array
    {
        $organization = Organization::factory()->create();
        $organization->featureFlags()->create([
            'feature_key' => OrganizationFeature::ClientRecords->value,
            'enabled' => true,
        ]);
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        $client = Client::factory()->forOrganization($organization)->create();
        $specialist = Specialist::factory()->forOrganization($organization)->create();
        app(OrganizationContext::class)->set($organization);

        return [$organization, $admin, $client, $specialist];
    }
}
