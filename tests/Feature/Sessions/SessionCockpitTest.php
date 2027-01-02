<?php

namespace Tests\Feature\Sessions;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\RelationManagers\ClientClinicalAiRelationManager;
use App\Filament\Resources\Clients\Resources\Sessions\MedicalSessionResource;
use App\Filament\Resources\Clients\Resources\Sessions\Pages\CreateMedicalSession;
use App\Filament\Resources\Clients\Resources\Sessions\Pages\EditMedicalSession;
use App\Filament\Resources\Clients\Resources\Sessions\Pages\ManageClientSessions;
use App\Filament\Resources\Clients\Resources\Sessions\Pages\ViewMedicalSession;
use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Livewire\ClinicalTestEditor;
use App\Livewire\MedicalSessionTestMap;
use App\Models\User;
use App\Modules\AI\Application\Actions\DispatchAsyncAiRun;
use App\Modules\AI\Application\Actions\GetClinicalAiResult;
use App\Modules\AI\Application\Data\AiRunRequest;
use App\Modules\AI\Domain\Enums\AiCapability;
use App\Modules\AI\Domain\Enums\AiExecutionMode;
use App\Modules\AI\Domain\Enums\AiRunOrigin;
use App\Modules\AI\Domain\Enums\AiRunStatus;
use App\Modules\AI\Domain\Enums\ClinicalSynthesizerWorkflow;
use App\Modules\AI\Domain\Enums\HumanReviewReasonCode;
use App\Modules\AI\Domain\Enums\HumanReviewStatus;
use App\Modules\AI\Domain\Models\AiRun;
use App\Modules\AI\Domain\Models\AiRunPayload;
use App\Modules\AI\Domain\ValueObjects\AiInputReference;
use App\Modules\Attachments\Domain\Enums\AttachmentType;
use App\Modules\Attachments\Domain\Models\MedicalAttachment;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Application\DTOs\UpdateMedicalProfileCommand;
use App\Modules\MedicalProfiles\Application\UpdateMedicalProfile;
use App\Modules\MedicalProfiles\Domain\Contracts\MedicalEncryptorInterface;
use App\Modules\MedicalProfiles\Domain\Models\MedicalFrequencyPeriodUnit;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationFeature;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\Models\OrganizationFeatureFlag;
use App\Modules\Scheduling\Domain\Models\Booking;
use App\Modules\Services\Domain\Models\Service;
use App\Modules\Sessions\Application\CreateSession;
use App\Modules\Sessions\Application\DTOs\CreateSessionCommand;
use App\Modules\Sessions\Application\DTOs\UpdateSessionCommand;
use App\Modules\Sessions\Application\GetSession;
use App\Modules\Sessions\Application\ListClientSessions;
use App\Modules\Sessions\Application\MedicalSessionPainInitializer;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalStage1BCatalogPreset;
use App\Modules\Sessions\Application\MedicalSessionSnapshotHasher;
use App\Modules\Sessions\Application\UpdateSession;
use App\Modules\Sessions\Domain\Enums\ClinicalSessionAiDraftTarget;
use App\Modules\Sessions\Domain\Models\MedicalCauseDefinition;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestValue;
use App\Modules\Specialists\Domain\Models\Specialist;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

