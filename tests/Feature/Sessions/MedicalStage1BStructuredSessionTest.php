<?php

namespace Tests\Feature\Sessions;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Sessions\Application\AggregateMedicalSessionCauses;
use App\Modules\Sessions\Application\CreateSession;
use App\Modules\Sessions\Application\DTOs\CreateSessionCommand;
use App\Modules\Sessions\Application\GetSession;
use App\Modules\Sessions\Application\MedicalSessionTagSelection;
use App\Modules\Sessions\Application\UpdateSession;
use App\Modules\Sessions\Application\DTOs\UpdateSessionCommand;
use App\Modules\Sessions\Domain\Models\MedicalCauseDefinition;
use App\Modules\Sessions\Domain\Models\MedicalClientRootCause;
use App\Modules\Sessions\Domain\Models\MedicalClientRootCauseHistory;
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

final class MedicalStage1BStructuredSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_structured_before_after_payload_is_encrypted_and_survives_reload_with_legacy_values(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_structured_roundtrip',
            'name' => 'Тест структурированного результата',
            'section' => 'Основные тесты',
            'test_type' => 'T1',
            'catalog_config' => [
                'version' => 1,
                'rows' => [['key' => 'shoulder', 'label' => 'Плечо', 'side' => 'R']],
                'rules' => ['index_violation' => [1, 2, 3]],
            ],
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $beforeValue = MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $definition->getKey(),
            'key' => 'violation',
            'label' => 'Нарушение',
            'is_abnormal' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $afterValue = MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $definition->getKey(),
            'key' => 'normal',
            'label' => 'Норма',
            'is_abnormal' => false,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $session = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-11-15 14:00:00', 'UTC'),
            testResults: [[
                'test_id' => $definition->getKey(),
                'before_value_id' => $beforeValue->getKey(),
                'after_value_id' => $afterValue->getKey(),
                'structured' => [
                    'before' => ['rows' => [['key' => 'shoulder', 'side' => 'R', 'index' => 2]]],
                    'after' => ['rows' => [['key' => 'shoulder', 'side' => 'R', 'index' => 0]]],
                ],
            ]],
        ));

        $raw = DB::table('medical_session_test_results')
            ->where('medical_session_id', $session->id)
            ->sole();
        self::assertNotNull($raw->structured_payload);
        self::assertStringNotContainsString('shoulder', (string) $raw->structured_payload);
        self::assertSame(1, (int) $raw->before_violation_count);
        self::assertSame(0, (int) $raw->after_violation_count);

        $reloaded = app(GetSession::class)->handle(
            $admin,
            MedicalSession::findOrFail($session->id),
            $client,
        );

        self::assertNotNull($reloaded);
        self::assertCount(1, $reloaded->testResults);
        self::assertSame((int) $beforeValue->getKey(), $reloaded->testResults[0]->beforeValueId);
        self::assertSame((int) $afterValue->getKey(), $reloaded->testResults[0]->afterValueId);
        self::assertSame(1, $reloaded->testResults[0]->beforeViolationCount);
        self::assertSame(0, $reloaded->testResults[0]->afterViolationCount);
        self::assertSame(1, $reloaded->testResults[0]->structuredPayload['evaluation']['before']);
        self::assertSame(0, $reloaded->testResults[0]->structuredPayload['evaluation']['after']);
        self::assertSame('T1', $reloaded->testResults[0]->structuredPayload['type']);
    }

    public function test_t13_general_index_and_measurement_payload_are_encrypted_and_survive_reload(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_structured_measurement',
            'name' => 'Ортопедическая проба',
            'section' => 'Специализированные тесты',
            'test_type' => 'T13',
            'catalog_config' => [
                'version' => 1,
                'rows' => [['key' => 'otto', 'label' => 'Отто', 'side' => 'R', 'unit_options' => ['cm'], 'phase_options' => ['flexion', 'extension']]],
                'measurement_units' => ['cm'],
                'movement_phases' => ['flexion', 'extension'],
                'rules' => ['index_violation' => [1, 2, 3], 'classification_enabled' => false],
            ],
            'catalog_set' => 'specialized',
            'default_in_session' => false,
            'is_active' => true,
            'sort_order' => 32,
        ]);

        $session = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-11-15 15:00:00', 'UTC'),
            testResults: [[
                'test_id' => $definition->getKey(),
                'structured' => [
                    'general_index' => ['before' => 2, 'after' => 0],
                    'before' => ['rows' => [['key' => 'otto', 'side' => 'R', 'unit' => 'cm', 'measurement' => 30, 'movement_phase' => 'flexion', 'index' => 0]]],
                    'after' => ['rows' => [['key' => 'otto', 'side' => 'R', 'unit' => 'cm', 'measurement' => 31, 'movement_phase' => 'extension', 'index' => 0]]],
                ],
            ]],
        ));

        $raw = DB::table('medical_session_test_results')->where('medical_session_id', $session->id)->sole();
        self::assertStringNotContainsString('general_index', (string) $raw->structured_payload);
        self::assertSame(1, (int) $raw->before_violation_count);
        self::assertSame(0, (int) $raw->after_violation_count);

        $reloaded = app(GetSession::class)->handle($admin, MedicalSession::findOrFail($session->id), $client);

        self::assertNotNull($reloaded);
        self::assertSame('T13', $reloaded->testResults[0]->structuredPayload['type']);
        self::assertSame(2, $reloaded->testResults[0]->structuredPayload['general_index']['before']);
        self::assertSame(0, $reloaded->testResults[0]->structuredPayload['general_index']['after']);
        self::assertSame(1, $reloaded->testResults[0]->structuredPayload['evaluation']['before']);
    }

    public function test_multiple_main_causes_complex_case_and_client_root_cause_history_are_preserved(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_complex_case',
            'name' => 'Тест сложного случая',
            'section' => 'Основные тесты',
            'test_type' => 'T1',
            'catalog_config' => [
                'version' => 1,
                'rows' => [['key' => 'region', 'label' => 'Регион', 'side' => 'R']],
                'rules' => ['index_violation' => [1, 2, 3]],
            ],
            'catalog_set' => 'main',
            'default_in_session' => false,
            'is_active' => true,
            'sort_order' => 40,
        ]);
        $causes = collect(range(1, 3))->map(function (int $number) use ($organization): MedicalCauseDefinition {
            return MedicalCauseDefinition::query()->create([
                'organization_id' => $organization->getKey(),
                'name' => 'Причина сложного случая '.$number,
                'is_active' => true,
                'moderation_status' => MedicalCauseDefinition::MODERATION_ACTIVE,
                'sort_order' => $number,
            ]);
        });
        foreach ($causes as $cause) {
            MedicalTestCauseLink::query()->create([
                'organization_id' => $organization->getKey(),
                'medical_test_definition_id' => $definition->getKey(),
                'medical_cause_definition_id' => $cause->getKey(),
                'scope_key' => null,
                'is_active' => true,
            ]);
        }

        $session = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-11-15 16:00:00', 'UTC'),
            rootCauses: [[
                'cause_id' => $causes[0]->getKey(),
                'status' => 'в работе',
                'region' => 'Поясница',
                'is_primary' => true,
                'influences' => [$causes[1]->getKey()],
            ]],
            testResults: [[
                'test_id' => $definition->getKey(),
                'structured' => [
                    'before' => ['rows' => [[
                        'key' => 'region',
                        'side' => 'R',
                        'index' => 2,
                        'cause_ids' => $causes->pluck('id')->all(),
                        'primary_cause_ids' => $causes->pluck('id')->all(),
                    ]]],
                    'after' => ['rows' => [['key' => 'region', 'side' => 'R', 'index' => 0]]],
                ],
            ]],
        ));

        $result = DB::table('medical_session_test_results')->where('medical_session_id', $session->id)->sole();
        self::assertTrue((bool) $result->is_complex_case);
        self::assertSame(1, MedicalClientRootCause::query()->where('client_id', $client->getKey())->count());
        self::assertSame('в работе', MedicalClientRootCause::query()->where('client_id', $client->getKey())->sole()->status);
        self::assertNotSame('Поясница', (string) MedicalClientRootCause::query()->where('client_id', $client->getKey())->sole()->region);
        self::assertSame(1, MedicalClientRootCauseHistory::query()->where('client_id', $client->getKey())->count());
    }

    public function test_root_cause_tiers_allow_multiple_causes_in_one_tier_and_survive_reload(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $causes = collect(range(1, 3))->map(fn (int $number): MedicalCauseDefinition => MedicalCauseDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Эшелонная причина '.$number,
            'is_active' => true,
            'moderation_status' => MedicalCauseDefinition::MODERATION_ACTIVE,
            'sort_order' => $number,
        ]));

        $session = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-18 16:00:00', 'UTC'),
            rootCauses: [
                ['cause_id' => $causes[0]->getKey(), 'tier' => 1],
                ['cause_id' => $causes[1]->getKey(), 'tier' => 1],
                ['cause_id' => $causes[2]->getKey(), 'tier' => 2],
            ],
        ));

        $reloaded = app(GetSession::class)->handle($admin, MedicalSession::findOrFail($session->id), $client);

        self::assertNotNull($reloaded);
        self::assertSame([1, 1, 2], array_map(
            static fn ($rootCause): ?int => $rootCause->tier,
            $reloaded->rootCauses,
        ));
        self::assertSame([1, 1, 2], DB::table('medical_session_root_causes')
            ->where('medical_session_id', $session->id)
            ->orderBy('sort_order')
            ->pluck('tier')
            ->map(static fn (mixed $tier): int => (int) $tier)
            ->all());
    }

    public function test_selected_tags_survive_reload_and_repeat_save_without_becoming_client_root_causes(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $linkedTag = MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Связанный тег',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $globalTag = MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Глобальный тег',
            'is_global' => true,
            'direction_key' => 'mechanical',
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $historicalTag = MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Историческая отметка строки',
            'is_global' => true,
            'is_active' => true,
            'sort_order' => 3,
        ]);
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_c2_tags',
            'name' => 'Тест тегов C-2',
            'section' => 'Основные тесты',
            'test_type' => 'T1',
            'catalog_config' => [
                'version' => 1,
                'tag_source' => 'problem_tags',
                'tag_selection_enabled' => true,
                'tag_ids' => [$linkedTag->getKey()],
                'rows' => [['key' => 'region', 'label' => 'Регион', 'index_enabled' => true]],
                'rules' => ['index_violation' => [1, 2, 3]],
            ],
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $testResults = [[
            'test_id' => $definition->getKey(),
            'structured' => [
                'tag_ids' => [$linkedTag->getKey()],
                'global_tag_ids' => [$globalTag->getKey()],
                'before' => ['rows' => [[
                    'key' => 'region',
                    'index' => 1,
                    'tag_keys' => [$globalTag->getKey(), $historicalTag->getKey()],
                ]]],
                'after' => ['rows' => [[
                    'key' => 'region',
                    'index' => 0,
                    'tag_keys' => [$linkedTag->getKey()],
                ]]],
            ],
        ]];
        $rootCauses = [[
            'tag_id' => $globalTag->getKey(),
            'is_primary' => true,
        ]];

        $session = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-10 14:00:00', 'UTC'),
            testResults: $testResults,
            rootCauses: $rootCauses,
        ));

        $reloaded = app(GetSession::class)->handle($admin, MedicalSession::findOrFail($session->id), $client);
        self::assertNotNull($reloaded);
        self::assertSame([
            $linkedTag->getKey(),
        ], $reloaded->testResults[0]->structuredPayload['tag_ids']);
        self::assertSame([
            $globalTag->getKey(),
        ], $reloaded->testResults[0]->structuredPayload['global_tag_ids']);
        self::assertSame([
            $globalTag->getKey(),
            $historicalTag->getKey(),
        ], $reloaded->testResults[0]->structuredPayload['before']['rows'][0]['tag_keys']);
        self::assertSame([
            $linkedTag->getKey(),
        ], $reloaded->testResults[0]->structuredPayload['after']['rows'][0]['tag_keys']);
        self::assertSame([], $reloaded->testResults[0]->structuredPayload[MedicalSessionTagSelection::MIRROR_IDS_KEY]);
        self::assertSame($globalTag->getKey(), $reloaded->rootCauses[0]->tagId);
        self::assertFalse($reloaded->rootCauses[0]->isPrimary);
        self::assertSame(0, MedicalClientRootCause::query()->where('client_id', $client->getKey())->count());
        self::assertSame([
            ['tag_id' => $linkedTag->getKey(), 'test_count' => 1, 'is_primary' => false],
            ['tag_id' => $globalTag->getKey(), 'test_count' => 1, 'is_primary' => false],
            ['tag_id' => $historicalTag->getKey(), 'test_count' => 1, 'is_primary' => false],
        ], app(AggregateMedicalSessionCauses::class)->tags($testResults));

        app(UpdateSession::class)->handle($admin, MedicalSession::findOrFail($session->id), new UpdateSessionCommand(
            pain: null,
            tests: null,
            observations: null,
            rootCauseHypothesis: null,
            protocol: null,
            result: null,
            testResults: [[
                'test_id' => $definition->getKey(),
                'structured' => [
                    'tag_ids' => [],
                    'global_tag_ids' => [],
                    'before' => ['rows' => [[
                        'key' => 'region',
                        'index' => 1,
                        'tag_keys' => [$globalTag->getKey(), $historicalTag->getKey()],
                    ]]],
                    'after' => ['rows' => [[
                        'key' => 'region',
                        'index' => 0,
                        'tag_keys' => [$linkedTag->getKey()],
                    ]]],
                ],
            ]],
            testResultsProvided: true,
            rootCauses: $rootCauses,
            rootCausesProvided: true,
        ), $client);

        self::assertSame(1, MedicalSession::findOrFail($session->id)->testResults()->count());
        self::assertSame(1, MedicalSession::findOrFail($session->id)->rootCauses()->count());
        self::assertSame(0, MedicalClientRootCause::query()->where('client_id', $client->getKey())->count());
        $deselected = app(GetSession::class)->handle($admin, MedicalSession::findOrFail($session->id), $client);
        self::assertNotNull($deselected);
        self::assertSame([], $deselected->testResults[0]->structuredPayload['tag_ids']);
        self::assertSame([], $deselected->testResults[0]->structuredPayload['global_tag_ids']);
        self::assertSame([
            $globalTag->getKey(),
            $historicalTag->getKey(),
        ], $deselected->testResults[0]->structuredPayload['before']['rows'][0]['tag_keys']);
        self::assertSame([
            $linkedTag->getKey(),
        ], $deselected->testResults[0]->structuredPayload['after']['rows'][0]['tag_keys']);
        self::assertSame([], $deselected->testResults[0]->structuredPayload[MedicalSessionTagSelection::MIRROR_IDS_KEY]);
        self::assertSame($globalTag->getKey(), $deselected->rootCauses[0]->tagId);
        self::assertSame([
            ['tag_id' => $linkedTag->getKey(), 'test_count' => 1, 'is_primary' => false],
            ['tag_id' => $globalTag->getKey(), 'test_count' => 1, 'is_primary' => false],
            ['tag_id' => $historicalTag->getKey(), 'test_count' => 1, 'is_primary' => false],
        ], app(AggregateMedicalSessionCauses::class)->tags([[
            'test_id' => $definition->getKey(),
            'structured' => $deselected->testResults[0]->structuredPayload,
        ]]));
    }

    public function test_only_current_session_tags_can_be_confirmed_and_no_more_than_two_are_allowed(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tags = collect(range(1, 4))->map(fn (int $number): MedicalProblemTag => MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Тег проверки '.$number,
            'is_global' => true,
            'is_active' => true,
            'sort_order' => $number,
        ]));
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_c2_server_rules',
            'name' => 'Тест серверных правил C-2',
            'section' => 'Основные тесты',
            'test_type' => 'T1',
            'catalog_config' => [
                'version' => 1,
                'tag_source' => 'problem_tags',
                'tag_selection_enabled' => true,
                'rows' => [['key' => 'region', 'label' => 'Регион', 'index_enabled' => true]],
                'rules' => ['index_violation' => [1, 2, 3]],
            ],
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $testResults = [[
            'test_id' => $definition->getKey(),
            'structured' => [
                'global_tag_ids' => $tags->take(3)->pluck('id')->all(),
                'before' => ['rows' => [['key' => 'region', 'index' => 1]]],
                'after' => ['rows' => [['key' => 'region', 'index' => 0]]],
            ],
        ]];

        $session = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-11 13:00:00', 'UTC'),
            testResults: $testResults,
            rootCauses: $tags->take(2)->map(static fn (MedicalProblemTag $tag): array => [
                'tag_id' => $tag->getKey(),
            ])->all(),
        ));
        self::assertCount(2, $session->rootCauses);

        $this->expectException(ValidationException::class);
        app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-11 14:00:00', 'UTC'),
            testResults: $testResults,
            rootCauses: $tags->take(3)->map(static fn (MedicalProblemTag $tag): array => [
                'tag_id' => $tag->getKey(),
            ])->all(),
        ));
    }

    public function test_a_root_tag_not_marked_in_the_current_session_is_rejected(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $tags = collect(range(1, 2))->map(fn (int $number): MedicalProblemTag => MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Неподтверждённый тег '.$number,
            'is_global' => true,
            'is_active' => true,
            'sort_order' => $number,
        ]));
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_c2_current_tag_guard',
            'name' => 'Проверка текущего тега C-2',
            'section' => 'Основные тесты',
            'test_type' => 'T1',
            'catalog_config' => [
                'version' => 1,
                'tag_source' => 'problem_tags',
                'tag_selection_enabled' => true,
                'rows' => [['key' => 'region', 'label' => 'Регион', 'index_enabled' => true]],
                'rules' => ['index_violation' => [1, 2, 3]],
            ],
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->expectException(ValidationException::class);
        app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-12 14:00:00', 'UTC'),
            testResults: [[
                'test_id' => $definition->getKey(),
                'structured' => [
                    'global_tag_ids' => [$tags[0]->getKey()],
                    'before' => ['rows' => [['key' => 'region', 'index' => 1]]],
                    'after' => ['rows' => [['key' => 'region', 'index' => 0]]],
                ],
            ]],
            rootCauses: [['tag_id' => $tags[1]->getKey()]],
        ));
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
}
