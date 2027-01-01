<?php

namespace Tests\Feature\Sessions;

use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Models\User;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Sessions\Application\MedicalStage1BCatalogPreset;
use App\Modules\Sessions\Application\SaveMedicalClinicalCatalog;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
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
        $selected = [
            $this->definition($definitions, 'medical_test_035'),
            $this->definition($definitions, 'medical_test_031'),
        ];

        app(SaveMedicalClinicalCatalog::class)->handle($admin, $selected, []);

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

        $second = $this->customTest('custom_main_second', 'main');
        app(SaveMedicalClinicalCatalog::class)->handle($admin, [$second], []);

        $next = MedicalTestDefinition::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', $second['key'])
            ->sole();
        self::assertSame('О12', $next->display_code);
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

    /** @param list<array<string, mixed>> $definitions */
    private function definition(array $definitions, string $key): array
    {
        $definition = collect($definitions)->firstWhere('key', $key);
        self::assertIsArray($definition);

        return $definition;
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