final class SessionCockpitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 8, 16, 12, 0, 0, 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_history_query_orders_desc_by_occurred_at_and_id_with_preload(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();

        $first = $this->createSession($admin, $client, $specialist, occurredAt: Carbon::parse('2026-01-10 09:00:00', 'UTC'));
        $second = $this->createSession($admin, $client, $specialist, occurredAt: Carbon::parse('2026-02-12 11:00:00', 'UTC'));
        $sameInstantA = $this->createSession($admin, $client, $specialist, occurredAt: Carbon::parse('2026-02-12 11:00:00', 'UTC'));
        $sameInstantB = $this->createSession($admin, $client, $specialist, occurredAt: Carbon::parse('2026-02-12 11:00:00', 'UTC'));

        $rows = app(ListClientSessions::class)
            ->query($admin, $client)
            ->get();

        self::assertSame([
            (int) $sameInstantB->getKey(),
            (int) $sameInstantA->getKey(),
            (int) $second->getKey(),
            (int) $first->getKey(),
        ], $rows->map(fn (MedicalSession $s): int => (int) $s->getKey())->all());

        self::assertTrue($rows->first()->relationLoaded('specialist'));
        self::assertTrue($rows->first()->relationLoaded('booking'));
    }

    public function test_history_query_projection_excludes_clinical_columns_and_decryption_does_not_run(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();

        $session = $this->createSession($admin, $client, $specialist, pain: 'Секретная боль отметки');

        $decryptionCalls = $this->decryptCallsInHistory($admin, $client);

        $query = app(ListClientSessions::class)->query($admin, $client);
        $columns = array_map('strval', array_keys((array) $query->getQuery()->columns ?? []));

        self::assertNotContains('pain', $columns);
        self::assertNotContains('tests', $columns);
        self::assertNotContains('observations', $columns);
        self::assertNotContains('root_cause_hypothesis', $columns);
        self::assertNotContains('protocol', $columns);
        self::assertNotContains('result', $columns);
        self::assertNotContains('encryption_key_version', $columns);

        self::assertNotContains('pain', $columns);
        self::assertSame(0, $decryptionCalls);

        $row = $query->first();
        self::assertNotNull($row);
        $rawAttributes = $row->getAttributes();
        self::assertArrayNotHasKey('pain', $rawAttributes);
        self::assertArrayNotHasKey('encryption_key_version', $rawAttributes);
    }

    public function test_history_query_is_organization_and_client_scoped(): void
    {
        [$orgA, $adminA, $clientA, $specialistA] = $this->fixture();
        [$orgB, $adminB] = $this->fixture();

        $otherClient = Client::factory()->forOrganization($orgA)->create();
        app(OrganizationContext::class)->set($orgA);

        $this->createSession($adminA, $clientA, $specialistA);
        $this->createSession($adminA, $otherClient, $specialistA);

        app(OrganizationContext::class)->set($orgB);
        $this->expectException(AuthorizationException::class);
        app(ListClientSessions::class)->query($adminB, $otherClient);
    }

    public function test_history_path_requires_view_clients_permission(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $auditor = User::factory()->create();
        app(OrganizationContext::class)->set($organization);

        self::assertFalse($auditor->hasPermission(OrganizationPermission::ViewClients, $organization));

        $this->expectException(AuthorizationException::class);
        app(ListClientSessions::class)->query($auditor, $client);
    }

    public function test_history_query_paginates_via_sql_with_bounded_sizes(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();

        for ($i = 0; $i < 30; $i++) {
            $this->createSession(
                $admin,
                $client,
                $specialist,
                occurredAt: Carbon::parse('2026-01-'.$this->padDay($i + 1).' 09:00:00', 'UTC'),
            );
        }

        $paged = app(ListClientSessions::class)
            ->query($admin, $client)
            ->paginate(page: 1, perPage: 25);

        self::assertCount(25, $paged->items());
        self::assertSame(30, $paged->total());
    }

    public function test_get_session_with_expected_client_denies_forged_same_organization_other_client_session(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $otherClient = Client::factory()->forOrganization($organization)->create();

        $session = $this->createSession($admin, $otherClient, $specialist);

        $this->expectException(AuthorizationException::class);
        app(GetSession::class)->handle($admin, $session, $client);
    }

    public function test_update_session_with_expected_client_denies_forged_same_organization_other_client_session(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $otherClient = Client::factory()->forOrganization($organization)->create();

        $session = $this->createSession($admin, $otherClient, $specialist);
        $command = new UpdateSessionCommand(
            pain: 'Злонамеренное изменение',
            tests: null,
            observations: null,
            rootCauseHypothesis: null,
            protocol: null,
            result: null,
        );

        $this->expectException(AuthorizationException::class);
        app(UpdateSession::class)->handle($admin, $session, $command, $client);
    }

    public function test_get_and_update_session_without_expected_client_remains_backward_compatible(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();

        $session = $this->createSession($admin, $client, $specialist, pain: 'открытая боль');

        $retrieved = app(GetSession::class)->handle($admin, $session);
        self::assertSame('открытая боль', $retrieved?->pain);

        $updated = app(UpdateSession::class)->handle($admin, $session, new UpdateSessionCommand(
            pain: 'измененная боль',
            tests: null,
            observations: null,
            rootCauseHypothesis: null,
            protocol: null,
            result: null,
        ));
        self::assertSame('измененная боль', $updated->pain);
    }

    public function test_filament_history_page_only_lists_parent_client_sessions(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $otherClient = Client::factory()->forOrganization($organization)->create();

        $first = $this->createSession($admin, $client, $specialist, occurredAt: Carbon::parse('2026-02-01 10:00:00', 'UTC'));
        $alien = $this->createSession($admin, $otherClient, $specialist, occurredAt: Carbon::parse('2026-01-01 10:00:00', 'UTC'));

        $viewed = $this->get($this->relativeUrl(ClientResource::getUrl('sessions', [
            'record' => $client,
        ], shouldGuessMissingParameters: true)));
        $viewed->assertSuccessful();
        $viewed->assertSee($first->occurred_at->format('d.m.Y H:i'));
        $viewed->assertDontSee($alien->occurred_at->format('d.m.Y H:i'));
    }

    public function test_filament_history_page_uses_projected_preloaded_and_tie_ordered_query(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $older = $this->createSession(
            $admin,
            $client,
            $specialist,
            occurredAt: Carbon::parse('2026-02-12 11:00:00', 'UTC'),
            pain: 'Секретная боль',
        );
        $newer = $this->createSession(
            $admin,
            $client,
            $specialist,
            occurredAt: Carbon::parse('2026-02-12 11:00:00', 'UTC'),
        );

        $encryptor = app(MedicalEncryptorInterface::class);
        $mock = Mockery::mock(MedicalEncryptorInterface::class);
        $mock->shouldReceive('decryptField')->never();
        app()->instance(MedicalEncryptorInterface::class, $mock);

        try {
            $component = Livewire::actingAs($admin)
                ->test(ManageClientSessions::class, ['record' => $client->getKey()]);
            $records = $component->instance()->getTableRecords();
            $rows = $records->getCollection();

            self::assertSame([$newer->getKey(), $older->getKey()], $rows->pluck('id')->all());
            self::assertCount(2, $rows);

            foreach ($rows as $row) {
                self::assertTrue($row->relationLoaded('specialist'));
                self::assertTrue($row->relationLoaded('booking'));
                self::assertArrayNotHasKey('pain', $row->getAttributes());
                self::assertArrayNotHasKey('tests', $row->getAttributes());
                self::assertArrayNotHasKey('observations', $row->getAttributes());
                self::assertArrayNotHasKey('root_cause_hypothesis', $row->getAttributes());
                self::assertArrayNotHasKey('protocol', $row->getAttributes());
                self::assertArrayNotHasKey('result', $row->getAttributes());
                self::assertArrayNotHasKey('encryption_key_version', $row->getAttributes());
            }
        } finally {
            app()->instance(MedicalEncryptorInterface::class, $encryptor);
        }
    }

    public function test_filament_history_page_paginates_sql_with_a_bounded_page(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        for ($day = 1; $day <= 30; $day++) {
            $this->createSession(
                $admin,
                $client,
                $specialist,
                occurredAt: Carbon::parse('2026-01-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT).' 09:00:00', 'UTC'),
            );
        }

        $component = Livewire::actingAs($admin)
            ->test(ManageClientSessions::class, ['record' => $client->getKey()]);
        $records = $component->instance()->getTableRecords();

        self::assertCount(25, $records->getCollection());
        self::assertSame(30, $records->total());
    }

    public function test_history_navigation_authorization_is_bounded_and_view_only_hides_edit(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $session = $this->createSession($admin, $client, $specialist);
        $renderHistory = function () use ($admin, $client): int {
            DB::flushQueryLog();
            DB::enableQueryLog();

            try {
                $component = Livewire::actingAs($admin)
                    ->test(ManageClientSessions::class, ['record' => $client->getKey()]);
                $component->instance()->getTableRecords();
                $component->assertSee('Открыть')->assertSee('Редактировать');

                return collect(DB::getQueryLog())
                    ->filter(fn (array $query): bool => str_contains(strtolower((string) $query['query']), 'organization_memberships'))
                    ->count();
            } finally {
                DB::disableQueryLog();
            }
        };

        $smallPageMembershipQueries = $renderHistory();

        for ($index = 0; $index < 24; $index++) {
            $this->createSession($admin, $client, $specialist);
        }

        $largePageMembershipQueries = $renderHistory();

        self::assertGreaterThan(0, $smallPageMembershipQueries);
        self::assertSame($smallPageMembershipQueries, $largePageMembershipQueries);

        Gate::before(static fn (User $user, string $ability): ?bool => in_array($ability, ['create', 'update'], true) ? false : null);

        $viewOnlyHistory = Livewire::actingAs($admin)
            ->test(ManageClientSessions::class, ['record' => $client->getKey()]);
        $viewOnlyHistory->assertSee('Открыть')->assertDontSee('Редактировать');

        $this->actingAs($admin)
            ->get($this->relativeUrl(EditMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertForbidden();
    }

    public function test_filament_detail_page_decrypts_the_opened_session_once(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $session = $this->createSession($admin, $client, $specialist, pain: 'Секретная боль');
        $original = app(MedicalEncryptorInterface::class);
        $mock = Mockery::mock(MedicalEncryptorInterface::class);
        $mock->shouldReceive('decryptField')
            ->times(9)
            ->andReturnUsing(static fn (int $organizationId, ?string $ciphertext): ?string => $ciphertext === null ? null : 'Расшифрованное поле');
        app()->forgetScopedInstances();
        app(OrganizationContext::class)->set($organization);
        app()->instance(MedicalEncryptorInterface::class, $mock);

        try {
            $this
                ->actingAs($admin)
                ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                    'client' => $client,
                    'record' => $session,
                ], shouldGuessMissingParameters: true)))
                ->assertSuccessful()
                ->assertSee('Расшифрованное поле');
        } finally {
            app()->forgetScopedInstances();
            app()->instance(MedicalEncryptorInterface::class, $original);
        }
    }

    public function test_filament_detail_http_page_renders_current_and_previous_session_facts(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $this->createSession(
            $admin,
            $client,
            $specialist,
            occurredAt: Carbon::parse('2026-08-10 10:00:00', 'UTC'),
            pain: 'Предыдущая запись о боли',
        );
        $current = $this->createSession(
            $admin,
            $client,
            $specialist,
            occurredAt: Carbon::parse('2026-08-16 10:00:00', 'UTC'),
            pain: 'Первичная запись о боли',
            painVas: 4,
        );

        $this
            ->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $current,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Первичная запись о боли')
            ->assertSee('Предыдущая запись о боли')
            ->assertSee('4/10')
            ->assertSee('Файлы сеанса');
    }

    public function test_filament_detail_http_page_renders_ten_session_factual_history_with_before_and_after_values(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        foreach (range(1, 10) as $day) {
            $this->createSession(
                $admin,
                $client,
                $specialist,
                occurredAt: Carbon::parse('2026-08-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT).' 10:00:00', 'UTC'),
                pain: 'Сохранённая запись '.$day,
            );
        }
        $current = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: Carbon::parse('2026-08-16 10:00:00', 'UTC'),
            pain: 'Текущая сохранённая запись',
            measurements: [
                'after_enabled' => true,
                'before' => ['vitals' => ['sys' => 120, 'dia' => 80]],
                'after' => ['vitals' => ['sys' => 118, 'dia' => 78]],
            ],
        ));
        $currentRecord = MedicalSession::query()->whereKey($current->id)->firstOrFail();

        $this
            ->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $currentRecord,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Динамика подтверждённых фактов')
            ->assertSee('Динамика медицинских показателей')
            ->assertSee('Медицинские выводы не формируются.')
            ->assertSee('Сеанс 9 назад')
            ->assertSee('Показатели до сеанса')
            ->assertSee('Показатели после сеанса')
            ->assertSee('SYS: 120')
            ->assertSee('SYS: 118')
            ->assertSee('Фактическая сводка')
            ->assertSee('Разница: последнее минус первое')
            ->assertSee('Сводка использует только сохранённые числовые значения в указанной единице и не формирует медицинских выводов.');
    }

    public function test_filament_detail_page_renders_normalized_pain_rows_with_scores_and_frequency(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $result = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-08-16 10:00:00', 'UTC'),
            pains: [[
                'name' => 'Шея',
                'frequency_mode' => 'count',
                'frequency_count' => 3,
                'frequency_period_unit' => 'week',
                'time_of_day' => ['morning', 'evening'],
                'before_score' => 6,
                'after_score' => 2,
            ]],
        ));
        $session = MedicalSession::query()->whereKey($result->id)->firstOrFail();
        MedicalFrequencyPeriodUnit::query()
            ->where('organization_id', $organization->getKey())
            ->where('key', 'week')
            ->update(['is_active' => false]);

        $this->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Боли')
            ->assertSee('Шея')
            ->assertSee('3 раз за неделя (неактивен)')
            ->assertSee('Утро, Вечер')
            ->assertSee('6/10')
            ->assertSee('2/10');
    }

    public function test_filament_detail_page_does_not_render_unspecified_frequency_as_permanent(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $result = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-08-16 10:00:00', 'UTC'),
            pains: [[
                'name' => 'Плечо',
                'frequency_mode' => 'unspecified',
                'before_score' => 4,
            ]],
        ));
        $session = MedicalSession::query()->whereKey($result->id)->firstOrFail();

        $this->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Не указана')
            ->assertDontSee('Постоянная');
    }

    public function test_filament_detail_page_shows_before_and_after_abnormal_test_counters(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $test = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'synthetic_posture_test',
            'name' => 'Синтетический тест осанки',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $abnormal = MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $test->getKey(),
            'key' => 'abnormal',
            'label' => 'Отклонение',
            'is_abnormal' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $normal = MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $test->getKey(),
            'key' => 'normal',
            'label' => 'Норма',
            'is_abnormal' => false,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $result = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-08-16 10:00:00', 'UTC'),
            testResults: [[
                'test_id' => $test->getKey(),
                'before_value_id' => $abnormal->getKey(),
                'after_value_id' => $normal->getKey(),
            ]],
        ));
        $session = MedicalSession::query()->whereKey($result->id)->firstOrFail();

        $this->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Нарушения по тестам')
            ->assertSee('До: 1 · После: 0');
    }

    public function test_posture_panel_uses_the_visual_test_key_not_its_catalog_position(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $test = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'medical_test_002',
            'name' => 'Визуальное тестирование тела и осанки',
            'is_active' => true,
            'sort_order' => 8,
        ]);
        $other = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'other_test',
            'name' => 'Другой тест',
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $visualValue = MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $test->getKey(),
            'key' => 'visual', 'label' => 'Результат визуального теста',
            'is_abnormal' => false, 'is_active' => true, 'sort_order' => 1,
        ]);
        $otherValue = MedicalTestValue::query()->create([
            'organization_id' => $organization->getKey(),
            'medical_test_definition_id' => $other->getKey(),
            'key' => 'other', 'label' => 'Результат другого теста',
            'is_abnormal' => false, 'is_active' => true, 'sort_order' => 1,
        ]);
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $admin, $client, new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-08-16 10:00:00', 'UTC'),
                testResults: [
                    ['test_id' => $test->getKey(), 'before_value_id' => $visualValue->getKey()],
                    ['test_id' => $other->getKey(), 'before_value_id' => $otherValue->getKey()],
                ],
            ),
        )->id);
        $component = Livewire::actingAs($admin)->test(EditMedicalSession::class, [
            'parentRecord' => $client, 'record' => $session->getKey(),
        ]);

        self::assertSame('Результат визуального теста', $component->instance()->postureAiPanelData()['test_two']['before']);
        $method = new \ReflectionMethod($component->instance(), 'postureAiSourcesForRun');
        $sources = $method->invoke($component->instance(), new AiRun);
        self::assertStringContainsString('справочно, не подтверждены как источник этого анализа', $sources);
        self::assertStringNotContainsString('Результат другого теста', $sources);
    }

    public function test_filament_session_cockpit_shows_reviewed_clinical_summary_and_canonical_workspace_link(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $run = $this->clinicalSynthesisRun($organization->getKey(), $client->getKey(), HumanReviewStatus::Accepted, [
            'client_summary' => 'Проверенная сводка в карточке сеанса.',
            'main_request' => 'Главный запрос клиента.',
        ]);
        $run->update(['finished_at' => Carbon::parse('2026-08-15 10:00:00', 'UTC')]);

        $clinicalRelation = array_search(
            ClientClinicalAiRelationManager::class,
            ClientResource::getRelations(),
            true,
        );

        $this->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Клиническое резюме')
            ->assertSee('Проверено')
            ->assertSee('Последнее проверенное')
            ->assertSee('Проверенная сводка в карточке сеанса.')
            ->assertSee(ClientResource::getUrl('view', [
                'record' => $client,
                'relation' => (string) $clinicalRelation,
            ]), false)
            ->assertDontSee('"client_summary"');
    }

    public function test_session_cockpit_keeps_normal_summary_separate_from_course_report(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $this->clinicalSynthesisRun($organization->getKey(), $client->getKey(), HumanReviewStatus::Accepted, [
            'client_summary' => 'Обычная сводка сеанса.',
        ], ClinicalSynthesizerWorkflow::Summary->value);
        $this->clinicalSynthesisRun($organization->getKey(), $client->getKey(), HumanReviewStatus::Accepted, [
            'course_summary' => 'Итоговый отчёт курса не должен подменять сводку.',
        ], ClinicalSynthesizerWorkflow::CourseReport->value);

        $this->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Обычная сводка сеанса.')
            ->assertDontSee('Итоговый отчёт курса не должен подменять сводку.');
    }

    public function test_filament_session_cockpit_shows_a_human_empty_state_without_a_reviewed_summary(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);

        $this->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Клиническое резюме')
            ->assertSee('Нет')
            ->assertSee('Клиническое резюме ещё не создано.')
            ->assertDontSee('AiRun')
            ->assertDontSee('client_id');
    }

    public function test_filament_session_cockpit_uses_previous_reviewed_summary_when_latest_synthesis_is_pending(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $acceptedRun = $this->clinicalSynthesisRun($organization->getKey(), $client->getKey(), HumanReviewStatus::Accepted, [
            'client_summary' => 'Предыдущая проверенная сводка.',
        ]);
        $acceptedRun->update(['finished_at' => Carbon::parse('2026-08-14 10:00:00', 'UTC')]);
        $pendingRun = $this->clinicalSynthesisRun($organization->getKey(), $client->getKey(), HumanReviewStatus::PendingReview, [
            'client_summary' => 'Непроверенная новая сводка.',
        ]);
        $pendingRun->update(['finished_at' => Carbon::parse('2026-08-15 10:00:00', 'UTC')]);

        $this->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Требует проверки')
            ->assertSee('Последнее проверенное')
            ->assertSee('Предыдущая проверенная сводка.')
            ->assertDontSee('Непроверенная новая сводка.');
    }

    public function test_filament_session_cockpit_uses_previous_reviewed_summary_when_latest_synthesis_is_rejected(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $acceptedRun = $this->clinicalSynthesisRun($organization->getKey(), $client->getKey(), HumanReviewStatus::Accepted, [
            'client_summary' => 'Предыдущая подтверждённая сводка.',
        ]);
        $acceptedRun->update(['finished_at' => Carbon::parse('2026-08-14 10:00:00', 'UTC')]);
        $rejectedRun = $this->clinicalSynthesisRun($organization->getKey(), $client->getKey(), HumanReviewStatus::Rejected, [
            'client_summary' => 'Отклонённая новая сводка.',
        ]);
        $rejectedRun->update(['finished_at' => Carbon::parse('2026-08-15 10:00:00', 'UTC')]);

        $this->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertSee('Отклонено')
            ->assertSee('Последнее проверенное')
            ->assertSee('Предыдущая подтверждённая сводка.')
            ->assertDontSee('Отклонённая новая сводка.');
    }

    public function test_filament_session_cockpit_omits_clinical_summary_without_ai_permission(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $this->clinicalSynthesisRun($organization->getKey(), $client->getKey(), HumanReviewStatus::Accepted, [
            'client_summary' => 'Секретная клиническая сводка.',
        ]);

        $authorizer = Mockery::mock(OrganizationAuthorizer::class, [app(OrganizationContext::class)])->makePartial();
        $authorizer->shouldReceive('allows')->andReturnUsing(
            static fn (User $actor, Organization $currentOrganization, OrganizationPermission $permission): bool => $permission !== OrganizationPermission::ViewAiRuns,
        );
        $this->app->instance(OrganizationAuthorizer::class, $authorizer);

        $this->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client,
                'record' => $session,
            ], shouldGuessMissingParameters: true)))
            ->assertSuccessful()
            ->assertDontSee('Клиническое резюме')
            ->assertDontSee('Секретная клиническая сводка.');
    }

    public function test_filament_detail_page_exposes_authorized_nested_edit_navigation(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $session = $this->createSession($admin, $client, $specialist);
        $component = Livewire::actingAs($admin)
            ->test(ViewMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()]);
        $action = collect($component->instance()->getCachedHeaderActions())
            ->first(fn (Action $action): bool => $action->getName() === 'edit');

        self::assertInstanceOf(Action::class, $action);
        self::assertTrue($action->isVisible());
        self::assertSame(MedicalSessionResource::getUrl('edit', [
            'client' => $client,
            'record' => $session,
        ]), $action->getUrl());
        $component->assertSee('Редактировать');
    }

    public function test_filament_detail_page_hides_edit_navigation_when_update_is_denied(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $session = $this->createSession($admin, $client, $specialist);
        Gate::before(static fn (User $user, string $ability): ?bool => $ability === 'update' ? false : null);

        $component = Livewire::actingAs($admin)
            ->test(ViewMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()]);
        $action = collect($component->instance()->getCachedHeaderActions())
            ->first(fn (Action $action): bool => $action->getName() === 'edit');

        self::assertInstanceOf(Action::class, $action);
        self::assertFalse($action->isVisible());
        $component->assertDontSee('Редактировать');
    }

    public function test_filament_session_uses_structured_pain_scores_and_hides_legacy_global_score(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)->test(CreateMedicalSession::class, ['parentRecord' => $client]);
        self::assertNull($component->instance()->getSchemaComponent('form.pain_vas'));
        self::assertNull($component->instance()->getSchemaComponent('form.pain_not_measured'));
        $component
            ->fillForm([
                'occurred_at' => '2026-08-16 10:00',
                'specialist_id' => $specialist->getKey(),
                'pains' => [[
                    'name' => 'Шея',
                    'before_score' => 0,
                    'before_score_ui' => 0,
                    'after_score_ui' => 0,
                ]],
            ])
            ->set('data.pains.0.after_score', null)
            ->call('create')
            ->assertHasNoErrors();

        $session = MedicalSession::query()->where('client_id', $client->getKey())->latest('id')->firstOrFail();
        $pain = $session->pains()->sole();
        self::assertSame(0, $pain->before_score);
        self::assertNull($pain->after_score);
        self::assertNull(app(GetSession::class)->handle($admin, $session, $client)?->painVas);

        $edit = Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()]);
        self::assertNull($edit->instance()->getSchemaComponent('form.pain_vas'));
        self::assertNull($edit->instance()->getSchemaComponent('form.pain_not_measured'));
    }

    public function test_filament_create_form_prefills_profile_pains_for_the_first_session(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        app(UpdateMedicalProfile::class)->handle($admin, $client, new UpdateMedicalProfileCommand(
            pains: [
                ['name' => 'Шея', 'score' => 7],
                ['name' => 'Поясница', 'score' => 0],
            ],
            painsProvided: true,
        ));
        self::assertSame(['Шея', 'Поясница'], array_map(
            static fn (array $pain): string => $pain['name'],
            app(MedicalSessionPainInitializer::class)->defaultsForClient($client),
        ));

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client]);
        $pains = array_values($component->get('data.pains'));
        self::assertSame(['Шея', 'Поясница'], array_column($pains, 'name'));
        self::assertSame([7, 0], array_map(static fn (mixed $score): int => (int) $score, array_column($pains, 'before_score')));
        self::assertSame([null, null], array_column($pains, 'after_score'));
        self::assertSame([7, 0], array_map(static fn (mixed $score): int => (int) $score, array_column($pains, 'before_score_ui')));
        self::assertSame([0, 0], array_map(static fn (mixed $score): int => (int) $score, array_column($pains, 'after_score_ui')));
    }

    public function test_filament_create_form_prefills_active_clinical_test_protocol(): void
    {
        [$organization, $admin, $client] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $test = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'synthetic_create_protocol',
            'name' => 'Синтетический протокол',
            'section' => 'Синтетика',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client]);
        $results = array_values($component->get('data.test_results'));

        self::assertCount(1, $results);
        self::assertSame((int) $test->getKey(), (int) ($results[0]['test_id'] ?? 0));
        self::assertSame('Синтетика · Синтетический протокол', $results[0]['test_label'] ?? null);
        self::assertNull($results[0]['before_value_id'] ?? null);
        self::assertNull($results[0]['after_value_id'] ?? null);
    }

    public function test_create_form_keeps_clinical_test_protocol_after_live_date_update(): void
    {
        [$organization, $admin, $client] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $test = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'synthetic_live_protocol',
            'name' => 'Синтетический тест обновления',
            'section' => 'Синтетика',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client])
            ->set('data.occurred_at', '2026-08-16 10:00');
        $results = array_values($component->get('data.test_results'));

        self::assertCount(1, $results);
        self::assertSame((int) $test->getKey(), (int) ($results[0]['test_id'] ?? 0));
        self::assertSame('Синтетика · Синтетический тест обновления', $results[0]['test_label'] ?? null);
    }

    public function test_compact_catalog_definition_does_not_eager_load_full_test_metadata(): void
    {
        [$organization, $admin] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'compact_catalog_definition',
            'name' => 'Компактная definition',
            'section' => 'Основные тесты',
            'test_type' => 'T1',
            'catalog_config' => ['rows' => []],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $catalog = app(MedicalClinicalCatalog::class);
        $summary = $catalog->testSummaryDefinition((int) $organization->getKey(), (int) $definition->getKey());
        self::assertNotNull($summary);
        self::assertFalse($summary->relationLoaded('values'));
        self::assertFalse($summary->relationLoaded('causeLinks'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            ClinicalTestProtocol::summaryStateFor([[
                'test_id' => $definition->getKey(),
                'before_value_id' => null,
                'after_value_id' => null,
                'before_abnormal' => false,
                'after_abnormal' => false,
                'structured' => [],
            ]]);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        self::assertFalse(collect($queries)->contains(
            static fn (array $query): bool => str_contains(strtolower((string) $query['query']), 'medical_test_values'),
        ));

        $full = $catalog->testDefinition((int) $organization->getKey(), (int) $definition->getKey());
        self::assertNotNull($full);
        self::assertTrue($full->relationLoaded('values'));
        self::assertTrue($full->relationLoaded('causeLinks'));
    }

    public function test_structured_clinical_test_action_writes_back_to_the_repeater_item(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'structured_action_roundtrip',
            'name' => 'Структурированный тест',
            'section' => 'Специализированные тесты',
            'test_type' => 'T13',
            'catalog_config' => [
                'version' => 1,
                'rows' => [[
                    'key' => 'otto',
                    'label' => 'Отто',
                    'unit_options' => ['cm'],
                    'phase_options' => ['flexion', 'extension'],
                    'fixed_movement_phase' => 'flexion',
                ]],
                'measurement_units' => ['cm'],
                'rules' => ['index_violation' => [1, 2, 3], 'classification_enabled' => false],
            ],
            'catalog_set' => 'specialized',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $created = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-08-16 10:00:00', 'UTC'),
            testResults: [[
                'test_id' => $definition->getKey(),
                'structured' => ClinicalTestProtocol::stateFor([
                    ['test_id' => $definition->getKey()],
                ])[0]['structured'] ?? [],
            ]],
        ));
        $session = MedicalSession::query()->whereKey($created->id)->firstOrFail();

        $component = Livewire::actingAs($admin)->test(EditMedicalSession::class, [
            'parentRecord' => $client,
            'record' => $session->getKey(),
        ]);
        $results = $component->get('data.test_results');
        $itemKey = collect(is_array($results) ? $results : [])
            ->filter(static fn (mixed $row): bool => is_array($row) && (int) ($row['test_id'] ?? 0) === (int) $definition->getKey())
            ->keys()
            ->first();

        self::assertNotNull($itemKey);
        $itemKey = (string) $itemKey;
        $editor = Livewire::actingAs($admin)->test(ClinicalTestEditor::class, [
            'sessionId' => (int) $session->getKey(),
            'testId' => (int) $definition->getKey(),
        ]);
        $structured = $editor->get('data.structured');
        self::assertIsArray($structured);
        $structured['general_index'] = ['before' => 2, 'after' => 0];
        $structured['before']['rows'][0]['measurement'] = 12;
        $structured['before']['rows'][0]['unit'] = 'cm';
        $structured['after']['rows'][0]['measurement'] = 13;
        $structured['after']['rows'][0]['unit'] = 'cm';
        unset($structured['before']['rows'][0]['movement_phase'], $structured['after']['rows'][0]['movement_phase']);

        $editor
            ->set('data.test_id', (string) $definition->getKey())
            ->set('data.priority', true)
            ->set('data.priority_regions', ['otto'])
            ->set('data.structured', $structured)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('clinical-test-editor-saved')
            ->assertNotified('Тест сохранён в сеансе');

        $map = Livewire::actingAs($admin)->test(MedicalSessionTestMap::class, [
            'sessionId' => (int) $session->getKey(),
        ]);
        $savedState = ClinicalTestProtocol::editorStateFor($admin, $session->fresh(), $client, (int) $definition->getKey());
        $summary = ClinicalTestProtocol::summaryStateFor([$savedState])[0] ?? [];
        $map->call('refreshAfterEditorSave', (int) $session->getKey(), (int) $definition->getKey(), $summary);

        $updated = collect(array_values($map->get('data.test_results') ?? []))
            ->first(static fn (mixed $row): bool => is_array($row) && (int) ($row['test_id'] ?? 0) === (int) $definition->getKey());

        self::assertIsArray($updated);
        self::assertTrue((bool) ($updated['summary_only'] ?? false));
        self::assertStringContainsString('До заполнено', (string) ($updated['status_label'] ?? ''));
        self::assertStringContainsString('После заполнено', (string) ($updated['status_label'] ?? ''));
        self::assertTrue((bool) ($updated['priority'] ?? false));
        self::assertSame(['otto'], $updated['priority_regions'] ?? null);

        $reloaded = app(GetSession::class)->handle($admin, MedicalSession::query()->findOrFail($session->getKey()), $client);
        $reloadedTest = collect($reloaded?->testResults ?? [])
            ->first(static fn (mixed $row): bool => $row->testId === (int) $definition->getKey());

        self::assertNotNull($reloadedTest);
        self::assertEquals(12, $reloadedTest->structuredPayload['before']['rows'][0]['measurement'] ?? null);
        self::assertEquals(13, $reloadedTest->structuredPayload['after']['rows'][0]['measurement'] ?? null);
        self::assertTrue($reloadedTest->priority);
        self::assertSame(['otto'], $reloadedTest->priorityRegions);
        self::assertNotEmpty($editor->get('data'));

        $editor
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saveStatus', 'saved');

        $editor->assertSee('button[aria-pressed]');
    }

    public function test_session_test_map_lists_both_catalog_groups_with_stable_code_and_independent_expansion(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $main = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'session_map_main',
            'display_code' => 'O1',
            'name' => 'Основной тест карты',
            'section' => 'Основные тесты',
            'test_type' => 'T1',
            'catalog_config' => ['rows' => []],
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 10,
        ]);
        $specialized = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'session_map_specialized',
            'display_code' => 'C1',
            'name' => 'Специализированный тест карты',
            'section' => 'Специализированные тесты',
            'test_type' => 'T1',
            'catalog_config' => ['rows' => []],
            'catalog_set' => 'specialized',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 20,
        ]);
        $session = $this->createSession($admin, $client, $specialist);

        $map = Livewire::actingAs($admin)->test(MedicalSessionTestMap::class, [
            'sessionId' => (int) $session->getKey(),
        ]);
        $groups = $map->get('testGroups');

        self::assertCount(1, $groups['main']);
        self::assertCount(1, $groups['specialized']);
        self::assertSame(1, $groups['main'][0]['ordinal']);
        self::assertSame(2, $groups['specialized'][0]['ordinal']);
        self::assertSame('O1', $groups['main'][0]['display_code']);
        self::assertSame('C1', $groups['specialized'][0]['display_code']);
        self::assertSame('Не заполнено', $groups['main'][0]['status_label']);

        $map
            ->call('toggleTest', (int) $main->getKey())
            ->assertHasNoErrors();
        self::assertSame([(int) $main->getKey()], $map->get('expandedTestIds'));

        $map
            ->call('toggleTest', (int) $specialized->getKey())
            ->assertHasNoErrors();
        self::assertSame([
            (int) $main->getKey(),
            (int) $specialized->getKey(),
        ], $map->get('expandedTestIds'));

        $map->call('toggleTest', (int) $main->getKey());
        self::assertSame([(int) $specialized->getKey()], $map->get('expandedTestIds'));
        self::assertSame([
            (int) $main->getKey(),
            (int) $specialized->getKey(),
        ], $map->get('mountedTestIds'));
    }

    public function test_session_test_map_saves_multiple_root_causes_per_tier_in_one_common_section(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'session_map_root_cause_tiers',
            'display_code' => 'O1',
            'name' => 'Тест для эшелонов первопричин',
            'section' => 'Основные тесты',
            'test_type' => 'T1',
            'catalog_config' => ['rows' => []],
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 10,
        ]);
        $causes = collect(range(1, 3))->map(fn (int $number): MedicalCauseDefinition => MedicalCauseDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Причина для эшелона '.$number,
            'is_active' => true,
            'moderation_status' => MedicalCauseDefinition::MODERATION_ACTIVE,
            'sort_order' => $number,
        ]));

        $session = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-18 16:00:00', 'UTC'),
            rootCauses: [
                ['cause_id' => $causes[0]->getKey()],
                ['cause_id' => $causes[1]->getKey()],
                ['cause_id' => $causes[2]->getKey()],
            ],
        ));

        $map = Livewire::actingAs($admin)->test(MedicalSessionTestMap::class, [
            'sessionId' => (int) $session->getKey(),
        ]);
        $options = $map->get('rootCauseOptions');

        self::assertCount(3, $options);
        self::assertSame([[], [], []], [
            $map->get('rootCauseSelections.1'),
            $map->get('rootCauseSelections.2'),
            $map->get('rootCauseSelections.3'),
        ]);

        $keys = array_column($options, 'key');
        $map
            ->set('rootCauseSelections', [
                1 => [$keys[0], $keys[1]],
                2 => [$keys[2]],
                3 => [],
            ])
            ->call('saveRootCauseTiers')
            ->assertHasNoErrors()
            ->assertSet('rootCauseSaveStatus', 'saved');

        $reloaded = app(GetSession::class)->handle($admin, MedicalSession::findOrFail($session->getKey()), $client);
        self::assertNotNull($reloaded);
        self::assertSame([1, 1, 2], array_map(
            static fn ($rootCause): ?int => $rootCause->tier,
            $reloaded->rootCauses,
        ));

        $unsavedSelections = [
            1 => [$keys[1]],
            2 => [$keys[2]],
            3 => [$keys[0]],
        ];
        $map
            ->set('rootCauseSelections', $unsavedSelections)
            ->call('refreshAfterEditorSave', (int) $session->getKey(), (int) $definition->getKey(), [])
            ->assertSet('rootCauseSelections', $unsavedSelections)
            ->assertSet('rootCauseSelectionDirty', true);

        $otherSession = MedicalSession::query()->findOrFail($session->getKey());
        $otherSource = app(GetSession::class)->handle($admin, $otherSession, $client);
        self::assertNotNull($otherSource);
        $otherRoots = array_map(static fn ($rootCause): array => [
            'cause_id' => $rootCause->causeId,
            'tag_id' => $rootCause->tagId,
            'free_text' => $rootCause->freeText,
            'is_primary' => $rootCause->isPrimary,
            'status' => $rootCause->status,
            'region' => $rootCause->region,
            'influences' => $rootCause->influences,
            'tier' => $rootCause->tier,
        ], $otherSource->rootCauses);
        $otherRoots[0]['tier'] = 2;
        app(UpdateSession::class)->handle(
            $admin,
            $otherSession,
            UpdateSessionCommand::fromArray([
                'pain' => $otherSource->pain,
                'tests' => $otherSource->tests,
                'observations' => $otherSource->observations,
                'root_cause_hypothesis' => $otherSource->rootCauseHypothesis,
                'protocol' => $otherSource->protocol,
                'result' => $otherSource->result,
                'root_causes' => $otherRoots,
                'expected_snapshot' => app(MedicalSessionSnapshotHasher::class)->forSessionWithoutTestResults($otherSession),
            ]),
            $client,
        );

        $map
            ->call('saveRootCauseTiers')
            ->assertHasErrors(['session'])
            ->assertSet('rootCauseSaveStatus', 'conflict')
            ->assertSet('rootCauseSelections', $unsavedSelections);

        $concurrent = app(GetSession::class)->handle($admin, $otherSession->fresh(), $client);
        self::assertNotNull($concurrent);
        self::assertSame([2, 1, 2], array_map(
            static fn ($rootCause): ?int => $rootCause->tier,
            $concurrent->rootCauses,
        ));
        self::assertSame(1, substr_count($map->html(), 'data-testid="medical-session-root-cause-tiers"'));
        self::assertArrayNotHasKey('root_cause_tiers', $map->get('testGroups.main.0'));
    }

    public function test_stale_clinical_test_action_keeps_entered_values_and_does_not_redirect(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'stale_structured_action_roundtrip',
            'name' => 'Тест конфликта вкладок',
            'section' => 'Специализированные тесты',
            'test_type' => 'T13',
            'catalog_config' => [
                'version' => 1,
                'rows' => [[
                    'key' => 'otto',
                    'label' => 'Отто',
                    'unit_options' => ['cm'],
                    'phase_options' => ['flexion'],
                    'fixed_movement_phase' => 'flexion',
                ]],
                'measurement_units' => ['cm'],
                'rules' => ['index_violation' => [1, 2, 3], 'classification_enabled' => false],
            ],
            'catalog_set' => 'specialized',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $created = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-08-16 10:00:00', 'UTC'),
            testResults: [[
                'test_id' => $definition->getKey(),
                'structured' => ClinicalTestProtocol::stateFor([
                    ['test_id' => $definition->getKey()],
                ])[0]['structured'] ?? [],
            ]],
        ));
        $session = MedicalSession::query()->whereKey($created->id)->firstOrFail();

        $firstTab = Livewire::actingAs($admin)->test(EditMedicalSession::class, [
            'parentRecord' => $client,
            'record' => $session->getKey(),
        ]);
        $itemKey = collect($firstTab->get('data.test_results'))
            ->filter(static fn (mixed $row): bool => is_array($row) && (int) ($row['test_id'] ?? 0) === (int) $definition->getKey())
            ->keys()
            ->first();

        self::assertNotNull($itemKey);
        $itemKey = (string) $itemKey;
        self::assertTrue((bool) $firstTab->get("data.test_results.{$itemKey}.summary_only"));
        self::assertArrayNotHasKey('before', (array) $firstTab->get("data.test_results.{$itemKey}.structured"));

        $firstEditor = Livewire::actingAs($admin)->test(ClinicalTestEditor::class, [
            'sessionId' => (int) $session->getKey(),
            'testId' => (int) $definition->getKey(),
        ]);
        $secondEditor = Livewire::actingAs($admin)->test(ClinicalTestEditor::class, [
            'sessionId' => (int) $session->getKey(),
            'testId' => (int) $definition->getKey(),
        ]);
        $enteredState = $firstEditor->get('data');
        $actionRows = $enteredState['structured']['before']['rows'] ?? null;
        self::assertIsArray($actionRows);
        $actionRowKey = array_key_first($actionRows);
        self::assertNotNull($actionRowKey);
        $enteredState['structured']['before']['rows'][$actionRowKey]['measurement'] = 12;
        $enteredState['structured']['before']['rows'][$actionRowKey]['unit'] = 'cm';

        $firstTab->set('data.result', 'Несохранённое поле другой части карты');
        self::assertSame(
            'Несохранённое поле другой части карты',
            app(GetSession::class)->handle($admin, $session->fresh(), $client)?->result,
        );

        $otherTabState = $secondEditor->get('data');
        $otherTabState['structured']['before']['rows'][$actionRowKey]['measurement'] = 11;
        $otherTabState['structured']['before']['rows'][$actionRowKey]['unit'] = 'cm';
        $secondEditor
            ->set('data.structured', $otherTabState['structured'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('Тест сохранён в сеансе');

        $firstEditor
            ->set('data.structured', $enteredState['structured'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saveStatus', 'conflict')
            ->assertNotified('Изменения не сохранены');

        self::assertSame(12, (int) $firstEditor->get("data.structured.before.rows.{$actionRowKey}.measurement"));
        self::assertTrue((bool) $firstTab->get("data.test_results.{$itemKey}.summary_only"));
        self::assertArrayNotHasKey('before', (array) $firstTab->get("data.test_results.{$itemKey}.structured"));

        $reloaded = app(GetSession::class)->handle($admin, $session->fresh(), $client);
        self::assertNotNull($reloaded);
        self::assertSame('Несохранённое поле другой части карты', $reloaded->result);
        self::assertSame(11, $reloaded->testResults[0]->structuredPayload['before']['rows'][0]['measurement'] ?? null);

        $firstEditor->call('save')->assertNotified('Тест сохранён в сеансе');

        $reloadedAfterRetry = app(GetSession::class)->handle($admin, $session->fresh(), $client);
        self::assertNotNull($reloadedAfterRetry);
        self::assertSame('Несохранённое поле другой части карты', $reloadedAfterRetry->result);
        self::assertSame(12, $reloadedAfterRetry->testResults[0]->structuredPayload['before']['rows'][0]['measurement'] ?? null);
    }

    public function test_clinical_test_editor_tag_state_dehydrates_after_selection_changes(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $tag = MedicalProblemTag::query()->create([
            'organization_id' => $organization->getKey(),
            'name' => 'Тег для проверки состояния',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'filament_tag_state_roundtrip',
            'name' => 'Проверка состояния тегов',
            'section' => 'Основные тесты',
            'test_type' => 'T1',
            'catalog_config' => [
                'version' => 1,
                'tag_source' => 'problem_tags',
                'tag_selection_enabled' => true,
                'tag_ids' => [$tag->getKey()],
                'rows' => [['key' => 'region', 'label' => 'Регион', 'index_enabled' => true]],
                'rules' => ['index_violation' => [1, 2, 3]],
            ],
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $created = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-15 14:00:00', 'UTC'),
            testResults: [[
                'test_id' => $definition->getKey(),
                'structured' => [
                    'tag_ids' => [$tag->getKey()],
                    'general_index' => ['before' => 0, 'after' => 0],
                    'before' => ['rows' => [['key' => 'region', 'index' => 1]]],
                    'after' => ['rows' => [['key' => 'region', 'index' => 0]]],
                ],
            ]],
        ));
        $session = MedicalSession::query()->findOrFail($created->id);

        $editor = Livewire::actingAs($admin)->test(ClinicalTestEditor::class, [
            'sessionId' => (int) $session->getKey(),
            'testId' => (int) $definition->getKey(),
        ]);
        $editor->set('data.tag_selection.tag_ids', []);
        self::assertSame([], $editor->get('data.tag_selection.tag_ids'));
        $editor
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('Тест сохранён в сеансе');

        $reloaded = app(GetSession::class)->handle($admin, MedicalSession::query()->findOrFail($session->getKey()), $client);
        self::assertNotNull($reloaded);
        self::assertSame([], $reloaded->testResults[0]->structuredPayload['tag_ids'] ?? null);
    }

    public function test_filament_hypothesis_state_dehydrates_after_direction_changes(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $preset = collect(MedicalStage1BCatalogPreset::definitions())->firstWhere('key', 'medical_test_035');
        self::assertIsArray($preset);
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'filament_hypothesis_state_roundtrip',
            'name' => 'Проверка гипотезы направления',
            'section' => 'Основные тесты',
            'test_type' => $preset['type'],
            'catalog_config' => $preset['configuration'],
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $directionKeys = array_keys(MedicalStage1BCatalogPreset::violationDirections());
        $beforeRows = array_map(
            static fn (string $key): array => ['key' => $key, 'answer' => 'yes'],
            $directionKeys,
        );
        $created = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-16 14:00:00', 'UTC'),
            testResults: [[
                'test_id' => $definition->getKey(),
                'structured' => [
                    'before' => ['rows' => $beforeRows],
                    'after' => ['rows' => []],
                    'hypothesis_keys' => ['mechanical'],
                ],
            ]],
        ));
        $session = MedicalSession::query()->findOrFail($created->id);
        $component = Livewire::actingAs($admin)->test(EditMedicalSession::class, [
            'parentRecord' => $client,
            'record' => $session->getKey(),
        ]);
        $itemKey = collect($component->get('data.test_results'))
            ->filter(static fn (mixed $row): bool => is_array($row) && (int) ($row['test_id'] ?? 0) === (int) $definition->getKey())
            ->keys()
            ->first();

        self::assertNotNull($itemKey);
        $itemKey = (string) $itemKey;
        $editorState = $component->instance()->clinicalTestEditorState((int) $definition->getKey());
        $actionRows = $editorState['structured']['before']['rows'] ?? null;
        self::assertIsArray($actionRows);
        foreach (array_keys($actionRows) as $rowKey) {
            $editorState['structured']['before']['rows'][$rowKey]['answer'] = 'no';
        }

        $updatedActionRows = $editorState['structured']['before']['rows'];
        $updatedActionRow = is_array($updatedActionRows) ? collect($updatedActionRows)->first() : null;
        self::assertSame(
            'no',
            is_array($updatedActionRow) ? ($updatedActionRow['answer'] ?? null) : null,
        );

        $component
            ->call('saveClinicalTestEditor', (int) $session->getKey(), (int) $definition->getKey(), $editorState, [
                'structured' => $editorState['structured'],
            ])
            ->assertHasNoErrors();

        $reloaded = app(GetSession::class)->handle($admin, MedicalSession::query()->findOrFail($session->getKey()), $client);
        self::assertNotNull($reloaded);
        self::assertSame([], $reloaded->testResults[0]->structuredPayload['hypothesis_keys'] ?? null);
        self::assertSame('no', $reloaded->testResults[0]->structuredPayload['before']['rows'][0]['answer'] ?? null);
    }

    public function test_filament_state_restores_configured_direction_rows_after_empty_payload_reload(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $preset = collect(MedicalStage1BCatalogPreset::definitions())->firstWhere('key', 'medical_test_035');
        self::assertIsArray($preset);
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $organization->getKey(),
            'key' => 'filament_direction_rows_after_empty_payload',
            'name' => 'Проверка строк направлений',
            'section' => 'Основные тесты',
            'test_type' => $preset['type'],
            'catalog_config' => $preset['configuration'],
            'catalog_set' => 'main',
            'default_in_session' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $directionKeys = array_keys(MedicalStage1BCatalogPreset::violationDirections());
        $created = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: CarbonImmutable::parse('2026-12-16 15:00:00', 'UTC'),
            testResults: [[
                'test_id' => $definition->getKey(),
                'structured' => ['before' => [], 'after' => []],
            ]],
        ));
        $session = MedicalSession::query()->findOrFail($created->id);

        $component = Livewire::actingAs($admin)->test(EditMedicalSession::class, [
            'parentRecord' => $client,
            'record' => $session->getKey(),
        ]);
        $itemKey = collect($component->get('data.test_results'))
            ->filter(static fn (mixed $row): bool => is_array($row) && (int) ($row['test_id'] ?? 0) === (int) $definition->getKey())
            ->keys()
            ->first();

        self::assertNotNull($itemKey);
        $actionState = $component->instance()->clinicalTestEditorState((int) $definition->getKey())['structured'] ?? null;
        self::assertIsArray($actionState);
        self::assertSame($directionKeys, array_map(
            static fn (mixed $row): string => (string) ($row['key'] ?? ''),
            array_values($actionState['before']['rows'] ?? []),
        ));
        self::assertCount(count($directionKeys), $actionState['after']['rows'] ?? []);
    }

    public function test_session_pain_frequency_and_time_are_optional_with_safe_defaults(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client]);

        $component
            ->fillForm([
                'occurred_at' => '2026-08-16 10:00',
                'specialist_id' => $specialist->getKey(),
                'pains' => [[
                    'name' => 'Шея',
                    'before_score' => 5,
                    'before_score_ui' => 5,
                    'after_score_ui' => 0,
                ]],
            ])
            ->set('data.pains.0.after_score', null)
            ->call('create')
            ->assertHasNoErrors();

        $pain = MedicalSession::query()
            ->where('organization_id', $organization->getKey())
            ->where('client_id', $client->getKey())
            ->sole()
            ->pains()
            ->sole();

        self::assertSame('unspecified', $pain->frequency_mode);
        self::assertSame(['all'], $pain->time_of_day);
    }

    public function test_filament_create_session_over_livewire_creates_for_fixed_parent_client_and_encrypts_clinical_fields(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client]);

        self::assertNull($component->instance()->getSchemaComponent('form.pain_vas'));
        self::assertNull($component->instance()->getSchemaComponent('form.pain_not_measured'));
        $component
            ->fillForm([
                'occurred_at' => '2026-08-16 10:00',
                'specialist_id' => $specialist->getKey(),
                'pain' => 'Сильная боль в шее',
                'tests' => 'МРТ шейного отдела',
                'observations' => 'Сглаженный лордоз',
                'root_cause_hypothesis' => 'Дисфункция сустава',
                'protocol' => 'Мануальная терапия 3 сеанса',
                'result' => 'Улучшение состояния',
            ]);

        $component
            ->call('create')
            ->assertHasNoErrors();

        $session = MedicalSession::query()
            ->where('organization_id', $organization->getKey())
            ->where('client_id', $client->getKey())
            ->sole();

        self::assertSame($specialist->getKey(), $session->specialist_id);
        self::assertNull($session->booking_id);
        self::assertStringNotContainsString('Сильная боль', (string) $session->pain);
        self::assertStringNotContainsString('МРТ шейного отдела', (string) $session->tests);

        $retrieved = app(GetSession::class)->handle($admin, $session, $client);
        self::assertSame('Сильная боль в шее', $retrieved?->pain);
        self::assertNull($retrieved?->painVas);
    }

    public function test_filament_create_session_denies_cross_organization_actor_for_parent_client(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        [$otherOrg, $otherAdmin] = $this->fixture();
        $this->resolveFilamentContext($otherAdmin, $otherOrg);

        $createUrl = $this->relativeUrl(CreateMedicalSession::getUrl([
            'client' => $client->getKey(),
        ], shouldGuessMissingParameters: true));

        $response = $this
            ->actingAs($otherAdmin)
            ->get($createUrl);

        $response->assertNotFound();
    }

    public function test_filament_create_session_rejects_invalid_specialist_identifier(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        session()->flush();

        $nonexistentSpecialistId = 999999999;

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client])
            ->fillForm([
                'occurred_at' => '2026-08-16 10:00',
                'specialist_id' => $nonexistentSpecialistId,
                'pain' => 'Без специалиста',
            ])
            ->call('create');

        $component->assertHasErrors();
        self::assertSame(0, MedicalSession::query()->where('client_id', $client->getKey())->count());
    }

    public function test_filament_edit_session_loads_decrypted_fields_via_get_session_and_persists_full_snapshot(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $session = $this->createSession(
            $admin,
            $client,
            $specialist,
            pain: 'Первоначальная боль',
            protocol: 'Первоначальный протокол',
            painVas: 4,
        );

        $component = Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->fillForm([
                'pain' => 'Обновлённая боль',
                'tests' => '',
                'observations' => '',
                'root_cause_hypothesis' => '',
                'protocol' => 'Расширенный протокол',
                'result' => '',
            ]);

        $component
            ->call('save')
            ->assertHasNoErrors();

        $updated = app(GetSession::class)->handle($admin, MedicalSession::findOrFail($session->getKey()), $client);

        self::assertSame('Обновлённая боль', $updated?->pain);
        self::assertSame(4, $updated?->painVas);
        self::assertSame('Расширенный протокол', $updated->protocol);
        self::assertNull($updated->tests);
        self::assertNull($updated->observations);
        self::assertNull($updated->rootCauseHypothesis);
        self::assertNull($updated->result);

        // Structural immutability under edit path.
        $raw = DB::table('medical_sessions')->where('id', $session->getKey())->first();
        self::assertSame((int) $session->organization_id, (int) $raw->organization_id);
        self::assertSame((int) $session->client_id, (int) $raw->client_id);
        self::assertSame((int) $session->specialist_id, (int) $raw->specialist_id);
        $expectedOccurredAt = $session->occurred_at->copy()->utc();
        $actualOccurredAt = Carbon::parse((string) $raw->occurred_at)->utc();
        self::assertTrue($expectedOccurredAt->equalTo($actualOccurredAt));
    }

    public function test_filament_edit_session_keeps_invalid_clinical_draft_and_allows_correction(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $session = $this->createSession($admin, $client, $specialist, pain: 'Исходная боль');
        $component = Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->fillForm([
                'pain' => ['Неверный формат'],
                'protocol' => 'Черновик протокола',
            ])
            ->call('save')
            ->assertHasErrors(['data.pain'])
            ->assertNotified('Не удалось сохранить. Исправьте отмеченные поля.')
            ->assertSet('data.pain', ['Неверный формат'])
            ->assertSet('data.protocol', 'Черновик протокола');

        self::assertSame('Исходная боль', app(GetSession::class)->handle($admin, $session->fresh(), $client)?->pain);

        $component
            ->fillForm(['pain' => 'Исправленная боль'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Сеанс обновлён');

        self::assertSame('Исправленная боль', app(GetSession::class)->handle($admin, $session->fresh(), $client)?->pain);
        self::assertSame('Черновик протокола', app(GetSession::class)->handle($admin, $session->fresh(), $client)?->protocol);
    }

    public function test_filament_session_ai_actions_are_reserved_without_mutation(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $created = app(CreateSession::class)->handle($admin, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: Carbon::parse('2026-08-16 10:00:00', 'UTC'),
            protocol: 'Исторический монолитный протокол',
            result: 'Исходный ручной результат',
        ));
        $session = MedicalSession::query()->whereKey($created->id)->firstOrFail();

        $component = Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()]);
        $prepareAction = $component->instance()->getSchema('form')?->getAction('prepareClinicalSessionAi');
        self::assertInstanceOf(Action::class, $prepareAction);
        self::assertTrue($prepareAction->isVisible());
        self::assertFalse($prepareAction->isDisabled());

        $component
            ->assertSee('ИИ-помощник сеанса')
            ->assertSee('Подготовить с ИИ')
            ->assertActionVisible('suggestSessionPainTags')
            ->assertActionExists('acceptSessionPainTags')
            ->mountAction('suggestSessionPainTags')
            ->assertFormFieldExists('pain_id')
            ->unmountAction()
            ->assertFormComponentActionExists('protocol', 'fillProtocol')
            ->assertFormComponentActionDisabled('protocol', 'fillProtocol')
            ->fillForm([
                'protocol' => 'Ручной пошаговый протокол пока не заполнен',
                'result' => 'Ручная правка специалиста',
            ])
            ->call('save')
            ->assertHasNoErrors();

        self::assertSame(
            'Ручная правка специалиста',
            app(GetSession::class)->handle($admin, $session->fresh(), $client)?->result,
        );
        self::assertSame(
            'Ручной пошаговый протокол пока не заполнен',
            app(GetSession::class)->handle($admin, $session->fresh(), $client)?->protocol,
        );
    }

    public function test_session_preparation_has_no_deferred_clinical_acceptance_targets(): void
    {
        self::assertSame(
            [ClinicalSessionAiDraftTarget::Result],
            array_values(array_filter(
                ClinicalSessionAiDraftTarget::cases(),
                static fn (ClinicalSessionAiDraftTarget $target): bool => $target->isAvailable(),
            )),
        );
    }

    public function test_filament_session_document_ai_action_scopes_options_to_the_current_client(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $owned = $this->medicalDocument($organization, $admin, $client, 'Томография клиента.pdf');
        $otherClient = Client::factory()->forOrganization($organization)->create();
        $foreign = $this->medicalDocument($organization, $admin, $otherClient, 'Чужой документ.pdf');
        $run = AiRun::make();
        $dispatcher = Mockery::mock(DispatchAsyncAiRun::class);
        $dispatcher->shouldReceive('handle')
            ->once()
            ->withArgs(function (?User $actor, AiRunRequest $request) use ($admin, $client, $session, $owned): bool {
                $references = array_map(
                    static fn (AiInputReference $reference): array => $reference->toArray(),
                    $request->inputReferences,
                );

                return $actor?->is($admin)
                    && $request->clientId === (int) $client->getKey()
                    && $request->workflowKey === 'clinical_document_extraction'
                    && $request->idempotencyKey !== null
                    && strlen($request->idempotencyKey) <= 120
                    && $references === [
                        ['type' => 'client', 'id' => $client->getKey()],
                        ['type' => 'medical_session', 'id' => $session->getKey()],
                        ['type' => 'medical_attachment', 'id' => $owned->getKey()],
                    ];
            })
            ->andReturn($run);
        $this->app->instance(DispatchAsyncAiRun::class, $dispatcher);

        $component = Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->call('mountAction', 'analyzeClinicalDocument', [], ['schemaComponent' => 'form']);
        $select = $component->instance()->getSchemaComponent('mountedActionSchema0.attachment_id');

        self::assertInstanceOf(Select::class, $select);
        self::assertArrayHasKey($owned->getKey(), $select->getOptions());
        self::assertArrayNotHasKey($foreign->getKey(), $select->getOptions());
        $component
            ->setActionData(['attachment_id' => $owned->getKey()])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Разбор документа запущен');
    }

    public function test_filament_session_document_ai_review_preserves_original_and_does_not_change_session_fields(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist, pain: 'Подтверждённая боль');
        $document = $this->medicalDocument($organization, $admin, $client, 'Заключение МРТ.pdf');
        $payload = [
            'exam_type' => 'МРТ',
            'anatomical_region' => 'Область исследования',
            'key_findings' => [['location' => 'Зона исследования', 'pathology' => 'Наблюдение из документа', 'size_mm' => null, 'impact' => 'Не определено']],
            'structural_deformations' => [],
            'critical_flags' => [],
            'plain_summary' => 'Оригинальное извлечение фактов.',
        ];
        $run = $this->clinicalDocumentRun(
            $organization->getKey(),
            $client->getKey(),
            $session->getKey(),
            $document->getKey(),
            HumanReviewStatus::PendingReview,
            $payload,
        );
        $originalCiphertext = AiRunPayload::query()->where('ai_run_id', $run->getKey())->value('encrypted_output_payload');

        $component = Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->call('mountAction', 'openClinicalDocumentAiDraft', [], ['schemaComponent' => 'form']);

        $component
            ->assertActionDataSet(['run_id' => $run->getKey()])
            ->assertFormFieldExists('original_output')
            ->assertFormFieldExists('edited_output')
            ->assertFormFieldExists('sources')
            ->assertSee('Заключение МРТ.pdf');

        $component
            ->setActionData(['edited_output' => 'Проверенные сведения специалиста'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Результат документа принят и сохранён в истории');

        self::assertSame(HumanReviewStatus::EditedAndAccepted, $run->fresh()->human_review_status);
        self::assertSame($originalCiphertext, AiRunPayload::query()->where('ai_run_id', $run->getKey())->value('encrypted_output_payload'));
        self::assertSame('Подтверждённая боль', app(GetSession::class)->handle($admin, $session->fresh(), $client)?->pain);
        self::assertSame('Проверенные сведения специалиста', app(GetClinicalAiResult::class)->handle($admin, $run->getKey(), $client->getKey())->humanEditedOutput);
    }

    public function test_filament_session_document_ai_rejection_and_reload_show_durable_history(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $document = $this->medicalDocument($organization, $admin, $client, 'Выписка клиента.pdf');
        $run = $this->clinicalDocumentRun(
            $organization->getKey(),
            $client->getKey(),
            $session->getKey(),
            $document->getKey(),
            HumanReviewStatus::PendingReview,
            [
                'exam_type' => 'Выписка',
                'anatomical_region' => 'Не указано',
                'key_findings' => [],
                'structural_deformations' => [],
                'critical_flags' => [],
                'plain_summary' => 'Результат для отклонения.',
            ],
        );

        Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->call('mountAction', 'rejectClinicalDocumentAiDraft', [], ['schemaComponent' => 'form'])
            ->setActionData([
                'reason_code' => HumanReviewReasonCode::IncorrectContent->value,
                'notes' => 'Нужна дополнительная проверка источника.',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Результат документа отклонён и сохранён в истории');

        self::assertSame(HumanReviewStatus::Rejected, $run->fresh()->human_review_status);
        Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->assertSee('session-document-ai-panel', false)
            ->assertSee('Выписка клиента.pdf')
            ->assertSee('Отклонено');
    }

    public function test_filament_session_document_ai_panel_polls_while_generation_is_in_progress(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $document = $this->medicalDocument($organization, $admin, $client, 'Ожидаемый документ.pdf');
        $run = $this->clinicalDocumentRun(
            $organization->getKey(),
            $client->getKey(),
            $session->getKey(),
            $document->getKey(),
            HumanReviewStatus::PendingReview,
            [],
            AiRunStatus::Running,
        );

        Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->assertSee('wire:poll.5s', false);
    }

    public function test_filament_session_document_ai_draft_review_action_mounts_the_editable_result(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $run = $this->clinicalSynthesisRun(
            $organization->getKey(),
            $client->getKey(),
            HumanReviewStatus::PendingReview,
            ['client_summary' => 'Фактический черновик для проверки'],
            ClinicalSynthesizerWorkflow::SessionDraft->value,
        );
        $run->update([
            'input_references' => [['type' => 'medical_session', 'id' => $session->getKey()]],
        ]);

        Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->call('mountAction', 'openClinicalSessionAiDraft', [], ['schemaComponent' => 'form'])
            ->assertActionMounted([
                'name' => 'openClinicalSessionAiDraft',
                'context' => ['schemaComponent' => 'form'],
            ])
            ->assertActionDataSet(['run_id' => $run->getKey()])
            ->assertFormFieldExists('edited_output')
            ->assertFormFieldExists('target')
            ->assertFormFieldExists('sources');
    }

    public function test_filament_session_synthesis_draft_shows_the_exact_reviewed_document_run_source(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $document = $this->medicalDocument($organization, $admin, $client, 'Выписка источника.pdf');
        $documentRun = $this->clinicalDocumentRun(
            $organization->getKey(),
            $client->getKey(),
            $session->getKey(),
            $document->getKey(),
            HumanReviewStatus::EditedAndAccepted,
            [
                'exam_type' => 'Выписка',
                'anatomical_region' => 'Не указано',
                'key_findings' => [],
                'structural_deformations' => [],
                'critical_flags' => [],
                'plain_summary' => 'Проверенный факт источника.',
            ],
        );
        $synthesisRun = $this->clinicalSynthesisRun(
            $organization->getKey(),
            $client->getKey(),
            HumanReviewStatus::PendingReview,
            ['client_summary' => 'Фактический черновик для проверки'],
            ClinicalSynthesizerWorkflow::SessionDraft->value,
        );
        $synthesisRun->update([
            'input_references' => [
                ['type' => 'client', 'id' => $client->getKey()],
                ['type' => 'medical_session', 'id' => $session->getKey()],
                ['type' => 'ai_run', 'id' => $documentRun->getKey()],
            ],
        ]);

        Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->call('mountAction', 'openClinicalSessionAiDraft', [], ['schemaComponent' => 'form'])
            ->assertSee('Выписка источника.pdf')
            ->assertSee('AiRun #'.$documentRun->getKey());
    }

    public function test_filament_session_ai_review_action_has_no_background_polling(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $run = $this->clinicalSynthesisRun(
            $organization->getKey(),
            $client->getKey(),
            HumanReviewStatus::PendingReview,
            ['client_summary' => 'Фактический черновик для проверки'],
            ClinicalSynthesizerWorkflow::SessionDraft->value,
        );
        $run->update([
            'input_references' => [['type' => 'medical_session', 'id' => $session->getKey()]],
        ]);

        Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->call('mountAction', 'openClinicalSessionAiDraft', [], ['schemaComponent' => 'form'])
            ->assertDontSee('wire:poll.5s', false)
            ->assertActionMounted([
                'name' => 'openClinicalSessionAiDraft',
                'context' => ['schemaComponent' => 'form'],
            ])
            ->assertActionDataSet(['run_id' => $run->getKey()]);
    }

    public function test_filament_session_ai_panel_polls_while_generation_is_in_progress(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);
        $session = $this->createSession($admin, $client, $specialist);
        $run = $this->clinicalSynthesisRun(
            $organization->getKey(),
            $client->getKey(),
            HumanReviewStatus::PendingReview,
            ['client_summary' => 'Фактический черновик готовится'],
            ClinicalSynthesizerWorkflow::SessionDraft->value,
        );
        $run->update([
            'status' => AiRunStatus::Running,
            'input_references' => [['type' => 'medical_session', 'id' => $session->getKey()]],
        ]);

        Livewire::actingAs($admin)
            ->test(EditMedicalSession::class, ['parentRecord' => $client, 'record' => $session->getKey()])
            ->assertSee('wire:poll.5s', false);
    }

    public function test_filament_create_form_reserves_result_action_without_stage_one_ai(): void
    {
        [$organization, $admin, $client] = $this->fixture();
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client])
            ->fillForm(['result' => 'Ручной результат без ИИ']);

        self::assertNotNull($component->instance()->getSchemaComponent('form.result'));
        $component->assertSet('data.result', 'Ручной результат без ИИ');
        self::assertSame(0, MedicalSession::query()->where('client_id', $client->getKey())->count());

    }

    public function test_filament_edit_session_rejects_forged_same_organization_other_client_record(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $otherClient = Client::factory()->forOrganization($organization)->create();
        $this->resolveFilamentContext($admin, $organization);

        $alien = $this->createSession($admin, $otherClient, $specialist);

        $this
            ->actingAs($admin)
            ->get($this->relativeUrl(EditMedicalSession::getUrl([
                'client' => $client->getKey(),
                'record' => $alien->getKey(),
            ], shouldGuessMissingParameters: true)))
            ->assertNotFound();
    }

    public function test_filament_view_session_rejects_forged_same_organization_other_client_record(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $otherClient = Client::factory()->forOrganization($organization)->create();
        $this->resolveFilamentContext($admin, $organization);

        $alien = $this->createSession($admin, $otherClient, $specialist);

        $this
            ->actingAs($admin)
            ->get($this->relativeUrl(ViewMedicalSession::getUrl([
                'client' => $client->getKey(),
                'record' => $alien->getKey(),
            ], shouldGuessMissingParameters: true)))
            ->assertNotFound();
    }

    public function test_specialist_select_options_present_inactive_specialists_after_active(): void
    {
        [$organization, $admin, $client] = $this->fixture();
        $active = Specialist::factory()->forOrganization($organization)->create(['display_name' => '000 Активный Специалист']);
        $inactive = Specialist::factory()->inactive()->forOrganization($organization)->create(['display_name' => '999 Архивный Специалист']);
        $foreignOrganization = Organization::factory()->create();
        $foreign = Specialist::factory()->forOrganization($foreignOrganization)->create(['display_name' => 'Чужой Специалист']);
        Specialist::factory()->count(55)->forOrganization($organization)->create();
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client]);
        $select = $component->instance()->getSchemaComponent('form.specialist_id');

        self::assertInstanceOf(Select::class, $select);
        self::assertTrue($select->isPreloaded());
        $initialOptions = $select->getOptions();
        self::assertCount(50, $initialOptions);
        self::assertSame('000 Активный Специалист (активен)', $initialOptions[$active->getKey()] ?? null);
        self::assertArrayNotHasKey($foreign->getKey(), $initialOptions);
        self::assertSame('000 Активный Специалист (активен)', $select->getSearchResults('Активный')[$active->getKey()] ?? null);
        self::assertSame('999 Архивный Специалист (неактивен)', $select->getSearchResults('Архивный')[$inactive->getKey()] ?? null);
        self::assertArrayNotHasKey($foreign->getKey(), $select->getSearchResults('Чужой'));
        self::assertCount(50, $select->getSearchResults(''));

        $component->fillForm(['specialist_id' => $active->getKey()]);
        $select = $component->instance()->getSchemaComponent('form.specialist_id');
        self::assertInstanceOf(Select::class, $select);
        self::assertSame((string) $active->getKey(), (string) $select->getState());
        self::assertSame('000 Активный Специалист (активен)', $select->getOptionLabel());

        $component->fillForm(['specialist_id' => $inactive->getKey()]);
        $select = $component->instance()->getSchemaComponent('form.specialist_id');
        self::assertInstanceOf(Select::class, $select);
        self::assertSame((string) $inactive->getKey(), (string) $select->getState());
        self::assertSame('999 Архивный Специалист (неактивен)', $select->getOptionLabel());

        $component->fillForm(['specialist_id' => $foreign->getKey()]);
        $select = $component->instance()->getSchemaComponent('form.specialist_id');
        self::assertInstanceOf(Select::class, $select);
        self::assertNull($select->getOptionLabel(false));
    }

    public function test_create_session_specialist_select_uses_filament_dynamic_search_beyond_initial_options(): void
    {
        [$organization, $admin, $client] = $this->fixture();

        for ($index = 1; $index <= 55; $index++) {
            Specialist::factory()->forOrganization($organization)->create([
                'display_name' => 'A Specialist '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            ]);
        }

        $target = Specialist::factory()->forOrganization($organization)->create([
            'display_name' => 'Z Target Specialist',
        ]);
        $otherOrganization = Organization::factory()->create();
        $foreign = Specialist::factory()->forOrganization($otherOrganization)->create([
            'display_name' => 'Z Target Specialist',
        ]);
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client]);
        $select = $component->instance()->getSchemaComponent('form.specialist_id');

        self::assertInstanceOf(Select::class, $select);
        self::assertTrue($select->hasDynamicOptions());
        self::assertTrue($select->hasDynamicSearchResults());

        $initialOptions = $select->getOptionsForJs();
        self::assertCount(50, $initialOptions);
        self::assertFalse(collect($initialOptions)->contains('value', (string) $target->getKey()));

        $searchResults = $component->instance()->callSchemaComponentMethod(
            'form.specialist_id',
            'getSearchResultsForJs',
            ['search' => 'Z Target Specialist'],
        );

        self::assertSame([
            ['label' => 'Z Target Specialist (активен)', 'value' => (string) $target->getKey(), 'isDisabled' => false],
        ], $searchResults);
        self::assertFalse(collect($searchResults)->contains('value', (string) $foreign->getKey()));
        self::assertStringContainsString('hasDynamicSearchResults: true', $component->html());
    }

    public function test_booking_select_narrowed_to_parent_client_and_selected_specialist(): void
    {
        [$organization, $admin, $client, $specialist] = $this->fixture();
        $otherClient = Client::factory()->forOrganization($organization)->create();
        $service = Service::factory()->forOrganization($organization)->create();
        $matching = Booking::factory()
            ->forOrganization($organization)
            ->forClient($client)
            ->forSpecialist($specialist)
            ->forService($service)
            ->create([
                'starts_at' => '2026-08-16 10:00:00',
                'ends_at' => '2026-08-16 11:00:00',
                'blocking_ends_at' => '2026-08-16 11:00:00',
            ]);
        $alienClient = Booking::factory()
            ->forOrganization($organization)
            ->forClient($otherClient)
            ->forSpecialist($specialist)
            ->forService($service)
            ->create([
                'starts_at' => '2026-08-16 12:00:00',
                'ends_at' => '2026-08-16 13:00:00',
                'blocking_ends_at' => '2026-08-16 13:00:00',
            ]);
        $otherSpecialist = Specialist::factory()->forOrganization($organization)->create();
        $alienSpecialist = Booking::factory()
            ->forOrganization($organization)
            ->forClient($client)
            ->forSpecialist($otherSpecialist)
            ->forService($service)
            ->create([
                'starts_at' => '2026-08-16 10:00:00',
                'ends_at' => '2026-08-16 11:00:00',
                'blocking_ends_at' => '2026-08-16 11:00:00',
            ]);
        Booking::factory()
            ->count(51)
            ->forOrganization($organization)
            ->forClient($client)
            ->forSpecialist($specialist)
            ->forService($service)
            ->sequence(static function (Sequence $sequence): array {
                $startsAt = Carbon::parse('2026-08-17 10:00:00', 'UTC')->addHours($sequence->index * 2);

                return [
                    'starts_at' => $startsAt,
                    'ends_at' => $startsAt->copy()->addHour(),
                    'blocking_ends_at' => $startsAt->copy()->addHour(),
                ];
            })
            ->create();
        $this->resolveFilamentContext($admin, $organization);

        $component = Livewire::actingAs($admin)
            ->test(CreateMedicalSession::class, ['parentRecord' => $client])
            ->fillForm(['specialist_id' => $specialist->getKey()]);
        $select = $component->instance()->getSchemaComponent('form.booking_id');

        self::assertInstanceOf(Select::class, $select);
        self::assertArrayHasKey($matching->getKey(), $select->getSearchResults((string) $matching->getKey()));
        self::assertArrayNotHasKey($alienClient->getKey(), $select->getSearchResults((string) $alienClient->getKey()));
        self::assertArrayNotHasKey($alienSpecialist->getKey(), $select->getSearchResults((string) $alienSpecialist->getKey()));
        self::assertCount(50, $select->getSearchResults(''));

        $component->fillForm([
            'specialist_id' => $specialist->getKey(),
            'booking_id' => $alienClient->getKey(),
        ]);
        $select = $component->instance()->getSchemaComponent('form.booking_id');
        self::assertInstanceOf(Select::class, $select);
        self::assertNull($select->getOptionLabel(false));
    }

    /**
     * @return array{Organization, User, Client, Specialist}
     */
    private function fixture(): array
    {
        $organization = Organization::factory()->create(['timezone' => 'UTC']);
        OrganizationFeatureFlag::factory()->forOrganization($organization)->create([
            'feature_key' => OrganizationFeature::ClientRecords->value,
            'enabled' => true,
        ]);
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        $admin->forceFill(['app_authentication_secret' => 'test-secret'])->save();
        $client = Client::factory()->forOrganization($organization)->create(['timezone' => 'UTC']);
        $specialist = Specialist::factory()->forOrganization($organization)->create(['timezone' => 'UTC']);
        app(OrganizationContext::class)->set($organization);

        return [$organization, $admin, $client, $specialist];
    }

    private function resolveFilamentContext(User $user, Organization $organization): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config()->set('tenancy.default_organization_id', $organization->getKey());
        app(OrganizationContext::class)->set($organization);
    }

    private function createSession(
        User $actor,
        Client $client,
        Specialist $specialist,
        ?Carbon $occurredAt = null,
        ?string $pain = null,
        ?string $protocol = null,
        ?int $painVas = null,
    ): MedicalSession {
        $result = app(CreateSession::class)->handle($actor, $client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: $occurredAt ?? Carbon::now('UTC'),
            pain: $pain ?? 'Тестовая боль',
            protocol: $protocol,
            painVas: $painVas,
        ));

        return MedicalSession::query()
            ->where('organization_id', $result->organizationId)
            ->where('id', $result->id)
            ->firstOrFail();
    }

    private function clinicalSynthesisRun(
        int $organizationId,
        int $clientId,
        HumanReviewStatus $reviewStatus,
        array $payload,
        string $workflowKey = ClinicalSynthesizerWorkflow::Summary->value,
    ): AiRun {
        $run = AiRun::create([
            'organization_id' => $organizationId,
            'capability' => AiCapability::ClinicalSynthesizer,
            'workflow_key' => $workflowKey,
            'origin' => AiRunOrigin::User,
            'execution_mode' => AiExecutionMode::Async,
            'client_id' => $clientId,
            'status' => AiRunStatus::Succeeded,
            'human_review_status' => $reviewStatus,
            'input_references' => [['type' => 'client', 'id' => $clientId]],
            'context_provenance' => [],
            'token_usage' => [],
        ]);
        $encodedPayload = json_encode($payload, JSON_THROW_ON_ERROR);
        $encryptor = app(MedicalEncryptorInterface::class);
        AiRunPayload::create([
            'organization_id' => $organizationId,
            'ai_run_id' => $run->getKey(),
            'encryption_key_version' => 1,
            'encrypted_output_payload' => $encryptor->encryptField($organizationId, $encodedPayload, 1),
            'encrypted_output_text' => $encryptor->encryptField($organizationId, $encodedPayload, 1),
        ]);

        return $run;
    }

    private function medicalDocument(
        Organization $organization,
        User $uploader,
        Client $client,
        string $filename,
    ): MedicalAttachment {
        $storagePath = 'medical/attachments/'.$organization->getKey().'/'.Str::uuid().'.pdf';
        $contents = 'Безопасный документ для проверки извлечения сведений.';
        Storage::disk('private')->put($storagePath, $contents);

        $attachment = new MedicalAttachment;
        $attachment->forceFill([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $organization->getKey(),
            'client_id' => $client->getKey(),
            'uploaded_by_user_id' => $uploader->getKey(),
            'attachment_type' => AttachmentType::MedicalReport,
            'disk' => 'private',
            'storage_path' => $storagePath,
            'original_filename' => $filename,
            'mime_type' => 'application/pdf',
            'size_bytes' => strlen($contents),
            'sha256_checksum' => hash('sha256', $contents),
        ]);
        $attachment->save();

        return $attachment;
    }

    private function clinicalDocumentRun(
        int $organizationId,
        int $clientId,
        int $sessionId,
        int $attachmentId,
        HumanReviewStatus $reviewStatus,
        array $payload,
        AiRunStatus $status = AiRunStatus::Succeeded,
    ): AiRun {
        $run = AiRun::create([
            'organization_id' => $organizationId,
            'capability' => AiCapability::ClinicalDocumentExtraction,
            'workflow_key' => 'clinical_document_extraction',
            'origin' => AiRunOrigin::User,
            'execution_mode' => AiExecutionMode::Async,
            'client_id' => $clientId,
            'status' => $status,
            'human_review_status' => $reviewStatus,
            'input_references' => [
                ['type' => 'client', 'id' => $clientId],
                ['type' => 'medical_session', 'id' => $sessionId],
                ['type' => 'medical_attachment', 'id' => $attachmentId],
            ],
            'context_provenance' => [],
            'token_usage' => [],
        ]);
        $encodedPayload = json_encode($payload, JSON_THROW_ON_ERROR);
        $encryptor = app(MedicalEncryptorInterface::class);
        AiRunPayload::create([
            'organization_id' => $organizationId,
            'ai_run_id' => $run->getKey(),
            'encryption_key_version' => 1,
            'encrypted_output_payload' => $encryptor->encryptField($organizationId, $encodedPayload, 1),
            'encrypted_output_text' => $encryptor->encryptField($organizationId, $encodedPayload, 1),
        ]);

        return $run;
    }

    private function relativeUrl(?string $url): string
    {
        $url ??= '/';
        if (str_starts_with($url, 'http')) {
            return parse_url($url, PHP_URL_PATH) ?? $url;
        }

        return $url;
    }

    private function padDay(int $day): string
    {
        return str_pad((string) $day, 2, '0', STR_PAD_LEFT);
    }

    private function decryptCallsInHistory(User $actor, Client $client): int
    {
        $mock = Mockery::mock(MedicalEncryptorInterface::class);
        $mock->shouldReceive('decryptField')
            ->andReturnUsing(function (int $orgId, ?string $cipher, int $version): ?string {
                self::fail('MedicalEncryptorInterface::decryptField must not be invoked from the history read path, got cipher for org '.$orgId.' version '.$version);
            });

        $original = app(MedicalEncryptorInterface::class);
        app()->instance(MedicalEncryptorInterface::class, $mock);

        try {
            app(ListClientSessions::class)->query($actor, $client)->get();

            return 0;
        } finally {
            app()->instance(MedicalEncryptorInterface::class, $original);
        }
    }
}
