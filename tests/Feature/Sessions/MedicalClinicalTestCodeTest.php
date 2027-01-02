<?php

namespace Tests\Feature\Sessions;

use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Sessions\Application\MedicalClinicalTestCodeCatalog;
use App\Modules\Sessions\Application\MedicalStage1BCatalogPreset;
use App\Modules\Sessions\Application\SaveMedicalClinicalCatalog;
use App\Modules\Sessions\Domain\Enums\MedicalSessionStatus;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalSessionTestResult;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestValue;
use App\Modules\Specialists\Domain\Models\Specialist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class MedicalClinicalTestCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_fixed_parent_and_subtest_codes_are_saved_without_changing_catalog_keys(): void
    {
        [$organization, $admin] = $this->fixture();
        $definitions = MedicalStage1BCatalogPreset::definitions();

        app(SaveMedicalClinicalCatalog::class)->handle(
            $admin,
            $definitions,
            [],
            array_map(
                static fn (array $tag): array => ['id' => null, ...$tag, 'is_active' => true],
                MedicalStage1BCatalogPreset::c1ProblemTagDirectory(),
            ),
        );

        $request = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_035')
            ->sole();
        $energy = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'medical_test_031')
            ->sole();

        self::assertSame('О1', $request->display_code);
        self::assertSame('С23', $energy->display_code);
        self::assertSame(['С23.1', 'С23.2'], array_column($energy->catalogConfiguration()['subtests'], 'display_code'));
        self::assertSame('medical_test_035', $request->key);
        self::assertSame('medical_test_031', $energy->key);

        $state = ClinicalTestProtocol::stateFor([['test_id' => $request->getKey()]]);

        self::assertStringContainsString('1 О1', (string) ($state[0]['test_label'] ?? ''));
    }

    public function test_all_fixed_codes_and_existing_history_survive_catalog_reordering(): void
    {
        [$organization, $admin] = $this->fixture();
        $definitions = MedicalStage1BCatalogPreset::definitions();
        $tags = array_map(
            static fn (array $tag): array => ['id' => null, ...$tag, 'is_active' => true],
            MedicalStage1BCatalogPreset::c1ProblemTagDirectory(),
        );

        app(SaveMedicalClinicalCatalog::class)->handle($admin, $definitions, [], $tags);

        $expectedCodes = [
            'medical_test_035' => 'О1',
            'medical_test_001' => 'О2',
            'medical_test_005' => 'О3',
            'medical_test_006' => 'О4',
            'medical_test_002' => 'О5',
            'medical_test_003' => 'О6',
            'medical_test_004' => 'О7',
            'medical_test_007' => 'О8',
            'medical_test_009' => 'О9',
            'medical_test_036' => 'О10',
            'medical_test_008' => 'С1',
            'medical_test_010' => 'С2',
            'medical_test_011' => 'С3',
            'medical_test_012' => 'С4',
            'medical_test_013' => 'С5',
            'medical_test_014' => 'С6',
            'medical_test_015' => 'С7',
            'medical_test_016' => 'С8',
            'medical_test_017' => 'С9',
            'medical_test_018' => 'С10',
            'medical_test_019' => 'С11',
            'medical_test_020' => 'С12',
            'medical_test_021' => 'С13',
            'medical_test_022' => 'С14',
            'medical_test_023' => 'С15',
            'medical_test_024' => 'С16',
            'medical_test_025' => 'С17',
            'medical_test_026' => 'С18',
            'medical_test_027' => 'С19',
            'medical_test_028' => 'С20',
            'medical_test_029' => 'С21',
            'medical_test_030' => 'С22',
            'medical_test_031' => 'С23',
            'medical_test_033' => 'С24',
            'medical_test_034' => 'С25',
            'medical_test_037' => 'С26',
            'medical_test_038' => 'С27',
        ];

        self::assertSame($expectedCodes, MedicalClinicalTestCodeCatalog::parentCodes());
        $persisted = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->whereIn('key', array_keys($expectedCodes))
            ->get(['id', 'key', 'display_code'])
            ->keyBy('key');
        self::assertCount(37, $persisted);
        $persistedCodes = $persisted->mapWithKeys(static fn (MedicalTestDefinition $test): array => [$test->key => $test->display_code])->all();
        ksort($expectedCodes);
        ksort($persistedCodes);
        self::assertSame($expectedCodes, $persistedCodes);
        $idsByKey = $persisted->mapWithKeys(static fn (MedicalTestDefinition $test): array => [$test->key => $test->getKey()])->all();

        $test34 = $persisted->get('medical_test_034');
        $tag = MedicalProblemTag::query()
            ->where('organization_id', $organization->getKey())
            ->where('name', 'Основание черепа')
            ->sole();
        app(SaveMedicalClinicalCatalog::class)->applyProblemTagBindings($admin, [[
            'tag_id' => $tag->getKey(),
            'test_id' => $test34->getKey(),
            'scope_key' => null,
        ]]);
        $bindingSnapshot = $test34->fresh()->catalogConfiguration()['tag_bindings'];
        $tagSnapshot = MedicalProblemTag::query()
            ->where('organization_id', $organization->getKey())
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();

        $client = Client::factory()->forOrganization($organization)->create();
        $specialist = Specialist::factory()->forOrganization($organization)->create();
        $session = new MedicalSession;
        $session->forceFill([
            'organization_id' => $organization->getKey(),
            'client_id' => $client->getKey(),
            'specialist_id' => $specialist->getKey(),
            'status' => MedicalSessionStatus::Draft,
            'encryption_key_version' => 1,
            'occurred_at' => now(),
        ])->save();
        $historyTest = $persisted->get('medical_test_035');
        $historyValues = MedicalTestValue::query()
            ->where('organization_id', $organization->getKey())
            ->where('medical_test_definition_id', $historyTest->getKey())
            ->orderBy('id')
            ->get();
        $history = new MedicalSessionTestResult;
        $history->forceFill([
            'organization_id' => $organization->getKey(),
            'client_id' => $client->getKey(),
            'medical_session_id' => $session->getKey(),
            'medical_test_definition_id' => $historyTest->getKey(),
            'before_value_id' => $historyValues[0]->getKey(),
            'after_value_id' => $historyValues[1]->getKey(),
            'before_violation_count' => 1,
            'after_violation_count' => 2,
        ])->save();
        $historySnapshot = [
            $history->getKey(),
            $history->medical_test_definition_id,
            $history->before_value_id,
            $history->after_value_id,
            $history->before_violation_count,
            $history->after_violation_count,
        ];

        app(SaveMedicalClinicalCatalog::class)->handle($admin, array_reverse($definitions), [], $tags);

        $reordered = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->whereIn('key', array_keys($expectedCodes))
            ->get(['id', 'key', 'display_code'])
            ->keyBy('key');
        $reorderedCodes = $reordered->mapWithKeys(static fn (MedicalTestDefinition $test): array => [$test->key => $test->display_code])->all();
        ksort($reorderedCodes);
        self::assertSame($expectedCodes, $reorderedCodes);
        self::assertSame($idsByKey, $reordered->mapWithKeys(static fn (MedicalTestDefinition $test): array => [$test->key => $test->getKey()])->all());
        self::assertSame($historySnapshot, [
            $history->fresh()->getKey(),
            $history->fresh()->medical_test_definition_id,
            $history->fresh()->before_value_id,
            $history->fresh()->after_value_id,
            $history->fresh()->before_violation_count,
            $history->fresh()->after_violation_count,
        ]);
        self::assertSame($tagSnapshot, MedicalProblemTag::query()->where('organization_id', $organization->getKey())->orderBy('id')->pluck('name', 'id')->all());
        self::assertSame($bindingSnapshot, MedicalTestDefinition::query()->where('organization_id', $organization->getKey())->where('key', 'medical_test_034')->sole()->catalogConfiguration()['tag_bindings']);
    }

    public function test_new_codes_start_after_the_fixed_catalog_and_are_not_reused_after_deactivation(): void
    {
        [$organization, $admin] = $this->fixture();
        $first = $this->customTest('custom_main_first', 'main');

        app(SaveMedicalClinicalCatalog::class)->handle($admin, [$first], []);

        $saved = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', $first['key'])
            ->sole();
        self::assertSame('О11', $saved->display_code);

        app(SaveMedicalClinicalCatalog::class)->handle($admin, [], []);
        self::assertFalse((bool) $saved->fresh()->is_active);
        self::assertDatabaseHas('medical_test_code_reservations', [
            'organization_id' => $organization->getKey(),
            'code' => 'О11',
            'test_key' => $first['key'],
            'scope_key' => null,
        ]);

        $second = $this->customTest('custom_main_second', 'main');
        app(SaveMedicalClinicalCatalog::class)->handle($admin, [$second], []);

        $next = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', $second['key'])
            ->sole();
        self::assertSame('О12', $next->display_code);
    }

    public function test_new_specialized_code_is_c28_and_foreign_subtest_code_is_rejected(): void
    {
        [$organization, $admin] = $this->fixture();
        $specialized = $this->customTest('custom_specialized', 'specialized');

        app(SaveMedicalClinicalCatalog::class)->handle($admin, [$specialized], []);

        $saved = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', $specialized['key'])
            ->sole();
        self::assertSame('С28', $saved->display_code);

        $foreignSubtest = $this->customTest('custom_specialized_foreign_subtest', 'specialized');
        $foreignSubtest['catalog_config']['subtests'] = [[
            'key' => 'custom.1',
            'label' => 'Подтест',
            'type' => 'T1',
            'display_code' => 'С23.1',
        ]];
        $this->expectException(ValidationException::class);
        app(SaveMedicalClinicalCatalog::class)->handle($admin, [$foreignSubtest], []);
    }

    public function test_duplicate_or_foreign_fixed_code_is_rejected(): void
    {
        [, $admin] = $this->fixture();
        $first = $this->customTest('custom_code_owner', 'main');
        $first['display_code'] = 'О11';
        app(SaveMedicalClinicalCatalog::class)->handle($admin, [$first], []);

        $duplicate = $this->customTest('custom_code_duplicate', 'main');
        $duplicate['display_code'] = 'О11';
        $this->expectException(ValidationException::class);
        app(SaveMedicalClinicalCatalog::class)->handle($admin, [$duplicate], []);
    }

    /** @return array<string, mixed> */
    private function customTest(string $key, string $catalogSet): array
    {
        return [
            'key' => $key,
            'name' => $key,
            'section' => $catalogSet === 'main' ? 'Основные тесты' : 'Специализированные тесты',
            'test_type' => 'T1',
            'catalog_set' => $catalogSet,
            'default_in_session' => false,
            'is_active' => true,
            'sort_order' => 1,
            'catalog_config' => [
                'version' => 1,
                'rows' => [[
                    'key' => 'point',
                    'label' => 'Точка',
                ]],
                'subtests' => [],
                'rules' => [],
            ],
            'values' => [
                ['key' => 'normal', 'label' => 'Норма', 'is_abnormal' => false, 'is_active' => true, 'sort_order' => 0],
                ['key' => 'violation', 'label' => 'Нарушение', 'is_abnormal' => true, 'is_active' => true, 'sort_order' => 1],
            ],
        ];
    }

    /** @return array{Organization, User} */
    private function fixture(): array
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        app(OrganizationContext::class)->set($organization);

        return [$organization, $admin];
    }
}
