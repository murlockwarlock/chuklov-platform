<?php

namespace App\Modules\AI\Application\Actions;

use App\Models\User;
use App\Modules\AI\Application\Data\AiRunRequest;
use App\Modules\AI\Application\Services\BoundedAiPromptContext;
use App\Modules\AI\Application\Services\MedicalTest18AiSafety;
use App\Modules\AI\Application\Validation\AiInputReferenceValidator;
use App\Modules\AI\Domain\Contracts\AiContextAssemblerInterface;
use App\Modules\AI\Domain\Enums\AiExecutionMode;
use App\Modules\AI\Domain\Enums\AiRunStatus;
use App\Modules\AI\Domain\Models\AiPrompt;
use App\Modules\AI\Domain\Models\AiPromptVersion;
use App\Modules\AI\Domain\Models\AiRun;
use App\Modules\AI\Domain\Registry\AiCapabilityRegistry;
use App\Modules\AI\Domain\Services\AiErrorSanitizer;
use App\Modules\AI\Domain\Services\AiRuntimeLimits;
use App\Modules\AI\Infrastructure\Jobs\ProcessAiRunJob;
use App\Modules\Knowledge\Domain\ValueObjects\EmbeddingExecutionSnapshot;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;

class DispatchAsyncAiRun
{
    public function __construct(
        private readonly OrganizationContext $context,
        private readonly OrganizationAuthorizer $authorizer,
        private readonly AiContextAssemblerInterface $contextAssembler,
        private readonly BoundedAiPromptContext $boundedPromptContext,
        private readonly MedicalTest18AiSafety $medicalTest18AiSafety,
        private readonly AiInputReferenceValidator $inputReferenceValidator,
        private readonly PrepareAiRun $prepareAiRun,
    ) {}

    public function handle(?User $actor, AiRunRequest $request): AiRun
    {
        $executionDeadlineAt = Carbon::now()->addSeconds(AiRuntimeLimits::wholeRunSeconds());
        $organization = $this->context->organization();

        if ($actor !== null) {
            $this->authorizer->authorize($actor, $organization, OrganizationPermission::ViewAiRuns);
        }

        $capabilityDef = AiCapabilityRegistry::get($request->capability);
        $this->inputReferenceValidator->validate(
            organizationId: (int) $organization->getKey(),
            capability: $request->capability,
            references: $request->inputReferences,
            clientId: $request->clientId,
        );

        $this->medicalTest18AiSafety->assertGenerationAllowed(
            organizationId: (int) $organization->getKey(),
            request: $request,
        );

        if ($request->idempotencyKey !== null) {
            $existing = AiRun::query()
                ->where('organization_id', $organization->getKey())
                ->where('idempotency_key', $request->idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        $promptVersion = null;
        if ($request->promptVersionId !== null) {
            $promptVersion = AiPromptVersion::query()
                ->where('organization_id', $organization->getKey())
                ->whereKey($request->promptVersionId)
                ->first();
        } else {
            $prompt = AiPrompt::query()
                ->where('organization_id', $organization->getKey())
                ->where('capability', $request->capability);

            if ($request->preferredPromptKey() !== null) {
                $prompt->where('key', $request->preferredPromptKey());
            } else {
                $prompt->latest('id');
            }

            $prompt = $prompt
                ->whereNotNull('active_version_id')
                ->first();

            if ($prompt !== null && $prompt->active_version_id !== null) {
                $promptVersion = AiPromptVersion::query()
                    ->where('organization_id', $organization->getKey())
                    ->whereKey($prompt->active_version_id)
                    ->first();
            }
        }

        if ($promptVersion === null) {
            throw new \InvalidArgumentException('Asynchronous AI execution requires a tenant-owned active prompt version.');
        }

        if ($promptVersion->prompt === null || $promptVersion->prompt->capability !== $request->capability) {
            throw new \InvalidArgumentException('The selected prompt version does not support this capability.');
        }

        if ($promptVersion->status->value === 'draft') {
            throw new \InvalidArgumentException('Draft prompt versions cannot execute asynchronously.');
        }

        $contextPolicy = $promptVersion->getContextPolicy();

        $claim = $this->prepareAiRun->claim(
            organizationId: (int) $organization->getKey(),
            request: $request,
            promptVersion: $promptVersion,
            contextPolicy: $contextPolicy,
            executionDeadlineAt: $executionDeadlineAt,
            maxToolCalls: 0,
            executionMode: AiExecutionMode::Async,
            initiatedByUserId: $actor?->getKey() ?? $request->initiatedByUserId,
        );
        $run = $claim['run'];
        if (! $claim['created']) {
            return $run;
        }

        $executionPolicySnapshot = is_array($run->execution_policy_snapshot)
            ? $run->execution_policy_snapshot
            : [];
        $acceptedMaxToolCalls = (int) ($executionPolicySnapshot['max_tool_calls'] ?? 0);

        try {
            $embeddingSnapshot = null;
            if (($contextPolicy->includeRag && AiRuntimeLimits::ragQuery($request->inputVariables) !== '') || $acceptedMaxToolCalls > 0) {
                $provenance = is_array($run->context_provenance ?? null) ? $run->context_provenance : [];
                $embedding = is_array($provenance['retrieval_embedding'] ?? null)
                    ? $provenance['retrieval_embedding']
                    : [];
                $embeddingSnapshot = EmbeddingExecutionSnapshot::fromArray($embedding);
            }
            $contextAssembly = $this->contextAssembler->assemble(
                organizationId: (int) $organization->getKey(),
                policy: $contextPolicy,
                inputVariables: $request->inputVariables,
                inputReferences: $request->inputReferences,
                actor: $actor,
                executionDeadlineAt: $executionDeadlineAt,
                embeddingSnapshot: $embeddingSnapshot,
                capability: $request->capability,
            );

            $boundedPrompt = $this->boundedPromptContext->render(
                systemTemplate: $promptVersion->system_prompt,
                userTemplate: $promptVersion->user_prompt_template,
                contextAssembly: $contextAssembly,
                capability: $capabilityDef,
                contextPolicy: $contextPolicy,
            );
            $contextAssembly = $boundedPrompt['contextAssembly'];
            $renderedSystemPrompt = $this->medicalTest18AiSafety->appendSystemInstruction(
                systemPrompt: $boundedPrompt['systemPrompt'],
                snapshot: $claim['test_18_safety_snapshot'],
            );
            $renderedUserPrompt = $boundedPrompt['userPrompt'];
            AiRuntimeLimits::assertRenderedPromptWithinLimit(
                $renderedSystemPrompt,
                $renderedUserPrompt,
                $capabilityDef,
            );
            $renderedPromptDigest = hash('sha256', $renderedSystemPrompt."\n---\n".$renderedUserPrompt);
            $completed = $this->prepareAiRun->complete(
                run: $run,
                contextAssembly: $contextAssembly,
                renderedSystemPrompt: $renderedSystemPrompt,
                renderedUserPrompt: $renderedUserPrompt,
                renderedPromptDigest: $renderedPromptDigest,
                keyVersion: (int) Config::get('medical.key_version', 1),
            );
            if (! $completed) {
                return $run->fresh() ?? $run;
            }
        } catch (\Throwable $exception) {
            $sanitized = AiErrorSanitizer::sanitize($exception);
            $this->prepareAiRun->fail($run, $sanitized['message']);
            throw $exception;
        }

        ProcessAiRunJob::dispatch(
            organizationId: $organization->getKey(),
            runId: $run->id,
        );

        $run->status = AiRunStatus::Queued;

        return $run;
    }
}
