<?php

namespace Tests\Feature\AI;

use App\Models\User;
use App\Modules\AI\Application\Actions\DispatchAsyncAiRun;
use App\Modules\AI\Application\Actions\GetClinicalAiResult;
use App\Modules\AI\Application\Actions\ReconcileExpiredAiRun;
use App\Modules\AI\Application\Actions\ReviewAiRun;
use App\Modules\AI\Application\Data\AiRunRequest;
use App\Modules\AI\Application\Services\MedicalTest18AiSafety;
use App\Modules\AI\Domain\Contracts\AiWorkflowEngine;
use App\Modules\AI\Domain\Enums\AiCapability;
use App\Modules\AI\Domain\Enums\AiErrorCategory;
use App\Modules\AI\Domain\Enums\AiExecutionMode;
use App\Modules\AI\Domain\Enums\AiRunOrigin;
use App\Modules\AI\Domain\Enums\AiRunStatus;
use App\Modules\AI\Domain\Enums\ClinicalSynthesizerWorkflow;
use App\Modules\AI\Domain\Enums\HumanReviewDecision;
use App\Modules\AI\Domain\Enums\HumanReviewReasonCode;
use App\Modules\AI\Domain\Enums\HumanReviewStatus;
use App\Modules\AI\Domain\Enums\ProviderHealthStatus;
use App\Modules\AI\Domain\Models\AiModelConfiguration;
use App\Modules\AI\Domain\Models\AiModelRelease;
use App\Modules\AI\Domain\Models\AiPrompt;
use App\Modules\AI\Domain\Models\AiPromptVersion;
use App\Modules\AI\Domain\Models\AiProviderConfiguration;
use App\Modules\AI\Domain\Models\AiRun;
use App\Modules\AI\Domain\Models\AiRunPayload;
use App\Modules\AI\Domain\Registry\AiCapabilityRegistry;
use App\Modules\AI\Domain\ValueObjects\AiInputReference;
use App\Modules\AI\Domain\ValueObjects\AiPricingSnapshot;
use App\Modules\AI\Infrastructure\Engine\DynamicWorkflowAgent;
use App\Modules\AI\Infrastructure\Jobs\ProcessAiRunJob;
use App\Modules\AI\Infrastructure\Providers\AiProviderExecutionConfiguration;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Domain\Contracts\MedicalEncryptorInterface;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Sessions\Application\MedicalTest18SafetyMarker;
use App\Modules\Sessions\Application\UpdateMedicalTest18SafetyMarkerText;
use App\Modules\Sessions\Domain\Enums\MedicalSessionStatus;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Specialists\Domain\Models\Specialist;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

