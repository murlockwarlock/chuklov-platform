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
use App\Modules\Sessions\Application\SuggestSpecializedTest;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Specialists\Domain\Models\Specialist;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $suggestion = app(SuggestSpecializedTest::class)->handle($admin, $session, $client);

        self::assertInstanceOf(MedicalSpecializedTestSuggestionData::class, $suggestion);
        self::assertSame((int) $target->getKey(), $suggestion->targetTestId);
        self::assertSame(100, $suggestion->energyValue);
        self::assertSame(600, $suggestion->energyThreshold);
        self::assertSame(['Тест вытяжения сидя'], $suggestion->hypotoniaSourceNames);
        self::assertSame('Тонкий план', $suggestion->problemTagName);
        self::assertSame($resultCount, $session->fresh()->testResults()->count());
        self::assertDatabaseMissing('medical_session_test_results', [
            'medical_session_id' => $session->getKey(),
            'medical_test_definition_id' => $target->getKey(),
        ]);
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

    private function hypotoniaDefinition(Organization $organization): MedicalTestDefinition
    {
        return $this->definition($organization, 'medical_test_010', 'Тест вытяжения сидя', 'T8', [
            'rows' => [
                ['key' => 'neck', 'label' => 'ШОП', 'input_mode' => 'traction', 'tone_options' => ['normal', 'hypotone', 'гипотонус']],
                ['key' => 'thoracic', 'label' => 'ГОП', 'input_mode' => 'traction', 'tone_options' => ['normal', 'hypotone', 'гипотонус']],
            ],
            'rules' => ['index_violation' => [1, 2, 3], 'tone_violation' => ['hypotone', 'гипотонус']],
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
    ): MedicalSession {
        $rows = [
            ['key' => 'neck', 'tone' => $allHypotone ? 'гипотонус' : 'normal'],
            ['key' => 'thoracic', 'tone' => 'гипотонус'],
        ];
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
}
