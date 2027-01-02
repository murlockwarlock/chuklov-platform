<?php

namespace Tests\Feature\AI;

use App\Filament\Support\ClinicalAiPresentation;
use App\Models\User;
use App\Modules\AI\Application\Actions\GetClinicalAiResult;
use App\Modules\AI\Application\Actions\ReviewClinicalSessionDocumentAiRun;
use App\Modules\AI\Application\Actions\StartClinicalCourseReport;
use App\Modules\AI\Application\Actions\StartClinicalDocumentAnalysis;
use App\Modules\AI\Application\Actions\StartClinicalSynthesis;
use App\Modules\AI\Application\Actions\StartPostureAnalysis;
use App\Modules\AI\Application\Evaluations\ControlledPostureFixtureRepository;
use App\Modules\AI\Application\Services\ListClinicalSessionAiRuns;
use App\Modules\AI\Application\Services\ClinicalSessionAiRunBinding;
use App\Modules\AI\Application\Services\ListClinicalSessionDocumentAiRuns;
use App\Modules\AI\Application\Services\ReadClinicalAiClientSummary;
use App\Modules\AI\Domain\Enums\AiCapability;
use App\Modules\AI\Domain\Enums\AiExecutionMode;
use App\Modules\AI\Domain\Enums\AiModelModality;
use App\Modules\AI\Domain\Enums\AiRunOrigin;
use App\Modules\AI\Domain\Enums\AiRunStatus;
use App\Modules\AI\Domain\Enums\ClinicalSynthesizerWorkflow;
use App\Modules\AI\Domain\Enums\HumanReviewDecision;
use App\Modules\AI\Domain\Enums\HumanReviewReasonCode;
use App\Modules\AI\Domain\Enums\HumanReviewStatus;
use App\Modules\AI\Domain\Models\AiModelConfiguration;
use App\Modules\AI\Domain\Models\AiModelRelease;
use App\Modules\AI\Domain\Models\AiPrompt;
use App\Modules\AI\Domain\Models\AiPromptVersion;
use App\Modules\AI\Domain\Models\AiProviderConfiguration;
use App\Modules\AI\Domain\Models\AiRun;
use App\Modules\AI\Domain\Models\AiRunPayload;
use App\Modules\AI\Domain\Registry\AiCapabilityRegistry;
use App\Modules\AI\Domain\Services\AiRuntimeLimits;
use App\Modules\AI\Domain\ValueObjects\AiInputReference;
use App\Modules\AI\Domain\ValueObjects\AiPricingSnapshot;
use App\Modules\AI\Infrastructure\Providers\AiProviderExecutionConfiguration;
use App\Modules\Attachments\Domain\Enums\AttachmentType;
use App\Modules\Attachments\Domain\Models\MedicalAttachment;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Application\DTOs\UpdateMedicalProfileCommand;
use App\Modules\MedicalProfiles\Application\UpdateMedicalProfile;
use App\Modules\MedicalProfiles\Domain\Contracts\MedicalEncryptorInterface;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Security\Domain\Enums\CredentialStatus;
use App\Modules\Security\Domain\Models\OrganizationCredential;
use App\Modules\Sessions\Application\AcceptClinicalSessionAiDraft;
use App\Modules\Sessions\Application\CreateSession;
use App\Modules\Sessions\Application\DTOs\CreateSessionCommand;
use App\Modules\Sessions\Application\GetSession;
use App\Modules\Sessions\Application\LinkSessionAttachment;
use App\Modules\Sessions\Application\MedicalTest18SafetyMarker;
use App\Modules\Sessions\Application\ReviewSessionPostureAiDraft;
use App\Modules\Sessions\Application\RejectClinicalSessionAiDraft;
use App\Modules\Sessions\Domain\Enums\ClinicalSessionAiDraftTarget;
use App\Modules\Sessions\Domain\Enums\MedicalSessionAttachmentGallery;
use App\Modules\Sessions\Domain\Enums\MedicalSessionAttachmentPlane;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Sessions\Domain\Models\MedicalTestValue;
use App\Modules\Specialists\Domain\Models\Specialist;
use App\Modules\Surveys\Domain\Enums\SurveyAttemptStatus;
use App\Modules\Surveys\Domain\Enums\SurveyVersionStatus;
use App\Modules\Surveys\Domain\Models\SurveyAttempt;
use App\Modules\Surveys\Domain\Models\SurveyDefinition;
use App\Modules\Surveys\Domain\Models\SurveyReport;
use App\Modules\Surveys\Domain\Models\SurveyVersion;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