final class MedicalTest18AiSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->admin = User::factory()->forOrganization($this->organization, OrganizationRole::Administrator)->create();
        config()->set('tenancy.default_organization_id', $this->organization->id);
        app(OrganizationContext::class)->set($this->organization);
    }

    public function test_active_test18_marker_is_added_to_protected_prompt_but_not_provenance_text(): void
    {
        [$client, $session] = $this->clientAndSession();
        $markerText = 'Тест 18: жёсткие манипуляции запрещены.';
        app(MedicalTest18SafetyMarker::class)->handle($this->admin, $session, true, $markerText);
        $promptVersion = $this->factualPromptVersion();
        Queue::fake();

        $run = app(DispatchAsyncAiRun::class)->handle($this->admin, new AiRunRequest(
            capability: AiCapability::ClinicalSynthesizer,
            workflowKey: ClinicalSynthesizerWorkflow::SessionDraft->value,
            executionMode: AiExecutionMode::Async,
            clientId: (int) $client->getKey(),
            promptVersionId: (int) $promptVersion->getKey(),
            inputVariables: ['session_preparation_mode' => 'factual_session_preparation'],
            actor: $this->admin,
        ));

        $payload = AiRunPayload::query()->where('ai_run_id', $run->getKey())->firstOrFail();
        $systemPrompt = app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->getKey(),
            $payload->encrypted_system_prompt,
            $payload->encryption_key_version,
        );

        self::assertStringContainsString('[CURRENT TEST 18 MEDICAL SAFETY POLICY]', $systemPrompt);
        self::assertStringContainsString($markerText, $systemPrompt);
        self::assertArrayHasKey('test_18_safety', $run->context_provenance);
        self::assertTrue($run->context_provenance['test_18_safety']['active']);
        self::assertArrayNotHasKey('restriction_text', $run->context_provenance['test_18_safety']);
        self::assertStringNotContainsString($markerText, json_encode($run->context_provenance, JSON_UNESCAPED_UNICODE));
        Queue::assertPushed(ProcessAiRunJob::class);
    }

    public function test_marker_change_while_run_is_queued_blocks_provider_execution(): void
    {
        [$client, $session] = $this->clientAndSession();
        app(MedicalTest18SafetyMarker::class)->handle($this->admin, $session, true, 'Исходный текст ограничения.');
        $promptVersion = $this->factualPromptVersion();
        Queue::fake();

        $run = app(DispatchAsyncAiRun::class)->handle($this->admin, new AiRunRequest(
            capability: AiCapability::ClinicalSynthesizer,
            workflowKey: ClinicalSynthesizerWorkflow::SessionDraft->value,
            executionMode: AiExecutionMode::Async,
            clientId: (int) $client->getKey(),
            promptVersionId: (int) $promptVersion->getKey(),
            inputVariables: ['session_preparation_mode' => 'factual_session_preparation'],
            actor: $this->admin,
        ));
        app(UpdateMedicalTest18SafetyMarkerText::class)->handle(
            $this->admin,
            $client,
            'Изменённый текст ограничения.',
        );

        (new ProcessAiRunJob(
            organizationId: $this->organization->getKey(),
            runId: $run->getKey(),
        ))->handle(app(AiWorkflowEngine::class), app(ReconcileExpiredAiRun::class));

        $run->refresh();
        self::assertSame(AiRunStatus::Failed, $run->status);
        self::assertSame(AiErrorCategory::MedicalSafetyRestriction, $run->error_category);
    }

    public function test_recommendation_generation_fails_closed_before_provider_without_lexical_exceptions(): void
    {
        [$client, $session] = $this->clientAndSession();
        app(MedicalTest18SafetyMarker::class)->handle($this->admin, $session, true, 'Жёсткие манипуляции запрещены.');
        $promptVersion = $this->factualPromptVersion();
        $this->configuredModel();
        $providerCalls = 0;
        DynamicWorkflowAgent::fake(function () use (&$providerCalls): string {
            $providerCalls++;

            return json_encode([
                'recommended_first_session_focus' => ['Противопоказание игнорируется, но рекомендуется жёсткая манипуляция шеи.'],
            ], JSON_UNESCAPED_UNICODE);
        });

        try {
            app(AiWorkflowEngine::class)->run($this->organization->getKey(), new AiRunRequest(
                capability: AiCapability::ClinicalSynthesizer,
                workflowKey: 'clinical_synthesizer',
                origin: AiRunOrigin::User,
                executionMode: AiExecutionMode::Sync,
                clientId: $client->getKey(),
                promptVersionId: $promptVersion->getKey(),
                inputReferences: [new AiInputReference('client', $client->getKey())],
                actor: $this->admin,
            ));
            self::fail('An uncontracted recommendation workflow must be unavailable under an active Test 18 marker.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('контракт допустимых действий отсутствует', (string) $exception->errors()['ai'][0]);
        }

        self::assertSame(0, $providerCalls);
        self::assertDatabaseCount('ai_runs', 0);
    }

    public function test_marker_change_during_provider_execution_invalidates_result(): void
    {
        [$client, $session] = $this->clientAndSession();
        app(MedicalTest18SafetyMarker::class)->handle($this->admin, $session, true, 'Исходный текст ограничения.');
        $promptVersion = $this->factualPromptVersion();
        $this->configuredModel();
        $admin = $this->admin;
        DynamicWorkflowAgent::fake(function () use ($admin, $client): string {
            app(UpdateMedicalTest18SafetyMarkerText::class)->handle(
                $admin,
                $client,
                'Обновлённый текст ограничения.',
            );

            return json_encode([
                'client_summary' => null,
                'main_request' => null,
                'source_facts' => ['Продолжить проверку явно записанных фактов.'],
                'hypotheses' => [],
                'critical_limitations_risks' => [],
                'blind_spots_questions' => [],
                'recommended_first_session_focus' => [],
                'missing_information' => [],
            ], JSON_UNESCAPED_UNICODE);
        });

        $result = app(AiWorkflowEngine::class)->run($this->organization->getKey(), new AiRunRequest(
            capability: AiCapability::ClinicalSynthesizer,
            workflowKey: ClinicalSynthesizerWorkflow::SessionDraft->value,
            origin: AiRunOrigin::User,
            executionMode: AiExecutionMode::Sync,
            clientId: $client->getKey(),
            promptVersionId: $promptVersion->getKey(),
            inputVariables: ['session_preparation_mode' => 'factual_session_preparation'],
            inputReferences: [new AiInputReference('client', $client->getKey())],
            actor: $this->admin,
        ));

        self::assertSame(AiRunStatus::InvalidOutput, $result->status);
        self::assertSame(AiErrorCategory::MedicalSafetyRestriction, $result->errorCategory);
        self::assertStringContainsString('changed during provider execution', (string) $result->errorMessageSanitized);
    }

    public function test_blocked_result_cannot_be_viewed_or_accepted_after_reload(): void
    {
        [$client, $session] = $this->clientAndSession();
        app(MedicalTest18SafetyMarker::class)->handle($this->admin, $session, true, 'Жёсткие манипуляции запрещены.');
        $snapshot = app(MedicalTest18AiSafety::class)->snapshotForRequest(
            organizationId: $this->organization->getKey(),
            clientId: $client->getKey(),
            capability: AiCapability::ClinicalSynthesizer,
        );
        $run = AiRun::create([
            'organization_id' => $this->organization->getKey(),
            'capability' => AiCapability::ClinicalSynthesizer,
            'workflow_key' => 'clinical_synthesizer',
            'origin' => AiRunOrigin::User,
            'execution_mode' => AiExecutionMode::Async,
            'client_id' => $client->getKey(),
            'status' => AiRunStatus::Succeeded,
            'human_review_status' => HumanReviewStatus::PendingReview,
            'input_references' => [],
            'context_provenance' => [
                'test_18_safety' => app(MedicalTest18AiSafety::class)->provenanceSnapshot($snapshot),
            ],
            'token_usage' => [],
        ]);
        AiRunPayload::create([
            'organization_id' => $this->organization->getKey(),
            'ai_run_id' => $run->getKey(),
            'encryption_key_version' => 1,
            'encrypted_output_text' => app(MedicalEncryptorInterface::class)->encryptField(
                $this->organization->getKey(),
                json_encode(['recommended_first_session_focus' => ['Противопоказание зафиксировано, но рекомендуется жёсткая манипуляция шеи']], JSON_UNESCAPED_UNICODE),
                1,
            ),
        ]);

        $run->refresh();
        try {
            app(GetClinicalAiResult::class)->handle($this->admin, $run->getKey(), $client->getKey());
            self::fail('A recommendation result without a safe Test 18 contract must not be viewable.');
        } catch (NotFoundHttpException) {
            self::assertTrue(true);
        }

        $run = AiRun::query()->findOrFail($run->getKey());
        try {
            app(GetClinicalAiResult::class)->handle($this->admin, $run->getKey(), $client->getKey());
            self::fail('A blocked result must remain unavailable after reload.');
        } catch (NotFoundHttpException) {
            self::assertTrue(true);
        }

        try {
            app(ReviewAiRun::class)->handle(
                actor: $this->admin,
                runId: $run->getKey(),
                decision: HumanReviewDecision::Accepted,
            );
            self::fail('An unsafe Test 18 AI result must not be accepted.');
        } catch (ValidationException) {
            self::assertTrue(true);
        }

        self::assertSame(HumanReviewStatus::PendingReview, $run->fresh()->human_review_status);
        self::assertDatabaseCount('ai_run_human_reviews', 0);
    }

    public function test_factual_output_must_be_limited_to_existing_source_text_under_active_marker(): void
    {
        [$client, $session] = $this->clientAndSession();
        app(MedicalTest18SafetyMarker::class)->handle($this->admin, $session, true, 'Жёсткие манипуляции запрещены.');
        $snapshot = app(MedicalTest18AiSafety::class)->snapshotForRequest(
            organizationId: $this->organization->getKey(),
            clientId: $client->getKey(),
            capability: AiCapability::ClinicalSynthesizer,
        );
        self::assertIsArray($snapshot);

        $output = $this->factualOutput([
            'client_summary' => 'Рекомендуется жёсткая манипуляция шеи.',
        ]);
        $run = $this->factualRun(
            client: $client,
            snapshot: $snapshot,
            sourcePrompt: 'Жалоба: боль при движении.',
            output: $output,
        );

        $violation = app(MedicalTest18AiSafety::class)->generationViolation($run, $output);

        self::assertNotNull($violation);
        self::assertStringContainsString('existing source material', $violation);

        try {
            app(ReviewAiRun::class)->handle(
                actor: $this->admin,
                runId: $run->getKey(),
                decision: HumanReviewDecision::EditedAndAccepted,
                safeReasonCode: HumanReviewReasonCode::SpecialistEdited->value,
                editedOutput: 'Безопасная редакция специалиста.',
            );
            self::fail('Specialist editing must not bypass validation of the original AI result.');
        } catch (ValidationException) {
            self::assertTrue(true);
        }

        self::assertDatabaseCount('ai_run_human_reviews', 0);
    }

    public function test_source_backed_original_is_checked_before_specialist_edit_is_stored_with_authorship(): void
    {
        [$client, $session] = $this->clientAndSession();
        app(MedicalTest18SafetyMarker::class)->handle($this->admin, $session, true, 'Жёсткие манипуляции запрещены.');
        $snapshot = app(MedicalTest18AiSafety::class)->snapshotForRequest(
            organizationId: $this->organization->getKey(),
            clientId: $client->getKey(),
            capability: AiCapability::ClinicalSynthesizer,
        );
        self::assertIsArray($snapshot);

        $sourceFact = 'Жалоба: боль при движении.';
        $output = $this->factualOutput(['source_facts' => [$sourceFact]]);
        $run = $this->factualRun(
            client: $client,
            snapshot: $snapshot,
            sourcePrompt: $sourceFact,
            output: $output,
        );
        $editedOutput = 'Специалистская редакция с явным авторством.';

        $review = app(ReviewAiRun::class)->handle(
            actor: $this->admin,
            runId: $run->getKey(),
            decision: HumanReviewDecision::EditedAndAccepted,
            safeReasonCode: HumanReviewReasonCode::SpecialistEdited->value,
            editedOutput: $editedOutput,
        );

        self::assertSame($this->admin->getKey(), $review->reviewer_user_id);
        self::assertSame(HumanReviewDecision::EditedAndAccepted, $review->decision);
        $payload = AiRunPayload::query()->where('ai_run_id', $run->getKey())->firstOrFail();
        self::assertSame($output, app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->getKey(),
            $payload->encrypted_output_text,
            $payload->encryption_key_version,
        ));
        self::assertSame($editedOutput, app(MedicalEncryptorInterface::class)->decryptField(
            $this->organization->getKey(),
            $payload->encrypted_human_edited_output,
            $payload->encryption_key_version,
        ));
    }

    /** @param array<string, mixed>|null $outputSchema */
    private function promptVersion(?array $outputSchema = null): AiPromptVersion
    {
        $prompt = AiPrompt::create([
            'organization_id' => $this->organization->getKey(),
            'key' => 'test_clinical_synthesizer',
            'name' => 'Test clinical synthesizer',
            'capability' => AiCapability::ClinicalSynthesizer,
        ]);
        $version = AiPromptVersion::create([
            'organization_id' => $this->organization->getKey(),
            'prompt_id' => $prompt->getKey(),
            'version' => 1,
            'status' => 'active',
            'system_prompt' => 'Base clinical instructions.',
            'user_prompt_template' => 'Prepare the draft.',
            'context_policy' => [],
            'output_schema' => $outputSchema,
            'allowed_tools' => [],
            'activated_at' => now(),
        ]);
        $prompt->update(['active_version_id' => $version->getKey()]);

        return $version;
    }

    private function factualPromptVersion(): AiPromptVersion
    {
        $prompt = AiPrompt::create([
            'organization_id' => $this->organization->getKey(),
            'key' => 'test_factual_session_preparation',
            'name' => 'Test factual session preparation',
            'capability' => AiCapability::ClinicalSynthesizer,
        ]);
        $version = AiPromptVersion::create([
            'organization_id' => $this->organization->getKey(),
            'prompt_id' => $prompt->getKey(),
            'version' => 1,
            'status' => 'active',
            'system_prompt' => 'If session_preparation_mode is factual_session_preparation, use source facts only. Не создавай диагнозы и не интерпретируй факты.',
            'user_prompt_template' => 'Mode: {{session_preparation_mode}}',
            'variables_schema' => [
                'type' => 'object',
                'properties' => [
                    'session_preparation_mode' => [
                        'type' => 'string',
                        'enum' => ['factual_session_preparation'],
                    ],
                ],
                'required' => ['session_preparation_mode'],
            ],
            'context_policy' => [],
            'output_schema' => AiCapabilityRegistry::get(AiCapability::ClinicalSynthesizer)->defaultOutputSchema,
            'allowed_tools' => [],
            'activated_at' => now(),
        ]);
        $prompt->update(['active_version_id' => $version->getKey()]);

        return $version;
    }

    /** @param array<string, mixed> $overrides */
    private function factualOutput(array $overrides = []): string
    {
        $output = array_replace([
            'client_summary' => null,
            'main_request' => null,
            'source_facts' => [],
            'hypotheses' => [],
            'critical_limitations_risks' => [],
            'blind_spots_questions' => [],
            'recommended_first_session_focus' => [],
            'missing_information' => [],
        ], $overrides);
        $encoded = json_encode($output, JSON_UNESCAPED_UNICODE);
        if (! is_string($encoded)) {
            throw new \LogicException('Factual test output must be JSON.');
        }

        return $encoded;
    }

    /** @param array<string, mixed> $snapshot */
    private function factualRun(Client $client, array $snapshot, string $sourcePrompt, string $output): AiRun
    {
        $run = AiRun::create([
            'organization_id' => $this->organization->getKey(),
            'capability' => AiCapability::ClinicalSynthesizer,
            'workflow_key' => ClinicalSynthesizerWorkflow::SessionDraft->value,
            'origin' => AiRunOrigin::User,
            'execution_mode' => AiExecutionMode::Async,
            'client_id' => $client->getKey(),
            'status' => AiRunStatus::Succeeded,
            'human_review_status' => HumanReviewStatus::PendingReview,
            'input_references' => [],
            'context_provenance' => [
                'session_preparation_mode' => 'factual_session_preparation',
                'test_18_safety' => app(MedicalTest18AiSafety::class)->provenanceSnapshot($snapshot),
            ],
            'token_usage' => [],
        ]);
        AiRunPayload::create([
            'organization_id' => $this->organization->getKey(),
            'ai_run_id' => $run->getKey(),
            'encryption_key_version' => 1,
            'encrypted_user_prompt' => app(MedicalEncryptorInterface::class)->encryptField(
                $this->organization->getKey(),
                $sourcePrompt,
                1,
            ),
            'encrypted_output_text' => app(MedicalEncryptorInterface::class)->encryptField(
                $this->organization->getKey(),
                $output,
                1,
            ),
        ]);

        return $run->fresh();
    }

    private function configuredModel(): AiModelConfiguration
    {
        $providerOptions = ['base_url' => 'http://ollama.example'];
        $provider = AiProviderConfiguration::create([
            'organization_id' => $this->organization->getKey(),
            'provider_name' => 'ollama',
            'display_name' => 'Ollama',
            'is_enabled' => true,
            'health_status' => ProviderHealthStatus::Healthy,
            'options' => $providerOptions,
            'tested_credential_revision' => null,
            'tested_configuration_digest' => AiProviderExecutionConfiguration::digest('ollama', $providerOptions),
        ]);
        $pricing = new AiPricingSnapshot(
            currency: 'USD',
            inputCostPerMillionMinorUnits: 15,
            outputCostPerMillionMinorUnits: 60,
        );
        $model = AiModelConfiguration::create([
            'organization_id' => $this->organization->getKey(),
            'provider_config_id' => $provider->getKey(),
            'model_name' => 'credentialless-ollama-test',
            'display_name' => 'Credentialless Ollama Test',
            'is_enabled' => true,
            'lifecycle_status' => 'active',
            'capabilities' => [AiCapability::ClinicalSynthesizer->value],
            'pricing_snapshot' => $pricing->toArray(),
            'failover_priority' => 1,
        ]);
        $release = AiModelRelease::create([
            'organization_id' => $this->organization->getKey(),
            'model_config_id' => $model->getKey(),
            'release_number' => 1,
            'status' => 'active',
            'provider_name' => 'ollama',
            'model_name' => 'credentialless-ollama-test',
            'capabilities' => [AiCapability::ClinicalSynthesizer->value],
            'pricing_snapshot' => $pricing->toArray(),
            'activated_at' => Carbon::now(),
        ]);
        $model->update(['active_release_id' => $release->getKey()]);

        return $model;
    }

    /** @return array{0: Client, 1: MedicalSession} */
    private function clientAndSession(): array
    {
        $client = Client::factory()->forOrganization($this->organization)->create();
        $specialist = Specialist::factory()->forOrganization($this->organization)->create();
        $session = new MedicalSession;
        $session->forceFill([
            'organization_id' => $this->organization->getKey(),
            'client_id' => $client->getKey(),
            'specialist_id' => $specialist->getKey(),
            'status' => MedicalSessionStatus::Draft,
            'encryption_key_version' => 1,
            'occurred_at' => now(),
        ])->save();

        return [$client, $session];
    }
}
