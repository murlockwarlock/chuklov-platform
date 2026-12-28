<?php

namespace Tests\Feature;

use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\User;
use App\Modules\Identity\Application\CreatePlatformLegalDocumentDraft;
use App\Modules\Identity\Application\PublishLegalDocument;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Identity\Domain\Models\LegalDocument;
use App\Modules\MedicalProfiles\Application\DTOs\UpdateMedicalProfileCommand;
use App\Modules\MedicalProfiles\Application\GetMedicalProfile;
use App\Modules\MedicalProfiles\Application\MedicalProfileCompletion;
use App\Modules\MedicalProfiles\Application\UpdateMedicalProfile;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProfile;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Application\OrganizationFeatureGate;
use App\Modules\Organizations\Domain\Enums\OrganizationFeature;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Security\Domain\Models\AuditEvent;
use App\Modules\Security\Infrastructure\Logging\RedactSensitiveLogData;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

final class September26MedicalProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_crm_medical_form_saves_reopens_and_projects_all_clinical_answers(): void
    {
        [$client, $staff] = $this->fixture();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $data = $this->answers('');
        unset($data['expected_snapshot']);
        $data['answers']['had_operations'] = true;
        $data['answers']['operation_year'] = 2020;
        $data['operations'] = 'Synthetic operation details';
        $data['answers']['had_injuries'] = true;
        $data['answers']['injury_year'] = 2021;
        $data['injuries'] = 'Synthetic injury details';
        $data['answers']['pain_vas'] = 10;
        $data['pain_not_measured'] = false;

        Livewire::actingAs($staff)->test(ViewClient::class, ['record' => $client->getKey()])
            ->callAction('editMedicalProfile', $data)->assertHasNoActionErrors();

        $profile = MedicalProfile::query()->where('client_id', $client->getKey())->sole();
        self::assertNotNull($profile->completed_at);
        self::assertNull($profile->client_confirmed_at);
        self::assertStringNotContainsString('Synthetic chronic', $profile->getRawOriginal('chronic_conditions'));
        self::assertStringNotContainsString('pain_vas', $profile->getRawOriginal('clinical_answers'));
        app(GetMedicalProfile::class)->invalidate();

        Livewire::actingAs($staff)->test(ViewClient::class, ['record' => $client->getKey()])
            ->assertSee('Synthetic chronic')->assertSee('Боль в шее')->assertSee('10 / 10')
            ->mountAction('editMedicalProfile')
            ->assertSchemaStateSet(['answers.pain_vas' => 10, 'answers.operation_year' => 2020, 'answers.injury_year' => 2021], 'mountedActionSchema0');

        $this->get(route('portal.medical-profile'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('profile.answers.pain_vas', 10)->where('profile.answers.operation_year', 2020)
            ->where('profile.answers.injury_year', 2021)->where('profile.fields.chronic_conditions', 'Synthetic chronic'));

        foreach ([0, null] as $value) {
            $data['answers']['pain_vas'] = $value;
            $data['pain_not_measured'] = $value === null;
            Livewire::actingAs($staff)->test(ViewClient::class, ['record' => $client->getKey()])
                ->callAction('editMedicalProfile', $data)->assertHasNoActionErrors();
            $this->get(route('portal.medical-profile'))->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.answers.pain_vas', $value)->where('profile.answers.operation_year', 2020));
        }
    }

    public function test_crm_medical_form_uses_repeatable_history_without_legacy_year_requirements(): void
    {
        [$client, $staff] = $this->fixture();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $data = $this->answers('');
        $data['answers']['had_operations'] = true;
        $data['answers']['had_injuries'] = true;
        unset($data['operations'], $data['injuries']);
        $data['operation_history'] = [
            ['type' => 'operation', 'year' => 2020, 'description' => 'Synthetic operation row'],
        ];
        $data['injury_history'] = [
            ['type' => 'injury', 'year' => 2021, 'description' => 'Synthetic injury row'],
        ];

        $component = Livewire::actingAs($staff)->test(ViewClient::class, ['record' => $client->getKey()])
            ->assertActionVisible('editMedicalProfile');
        $component->callAction('editMedicalProfile', $data)
            ->assertHasNoActionErrors()
            ->assertNotified('Медицинский профиль сохранён');

        $profile = app(GetMedicalProfile::class)->handle($staff, $client);
        self::assertNotNull(MedicalProfile::query()->where('client_id', $client->getKey())->sole()->completed_at);
        $answers = json_decode((string) $profile?->clinicalAnswers, true, flags: JSON_THROW_ON_ERROR);
        self::assertNull($answers['operation_year']);
        self::assertNull($answers['injury_year']);
        $historyDescriptions = array_map(
            static fn ($entry): string => $entry->description,
            $profile?->historyEntries ?? [],
        );
        sort($historyDescriptions);
        self::assertSame(['Synthetic injury row', 'Synthetic operation row'], $historyDescriptions);
        self::assertSame(1, AuditEvent::query()->where('target_type', MedicalProfile::class)->count());
    }

    public function test_client_medical_update_is_encrypted_visible_in_crm_and_preserved_after_staff_correction(): void
    {
        [$client, $staff] = $this->fixture();
        $page = $this->get(route('portal.medical-profile'))->assertOk();
        $snapshot = $page->viewData('page')['props']['profile']['expectedSnapshot'];
        $data = $this->portalAnswers($snapshot);
        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $profile = MedicalProfile::query()->where('client_id', $client->id)->firstOrFail();
        self::assertNotNull($profile->client_confirmed_at);
        self::assertStringNotContainsString('Synthetic chronic', $profile->getRawOriginal('chronic_conditions'));
        self::assertStringNotContainsString('pain_vas', $profile->getRawOriginal('clinical_answers'));
        $crm = app(GetMedicalProfile::class)->handle($staff, $client);
        self::assertSame('Synthetic chronic', $crm->chronicConditions);
        self::assertSame(0, json_decode($crm->clinicalAnswers, true, flags: JSON_THROW_ON_ERROR)['pain_vas']);
        app(UpdateMedicalProfile::class)->handle($staff, $client, UpdateMedicalProfileCommand::fromArray(['chronic_conditions' => 'Synthetic corrected']));
        $this->get(route('portal.medical-profile'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('profile.fields.chronic_conditions', 'Synthetic corrected')
            ->where('profile.answers.pain_vas', 0)
            ->missing('root_cause_hypothesis')->missing('session_protocol')->missing('ai_summary_json'));
        $audit = AuditEvent::query()->where('target_type', MedicalProfile::class)->get()->toJson();
        self::assertStringNotContainsString('Synthetic chronic', $audit);
        self::assertStringNotContainsString('Synthetic corrected', $audit);
    }

    public function test_portal_questionnaire_uses_per_symptom_scores_optional_details_and_required_consents(): void
    {
        [$client] = $this->fixture();
        $snapshot = $this->get(route('portal.medical-profile'))->viewData('page')['props']['profile']['expectedSnapshot'];
        $data = $this->portalAnswers($snapshot);
        $data['complaints'] = '';
        $data['answers']['symptoms'] = ['neck', 'back'];
        $data['answers']['symptom_scores'] = ['neck' => 7, 'back' => 2];
        $data['consents'] = [];

        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasErrors('consents');
        self::assertFalse(MedicalProfile::query()->where('client_id', $client->getKey())->exists());

        $data['consents'] = $this->portalAnswers($snapshot)['consents'];
        unset($data['answers']['symptom_scores']['back']);
        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasErrors('answers.symptom_scores.back');
        self::assertFalse(MedicalProfile::query()->where('client_id', $client->getKey())->exists());

        $data['answers']['symptom_scores']['back'] = 2;
        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('portal.medical-profile'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('profile.fields.complaints', null)
            ->where('profile.answers.symptoms', ['neck', 'back'])
            ->where('profile.answers.symptom_scores.neck', 7)
            ->where('profile.answers.symptom_scores.back', 2)
            ->has('profile.legalDocuments', 3));
    }

    public function test_client_can_save_repeatable_operations_and_injuries_without_losing_rows_on_reload(): void
    {
        [$client, $staff] = $this->fixture();
        $response = $this->get(route('portal.medical-profile'));
        $data = $this->portalAnswers($response->viewData('page')['props']['profile']['expectedSnapshot']);
        $data['answers']['had_operations'] = true;
        $data['answers']['had_injuries'] = true;
        $data['history_entries'] = [
            ['lineage_key' => '11111111-1111-4111-8111-111111111111', 'type' => 'operation', 'year' => 2020, 'description' => 'Synthetic first operation'],
            ['lineage_key' => '22222222-2222-4222-8222-222222222222', 'type' => 'operation', 'year' => 2021, 'description' => 'Synthetic middle operation'],
            ['lineage_key' => '33333333-3333-4333-8333-333333333333', 'type' => 'operation', 'year' => 2022, 'description' => 'Synthetic last operation'],
            ['lineage_key' => '44444444-4444-4444-8444-444444444444', 'type' => 'injury', 'year' => 2019, 'description' => 'Synthetic first injury'],
            ['lineage_key' => '55555555-5555-4555-8555-555555555555', 'type' => 'injury', 'year' => 2023, 'description' => 'Synthetic second injury'],
        ];

        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $response = $this->get(route('portal.medical-profile'));
        $history = $response->viewData('page')['props']['profile']['historyEntries'];
        self::assertCount(5, $history);
        self::assertSame(
            [
                'Synthetic first injury',
                'Synthetic second injury',
                'Synthetic first operation',
                'Synthetic middle operation',
                'Synthetic last operation',
            ],
            array_map(static fn (array $entry): string => $entry['description'], $history),
        );

        $data['expected_snapshot'] = $response->viewData('page')['props']['profile']['expectedSnapshot'];
        $data['history_entries'] = [$data['history_entries'][0], $data['history_entries'][2], $data['history_entries'][3], $data['history_entries'][4]];
        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasNoErrors()->assertRedirect();

        $profile = app(GetMedicalProfile::class)->handle($staff, $client);
        self::assertSame(
            ['Synthetic first injury', 'Synthetic second injury', 'Synthetic first operation', 'Synthetic last operation'],
            array_map(static fn ($entry): string => $entry->description, $profile?->historyEntries ?? []),
        );
        self::assertSame(4, DB::table('medical_profile_history_entries')->where('client_id', $client->getKey())->count());
        self::assertDatabaseMissing('medical_profile_history_entries', ['lineage_key' => '22222222-2222-4222-8222-222222222222']);
    }

    public function test_invalid_and_stale_forms_do_not_replace_saved_medical_data(): void
    {
        [$client] = $this->fixture();
        $snapshot = $this->get(route('portal.medical-profile'))->viewData('page')['props']['profile']['expectedSnapshot'];
        $data = $this->portalAnswers($snapshot);
        $data['answers']['pain_vas'] = 11;
        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasErrors('answers.pain_vas');
        self::assertFalse(MedicalProfile::query()->where('client_id', $client->id)->exists());
        $data['answers']['pain_vas'] = 10;
        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasNoErrors();
        $data['complaints'] = 'Stale overwrite';
        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasErrors('medical_profile');
        $this->get(route('portal.medical-profile'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('profile.fields.complaints', 'Synthetic symptoms')->where('profile.answers.pain_vas', 10));
    }

    public function test_removing_required_data_in_crm_invalidates_completion_until_client_reconfirms(): void
    {
        [$client, $staff] = $this->fixture();
        $snapshot = $this->get(route('portal.medical-profile'))->viewData('page')['props']['profile']['expectedSnapshot'];
        $this->post(route('portal.medical-profile.update'), $this->portalAnswers($snapshot))->assertSessionHasNoErrors();
        $completion = app(MedicalProfileCompletion::class);
        self::assertTrue($completion->isComplete($client->organization_id, $client->id));

        app(UpdateMedicalProfile::class)->handle($staff, $client, UpdateMedicalProfileCommand::fromArray(['goals' => null]));

        self::assertFalse($completion->isComplete($client->organization_id, $client->id));
        self::assertNull(MedicalProfile::query()->where('client_id', $client->id)->sole()->client_confirmed_at);
        $page = $this->get(route('portal.medical-profile'))->assertOk();
        $snapshot = $page->viewData('page')['props']['profile']['expectedSnapshot'];
        $this->post(route('portal.medical-profile.update'), $this->portalAnswers($snapshot))->assertSessionHasNoErrors();
        self::assertTrue($completion->isComplete($client->organization_id, $client->id));
        self::assertFalse($completion->isComplete(Organization::factory()->create()->id, $client->id));
    }

    public function test_complete_manual_crm_entry_stops_prompts_without_fabricating_client_confirmation(): void
    {
        [$client, $staff] = $this->fixture();
        $data = $this->answers('');
        app(UpdateMedicalProfile::class)->handle($staff, $client, new UpdateMedicalProfileCommand(
            complaints: $data['complaints'], goals: $data['goals'], chronicConditions: $data['chronic_conditions'],
            clinicalAnswers: json_encode($data['answers'], JSON_THROW_ON_ERROR), clinicalAnswersProvided: true,
            confirmCurrentData: true,
            anamnesisProvided: false, complaintsGoalsProvided: false, operationsInjuriesProvided: false,
            complaintsProvided: true, goalsProvided: true, chronicConditionsProvided: true,
        ));
        $profile = MedicalProfile::query()->where('client_id', $client->id)->sole();
        self::assertNotNull($profile->completed_at);
        self::assertNull($profile->client_confirmed_at);
        self::assertTrue(app(MedicalProfileCompletion::class)->isComplete($client->organization_id, $client->id));
        app(UpdateMedicalProfile::class)->handle($staff, $client, UpdateMedicalProfileCommand::fromArray(['goals' => null]));
        self::assertNull($profile->fresh()->completed_at);
        self::assertFalse(app(MedicalProfileCompletion::class)->isComplete($client->organization_id, $client->id));
    }

    public function test_direct_self_commands_cannot_confirm_empty_complaints_or_missing_operation_details(): void
    {
        [$client] = $this->fixture();
        $snapshot = $this->get(route('portal.medical-profile'))->viewData('page')['props']['profile']['expectedSnapshot'];
        $data = $this->portalAnswers($snapshot);
        foreach ([
            ['symptoms' => [], 'had_operations' => false, 'operation_year' => null, 'field' => 'complaints'],
            ['symptoms' => ['neck'], 'had_operations' => true, 'operation_year' => 2020, 'field' => 'operations'],
        ] as $invalid) {
            $answers = [...$data['answers'], 'symptoms' => $invalid['symptoms'], 'had_operations' => $invalid['had_operations'], 'operation_year' => $invalid['operation_year']];
            try {
                app(UpdateMedicalProfile::class)->handle($client, $client, new UpdateMedicalProfileCommand(
                    expectedSnapshot: $snapshot,
                    complaints: null,
                    goals: 'Synthetic goals',
                    operations: null,
                    clinicalAnswers: json_encode($answers, JSON_THROW_ON_ERROR),
                    anamnesisProvided: false,
                    complaintsGoalsProvided: false,
                    operationsInjuriesProvided: false,
                    complaintsProvided: true,
                    goalsProvided: true,
                    operationsProvided: true,
                    clinicalAnswersProvided: true,
                    confirmCurrentData: true,
                ));
                self::fail('Incomplete medical data must not be confirmed.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey($invalid['field'], $exception->errors());
            }
            self::assertFalse(MedicalProfile::query()->where('client_id', $client->getKey())->exists());
            self::assertSame(0, AuditEvent::query()->where('target_type', MedicalProfile::class)->count());
        }
    }

    public function test_foreign_booking_return_and_unauthenticated_profile_are_rejected(): void
    {
        $this->fixture();
        $this->withSession(['client_portal.client_id' => null]);
        $this->get(route('portal.medical-profile'))->assertUnauthorized();
        $this->fixture();
        $this->get(route('portal.medical-profile', ['booking_id' => 999999]))->assertNotFound();
    }

    public function test_extended_clinical_values_are_redacted_from_log_context_and_messages(): void
    {
        $processor = new RedactSensitiveLogData;
        $record = $processor(new LogRecord(new \DateTimeImmutable, 'test', Level::Info, 'chronic_conditions: Synthetic sensitive message', [
            'chronic_conditions' => 'Synthetic chronic', 'clinical_answers' => 'Synthetic answer',
            'answers' => ['symptoms' => ['neck'], 'pain_vas' => 10], 'goals' => 'Synthetic goal',
            'pain_not_measured' => true,
        ]));
        self::assertSame('[REDACTED]', $record->context['chronic_conditions']);
        self::assertSame('[REDACTED]', $record->context['clinical_answers']);
        self::assertSame('[REDACTED]', $record->context['pain_not_measured']);
        self::assertSame('[REDACTED]', $record->context['goals']);
        self::assertSame('[REDACTED]', $record->context['answers']['symptoms']);
        self::assertSame('[REDACTED]', $record->context['answers']['pain_vas']);
        self::assertStringNotContainsString('Synthetic sensitive', $record->message);
    }

    public function test_disabled_client_records_rejects_a_direct_self_update(): void
    {
        [$client] = $this->fixture();
        $snapshot = $this->get(route('portal.medical-profile'))->viewData('page')['props']['profile']['expectedSnapshot'];
        $client->organization->featureFlags()->where('feature_key', OrganizationFeature::ClientRecords->value)->update(['enabled' => false]);
        OrganizationFeatureGate::invalidate();
        $this->post(route('portal.medical-profile.update'), $this->answers($snapshot))->assertForbidden();
        self::assertFalse(MedicalProfile::query()->where('client_id', $client->id)->exists());
    }

    public function test_legacy_combined_medical_fields_remain_readable_without_guessing_how_to_split_them(): void
    {
        [$client, $staff] = $this->fixture();
        app(UpdateMedicalProfile::class)->handle($staff, $client, UpdateMedicalProfileCommand::fromArray([
            'complaints_goals' => 'Synthetic legacy complaints and goals',
            'operations_injuries' => 'Synthetic legacy operations and injuries',
        ]));
        $this->get(route('portal.medical-profile'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('profile.legacyFields.complaintsGoals', 'Synthetic legacy complaints and goals')
            ->where('profile.legacyFields.operationsInjuries', 'Synthetic legacy operations and injuries')
            ->where('profile.fields.complaints', null)->where('profile.fields.operations', null));
        $snapshot = $this->get(route('portal.medical-profile'))->viewData('page')['props']['profile']['expectedSnapshot'];
        $this->post(route('portal.medical-profile.update'), $this->portalAnswers($snapshot))->assertSessionHasNoErrors();
        self::assertSame('Synthetic legacy complaints and goals', app(GetMedicalProfile::class)->handle($staff, $client)->complaintsGoals);
        self::assertStringNotContainsString('Synthetic legacy complaints', MedicalProfile::query()->where('client_id', $client->id)->sole()->getRawOriginal('complaints_goals'));
    }

    private function fixture(): array
    {
        $organization = Organization::factory()->create();
        app(OrganizationContext::class)->set($organization);
        config(['tenancy.default_organization_id' => $organization->id]);
        $organization->featureFlags()->create(['feature_key' => OrganizationFeature::ClientRecords->value, 'enabled' => true]);
        foreach ([
            'offer' => 'offer_consent',
            'privacy' => 'privacy_consent',
            'medical_disclaimer' => 'medical_consent',
        ] as $documentType => $purpose) {
            app(PublishLegalDocument::class)->handle(
                app(CreatePlatformLegalDocumentDraft::class)->handle(
                    organization: $organization,
                    documentType: $documentType,
                    purpose: $purpose,
                    locale: 'ru',
                    version: '2026-12-28-'.$documentType,
                    content: 'Synthetic legal fixture.',
                    isRequired: true,
                ),
            );
        }
        $client = Client::factory()->forOrganization($organization)->create();
        $staff = User::factory()->forOrganization($organization)->create();
        $this->withSession(['client_portal.client_id' => $client->id]);

        return [$client, $staff];
    }

    private function answers(string $snapshot): array
    {
        return [
            'expected_snapshot' => $snapshot, 'complaints' => 'Synthetic symptoms', 'goals' => 'Synthetic goals',
            'chronic_conditions' => 'Synthetic chronic', 'operations' => '', 'injuries' => '', 'medicines' => '', 'supplements' => '',
            'answers' => ['symptoms' => ['neck'], 'pain_vas' => 0, 'no_chronic_conditions' => false,
                'had_operations' => false, 'operation_year' => null, 'had_injuries' => false, 'injury_year' => null],
        ];
    }

    private function portalAnswers(string $snapshot): array
    {
        $answers = $this->answers($snapshot);
        $answers['answers']['symptom_scores'] = ['neck' => 0];

        return [
            ...$answers,
            'consents' => LegalDocument::query()
                ->where('organization_id', config('tenancy.default_organization_id'))
                ->get()
                ->map(static fn (LegalDocument $document): array => [
                    'legal_document_id' => $document->getKey(),
                    'granted' => true,
                ])->all(),
        ];
    }
}