final class ClinicalAiWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $staff;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        $this->organization = Organization::create([
            'name' => 'Clinical AI Test Clinic',
            'slug' => 'clinical-ai-test-clinic',
            'timezone' => 'UTC',
        ]);
        $this->staff = User::factory()->forOrganization($this->organization, OrganizationRole::Staff)->create();
        $this->client = $this->newClient('Synthetic client');
        config()->set('tenancy.default_organization_id', $this->organization->id);
        app(OrganizationContext::class)->set($this->organization);
        $this->configureModel();
        $this->configurePrompt(AiCapability::ClinicalDocumentExtraction, 'document', '{{document_text}}');
        $this->configurePrompt(AiCapability::PostureAnalysis, 'posture', 'Три изображения осанки.');
        $this->configurePrompt(
            AiCapability::ClinicalSynthesizer,
            'clinical_synthesizer_source_draft',
            '{{client_name}} {{anamnesis}} {{complaints_goals}} {{recent_sessions}} {{agent_one_result}} {{agent_two_result}} {{survey_results}}',
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_document_and_posture_launches_are_explicit_idempotent_and_tenant_scoped(): void
    {
        Queue::fake();
        $document = $this->attachment($this->client, AttachmentType::MedicalReport, 'report.pdf', 'application/pdf');

        $documentAction = app(StartClinicalDocumentAnalysis::class);
        $firstDocumentRun = $documentAction->handle($this->staff, $document);
        $sameDocumentRun = $documentAction->handle($this->staff, $document);

        self::assertSame($firstDocumentRun->id, $sameDocumentRun->id);
        self::assertSame(1, AiRun::query()->where('client_id', $this->client->id)->count());
        self::assertSame(AiRunStatus::Queued, $firstDocumentRun->status);

        $rerun = $documentAction->handle($this->staff, $document, true);
        self::assertNotSame($firstDocumentRun->id, $rerun->id);
        self::assertLessThanOrEqual(120, strlen((string) $rerun->idempotency_key));
        self::assertSame(2, AiRun::query()->where('client_id', $this->client->id)->count());

        $photos = [
            $this->attachment($this->client, AttachmentType::PosturePhoto, 'front.png'),
            $this->attachment($this->client, AttachmentType::PosturePhoto, 'side.png'),
            $this->attachment($this->client, AttachmentType::PosturePhoto, 'back.png'),
        ];
        $postureAction = app(StartPostureAnalysis::class);
        $postureRun = $postureAction->handle($this->staff, $this->client, [
            'front' => $photos[0]->id,
            'side' => $photos[1]->id,
            'back' => $photos[2]->id,
        ]);
        $samePostureRun = $postureAction->handle($this->staff, $this->client, [
            'front' => $photos[0]->id,
            'side' => $photos[1]->id,
            'back' => $photos[2]->id,
        ]);

        self::assertSame($postureRun->id, $samePostureRun->id);
        self::assertSame(
            ['front', 'side', 'back'],
            array_map(
                static fn (array $reference): string => (string) ($reference['role'] ?? ''),
                array_values(array_filter($postureRun->input_references, static fn (array $reference): bool => $reference['type'] === 'medical_attachment')),
            ),
        );

        $otherClient = $this->newClient('Other synthetic client');
        $otherPhoto = $this->attachment($otherClient, AttachmentType::PosturePhoto, 'other.png');
        $this->expectException(AuthorizationException::class);
        $postureAction->handle($this->staff, $this->client, [
            'front' => $photos[0]->id,
            'side' => $photos[1]->id,
            'back' => $otherPhoto->id,
        ]);
    }

    public function test_synthesis_pins_reviewed_results_and_marks_missing_source_data(): void
    {
        Queue::fake();
        $document = $this->attachment($this->client, AttachmentType::MedicalReport, 'report.pdf', 'application/pdf');
        $documentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [new AiInputReference('client', $this->client->id), new AiInputReference('medical_attachment', $document->id)],
            ['exam_type' => 'Synthetic MRI', 'plain_summary' => 'Old document fact'],
        );
        $postureRun = $this->reviewedRun(
            AiCapability::PostureAnalysis,
            [new AiInputReference('client', $this->client->id)],
            [
                'visual_findings' => [['plane' => 'front', 'observations' => ['Old posture observation']]],
                'leading_compensatory_patterns' => [],
                'practitioner_focus' => [],
                'limitations' => [],
            ],
            HumanReviewStatus::EditedAndAccepted,
        );
        $pendingDocumentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [new AiInputReference('client', $this->client->id)],
            ['plain_summary' => 'Pending document must not be used.'],
            HumanReviewStatus::PendingReview,
        );
        $rejectedPostureRun = $this->reviewedRun(
            AiCapability::PostureAnalysis,
            [new AiInputReference('client', $this->client->id)],
            ['visual_findings' => [['plane' => 'front', 'observations' => ['Rejected posture must not be used']]]],
            HumanReviewStatus::Rejected,
        );

        $synthesisAction = app(StartClinicalSynthesis::class);
        $synthesisRun = $synthesisAction->handle($this->staff, $this->client);
        $payload = AiRunPayload::query()->where('ai_run_id', $synthesisRun->id)->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );

        self::assertStringContainsString('Old document fact', (string) $prompt);
        self::assertStringContainsString('Old posture observation', (string) $prompt);
        self::assertStringContainsString('9 систем', (string) $prompt);
        self::assertEqualsCanonicalizing(
            [$documentRun->id, $postureRun->id],
            collect($synthesisRun->input_references)
                ->filter(static fn (array $reference): bool => $reference['type'] === 'ai_run')
                ->pluck('id')
                ->all(),
        );
        self::assertNotContains($pendingDocumentRun->id, collect($synthesisRun->input_references)->pluck('id')->all());
        self::assertNotContains($rejectedPostureRun->id, collect($synthesisRun->input_references)->pluck('id')->all());

        $synthesisRun->update(['status' => AiRunStatus::Failed]);
        $retrySynthesisRun = $synthesisAction->handle($this->staff, $this->client);
        self::assertNotSame($synthesisRun->id, $retrySynthesisRun->id);
        self::assertLessThanOrEqual(120, strlen((string) $retrySynthesisRun->idempotency_key));

        $documentPayload = AiRunPayload::query()->where('ai_run_id', $documentRun->id)->firstOrFail();
        $documentPayload->update([
            'encrypted_output_payload' => app(MedicalEncryptorInterface::class)->encryptField(
                $this->organization->id,
                json_encode(['plain_summary' => 'New document fact'], JSON_THROW_ON_ERROR),
                $documentPayload->encryption_key_version,
            ),
        ]);

        $newSynthesisRun = $synthesisAction->handle($this->staff, $this->client);
        self::assertNotSame($synthesisRun->id, $newSynthesisRun->id);
        $refreshedPayload = AiRunPayload::query()->where('ai_run_id', $synthesisRun->id)->firstOrFail();
        $originalPrompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $refreshedPayload->encrypted_user_prompt,
            $refreshedPayload->encryption_key_version,
        );
        self::assertStringContainsString('Old document fact', (string) $originalPrompt);
        self::assertStringNotContainsString('New document fact', (string) $originalPrompt);
    }

    public function test_session_linked_reviewed_document_is_used_by_the_existing_clinical_synthesizer(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        $document = $this->attachment($this->client, AttachmentType::MedicalReport, 'reviewed-session-report.pdf', 'application/pdf');
        $documentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [
                new AiInputReference('client', $this->client->id),
                new AiInputReference('medical_session', $session->id),
                new AiInputReference('medical_attachment', $document->id),
            ],
            [
                'exam_type' => 'МРТ',
                'anatomical_region' => 'Область исследования',
                'key_findings' => [],
                'structural_deformations' => [],
                'critical_flags' => [],
                'plain_summary' => 'Подтверждённый источник из текущего сеанса.',
            ],
            HumanReviewStatus::EditedAndAccepted,
            humanEditedOutput: 'Исправленная проверенная версия источника из текущего сеанса.',
        );

        $synthesisRun = app(StartClinicalSynthesis::class)->handleSession($this->staff, $this->client, $session);
        $payload = AiRunPayload::query()->where('ai_run_id', $synthesisRun->getKey())->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );

        self::assertStringContainsString('Исправленная проверенная версия источника из текущего сеанса.', (string) $prompt);
        self::assertStringNotContainsString('Подтверждённый источник из текущего сеанса.', (string) $prompt);
        self::assertContains(
            ['type' => 'ai_run', 'id' => $documentRun->getKey()],
            $synthesisRun->input_references,
        );
    }

    public function test_session_synthesis_uses_all_current_reviewed_documents_and_excludes_later_other_session_sources(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $currentSession = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        $otherSession = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 11:00:00', 'UTC'),
            ),
        )->id);
        $currentDocument = $this->attachment($this->client, AttachmentType::MedicalReport, 'current-report.pdf', 'application/pdf');
        $secondCurrentDocument = $this->attachment($this->client, AttachmentType::MedicalReport, 'second-current-report.pdf', 'application/pdf');
        $otherDocument = $this->attachment($this->client, AttachmentType::MedicalReport, 'other-session-report.pdf', 'application/pdf');

        $currentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [
                new AiInputReference('client', $this->client->id),
                new AiInputReference('medical_session', $currentSession->id),
                new AiInputReference('medical_attachment', $currentDocument->id),
            ],
            ['plain_summary' => 'Источник A текущего сеанса.'],
            HumanReviewStatus::EditedAndAccepted,
            humanEditedOutput: 'Проверенный факт A текущего сеанса.',
        );
        $secondCurrentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [
                new AiInputReference('client', $this->client->id),
                new AiInputReference('medical_session', $currentSession->id),
                new AiInputReference('medical_attachment', $secondCurrentDocument->id),
            ],
            ['plain_summary' => 'Источник A2 текущего сеанса.'],
            HumanReviewStatus::Accepted,
        );
        $otherSessionRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [
                new AiInputReference('client', $this->client->id),
                new AiInputReference('medical_session', $otherSession->id),
                new AiInputReference('medical_attachment', $otherDocument->id),
            ],
            ['plain_summary' => 'Источник B другого сеанса.'],
            HumanReviewStatus::EditedAndAccepted,
            humanEditedOutput: 'Проверенный факт B другого сеанса.',
        );
        $pendingCurrentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [
                new AiInputReference('client', $this->client->id),
                new AiInputReference('medical_session', $currentSession->id),
                new AiInputReference('medical_attachment', $this->attachment($this->client, AttachmentType::MedicalReport, 'pending-report.pdf', 'application/pdf')->id),
            ],
            ['plain_summary' => 'Неподтверждённый факт не использовать.'],
            HumanReviewStatus::PendingReview,
        );
        $rejectedCurrentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [
                new AiInputReference('client', $this->client->id),
                new AiInputReference('medical_session', $currentSession->id),
                new AiInputReference('medical_attachment', $this->attachment($this->client, AttachmentType::MedicalReport, 'rejected-report.pdf', 'application/pdf')->id),
            ],
            ['plain_summary' => 'Отклонённый факт не использовать.'],
            HumanReviewStatus::Rejected,
        );

        $synthesisRun = app(StartClinicalSynthesis::class)->handleSession($this->staff, $this->client, $currentSession);
        $payload = AiRunPayload::query()->where('ai_run_id', $synthesisRun->getKey())->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );
        $sourceRunIds = collect($synthesisRun->input_references)
            ->filter(static fn (array $reference): bool => ($reference['type'] ?? null) === 'ai_run')
            ->pluck('id')
            ->all();

        self::assertStringContainsString('Проверенный факт A текущего сеанса.', (string) $prompt);
        self::assertStringContainsString('Источник A2 текущего сеанса.', (string) $prompt);
        self::assertStringNotContainsString('Проверенный факт B другого сеанса.', (string) $prompt);
        self::assertStringNotContainsString('Неподтверждённый факт не использовать.', (string) $prompt);
        self::assertStringNotContainsString('Отклонённый факт не использовать.', (string) $prompt);
        self::assertEqualsCanonicalizing([$currentRun->id, $secondCurrentRun->id], $sourceRunIds);
        self::assertNotContains($otherSessionRun->id, $sourceRunIds);
        self::assertNotContains($pendingCurrentRun->id, $sourceRunIds);
        self::assertNotContains($rejectedCurrentRun->id, $sourceRunIds);
    }

    public function test_session_synthesis_replay_returns_the_active_run_and_rerun_is_single_flight(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);

        $action = app(StartClinicalSynthesis::class);
        $firstRun = $action->handleSession($this->staff, $this->client, $session);
        $sameActiveRun = $action->handleSession($this->staff, $this->client, $session, true);

        self::assertSame($firstRun->getKey(), $sameActiveRun->getKey());

        $firstRun->update(['status' => AiRunStatus::Succeeded]);
        $rerun = $action->handleSession($this->staff, $this->client, $session, true);
        $sameRerun = $action->handleSession($this->staff, $this->client, $session, true);

        self::assertNotSame($firstRun->getKey(), $rerun->getKey());
        self::assertSame($rerun->getKey(), $sameRerun->getKey());
    }

    public function test_session_preparation_uses_dynamics_and_confirmed_session_posture_without_deferred_clinical_content(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        app(CreateSession::class)->handle($this->staff, $this->client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: Carbon::parse('2026-11-17 10:00:00', 'UTC'),
            pain: 'Предыдущая боль',
            tests: 'Предыдущие тесты',
            observations: 'Предыдущее наблюдение',
            result: 'Предыдущий результат',
            rootCauseHypothesis: 'Не передавать гипотезу',
            protocol: 'Не передавать протокол',
        ));
        $current = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
                pain: 'Текущая боль',
                tests: 'Текущие тесты',
                observations: 'Текущее наблюдение',
                result: 'Текущий результат',
                rootCauseHypothesis: 'Текущая гипотеза не передаётся',
                protocol: 'Текущий протокол не передаётся',
            ),
        )->id);
        $postureRun = $this->reviewedRun(
            AiCapability::PostureAnalysis,
            [
                new AiInputReference('client', $this->client->id),
                new AiInputReference('medical_session', $current->id, 'before'),
            ],
            [
                'visual_findings' => [['plane' => 'front', 'observations' => ['Подтверждённое наблюдение осанки.']]],
                'leading_compensatory_patterns' => [],
                'practitioner_focus' => [],
                'limitations' => [],
            ],
            HumanReviewStatus::EditedAndAccepted,
            'posture_analysis_session',
        );

        $run = app(StartClinicalSynthesis::class)->handleSession($this->staff, $this->client, $current);
        $payload = AiRunPayload::query()->where('ai_run_id', $run->getKey())->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );

        self::assertStringContainsString('Предыдущая боль', (string) $prompt);
        self::assertStringContainsString('Предыдущий результат', (string) $prompt);
        self::assertStringContainsString('Текущая боль', (string) $prompt);
        self::assertStringContainsString('Текущий результат', (string) $prompt);
        self::assertStringContainsString('Подтверждённое наблюдение осанки.', (string) $prompt);
        self::assertStringNotContainsString('Не передавать гипотезу', (string) $prompt);
        self::assertStringNotContainsString('Не передавать протокол', (string) $prompt);
        self::assertStringNotContainsString('Текущая гипотеза не передаётся', (string) $prompt);
        self::assertStringNotContainsString('Текущий протокол не передаётся', (string) $prompt);
        self::assertContains(['type' => 'ai_run', 'id' => $postureRun->getKey()], $run->input_references);
        self::assertEqualsCanonicalizing(
            MedicalSession::query()->where('client_id', $this->client->getKey())->pluck('id')->all(),
            collect($run->input_references)
                ->filter(static fn (array $reference): bool => ($reference['type'] ?? null) === 'medical_session')
                ->pluck('id')
                ->all(),
        );
    }

    public function test_session_preparation_passes_filled_structured_test_facts_to_the_existing_draft_workflow(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $definition = MedicalTestDefinition::query()->create([
            'organization_id' => $this->organization->getKey(),
            'key' => 'ai_session_structured_test',
            'name' => 'Синтетический тест измерений',
            'section' => 'Синтетика',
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
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
                testResults: [[
                    'test_id' => $definition->getKey(),
                    'structured' => [
                        'before' => [
                            'rows' => [[
                                'key' => 'otto',
                                'measurement' => 12,
                                'unit' => 'cm',
                                'movement_phase' => 'flexion',
                            ]],
                        ],
                        'after' => [
                            'rows' => [[
                                'key' => 'otto',
                                'measurement' => 13,
                                'unit' => 'cm',
                                'movement_phase' => 'flexion',
                            ]],
                        ],
                    ],
                ]],
            ),
        )->id);

        $run = app(StartClinicalSynthesis::class)->handleSession($this->staff, $this->client, $session);
        $payload = AiRunPayload::query()->where('ai_run_id', $run->getKey())->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );

        self::assertStringContainsString('Синтетический тест измерений', (string) $prompt);
        self::assertStringContainsString('до: позиция 1: измерение: 12', (string) $prompt);
        self::assertStringContainsString('после: позиция 1: измерение: 13', (string) $prompt);
        self::assertContains(
            ['type' => 'medical_session', 'id' => $session->getKey()],
            $run->input_references,
        );
    }

    public function test_session_preparation_distinguishes_missing_zero_and_normal_across_26_tests(): void
    {
        $action = app(StartClinicalSynthesis::class);
        $method = new \ReflectionMethod($action, 'sessionsContext');
        $tests = [];
        for ($index = 1; $index <= 26; $index++) {
            $tests[] = [
                'test_name' => 'Тест '.$index,
                'before_label' => $index === 2 ? 'Норма' : null,
                'after_label' => null,
                'structured' => $index === 2 ? null : [
                    'before' => ['measurement' => $index === 1 ? 0 : $index, 'private_id' => 987654],
                    'after' => [],
                ],
                'before_violation_count' => 0,
                'after_violation_count' => 0,
            ];
        }
        $tests[] = ['test_name' => 'Пустой тест', 'before_violation_count' => 0, 'after_violation_count' => 0];
        $context = $method->invoke($action, [['id' => 1, 'test_results' => $tests]], 1);

        self::assertStringContainsString('Тест 1; до: измерение: 0; после: нет данных', $context);
        self::assertStringContainsString('Тест 2; до: Норма; после: нет данных', $context);
        self::assertStringContainsString('Тест 26;', $context);
        self::assertStringNotContainsString('Пустой тест', $context);
        self::assertStringNotContainsString('987654', $context);
        self::assertStringNotContainsString('нарушений до: 0', $context);
    }

    public function test_session_preparation_passes_selected_root_cause_tiers_without_technical_ids(): void
    {
        $action = app(StartClinicalSynthesis::class);
        $method = new \ReflectionMethod($action, 'sessionsContext');
        $context = $method->invoke($action, [[
            'id' => 1,
            'root_causes' => [
                [
                    'cause_id' => 101,
                    'cause_name' => 'Стопы',
                    'tier' => 1,
                    'status' => 'в работе',
                    'region' => 'Поясница',
                ],
                [
                    'tag_id' => 202,
                    'tag_name' => 'Эмоциональная нагрузка',
                    'tier' => 1,
                    'status' => 'новая',
                ],
                [
                    'free_text' => 'Сохранённое описание',
                    'tier' => 2,
                    'status' => 'устранена',
                ],
            ],
        ]], 1);

        self::assertStringContainsString('эшелон 1: Стопы', $context);
        self::assertStringContainsString('эшелон 1: Эмоциональная нагрузка', $context);
        self::assertStringContainsString('эшелон 2: Сохранённое описание', $context);
        self::assertStringContainsString('регион: Поясница', $context);
        self::assertStringNotContainsString('101', $context);
        self::assertStringNotContainsString('202', $context);
    }

    public function test_active_test18_marker_blocks_free_clinical_generation_but_keeps_document_fact_extraction_available(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        app(MedicalTest18SafetyMarker::class)->handle(
            $this->staff,
            $session,
            true,
            'Демонстрационное ограничение Test 18.',
        );

        try {
            app(StartClinicalSynthesis::class)->handleSession($this->staff, $this->client, $session);
            self::fail('Free clinical generation must be unavailable under an active Test 18 marker.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('контракт допустимых действий отсутствует', (string) $exception->errors()['ai'][0]);
        }

        $document = $this->attachment($this->client, AttachmentType::MedicalReport, 'factual-report.pdf', 'application/pdf');
        $documentRun = app(StartClinicalDocumentAnalysis::class)->handle($this->staff, $document);
        self::assertSame(AiRunStatus::Queued, $documentRun->status);

        try {
            app(StartClinicalSynthesis::class)->handle($this->staff, $this->client);
            self::fail('The recommendation workflow must be unavailable under an active Test 18 marker.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('контракт допустимых действий отсутствует', (string) $exception->errors()['ai'][0]);
        }

        self::assertDatabaseCount('ai_runs', 1);
        self::assertDatabaseHas('ai_runs', [
            'id' => $documentRun->getKey(),
            'capability' => AiCapability::ClinicalDocumentExtraction->value,
            'status' => AiRunStatus::Queued->value,
        ]);
    }

    public function test_session_preparation_presentation_hides_deferred_clinical_sections(): void
    {
        $result = ClinicalAiPresentation::result(
            AiCapability::ClinicalSynthesizer,
            [
                'client_summary' => 'Фактическая сводка.',
                'main_request' => 'Запрос клиента.',
                'source_facts' => ['Факт из источника.'],
                'hypotheses' => [['statement' => 'Гипотеза не показывается.']],
                'critical_limitations_risks' => ['Клинический риск не показывается.'],
                'blind_spots_questions' => ['Уточнить дату записи.'],
                'recommended_first_session_focus' => ['Рекомендация не показывается.'],
                'missing_information' => ['Не хватает результата теста.'],
            ],
            null,
            ClinicalSynthesizerWorkflow::SessionDraft->value,
        );

        self::assertStringContainsString('Факт из источника.', (string) $result);
        self::assertStringContainsString('Не хватает результата теста.', (string) $result);
        self::assertStringNotContainsString('Гипотеза не показывается.', (string) $result);
        self::assertStringNotContainsString('Клинический риск не показывается.', (string) $result);
        self::assertStringNotContainsString('Рекомендация не показывается.', (string) $result);
    }

    public function test_synthesis_prompt_includes_the_complete_medical_profile_and_profile_changes_change_idempotency(): void
    {
        Queue::fake();
        app(UpdateMedicalProfile::class)->handle($this->staff, $this->client, new UpdateMedicalProfileCommand(
            anamnesis: 'Анамнез X',
            complaintsGoals: 'Жалобы и цели W',
            operationsInjuries: 'Операция Y',
            medicines: 'Лекарство Z',
            supplements: 'Добавка Q',
        ));

        $firstRun = app(StartClinicalSynthesis::class)->handle($this->staff, $this->client);
        $firstPayload = AiRunPayload::query()->where('ai_run_id', $firstRun->id)->firstOrFail();
        $firstPrompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $firstPayload->encrypted_user_prompt,
            $firstPayload->encryption_key_version,
        );

        self::assertStringContainsString('Анамнез X', (string) $firstPrompt);
        self::assertStringContainsString('Жалобы и цели W', (string) $firstPrompt);
        self::assertStringContainsString('Операция Y', (string) $firstPrompt);
        self::assertStringContainsString('Лекарство Z', (string) $firstPrompt);
        self::assertStringContainsString('Добавка Q', (string) $firstPrompt);

        app(UpdateMedicalProfile::class)->handle($this->staff, $this->client, new UpdateMedicalProfileCommand(
            anamnesis: 'Анамнез X',
            complaintsGoals: 'Жалобы и цели W',
            operationsInjuries: 'Новая операция Y2',
            medicines: 'Новое лекарство Z2',
            supplements: 'Новая добавка Q2',
        ));

        $secondRun = app(StartClinicalSynthesis::class)->handle($this->staff, $this->client);
        $secondPayload = AiRunPayload::query()->where('ai_run_id', $secondRun->id)->firstOrFail();
        $secondPrompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $secondPayload->encrypted_user_prompt,
            $secondPayload->encryption_key_version,
        );

        self::assertNotSame($firstRun->idempotency_key, $secondRun->idempotency_key);
        self::assertStringContainsString('Новая операция Y2', (string) $secondPrompt);
        self::assertStringContainsString('Новое лекарство Z2', (string) $secondPrompt);
        self::assertStringContainsString('Новая добавка Q2', (string) $secondPrompt);
    }

    public function test_synthesis_prompt_does_not_fabricate_empty_optional_medical_profile_fields(): void
    {
        Queue::fake();
        app(UpdateMedicalProfile::class)->handle($this->staff, $this->client, new UpdateMedicalProfileCommand(
            anamnesis: 'Только анамнез',
            complaintsGoals: 'Только жалобы и цели',
        ));

        $run = app(StartClinicalSynthesis::class)->handle($this->staff, $this->client);
        $payload = AiRunPayload::query()->where('ai_run_id', $run->id)->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );

        self::assertStringContainsString('Только анамнез', (string) $prompt);
        self::assertStringContainsString('Только жалобы и цели', (string) $prompt);
        self::assertStringNotContainsString('Операция Y', (string) $prompt);
        self::assertStringNotContainsString('Лекарство Z', (string) $prompt);
        self::assertStringNotContainsString('Добавка Q', (string) $prompt);
    }

    public function test_session_synthesis_pins_the_current_session_and_stays_out_of_client_health_flow(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = app(CreateSession::class)->handle($this->staff, $this->client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: Carbon::parse('2026-11-17 10:00:00', 'UTC'),
            pain: 'Текущая жалоба сеанса',
            protocolSteps: [['text' => 'Сохранённый факт протокола']],
        ));

        $run = app(StartClinicalSynthesis::class)->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: MedicalSession::query()->whereKey($session->id)->firstOrFail(),
        );

        self::assertSame(ClinicalSynthesizerWorkflow::SessionDraft->value, $run->workflow_key);
        self::assertSame('clinical_synthesizer_source_draft', $run->promptVersion?->prompt?->key);
        self::assertContains(
            ['type' => 'medical_session', 'id' => $session->id],
            $run->input_references,
        );

        $payload = AiRunPayload::query()->where('ai_run_id', $run->id)->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );
        self::assertStringContainsString('Текущая жалоба сеанса', (string) $prompt);
        self::assertStringNotContainsString('Сохранённый факт протокола', (string) $prompt);

        $sameRun = app(StartClinicalSynthesis::class)->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: MedicalSession::query()->whereKey($session->id)->firstOrFail(),
        );
        self::assertSame($run->id, $sameRun->id);

        $run->forceFill([
            'status' => AiRunStatus::Succeeded,
            'human_review_status' => HumanReviewStatus::Accepted,
        ])->save();
        $summary = app(ReadClinicalAiClientSummary::class)->handle($this->staff, $this->client);

        self::assertNotNull($summary);
        self::assertSame('Нет', $summary['states']['synthesis']['state']);

        $rerun = app(StartClinicalSynthesis::class)->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: MedicalSession::query()->whereKey($session->id)->firstOrFail(),
            rerun: true,
        );
        self::assertNotSame($run->id, $rerun->id);
        self::assertSame(2, AiRun::query()
            ->where('client_id', $this->client->id)
            ->where('workflow_key', ClinicalSynthesizerWorkflow::SessionDraft->value)
            ->count());
        self::assertNotNull(AiRunPayload::query()->where('ai_run_id', $run->id)->first());
    }

    public function test_session_preparation_does_not_reuse_a_later_sessions_run_when_history_references_the_current_session(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $older = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-17 10:00:00', 'UTC'),
            ),
        )->id);
        $later = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);

        $laterRun = app(StartClinicalSynthesis::class)->handleSession($this->staff, $this->client, $later);
        self::assertContains(['type' => 'medical_session', 'id' => $older->getKey()], $laterRun->input_references);
        self::assertSame(
            ['type' => 'medical_session', 'id' => $later->getKey()],
            collect($laterRun->input_references)->first(static fn (array $reference): bool => $reference['type'] === 'medical_session'),
        );
        self::assertCount(0, app(ListClinicalSessionAiRuns::class)->handle($this->staff, $older, $this->client));

        $olderRun = app(StartClinicalSynthesis::class)->handleSession($this->staff, $this->client, $older);
        self::assertNotSame($laterRun->getKey(), $olderRun->getKey());
        self::assertSame([$olderRun->getKey()], app(ListClinicalSessionAiRuns::class)->handle($this->staff, $older, $this->client)->modelKeys());
        self::assertSame([$laterRun->getKey()], app(ListClinicalSessionAiRuns::class)->handle($this->staff, $later, $this->client)->modelKeys());

        $laterRun->forceFill([
            'status' => AiRunStatus::Succeeded,
            'human_review_status' => HumanReviewStatus::PendingReview,
        ])->save();
        try {
            app(AcceptClinicalSessionAiDraft::class)->handle(
                $this->staff, $older, $this->client, (int) $laterRun->getKey(),
                ClinicalSessionAiDraftTarget::Result, 'Правка специалиста', 'snapshot',
            );
            self::fail('A draft from a later session must not be accepted in a historical session.');
        } catch (ValidationException $exception) {
            self::assertSame('Черновик AI не относится к текущему сеансу.', $exception->errors()['run'][0]);
        }
        try {
            app(RejectClinicalSessionAiDraft::class)->handle(
                $this->staff, $older, $this->client, (int) $laterRun->getKey(), HumanReviewReasonCode::SpecialistRejected->value,
            );
            self::fail('A draft from a later session must not be rejected in a historical session.');
        } catch (ValidationException $exception) {
            self::assertSame('Черновик AI не найден в этом сеансе.', $exception->errors()['run'][0]);
        }
        self::assertSame(HumanReviewStatus::PendingReview, $laterRun->fresh()->human_review_status);
    }

    public function test_legacy_session_draft_binding_uses_the_pinned_target_not_reference_order(): void
    {
        $run = new AiRun;
        $run->input_references = [
            ['type' => 'medical_session', 'id' => 42],
            ['type' => 'medical_session', 'id' => 17],
        ];
        $run->idempotency_key = 'clinical_session_draft:17:'.str_repeat('a', 64).':rerun:123';
        self::assertTrue(ClinicalSessionAiRunBinding::matches($run, 17));
        self::assertFalse(ClinicalSessionAiRunBinding::matches($run, 42));
        $run->idempotency_key = null;
        self::assertFalse(ClinicalSessionAiRunBinding::matches($run, 17));
        $run->input_references = [['type' => 'medical_session', 'id' => 17]];
        self::assertTrue(ClinicalSessionAiRunBinding::matches($run, 17));
        $run->idempotency_key = 'invalid';
        self::assertFalse(ClinicalSessionAiRunBinding::matches($run, 17));
    }

    public function test_session_synthesis_matches_the_source_backed_variable_schema(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        $prompt = AiPrompt::query()
            ->where('organization_id', $this->organization->id)
            ->where('key', 'clinical_synthesizer_source_draft')
            ->firstOrFail();
        $version = AiPromptVersion::query()->whereKey($prompt->active_version_id)->firstOrFail();
        $version->update([
            'variables_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_name' => ['type' => 'string'],
                    'anamnesis' => ['type' => 'string'],
                    'complaints_goals' => ['type' => 'string'],
                    'session_preparation_mode' => [
                        'type' => 'string',
                        'enum' => ['client_summary', 'factual_session_preparation'],
                    ],
                    'recent_sessions' => ['type' => 'array'],
                    'agent_one_result' => ['type' => 'object'],
                    'agent_two_result' => ['type' => 'object'],
                    'survey_results' => ['type' => 'object'],
                ],
                'required' => [
                    'client_name',
                    'anamnesis',
                    'complaints_goals',
                    'session_preparation_mode',
                    'recent_sessions',
                    'agent_one_result',
                    'agent_two_result',
                    'survey_results',
                ],
            ],
        ]);

        $run = app(StartClinicalSynthesis::class)->handleSession($this->staff, $this->client, $session);

        self::assertSame(ClinicalSynthesizerWorkflow::SessionDraft->value, $run->workflow_key);
        self::assertSame(AiRunStatus::Queued, $run->status);
        self::assertNotNull(AiRunPayload::query()->where('ai_run_id', $run->getKey())->first());
    }

    public function test_session_synthesis_fails_closed_when_the_active_prompt_lacks_the_factual_contract(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        $prompt = AiPrompt::query()
            ->where('organization_id', $this->organization->id)
            ->where('key', 'clinical_synthesizer_source_draft')
            ->firstOrFail();
        $version = AiPromptVersion::query()->whereKey($prompt->active_version_id)->firstOrFail();
        $version->update([
            'variables_schema' => [],
            'system_prompt' => 'Use only source facts.',
            'user_prompt_template' => '{{client_name}}',
        ]);

        try {
            app(StartClinicalSynthesis::class)->handleSession($this->staff, $this->client, $session);
            self::fail('A factual session preparation run must fail closed without its prompt contract.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('factual session preparation contract', $exception->getMessage());
        }

        Queue::assertNothingPushed();
        self::assertDatabaseCount('ai_runs', 0);
    }

    public function test_course_report_uses_full_profile_and_dedicated_prompt_with_server_period(): void
    {
        Queue::fake();
        app(UpdateMedicalProfile::class)->handle($this->staff, $this->client, new UpdateMedicalProfileCommand(
            anamnesis: 'Курс: анамнез A',
            complaintsGoals: 'Курс: жалобы B',
            operationsInjuries: 'Курс: операция C',
            medicines: 'Курс: лекарство D',
            supplements: 'Курс: добавка E',
        ));

        Carbon::setTestNow(Carbon::parse('2026-09-15 08:30:00', 'UTC'));
        $run = app(StartClinicalCourseReport::class)->handle($this->staff, $this->client, '2026-09-01');

        self::assertSame(AiCapability::ClinicalSynthesizer, $run->capability);
        self::assertSame('clinical_course_report', $run->workflow_key);
        self::assertSame('clinical_course_report', $run->promptVersion?->prompt?->key);

        $payload = AiRunPayload::query()->where('ai_run_id', $run->getKey())->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );

        self::assertStringContainsString('Курс: анамнез A', (string) $prompt);
        self::assertStringContainsString('Курс: операция C', (string) $prompt);
        self::assertStringContainsString('Курс: лекарство D', (string) $prompt);
        self::assertStringContainsString('Курс: добавка E', (string) $prompt);
        self::assertStringContainsString('Курс: жалобы B', (string) $prompt);
        self::assertStringContainsString('01.09.2026', (string) $prompt);
        self::assertStringContainsString('15.09.2026 08:30', (string) $prompt);
    }

    public function test_existing_course_prompt_without_active_version_fails_without_using_normal_prompt(): void
    {
        AiPrompt::create([
            'organization_id' => $this->organization->id,
            'key' => 'clinical_course_report',
            'name' => 'Course report',
            'capability' => AiCapability::ClinicalSynthesizer,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('нет активной версии промпта');

        app(StartClinicalCourseReport::class)->handle($this->staff, $this->client, '2026-09-01');
    }

    public function test_course_report_rejects_a_start_date_after_the_server_generation_instant(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-15 08:30:00', 'UTC'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('не может быть позже');

        app(StartClinicalCourseReport::class)->handle($this->staff, $this->client, '2026-09-16');
    }

    public function test_course_report_preserves_an_existing_admin_managed_active_prompt(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-09-15 08:30:00', 'UTC'));

        app(StartClinicalCourseReport::class)->handle($this->staff, $this->client, '2026-09-01');
        $prompt = AiPrompt::query()->where('organization_id', $this->organization->id)->where('key', 'clinical_course_report')->firstOrFail();
        $version = AiPromptVersion::query()->findOrFail($prompt->active_version_id);
        $version->update([
            'system_prompt' => 'Admin-managed course system prompt.',
            'user_prompt_template' => 'Admin-managed course template {{course_period}}',
        ]);

        $run = app(StartClinicalCourseReport::class)->handle($this->staff, $this->client, '2026-09-02');
        $payload = AiRunPayload::query()->where('ai_run_id', $run->getKey())->firstOrFail();
        $userPrompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );

        self::assertSame($version->getKey(), $run->prompt_version_id);
        self::assertStringContainsString('Admin-managed course template', (string) $userPrompt);
        self::assertStringNotContainsString('Сформируй консервативный итоговый отчёт курса', (string) $userPrompt);
    }

    public function test_course_report_uses_one_organization_local_start_boundary_for_sessions(): void
    {
        Queue::fake();
        $this->organization->update(['timezone' => 'Asia/Almaty']);
        app(OrganizationContext::class)->set($this->organization->fresh());
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        app(CreateSession::class)->handle($this->staff, $this->client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: Carbon::parse('2026-08-31 19:30:00', 'UTC'),
            pain: 'Сеанс внутри локального периода',
        ));
        app(CreateSession::class)->handle($this->staff, $this->client, new CreateSessionCommand(
            specialistId: (int) $specialist->getKey(),
            occurredAt: Carbon::parse('2026-08-31 18:59:00', 'UTC'),
            pain: 'Сеанс до локальной границы',
        ));

        Carbon::setTestNow(Carbon::parse('2026-09-01 01:00:00', 'UTC'));
        $run = app(StartClinicalCourseReport::class)->handle($this->staff, $this->client, '2026-09-01');
        $payload = AiRunPayload::query()->where('ai_run_id', $run->getKey())->firstOrFail();
        $userPrompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );

        self::assertStringContainsString('Начало курса: 01.09.2026', (string) $userPrompt);
        self::assertStringContainsString('01.09.2026 06:00', (string) $userPrompt);
        self::assertStringContainsString('Сеанс внутри локального периода', (string) $userPrompt);
        self::assertStringNotContainsString('Сеанс до локальной границы', (string) $userPrompt);
    }

    public function test_normal_summary_does_not_use_course_report_runs(): void
    {
        $normalRun = $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['client_summary' => 'Обычное клиническое резюме.'],
            HumanReviewStatus::Accepted,
            ClinicalSynthesizerWorkflow::Summary->value,
        );
        $normalRun->update(['finished_at' => Carbon::parse('2026-09-12 10:00:00', 'UTC')]);
        $courseRun = $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['course_summary' => 'Итоговый отчёт курса.'],
            HumanReviewStatus::Accepted,
            ClinicalSynthesizerWorkflow::CourseReport->value,
        );
        $courseRun->update(['finished_at' => Carbon::parse('2026-09-15 10:00:00', 'UTC')]);

        $summary = app(ReadClinicalAiClientSummary::class)->handle($this->staff, $this->client);

        self::assertIsArray($summary);
        self::assertSame('Проверено', $summary['states']['synthesis']['state']);
        self::assertStringContainsString('Обычное клиническое резюме.', (string) $summary['synthesisPreview']);
        self::assertStringNotContainsString('Итоговый отчёт курса.', (string) $summary['synthesisPreview']);
        self::assertSame('Проверено', $summary['states']['courseReport']['state']);
    }

    public function test_course_report_state_uses_latest_run_review_status_without_exposing_pending_output(): void
    {
        $accepted = $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['course_summary' => 'Предыдущий отчёт курса.'],
            HumanReviewStatus::Accepted,
            ClinicalSynthesizerWorkflow::CourseReport->value,
        );
        $accepted->update(['finished_at' => Carbon::parse('2026-09-12 10:00:00', 'UTC')]);
        $pending = $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['course_summary' => 'Непроверенный новый отчёт курса.'],
            HumanReviewStatus::PendingReview,
            ClinicalSynthesizerWorkflow::CourseReport->value,
        );
        $pending->update(['finished_at' => Carbon::parse('2026-09-15 10:00:00', 'UTC')]);

        $summary = app(ReadClinicalAiClientSummary::class)->handle($this->staff, $this->client);

        self::assertIsArray($summary);
        self::assertSame('Требует проверки', $summary['states']['courseReport']['state']);
        self::assertSame('12.09.2026 10:00', $summary['states']['courseReport']['lastReadyAt']);
        self::assertStringNotContainsString('Непроверенный новый отчёт курса.', serialize($summary));
    }

    public function test_course_report_uses_bounded_sessions_and_first_latest_completed_survey_results(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        foreach (range(1, 26) as $index) {
            app(CreateSession::class)->handle($this->staff, $this->client, new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-09-'.$index.' 10:00:00', 'UTC'),
                pain: 'Сеанс '.$index,
            ));
        }

        $definition = SurveyDefinition::create([
            'organization_id' => $this->organization->id,
            'definition_key' => 'course-survey',
            'title' => 'Course survey',
            'is_available' => true,
        ]);
        $version = SurveyVersion::create([
            'organization_id' => $this->organization->id,
            'survey_definition_id' => $definition->id,
            'version' => 1,
            'status' => SurveyVersionStatus::Published,
            'title' => 'Course survey',
            'definition' => ['sections' => []],
            'scoring' => [],
            'published_at' => Carbon::now(),
        ]);
        $definition->update(['active_version_id' => $version->id]);

        $attempts = [];
        foreach ([5, 12, 20] as $index) {
            $attempts[$index] = SurveyAttempt::create([
                'organization_id' => $this->organization->id,
                'client_id' => $this->client->id,
                'survey_definition_id' => $definition->id,
                'survey_version_id' => $version->id,
                'status' => SurveyAttemptStatus::Completed,
                'definition_snapshot' => ['title' => 'Course survey', 'sections' => []],
                'answers_snapshot' => [],
                'scoring_snapshot' => [],
                'result_snapshot' => [
                    'survey' => ['title' => ['ru' => 'Course survey']],
                    'summary' => ['short' => ['ru' => 'Survey result '.$index]],
                    'comparison' => null,
                ],
                'metric_schema_key' => 'course-survey-v1',
                'started_at' => Carbon::parse('2026-09-'.$index.' 09:00:00', 'UTC'),
                'completed_at' => Carbon::parse('2026-09-'.$index.' 09:30:00', 'UTC'),
            ]);
        }

        SurveyReport::create([
            'organization_id' => $this->organization->id,
            'client_id' => $this->client->id,
            'survey_attempt_id' => $attempts[20]->id,
            'survey_version_id' => $version->id,
            'title' => 'Course survey',
            'report_snapshot' => [
                'comparison' => [
                    'message' => ['ru' => 'Есть динамика'],
                    'items' => [[
                        'label' => ['ru' => 'Боль'],
                        'before' => 8,
                        'after' => 3,
                        'change' => -5,
                    ]],
                ],
            ],
            'materialized_at' => Carbon::parse('2026-09-20 09:30:00', 'UTC'),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-09-30 09:00:00', 'UTC'));
        $run = app(StartClinicalCourseReport::class)->handle($this->staff, $this->client, '2026-09-01');
        Carbon::setTestNow();

        $payload = AiRunPayload::query()->where('ai_run_id', $run->getKey())->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );
        $sessionReferences = collect($run->input_references)
            ->filter(static fn (array $reference): bool => ($reference['type'] ?? null) === 'medical_session')
            ->pluck('id')
            ->all();
        $surveyReferences = collect($run->input_references)
            ->filter(static fn (array $reference): bool => ($reference['type'] ?? null) === 'survey_attempt')
            ->pluck('id')
            ->all();

        self::assertCount(24, $sessionReferences);
        self::assertStringContainsString('Сеанс 1', (string) $prompt);
        self::assertStringContainsString('Сеанс 26', (string) $prompt);
        self::assertStringNotContainsString('Сеанс 13', (string) $prompt);
        self::assertEqualsCanonicalizing([$attempts[5]->id, $attempts[20]->id], $surveyReferences);
        self::assertStringContainsString('Survey result 5', (string) $prompt);
        self::assertStringContainsString('Survey result 20', (string) $prompt);
        self::assertStringContainsString('Динамика Боль: 8 → 3 (изменение: -5)', (string) $prompt);
        self::assertStringNotContainsString('Survey result 12', (string) $prompt);
    }

    public function test_clinical_client_summary_uses_latest_state_and_human_synthesis_preview(): void
    {
        $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [new AiInputReference('client', $this->client->id)],
            ['plain_summary' => 'Предыдущий подтверждённый документ.'],
        );
        $latestDocumentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [new AiInputReference('client', $this->client->id)],
            ['plain_summary' => 'Новый результат отклонён.'],
            HumanReviewStatus::Rejected,
        );
        $synthesisRun = $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            [
                'client_summary' => 'Короткая сводка для специалиста.',
                'main_request' => 'Уточнить основную жалобу.',
            ],
        );

        $summary = app(ReadClinicalAiClientSummary::class)->handle($this->staff, $this->client);

        self::assertIsArray($summary);
        self::assertSame('Отклонено', $summary['states']['documents']['state']);
        self::assertTrue($summary['readiness'][1]['available']);
        self::assertSame('Проверено', $summary['states']['synthesis']['state']);
        self::assertStringContainsString('Короткая сводка для специалиста.', (string) $summary['synthesisPreview']);
        self::assertStringNotContainsString('"client_summary"', (string) $summary['synthesisPreview']);
        self::assertSame($synthesisRun->getKey(), AiRun::query()->find($synthesisRun->getKey())?->getKey());
        self::assertSame(HumanReviewStatus::Rejected, $latestDocumentRun->fresh()->human_review_status);
    }

    public function test_pending_synthesis_is_not_presented_as_ready_or_previewed(): void
    {
        $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['client_summary' => 'Непроверенная сводка.'],
            HumanReviewStatus::PendingReview,
        );

        $summary = app(ReadClinicalAiClientSummary::class)->handle($this->staff, $this->client);

        self::assertIsArray($summary);
        self::assertSame('Требует проверки', $summary['states']['synthesis']['state']);
        self::assertNull($summary['synthesisPreview']);
        self::assertNull($summary['states']['synthesis']['lastReadyAt']);
    }

    public function test_rejected_synthesis_is_not_presented_as_ready_or_previewed(): void
    {
        $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['client_summary' => 'Отклонённая сводка.'],
            HumanReviewStatus::Rejected,
        );

        $summary = app(ReadClinicalAiClientSummary::class)->handle($this->staff, $this->client);

        self::assertIsArray($summary);
        self::assertSame('Отклонено', $summary['states']['synthesis']['state']);
        self::assertNull($summary['synthesisPreview']);
        self::assertNull($summary['states']['synthesis']['lastReadyAt']);
    }

    public function test_previous_accepted_synthesis_remains_the_explicit_preview_when_newer_run_is_rejected(): void
    {
        $acceptedRun = $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['client_summary' => 'Последнее проверенное резюме.'],
        );
        $acceptedRun->update(['finished_at' => Carbon::parse('2026-09-12 10:00:00', 'UTC')]);

        $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['client_summary' => 'Новое отклонённое резюме.'],
            HumanReviewStatus::Rejected,
        )->update(['finished_at' => Carbon::parse('2026-09-14 10:00:00', 'UTC')]);

        $summary = app(ReadClinicalAiClientSummary::class)->handle($this->staff, $this->client);

        self::assertIsArray($summary);
        self::assertSame('Отклонено', $summary['states']['synthesis']['state']);
        self::assertStringContainsString('Последнее проверенное резюме.', (string) $summary['synthesisPreview']);
        self::assertStringNotContainsString('Новое отклонённое резюме.', (string) $summary['synthesisPreview']);
        self::assertSame('12.09.2026 10:00', $summary['states']['synthesis']['lastReadyAt']);
        self::assertSame('12.09.2026 10:00', $summary['synthesisPreviewAt']);
    }

    public function test_previous_accepted_synthesis_remains_the_explicit_preview_when_newer_run_is_pending(): void
    {
        $acceptedRun = $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['client_summary' => 'Предыдущее проверенное резюме.'],
        );
        $acceptedRun->update(['finished_at' => Carbon::parse('2026-09-12 10:00:00', 'UTC')]);

        $this->reviewedRun(
            AiCapability::ClinicalSynthesizer,
            [new AiInputReference('client', $this->client->id)],
            ['client_summary' => 'Новое резюме ожидает проверки.'],
            HumanReviewStatus::PendingReview,
        )->update(['finished_at' => Carbon::parse('2026-09-14 10:00:00', 'UTC')]);

        $summary = app(ReadClinicalAiClientSummary::class)->handle($this->staff, $this->client);

        self::assertIsArray($summary);
        self::assertSame('Требует проверки', $summary['states']['synthesis']['state']);
        self::assertStringContainsString('Предыдущее проверенное резюме.', (string) $summary['synthesisPreview']);
        self::assertStringNotContainsString('Новое резюме ожидает проверки.', (string) $summary['synthesisPreview']);
        self::assertSame('12.09.2026 10:00', $summary['states']['synthesis']['lastReadyAt']);
        self::assertSame('12.09.2026 10:00', $summary['synthesisPreviewAt']);
    }

    public function test_source_readiness_explains_previous_reviewed_document_and_posture_results(): void
    {
        $documentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [new AiInputReference('client', $this->client->id)],
            ['plain_summary' => 'Предыдущий проверенный документ.'],
        );
        $documentRun->update(['finished_at' => Carbon::parse('2026-09-12 10:00:00', 'UTC')]);
        $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [new AiInputReference('client', $this->client->id)],
            ['plain_summary' => 'Новый документ отклонён.'],
            HumanReviewStatus::Rejected,
        )->update(['finished_at' => Carbon::parse('2026-09-14 10:00:00', 'UTC')]);

        $postureRun = $this->reviewedRun(
            AiCapability::PostureAnalysis,
            [new AiInputReference('client', $this->client->id)],
            ['visual_findings' => [['plane' => 'front', 'observations' => ['Предыдущее наблюдение.']]]],
        );
        $postureRun->update(['finished_at' => Carbon::parse('2026-09-12 10:00:00', 'UTC')]);
        $this->reviewedRun(
            AiCapability::PostureAnalysis,
            [new AiInputReference('client', $this->client->id)],
            ['visual_findings' => [['plane' => 'front', 'observations' => ['Новое наблюдение отклонено.']]]],
            HumanReviewStatus::Rejected,
        )->update(['finished_at' => Carbon::parse('2026-09-14 10:00:00', 'UTC')]);

        $summary = app(ReadClinicalAiClientSummary::class)->handle($this->staff, $this->client);

        self::assertIsArray($summary);
        self::assertSame('Отклонено', $summary['states']['documents']['state']);
        self::assertSame('Отклонено', $summary['states']['posture']['state']);
        self::assertTrue($summary['readiness'][1]['available']);
        self::assertTrue($summary['readiness'][2]['available']);
        self::assertStringContainsString('12.09.2026 10:00', $summary['readiness'][1]['availability']);
        self::assertStringContainsString('12.09.2026 10:00', $summary['readiness'][2]['availability']);
    }

    public function test_synthesis_bounds_large_reviewed_context_before_persisting_the_prompt(): void
    {
        Queue::fake();

        $documentRun = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [new AiInputReference('client', $this->client->id)],
            [
                'exam_type' => 'Synthetic MRI',
                'anatomical_region' => 'Lumbar spine',
                'key_findings' => [
                    [
                        'location' => 'L4-L5',
                        'pathology' => 'Dorsal paramedian extrusion',
                        'size_mm' => 5.4,
                        'impact' => str_repeat('document detail ', 500),
                    ],
                ],
                'structural_deformations' => [str_repeat('structural detail ', 500)],
                'critical_flags' => [str_repeat('critical detail ', 500)],
                'plain_summary' => str_repeat('document summary ', 500),
            ],
        );
        $postureRun = $this->reviewedRun(
            AiCapability::PostureAnalysis,
            [new AiInputReference('client', $this->client->id)],
            [
                'visual_findings' => [
                    ['plane' => 'front', 'observations' => ['Shoulder asymmetry '.str_repeat('posture detail ', 500)]],
                    ['plane' => 'side', 'observations' => ['Forward head position '.str_repeat('posture detail ', 500)]],
                    ['plane' => 'back', 'observations' => ['Pelvic asymmetry '.str_repeat('posture detail ', 500)]],
                ],
                'leading_compensatory_patterns' => [str_repeat('pattern detail ', 500)],
                'practitioner_focus' => [str_repeat('focus detail ', 500)],
                'limitations' => [str_repeat('limitation detail ', 500)],
            ],
        );

        $definition = SurveyDefinition::create([
            'organization_id' => $this->organization->id,
            'definition_key' => 'large-clinical-context',
            'title' => 'Large clinical context',
            'is_available' => true,
        ]);
        $version = SurveyVersion::create([
            'organization_id' => $this->organization->id,
            'survey_definition_id' => $definition->id,
            'version' => 1,
            'status' => SurveyVersionStatus::Published,
            'title' => 'Large clinical context',
            'definition' => ['sections' => []],
            'scoring' => [],
            'published_at' => Carbon::now(),
        ]);
        $definition->update(['active_version_id' => $version->id]);

        foreach (range(1, 5) as $index) {
            SurveyAttempt::create([
                'organization_id' => $this->organization->id,
                'client_id' => $this->client->id,
                'survey_definition_id' => $definition->id,
                'survey_version_id' => $version->id,
                'status' => SurveyAttemptStatus::Completed,
                'definition_snapshot' => ['sections' => []],
                'answers_snapshot' => [],
                'scoring_snapshot' => [],
                'result_snapshot' => [
                    'survey' => [
                        'definition_key' => 'large-clinical-context',
                        'version' => 1,
                        'title' => ['ru' => 'Большой контекст'],
                        'methodology' => 'platform_default',
                    ],
                    'completed_at' => Carbon::now()->subMinutes($index)->toIso8601String(),
                    'summary' => ['short' => ['ru' => 'Краткое резюме']],
                    'attention_areas' => [[
                        'label' => ['ru' => 'Сон'],
                        'score' => 40,
                        'status' => ['ru' => 'Стоит обратить внимание'],
                        'reason' => ['ru' => 'На основании ответов'],
                        'evidence' => [['question' => str_repeat('survey detail ', 500)]],
                    ]],
                    'domains' => [[
                        'label' => ['ru' => 'Сон'],
                        'score' => 40,
                        'raw_score' => 8,
                        'status' => ['ru' => 'Стоит обратить внимание'],
                    ]],
                    'comparison' => null,
                ],
                'metric_schema_key' => 'large-clinical-context-v1',
                'started_at' => Carbon::now()->subMinutes($index + 1),
                'completed_at' => Carbon::now()->subMinutes($index),
            ]);
        }

        $synthesisRun = app(StartClinicalSynthesis::class)->handle($this->staff, $this->client);
        $payload = AiRunPayload::query()->where('ai_run_id', $synthesisRun->id)->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );
        $systemPrompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_system_prompt,
            $payload->encryption_key_version,
        );
        $budget = AiRuntimeLimits::inputContextBudget(
            $systemPrompt,
            $prompt,
            AiCapabilityRegistry::get(AiCapability::ClinicalSynthesizer),
        );

        self::assertTrue($budget->fits());
        self::assertStringContainsString('Попытка #', $prompt);
        self::assertStringContainsString('L4-L5', $prompt);
        self::assertStringContainsString('5.4', $prompt);
        self::assertStringContainsString('Shoulder asymmetry', $prompt);
        self::assertStringNotContainsString(str_repeat('posture detail ', 500), $prompt);
        self::assertStringNotContainsString(str_repeat('survey detail ', 500), $prompt);
        self::assertEqualsCanonicalizing(
            [$documentRun->id, $postureRun->id],
            collect($synthesisRun->input_references)
                ->filter(static fn (array $reference): bool => $reference['type'] === 'ai_run')
                ->pluck('id')
                ->all(),
        );
    }

    public function test_production_posture_launch_cannot_select_controlled_evaluation_attachments(): void
    {
        $fixture = app(ControlledPostureFixtureRepository::class)->ensure(
            organization: $this->organization,
            actor: $this->staff,
            key: 'ai-eval:production-selector-boundary',
        );

        $this->expectException(InvalidArgumentException::class);
        app(StartPostureAnalysis::class)->handle(
            actor: $this->staff,
            client: Client::query()->findOrFail($fixture['client_id']),
            attachmentIds: [
                'front' => $fixture['references'][0]->id,
                'side' => $fixture['references'][1]->id,
                'back' => $fixture['references'][2]->id,
            ],
        );
    }

    public function test_session_posture_launch_is_scoped_to_one_phase_and_is_idempotent(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        $beforePhotos = [
            'front' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'before-front.png'),
            'side' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'before-side.png'),
            'back' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'before-back.png'),
        ];
        $afterPhotos = [
            'front' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'after-front.png'),
            'side' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'after-side.png'),
            'back' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'after-back.png'),
        ];
        foreach ([
            [$beforePhotos, MedicalSessionAttachmentGallery::Before],
            [$afterPhotos, MedicalSessionAttachmentGallery::After],
        ] as [$photos, $gallery]) {
            foreach ($photos as $role => $photo) {
                app(LinkSessionAttachment::class)->handle(
                    $this->staff,
                    $session,
                    $this->client,
                    (int) $photo->getKey(),
                    $gallery,
                    MedicalSessionAttachmentPlane::from($role),
                );
            }
        }

        $action = app(StartPostureAnalysis::class);
        $beforeRun = $action->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: $session,
            gallery: MedicalSessionAttachmentGallery::Before,
            attachmentIds: array_map(static fn ($photo): int => (int) $photo->getKey(), $beforePhotos),
        );
        $sameBeforeRun = $action->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: $session,
            gallery: MedicalSessionAttachmentGallery::Before,
            attachmentIds: array_map(static fn ($photo): int => (int) $photo->getKey(), $beforePhotos),
        );
        $afterRun = $action->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: $session,
            gallery: MedicalSessionAttachmentGallery::After,
            attachmentIds: array_map(static fn ($photo): int => (int) $photo->getKey(), $afterPhotos),
        );

        self::assertSame($beforeRun->getKey(), $sameBeforeRun->getKey());
        $beforeRun->update(['status' => AiRunStatus::Succeeded]);
        $beforeRerun = $action->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: $session,
            gallery: MedicalSessionAttachmentGallery::Before,
            attachmentIds: array_map(static fn ($photo): int => (int) $photo->getKey(), $beforePhotos),
            rerun: true,
        );
        $sameBeforeRerun = $action->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: $session,
            gallery: MedicalSessionAttachmentGallery::Before,
            attachmentIds: array_map(static fn ($photo): int => (int) $photo->getKey(), $beforePhotos),
            rerun: true,
        );

        self::assertSame($beforeRerun->getKey(), $sameBeforeRerun->getKey());
        self::assertNotSame($beforeRun->getKey(), $beforeRerun->getKey());
        self::assertNotSame($beforeRun->getKey(), $afterRun->getKey());
        self::assertContains(
            ['type' => 'medical_session', 'id' => $session->getKey(), 'role' => MedicalSessionAttachmentGallery::Before->value],
            $beforeRun->input_references,
        );
        self::assertSame('posture_analysis_session', $beforeRun->workflow_key);
        self::assertSame(
            ['front', 'side', 'back'],
            collect($beforeRun->input_references)
                ->filter(static fn (array $reference): bool => ($reference['type'] ?? null) === 'medical_attachment')
                ->pluck('role')
                ->values()
                ->all(),
        );
    }

    public function test_session_posture_prompt_is_compatible_with_legacy_and_new_versions(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $definition = MedicalTestDefinition::create([
            'organization_id' => $this->organization->id,
            'key' => 'medical_test_002',
            'name' => 'Визуальное тестирование тела и осанки',
            'is_active' => true,
            'sort_order' => 8,
        ]);
        $beforeValue = MedicalTestValue::create([
            'organization_id' => $this->organization->id,
            'medical_test_definition_id' => $definition->id,
            'key' => 'visual-before-zero',
            'label' => '0',
            'is_abnormal' => false,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $afterValue = MedicalTestValue::create([
            'organization_id' => $this->organization->id,
            'medical_test_definition_id' => $definition->id,
            'key' => 'visual-after-normal',
            'label' => 'Норма',
            'is_abnormal' => false,
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
                testResults: [[
                    'test_id' => $definition->id,
                    'before_value_id' => $beforeValue->id,
                    'after_value_id' => $afterValue->id,
                ]],
            ),
        )->id);
        $photos = [
            'front' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'snapshot-front.png'),
            'side' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'snapshot-side.png'),
            'back' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'snapshot-back.png'),
        ];
        foreach ($photos as $role => $photo) {
            app(LinkSessionAttachment::class)->handle(
                $this->staff,
                $session,
                $this->client,
                (int) $photo->getKey(),
                MedicalSessionAttachmentGallery::Before,
                MedicalSessionAttachmentPlane::from($role),
            );
        }

        $this->configurePrompt(
            AiCapability::PostureAnalysis,
            'posture_legacy',
            'Три изображения осанки.',
            includePostureTestTwoFacts: false,
        );
        $legacyRun = app(StartPostureAnalysis::class)->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: $session,
            gallery: MedicalSessionAttachmentGallery::Before,
            attachmentIds: array_map(static fn ($photo): int => (int) $photo->getKey(), $photos),
        );
        $legacyPayload = AiRunPayload::query()->where('ai_run_id', $legacyRun->id)->firstOrFail();
        $legacyPrompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $legacyPayload->encrypted_user_prompt,
            $legacyPayload->encryption_key_version,
        );
        self::assertStringNotContainsString('Визуальный тест №2', (string) $legacyPrompt);

        $this->configurePrompt(AiCapability::PostureAnalysis, 'posture_new', 'Три изображения осанки.');
        $run = app(StartPostureAnalysis::class)->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: $session,
            gallery: MedicalSessionAttachmentGallery::Before,
            attachmentIds: array_map(static fn ($photo): int => (int) $photo->getKey(), $photos),
            rerun: true,
        );
        $payload = AiRunPayload::query()->where('ai_run_id', $run->id)->firstOrFail();
        $prompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->encrypted_user_prompt,
            $payload->encryption_key_version,
        );

        self::assertStringContainsString('Визуальный тест №2', (string) $prompt);
        self::assertStringContainsString('до: 0', (string) $prompt);
        self::assertStringContainsString('после: Норма', (string) $prompt);
        self::assertStringNotContainsString('medical_test_002', (string) $prompt);
        self::assertStringNotContainsString('test_id', (string) $prompt);

        $session->testResults()->update(['before_value_id' => $afterValue->id]);
        $unchangedPrompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->id,
            $payload->fresh()->encrypted_user_prompt,
            $payload->encryption_key_version,
        );
        self::assertStringContainsString('до: 0', (string) $unchangedPrompt);
    }

    public function test_session_posture_launch_rejects_missing_or_wrong_phase_photo_before_dispatch(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        $photos = [
            'front' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'before-front.png'),
            'side' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'before-side.png'),
            'back' => $this->attachment($this->client, AttachmentType::PosturePhoto, 'before-back.png'),
        ];
        foreach ($photos as $role => $photo) {
            app(LinkSessionAttachment::class)->handle(
                $this->staff,
                $session,
                $this->client,
                (int) $photo->getKey(),
                MedicalSessionAttachmentGallery::Before,
                MedicalSessionAttachmentPlane::from($role),
            );
        }

        $this->expectException(InvalidArgumentException::class);
        app(StartPostureAnalysis::class)->handleSession(
            actor: $this->staff,
            client: $this->client,
            session: $session,
            gallery: MedicalSessionAttachmentGallery::After,
            attachmentIds: array_map(static fn ($photo): int => (int) $photo->getKey(), $photos),
        );

        self::assertDatabaseCount('ai_runs', 0);
    }

    public function test_session_document_launch_is_scoped_idempotent_and_keeps_document_provenance(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        $document = $this->attachment($this->client, AttachmentType::MedicalReport, 'session-report.pdf', 'application/pdf');

        $action = app(StartClinicalDocumentAnalysis::class);
        $firstRun = $action->handleSession($this->staff, $this->client, $session, $document);
        $sameRun = $action->handleSession($this->staff, $this->client, $session, $document);

        self::assertSame($firstRun->getKey(), $sameRun->getKey());
        self::assertLessThanOrEqual(120, strlen((string) $firstRun->idempotency_key));
        self::assertSame('clinical_document_extraction', $firstRun->workflow_key);
        self::assertContains(
            ['type' => 'client', 'id' => $this->client->getKey()],
            $firstRun->input_references,
        );
        self::assertContains(
            ['type' => 'medical_session', 'id' => $session->getKey()],
            $firstRun->input_references,
        );
        self::assertContains(
            ['type' => 'medical_attachment', 'id' => $document->getKey()],
            $firstRun->input_references,
        );

        $firstRun->update(['status' => AiRunStatus::Succeeded]);
        $rerun = $action->handleSession($this->staff, $this->client, $session, $document, true);
        $sameRerun = $action->handleSession($this->staff, $this->client, $session, $document, true);

        self::assertNotSame($firstRun->getKey(), $rerun->getKey());
        self::assertSame($rerun->getKey(), $sameRerun->getKey());

        $clientOnlyRun = $action->handle($this->staff, $document);
        $sessionRuns = app(ListClinicalSessionDocumentAiRuns::class)->handle($this->staff, $session, $this->client);

        self::assertEqualsCanonicalizing(
            [$firstRun->getKey(), $rerun->getKey()],
            $sessionRuns->pluck('id')->all(),
        );
        self::assertNotContains($clientOnlyRun->getKey(), $sessionRuns->pluck('id')->all());
        self::assertContains(
            ['type' => 'medical_session', 'id' => $session->getKey()],
            $rerun->input_references,
        );
    }

    public function test_session_document_launch_rejects_a_session_from_another_client(): void
    {
        Queue::fake();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $otherClient = $this->newClient('Other session document client');
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $otherClient,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        $document = $this->attachment($this->client, AttachmentType::MedicalReport, 'wrong-session-report.pdf', 'application/pdf');

        $this->expectException(AuthorizationException::class);
        app(StartClinicalDocumentAnalysis::class)->handleSession($this->staff, $this->client, $session, $document);
    }

    public function test_session_document_review_cannot_cross_the_bound_session(): void
    {
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $firstSession = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
            ),
        )->id);
        $secondSession = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 11:00:00', 'UTC'),
            ),
        )->id);
        $document = $this->attachment($this->client, AttachmentType::MedicalReport, 'bound-report.pdf', 'application/pdf');
        $run = $this->reviewedRun(
            AiCapability::ClinicalDocumentExtraction,
            [
                new AiInputReference('client', $this->client->id),
                new AiInputReference('medical_session', $firstSession->id),
                new AiInputReference('medical_attachment', $document->id),
            ],
            ['plain_summary' => 'Bound document result'],
            HumanReviewStatus::PendingReview,
        );

        $this->expectException(AuthorizationException::class);
        app(ReviewClinicalSessionDocumentAiRun::class)->handle(
            actor: $this->staff,
            client: $this->client,
            session: $secondSession,
            runId: $run->getKey(),
            decision: HumanReviewDecision::Accepted,
            safeReasonCode: 'specialist_confirmed',
        );
    }

    public function test_document_extraction_capability_allows_a_medical_session_reference(): void
    {
        self::assertContains(
            'medical_session',
            AiCapabilityRegistry::get(AiCapability::ClinicalDocumentExtraction)->allowedInputReferenceTypes,
        );
    }

    public function test_session_posture_review_preserves_ai_payload_and_confirmed_session_fields(): void
    {
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = MedicalSession::query()->findOrFail(app(CreateSession::class)->handle(
            $this->staff,
            $this->client,
            new CreateSessionCommand(
                specialistId: (int) $specialist->getKey(),
                occurredAt: Carbon::parse('2026-11-18 10:00:00', 'UTC'),
                visualPostureDiagnostics: 'Подтверждённое наблюдение специалиста',
            ),
        )->id);
        $payload = [
            'visual_findings' => [['plane' => 'front', 'observations' => ['Наблюдение из черновика']]],
            'leading_compensatory_patterns' => [],
            'practitioner_focus' => [],
            'limitations' => ['Проверка специалистом обязательна.'],
        ];
        $run = $this->reviewedRun(
            AiCapability::PostureAnalysis,
            [
                new AiInputReference('client', $this->client->id),
                new AiInputReference('medical_session', $session->id, MedicalSessionAttachmentGallery::Before->value),
            ],
            $payload,
            HumanReviewStatus::PendingReview,
            'posture_analysis_session',
        );

        $review = app(ReviewSessionPostureAiDraft::class)->accept(
            actor: $this->staff,
            session: $session,
            client: $this->client,
            runId: (int) $run->getKey(),
            editedOutput: 'Исправленное наблюдение специалиста',
        );

        self::assertSame(HumanReviewDecision::EditedAndAccepted, $review->decision);
        self::assertSame('posture_observations', $review->target_field);
        self::assertSame(HumanReviewStatus::EditedAndAccepted, $run->fresh()->human_review_status);
        self::assertSame(
            'Подтверждённое наблюдение специалиста',
            app(GetSession::class)->handle($this->staff, $session->fresh(), $this->client)?->visualPostureDiagnostics,
        );
        $storedPayload = AiRunPayload::query()->where('ai_run_id', $run->getKey())->firstOrFail();
        self::assertSame(
            json_encode($payload, JSON_THROW_ON_ERROR),
            app(MedicalEncryptorInterface::class)->decryptField(
                $this->organization->id,
                $storedPayload->encrypted_output_payload,
                $storedPayload->encryption_key_version,
            ),
        );
        self::assertSame(
            'Исправленное наблюдение специалиста',
            app(MedicalEncryptorInterface::class)->decryptField(
                $this->organization->id,
                $storedPayload->encrypted_human_edited_output,
                $storedPayload->encryption_key_version,
            ),
        );
        self::assertSame(
            'Исправленное наблюдение специалиста',
            app(GetClinicalAiResult::class)->handle($this->staff, $run->getKey(), $this->client->getKey())->humanEditedOutput,
        );
    }

    public function test_document_launch_rejects_an_attachment_from_another_organization(): void
    {
        $foreignOrganization = Organization::create([
            'name' => 'Foreign Clinical AI Clinic',
            'slug' => 'foreign-clinical-ai-clinic',
        ]);
        $foreignStaff = User::factory()->forOrganization($foreignOrganization, OrganizationRole::Staff)->create();
        $foreignClient = $this->newClient('Foreign synthetic client', $foreignOrganization);
        $foreignAttachment = $this->attachment(
            client: $foreignClient,
            type: AttachmentType::MedicalReport,
            filename: 'foreign-report.pdf',
            mime: 'application/pdf',
            organization: $foreignOrganization,
            uploader: $foreignStaff,
        );

        $this->expectException(AuthorizationException::class);
        app(StartClinicalDocumentAnalysis::class)->handle($this->staff, $foreignAttachment);
    }

    public function test_posture_launch_rejects_a_client_from_another_organization(): void
    {
        $foreignOrganization = Organization::create([
            'name' => 'Foreign Posture Clinic',
            'slug' => 'foreign-posture-clinic',
        ]);
        $foreignClient = $this->newClient('Foreign posture client', $foreignOrganization);

        $this->expectException(AuthorizationException::class);
        app(StartPostureAnalysis::class)->handle($this->staff, $foreignClient, [
            'front' => 1,
            'side' => 2,
            'back' => 3,
        ]);
    }

    private function configureModel(): void
    {
        $credential = new OrganizationCredential([
            'provider' => 'openai',
            'credential_name' => 'Clinical AI test provider',
            'revision_id' => (string) Str::uuid(),
        ]);
        $credential->forceFill([
            'organization_id' => $this->organization->id,
            'credentials' => ['api_key' => 'test-key'],
        ]);
        $credential->status = CredentialStatus::Active;
        $credential->save();

        $provider = AiProviderConfiguration::create([
            'organization_id' => $this->organization->id,
            'provider_name' => 'openai',
            'display_name' => 'OpenAI test provider',
            'is_enabled' => true,
            'health_status' => 'healthy',
            'credential_id' => $credential->id,
            'tested_credential_revision' => $credential->revision_id,
            'tested_configuration_digest' => AiProviderExecutionConfiguration::digest('openai'),
        ]);
        $pricing = new AiPricingSnapshot('USD', 15, 60);
        $capabilities = [
            AiCapability::ClinicalDocumentExtraction->value,
            AiCapability::PostureAnalysis->value,
            AiCapability::ClinicalSynthesizer->value,
            AiModelModality::ImageInput->value,
            AiModelModality::DocumentInput->value,
        ];
        $model = AiModelConfiguration::create([
            'organization_id' => $this->organization->id,
            'provider_config_id' => $provider->id,
            'model_name' => 'test-clinical-model',
            'display_name' => 'Test clinical model',
            'is_enabled' => true,
            'capabilities' => $capabilities,
            'pricing_snapshot' => $pricing->toArray(),
            'failover_priority' => 1,
        ]);
        $release = AiModelRelease::create([
            'organization_id' => $this->organization->id,
            'model_config_id' => $model->id,
            'release_number' => 1,
            'status' => 'active',
            'provider_name' => 'openai',
            'model_name' => 'test-clinical-model',
            'capabilities' => $capabilities,
            'pricing_snapshot' => $pricing->toArray(),
            'activated_at' => Carbon::now(),
        ]);
        $model->update(['active_release_id' => $release->id]);
    }

    private function configurePrompt(
        AiCapability $capability,
        string $key,
        string $template,
        bool $includePostureTestTwoFacts = true,
    ): void
    {
        $systemPrompt = 'Use only source facts. Return structured output.';
        $userPromptTemplate = $template;
        $variablesSchema = [];

        if ($capability === AiCapability::ClinicalSynthesizer) {
            $systemPrompt = 'Use only source facts. If session_preparation_mode is factual_session_preparation, prepare factual facts only. Не создавай диагнозы и не интерпретируй факты. Return structured output with hypotheses, critical_limitations_risks, and recommended_first_session_focus fields.';
            $userPromptTemplate .= ' {{session_preparation_mode}}';
            $variablesSchema = [
                'type' => 'object',
                'properties' => [
                    'session_preparation_mode' => [
                        'type' => 'string',
                        'enum' => ['client_summary', 'factual_session_preparation'],
                    ],
                ],
                'required' => ['session_preparation_mode'],
            ];
        } elseif ($capability === AiCapability::PostureAnalysis && $includePostureTestTwoFacts) {
            $userPromptTemplate .= ' {{posture_test_two_facts}}';
            $variablesSchema = [
                'type' => 'object',
                'properties' => [
                    'posture_test_two_facts' => ['type' => 'string'],
                ],
                'required' => [],
            ];
        }

        $prompt = AiPrompt::create([
            'organization_id' => $this->organization->id,
            'key' => $key,
            'name' => $key,
            'capability' => $capability,
        ]);
        $version = AiPromptVersion::create([
            'organization_id' => $this->organization->id,
            'prompt_id' => $prompt->id,
            'version' => 1,
            'status' => 'active',
            'system_prompt' => $systemPrompt,
            'user_prompt_template' => $userPromptTemplate,
            'variables_schema' => $variablesSchema,
            'output_schema' => AiCapabilityRegistry::get($capability)->defaultOutputSchema,
            'context_policy' => $capability === AiCapability::ClinicalSynthesizer
                ? ['include_client_profile' => true, 'include_medical_summary' => true, 'include_recent_sessions_count' => 5]
                : [],
            'activated_at' => Carbon::now(),
        ]);
        $prompt->update(['active_version_id' => $version->id]);
    }

    private function newClient(string $name, ?Organization $organization = null): Client
    {
        $organization ??= $this->organization;
        $client = new Client;
        $client->forceFill([
            'organization_id' => $organization->id,
            'full_name' => $name,
            'language' => 'ru',
            'timezone' => 'UTC',
        ]);
        $client->save();

        return $client;
    }

    private function attachment(
        Client $client,
        AttachmentType $type,
        string $filename,
        string $mime = 'image/png',
        ?Organization $organization = null,
        ?User $uploader = null,
    ): MedicalAttachment {
        $organization ??= $this->organization;
        $uploader ??= $this->staff;
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
        self::assertIsString($bytes);
        $uuid = (string) Str::uuid();
        $path = 'medical/attachments/'.$organization->id.'/'.$uuid.'.'.($mime === 'application/pdf' ? 'pdf' : 'png');
        Storage::disk('private')->put($path, $bytes);
        $attachment = new MedicalAttachment;
        $attachment->forceFill([
            'uuid' => $uuid,
            'organization_id' => $organization->id,
            'client_id' => $client->id,
            'uploaded_by_user_id' => $uploader->id,
            'attachment_type' => $type,
            'disk' => 'private',
            'storage_path' => $path,
            'original_filename' => $filename,
            'mime_type' => $mime,
            'size_bytes' => strlen($bytes),
            'sha256_checksum' => hash('sha256', $bytes),
        ]);
        $attachment->save();

        return $attachment;
    }

    /**
     * @param  list<AiInputReference>  $references
     * @param  array<string, mixed>  $payload
     */
    private function reviewedRun(
        AiCapability $capability,
        array $references,
        array $payload,
        HumanReviewStatus $reviewStatus = HumanReviewStatus::Accepted,
        ?string $workflowKey = null,
        ?string $humanEditedOutput = null,
    ): AiRun {
        $workflowKey ??= match ($capability) {
            AiCapability::ClinicalDocumentExtraction => 'clinical_document_extraction',
            AiCapability::PostureAnalysis => 'posture_analysis',
            default => 'clinical_synthesizer',
        };

        $run = AiRun::create([
            'organization_id' => $this->organization->id,
            'capability' => $capability,
            'workflow_key' => $workflowKey,
            'origin' => AiRunOrigin::User,
            'execution_mode' => AiExecutionMode::Async,
            'client_id' => $this->client->id,
            'status' => AiRunStatus::Succeeded,
            'human_review_status' => $reviewStatus,
            'input_references' => array_map(static fn (AiInputReference $reference): array => $reference->toArray(), $references),
            'context_provenance' => [],
            'token_usage' => [],
        ]);
        $encryptor = app(MedicalEncryptorInterface::class);
        AiRunPayload::create([
            'organization_id' => $this->organization->id,
            'ai_run_id' => $run->id,
            'encryption_key_version' => 1,
            'encrypted_output_payload' => $encryptor->encryptField($this->organization->id, json_encode($payload, JSON_THROW_ON_ERROR), 1),
            'encrypted_output_text' => $encryptor->encryptField($this->organization->id, json_encode($payload, JSON_THROW_ON_ERROR), 1),
            'encrypted_human_edited_output' => $humanEditedOutput === null
                ? null
                : $encryptor->encryptField($this->organization->id, $humanEditedOutput, 1),
        ]);

        return $run;
    }
}
