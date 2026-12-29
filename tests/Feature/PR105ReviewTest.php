<?php

namespace Tests\Feature;

use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\User;
use App\Modules\Identity\Application\AcceptPatientInvitation;
use App\Modules\Identity\Application\BindPatientInvitationToAccount;
use App\Modules\Identity\Application\CreatePlatformLegalDocumentDraft;
use App\Modules\Identity\Application\CreatePatientProfile;
use App\Modules\Identity\Application\IssuePatientInvitation;
use App\Modules\Identity\Application\PublishLegalDocument;
use App\Modules\Identity\Application\RecordPortalClientConsents;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Identity\Domain\Models\ClientConsent;
use App\Modules\Identity\Domain\Models\LegalDocument;
use App\Modules\Identity\Domain\Enums\LegalDocumentStatus;
use App\Modules\MedicalProfiles\Application\DTOs\UpdateMedicalProfileCommand;
use App\Modules\MedicalProfiles\Application\GetMedicalProfile;
use App\Modules\MedicalProfiles\Application\MedicalProfileSnapshotHasher;
use App\Modules\MedicalProfiles\Application\UpdateMedicalProfile;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProfile;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProfilePain;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationFeature;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Security\Domain\Models\AuditEvent;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use Tests\TestCase;

final class PR105ReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_portal_complaint_scores_are_visible_in_crm_and_survive_staff_edit(): void
    {
        [$client, $staff] = $this->fixture();
        $initial = $this->get(route('portal.medical-profile'))->viewData('page')['props']['profile'];
        $data = $this->portalData($initial['expectedSnapshot']);
        $data['complaints'] = '';
        $data['answers']['symptoms'] = ['neck', 'back'];
        $data['answers']['symptom_scores'] = ['neck' => 7, 'back' => 2];

        $this->post(route('portal.medical-profile.update'), $data)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::actingAs($staff)
            ->test(ViewClient::class, ['record' => $client->getKey()])
            ->mountAction('editMedicalProfile')
            ->assertSchemaStateSet([
                'answers.symptoms' => ['neck', 'back'],
                'answers.symptom_scores.neck' => 7,
                'answers.symptom_scores.back' => 2,
            ], 'mountedActionSchema0');

        $component
            ->setActionData(['chronic_conditions' => 'Synthetic staff correction'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        app(GetMedicalProfile::class)->invalidate();
        $this->get(route('portal.medical-profile'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('profile.answers.symptom_scores.neck', 7)
            ->where('profile.answers.symptom_scores.back', 2)
            ->where('profile.fields.chronic_conditions', 'Synthetic staff correction'));
    }

    public function test_historical_complaints_use_lineage_and_keep_missing_scores_unset(): void
    {
        [$client, $staff] = $this->fixture();
        $initial = $this->get(route('portal.medical-profile'))->viewData('page')['props']['profile'];
        $data = $this->portalData($initial['expectedSnapshot']);
        $this->post(route('portal.medical-profile.update'), $data)->assertSessionHasNoErrors();

        $profile = MedicalProfile::query()->where('client_id', $client->getKey())->sole();
        app(UpdateMedicalProfile::class)->handle($staff, $client, UpdateMedicalProfileCommand::fromArray([
            'expected_snapshot' => app(MedicalProfileSnapshotHasher::class)->forProfile($profile),
            'pains' => [
                ['lineage_key' => '11111111-1111-4111-8111-111111111111', 'name' => 'Боль в шее', 'score' => 6],
                ['lineage_key' => '22222222-2222-4222-8222-222222222222', 'name' => 'Боль в шее', 'score' => null],
            ],
        ]));

        app(GetMedicalProfile::class)->invalidate();
        $this->get(route('portal.medical-profile'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('profile.pains', 2)
            ->where('profile.pains.0.lineage_key', '11111111-1111-4111-8111-111111111111')
            ->where('profile.pains.0.score', 6)
            ->where('profile.pains.1.lineage_key', '22222222-2222-4222-8222-222222222222')
            ->where('profile.pains.1.score', null));
    }

    public function test_portal_keeps_historical_pains_without_requiring_complaint_reentry(): void
    {
        [$client, $staff] = $this->fixture();
        app(UpdateMedicalProfile::class)->handle($staff, $client, new UpdateMedicalProfileCommand(
            complaints: null,
            goals: 'Existing health goals',
            complaintsProvided: true,
            goalsProvided: true,
            clinicalAnswersProvided: true,
            clinicalAnswers: json_encode([
                'symptoms' => [], 'symptom_scores' => [], 'pain_vas' => null,
                'no_chronic_conditions' => true, 'had_operations' => false, 'operation_year' => null,
                'had_injuries' => false, 'injury_year' => null,
            ], JSON_THROW_ON_ERROR),
            pains: [['lineage_key' => '33333333-3333-4333-8333-333333333333', 'name' => 'Историческая боль', 'score' => 5]],
            painsProvided: true,
        ));

        $initial = $this->get(route('portal.medical-profile'))->viewData('page')['props']['profile'];
        $data = $this->portalData($initial['expectedSnapshot']);
        $data['complaints'] = '';
        $data['answers']['symptoms'] = [];
        $data['answers']['symptom_scores'] = [];

        $this->post(route('portal.medical-profile.update'), $data)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        self::assertSame(1, MedicalProfilePain::query()->where('client_id', $client->getKey())->count());
        $this->get(route('portal.medical-profile'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('profile.fields.complaints', null)
            ->where('profile.pains.0.lineage_key', '33333333-3333-4333-8333-333333333333')
            ->where('profile.pains.0.score', 5));
    }

    public function test_family_profile_records_actual_consent_actor_and_rolls_back_replays(): void
    {
        [$owner, $staff] = $this->fixture();
        $patient = app(CreatePatientProfile::class)->handle($owner, [
            'first_name' => 'Family', 'last_name' => 'Patient', 'gender' => 'FEMALE',
            'birth_date' => '1990-01-02', 'relationship' => 'SPOUSE',
        ], '00000000-0000-4000-8000-000000000101');
        $adult = Client::factory()->forOrganization($owner->organization)->create([
            'first_name' => 'Family', 'last_name' => 'Patient', 'gender' => 'FEMALE', 'birth_date' => '1990-01-02',
        ]);
        $invitation = app(IssuePatientInvitation::class)->handle($owner, $patient, '00000000-0000-4000-8000-000000000102');
        app(BindPatientInvitationToAccount::class)->handle($invitation->encrypted_token, $adult);
        app(AcceptPatientInvitation::class)->handle($adult, (int) $invitation->getKey(), true);
        $this->withSession(['client_portal.client_id' => $adult->getKey()]);

        $route = route('portal.medical-profile', ['patient_profile_id' => $patient->getKey()]);
        $initial = $this->get($route)->viewData('page')['props']['profile'];
        $data = $this->portalData($initial['expectedSnapshot']);
        $data['complaints'] = 'Family profile complaint';
        $data['answers']['symptoms'] = ['neck'];
        $data['answers']['symptom_scores'] = ['neck' => 4];
        $updateRoute = route('portal.medical-profile.update', ['patient_profile_id' => $patient->getKey()]);
        $this->post($updateRoute, $data)->assertSessionHasNoErrors()->assertRedirect();

        $subjectId = (int) $patient->clinical_client_id;
        $consentCount = ClientConsent::query()->where('client_id', $subjectId)->count();
        $auditCount = AuditEvent::query()->where('action', 'client.consent.recorded')->count();
        self::assertSame(3, $consentCount);
        self::assertSame(3, $auditCount);
        self::assertSame([$adult->getKey()], ClientConsent::query()
            ->where('client_id', $subjectId)
            ->pluck('recorded_by_client_id')
            ->unique()
            ->values()
            ->all());
        $audit = AuditEvent::query()->where('action', 'client.consent.recorded')->latest('id')->firstOrFail();
        self::assertSame('client', $audit->metadata['actor_type']);
        self::assertSame($adult->getKey(), $audit->metadata['actor_client_id']);
        self::assertSame($subjectId, $audit->metadata['subject_client_id']);

        $repeatSnapshot = $this->get($route)->viewData('page')['props']['profile']['expectedSnapshot'];
        $repeat = $this->portalData($repeatSnapshot);
        $repeat['complaints'] = 'Family profile complaint';
        $this->post($updateRoute, $repeat)->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame($consentCount, ClientConsent::query()->where('client_id', $subjectId)->count());
        self::assertSame($auditCount, AuditEvent::query()->where('action', 'client.consent.recorded')->count());

        $staleSnapshot = $this->get($route)->viewData('page')['props']['profile']['expectedSnapshot'];
        foreach (['offer' => 'offer_consent', 'privacy' => 'privacy_consent', 'medical_disclaimer' => 'medical_consent'] as $type => $purpose) {
            app(PublishLegalDocument::class)->handle(app(CreatePlatformLegalDocumentDraft::class)->handle(
                organization: $owner->organization,
                documentType: $type,
                purpose: $purpose,
                locale: 'ru',
                version: '2026-12-28-'.$type.'-2',
                content: 'Synthetic legal fixture replacement.',
                isRequired: true,
            ));
        }
        app(UpdateMedicalProfile::class)->handle($staff, $patient->clinicalClient, new UpdateMedicalProfileCommand(
            goals: 'Concurrent staff edit',
            anamnesisProvided: false,
            complaintsGoalsProvided: false,
            operationsInjuriesProvided: false,
            medicinesProvided: false,
            supplementsProvided: false,
            complaintsProvided: false,
            goalsProvided: true,
            operationsProvided: false,
            injuriesProvided: false,
        ));
        $conflicting = $this->portalData($staleSnapshot);
        $conflicting['complaints'] = 'Family profile complaint';
        $this->post($updateRoute, $conflicting)->assertSessionHasErrors('medical_profile');
        self::assertSame($consentCount, ClientConsent::query()->where('client_id', $subjectId)->count());
        self::assertSame(0, ClientConsent::query()->where('client_id', $subjectId)->where('version', '2026-12-28-offer-2')->count());
        self::assertSame($auditCount, AuditEvent::query()->where('action', 'client.consent.recorded')->count());
    }

    public function test_portal_consent_replay_compares_with_latest_state_only(): void
    {
        [$client] = $this->fixture();
        $marketing = app(CreatePlatformLegalDocumentDraft::class)->handle(
            organization: $client->organization,
            documentType: 'marketing',
            purpose: 'marketing_consent',
            locale: 'ru',
            version: '2026-12-28-marketing',
            content: 'Synthetic marketing fixture.',
            isRequired: false,
        );
        app(PublishLegalDocument::class)->handle($marketing);
        $documents = LegalDocument::query()
            ->where('organization_id', $client->organization_id)
            ->where('status', LegalDocumentStatus::Published)
            ->get();
        $answers = $documents->map(static fn (LegalDocument $document): array => [
            'legal_document_id' => $document->getKey(), 'granted' => true,
        ])->all();
        $marketingIndex = array_search($marketing->getKey(), array_column($answers, 'legal_document_id'), true);
        self::assertIsInt($marketingIndex);

        $record = app(RecordPortalClientConsents::class);
        $record->handle($client, $answers);
        $answers[$marketingIndex]['granted'] = false;
        $record->handle($client, $answers);
        $answers[$marketingIndex]['granted'] = true;
        $record->handle($client, $answers);
        $record->handle($client, $answers);

        $history = ClientConsent::query()
            ->where('client_id', $client->getKey())
            ->where('legal_document_id', $marketing->getKey())
            ->orderBy('id')
            ->pluck('granted')
            ->map(static fn (mixed $granted): bool => (bool) $granted)
            ->all();
        self::assertSame([true, false, true], $history);
    }

    /** @return array{0: Client, 1: User} */
    private function fixture(): array
    {
        $organization = Organization::factory()->create();
        app(OrganizationContext::class)->set($organization);
        config(['tenancy.default_organization_id' => $organization->getKey()]);
        $organization->featureFlags()->create(['feature_key' => OrganizationFeature::ClientRecords->value, 'enabled' => true]);
        foreach (['offer' => 'offer_consent', 'privacy' => 'privacy_consent', 'medical_disclaimer' => 'medical_consent'] as $type => $purpose) {
            app(PublishLegalDocument::class)->handle(app(CreatePlatformLegalDocumentDraft::class)->handle(
                organization: $organization, documentType: $type, purpose: $purpose, locale: 'ru',
                version: '2026-12-28-'.$type, content: 'Synthetic legal fixture.', isRequired: true,
            ));
        }
        $client = Client::factory()->forOrganization($organization)->create();
        $staff = User::factory()->forOrganization($organization)->create();
        $this->withSession(['client_portal.client_id' => $client->getKey()]);

        return [$client, $staff];
    }

    /** @return array<string, mixed> */
    private function portalData(string $snapshot): array
    {
        return [
            'expected_snapshot' => $snapshot,
            'complaints' => 'Synthetic complaint',
            'goals' => 'Synthetic goals',
            'chronic_conditions' => null,
            'operations' => '',
            'injuries' => '',
            'medicines' => '',
            'supplements' => '',
            'answers' => [
                'symptoms' => ['neck'],
                'symptom_scores' => ['neck' => 0],
                'pain_vas' => null,
                'no_chronic_conditions' => true,
                'had_operations' => false,
                'operation_year' => null,
                'had_injuries' => false,
                'injury_year' => null,
            ],
            'consents' => LegalDocument::query()
                ->where('organization_id', config('tenancy.default_organization_id'))
                ->where('status', LegalDocumentStatus::Published)
                ->get()
                ->map(static fn (LegalDocument $document): array => [
                    'legal_document_id' => $document->getKey(), 'granted' => true,
                ])->all(),
        ];
    }
}
