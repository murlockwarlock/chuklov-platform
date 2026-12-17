<?php

namespace App\Modules\Sessions\Application;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Domain\Contracts\MedicalEncryptorInterface;
use App\Modules\MedicalProfiles\Domain\Contracts\MedicalKeyResolverInterface;
use App\Modules\Security\Application\RecordAuditEvent;
use App\Modules\Sessions\Application\DTOs\MedicalSessionData;
use App\Modules\Sessions\Application\DTOs\UpdateSessionCommand;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use App\Modules\Sessions\Domain\ValueObjects\EncryptedSessionPayload;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class UpdateSession
{
    public function __construct(
        private MedicalSessionAuthorization $authorization,
        private MedicalEncryptorInterface $encryptor,
        private MedicalKeyResolverInterface $keyResolver,
        private RecordAuditEvent $audit,
        private GetSession $getSession,
        private MedicalSessionSnapshotHasher $snapshotHasher,
        private MedicalSessionPainWriter $painWriter,
        private MedicalSessionPainReader $painReader,
        private MedicalSessionTestWriter $testWriter,
        private MedicalSessionTestReader $testReader,
        private MedicalSessionCauseWriter $causeWriter,
        private MedicalTest18SafetyMarker $test18SafetyMarker,
        private MedicalMeasurementCalculator $measurementCalculator,
        private MedicalVitalsSafetyMarker $vitalsSafetyMarker,
        private MedicalSessionProtocolStepWriter $protocolStepWriter,
        private MedicalSessionProtocolStepReader $protocolStepReader,
    ) {}

    public function handle(User $actor, MedicalSession $session, UpdateSessionCommand $command, ?Client $expectedClient = null): MedicalSessionData
    {
        $startedAt = hrtime(true);
        $organization = $this->authorization->authorizeManageSession($actor, $session, $expectedClient);
        $orgId = (int) $organization->getKey();

        $this->validateCommand($command);

        $requestedMeasurements = $command->measurementsProvided
            ? $this->measurementCalculator->normalizeSession($command->measurements)
            : null;

        $keyVersion = $this->keyResolver->getCurrentKeyVersion($orgId);

        $encrypted = new EncryptedSessionPayload(
            encryptedPain: $this->encryptor->encryptField($orgId, $command->pain, $keyVersion),
            encryptedTests: $this->encryptor->encryptField($orgId, $command->tests, $keyVersion),
            encryptedObservations: $this->encryptor->encryptField($orgId, $command->observations, $keyVersion),
            encryptedSubjectiveFeelings: $this->encryptor->encryptField($orgId, $command->subjectiveFeelings, $keyVersion),
            encryptedVisualPostureDiagnostics: $this->encryptor->encryptField($orgId, $command->visualPostureDiagnostics, $keyVersion),
            encryptedRootCauseHypothesis: $this->encryptor->encryptField($orgId, $command->rootCauseHypothesis, $keyVersion),
            encryptedProtocol: $this->encryptor->encryptField($orgId, $command->protocol, $keyVersion),
            encryptedResult: $this->encryptor->encryptField($orgId, $command->result, $keyVersion),
            keyVersion: $keyVersion,
        );

        $result = DB::transaction(function () use ($actor, $organization, $session, $command, $encrypted, $requestedMeasurements, $keyVersion, $orgId): MedicalSessionData {
            /** @var MedicalSession|null $existing */
            $existing = MedicalSession::query()
                ->where('organization_id', $orgId)
                ->where('id', $session->getKey())
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                throw ValidationException::withMessages([
                    'session' => 'The medical session was not found within the current organization.',
                ]);
            }

            if ($command->expectedSnapshot !== null
                && ! hash_equals($command->expectedSnapshot, $this->snapshotHasher->forSession($existing))) {
                throw ValidationException::withMessages([
                    'session' => 'Медицинский сеанс изменился в другой вкладке. Обновите его перед сохранением.',
                ]);
            }

            $previousKeyVersion = (int) $existing->encryption_key_version;

            $existingPain = $this->encryptor->decryptField($orgId, $existing->pain, $previousKeyVersion);
            $existingTests = $this->encryptor->decryptField($orgId, $existing->tests, $previousKeyVersion);
            $existingObservations = $this->encryptor->decryptField($orgId, $existing->observations, $previousKeyVersion);
            $existingTherapistNotes = $this->encryptor->decryptField($orgId, $existing->therapist_notes, $previousKeyVersion);
            $existingSubjectiveFeelings = $this->encryptor->decryptField($orgId, $existing->subjective_feelings, $previousKeyVersion);
            $existingVisualPostureDiagnostics = $this->encryptor->decryptField($orgId, $existing->visual_posture_diagnostics, $previousKeyVersion);
            $existingMeasurements = $this->decodeMeasurements(
                $this->encryptor->decryptField($orgId, $existing->measurements, $previousKeyVersion),
            );
            $existingRootCauseHypothesis = $this->encryptor->decryptField($orgId, $existing->root_cause_hypothesis, $previousKeyVersion);
            $existingProtocol = $this->encryptor->decryptField($orgId, $existing->protocol, $previousKeyVersion);
            $existingResult = $this->encryptor->decryptField($orgId, $existing->result, $previousKeyVersion);
            $existingPainVas = $this->painVas($this->encryptor->decryptField($orgId, $existing->pain_vas, $previousKeyVersion));
            $painVas = $command->shouldUpdatePainVas() ? $command->painVas : $existingPainVas;
            $subjectiveFeelings = $command->shouldUpdateSubjectiveFeelings() ? $command->subjectiveFeelings : $existingSubjectiveFeelings;
            $visualPostureDiagnostics = $command->shouldUpdateVisualPostureDiagnostics() ? $command->visualPostureDiagnostics : $existingVisualPostureDiagnostics;
            $measurements = $command->measurementsProvided ? $requestedMeasurements : $existingMeasurements;
            $therapistNotes = $command->therapistNotesProvided ? $command->therapistNotes : $existingTherapistNotes;
            $encryptedPainVas = $this->encryptor->encryptField(
                $orgId,
                $painVas === null ? null : (string) $painVas,
                $keyVersion,
            );

            $updatedFields = $this->diffUpdatedFieldNames(
                previous: [
                    'pain' => $existingPain,
                    'tests' => $existingTests,
                    'observations' => $existingObservations,
                    'therapist_notes' => $existingTherapistNotes,
                    'subjective_feelings' => $existingSubjectiveFeelings,
                    'visual_posture_diagnostics' => $existingVisualPostureDiagnostics,
                    'measurements' => $existingMeasurements,
                    'root_cause_hypothesis' => $existingRootCauseHypothesis,
                    'protocol' => $existingProtocol,
                    'result' => $existingResult,
                    'pain_vas' => $existingPainVas,
                ],
                command: $command,
                painVas: $painVas,
            );
            if ($command->therapistNotesProvided && $existingTherapistNotes !== $therapistNotes) {
                $updatedFields[] = 'therapist_notes';
            }
            if ($command->measurementsProvided && $existingMeasurements !== $measurements) {
                $updatedFields[] = 'measurements';
            }
            if ($command->protocolStepsProvided) {
                $updatedFields[] = 'protocol_steps';
            }

            $existing->forceFill([
                'pain' => $encrypted->encryptedPain,
                'pain_vas' => $encryptedPainVas,
                'tests' => $encrypted->encryptedTests,
                'observations' => $encrypted->encryptedObservations,
                'therapist_notes' => $this->encryptor->encryptField($orgId, $therapistNotes, $keyVersion),
                'subjective_feelings' => $this->encryptor->encryptField($orgId, $subjectiveFeelings, $keyVersion),
                'visual_posture_diagnostics' => $this->encryptor->encryptField($orgId, $visualPostureDiagnostics, $keyVersion),
                'measurements' => $this->encryptor->encryptField(
                    $orgId,
                    $measurements === null ? null : json_encode($measurements, JSON_THROW_ON_ERROR),
                    $keyVersion,
                ),
                'root_cause_hypothesis' => $encrypted->encryptedRootCauseHypothesis,
                'protocol' => $encrypted->encryptedProtocol,
                'result' => $encrypted->encryptedResult,
                'causes_manual_override' => $command->causesManualOverrideProvided
                    ? $command->causesManualOverride
                    : (bool) $existing->causes_manual_override,
                'encryption_key_version' => $keyVersion,
            ]);
            if ($existing->status->value === 'completed' && $updatedFields !== []) {
                $existing->edited_at = now();
            }
            $existing->save();

            if ($command->painsProvided) {
                $this->painWriter->replace($existing, $command->pains ?? [], $keyVersion);
            }
            if ($command->protocolStepsProvided) {
                $this->protocolStepWriter->replace($existing, $command->protocolSteps ?? [], $keyVersion);
            }
            if ($command->testResultsProvided) {
                $testWriterStartedAt = hrtime(true);
                $existingSessionCauseIds = $command->causesManualOverrideProvided
                    ? ($command->causesManualOverride ? ($command->causeIds ?? []) : [])
                    : ($existing->causes_manual_override ? $existing->causes()->pluck('medical_cause_definitions.id')->all() : []);
                $this->testWriter->replace(
                    $existing,
                    $command->testResults ?? [],
                    $command->rootCauses ?? [],
                    $keyVersion,
                    $existingSessionCauseIds,
                );
                $this->syncTest18SafetyMarker($actor, $existing, $command->testResults ?? []);
                file_put_contents(storage_path('logs/medical-session-perf.log'), 'medical_session.performance '.json_encode([
                    'phase' => 'test_writer',
                    'duration_ms' => round((hrtime(true) - $testWriterStartedAt) / 1_000_000, 1),
                    'session_id' => (int) $existing->getKey(),
                    'test_count' => count($command->testResults ?? []),
                ], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
            } elseif ($command->rootCausesProvided) {
                $existingSessionCauseIds = $command->causesManualOverrideProvided
                    ? ($command->causesManualOverride ? ($command->causeIds ?? []) : [])
                    : ($existing->causes_manual_override ? $existing->causes()->pluck('medical_cause_definitions.id')->all() : []);
                $this->testWriter->replaceRootCauses(
                    $existing,
                    $command->rootCauses ?? [],
                    $keyVersion,
                    $existingSessionCauseIds,
                );
            }
            if ($command->causesProvided || $command->causesManualOverrideProvided) {
                $this->causeWriter->replace(
                    $existing,
                    $command->causeIds ?? [],
                    $command->causesManualOverrideProvided ? $command->causesManualOverride : (bool) $existing->causes_manual_override,
                );
            }
            if ($command->measurementsProvided) {
                $this->vitalsSafetyMarker->sync($actor, $existing, $measurements);
            }

            $this->audit->handle(
                organization: $organization,
                actor: $actor,
                action: 'medical.session.updated',
                targetType: MedicalSession::class,
                targetId: (string) $existing->getKey(),
                metadata: [
                    'source' => 'crm',
                    'key_version' => $keyVersion,
                    'updated_fields' => implode(',', $updatedFields),
                ],
            );

            return new MedicalSessionData(
                id: (int) $existing->getKey(),
                organizationId: $orgId,
                clientId: (int) $existing->client_id,
                specialistId: (int) $existing->specialist_id,
                bookingId: $existing->booking_id !== null ? (int) $existing->booking_id : null,
                pain: $command->pain,
                tests: $command->tests,
                observations: $command->observations,
                rootCauseHypothesis: $command->rootCauseHypothesis,
                protocol: $command->protocol,
                result: $command->result,
                encryptionKeyVersion: $keyVersion,
                occurredAt: $existing->occurred_at,
                createdAt: $existing->created_at,
                updatedAt: $existing->updated_at,
                painVas: $painVas,
                pains: $this->painReader->forSession($existing),
                subjectiveFeelings: $subjectiveFeelings,
                visualPostureDiagnostics: $visualPostureDiagnostics,
                measurements: $measurements,
                testResults: $this->testReader->tests($existing),
                rootCauses: $this->testReader->rootCauses($existing),
                causes: $this->testReader->causes($existing),
                causesManualOverride: (bool) $existing->causes_manual_override,
                therapistNotes: $therapistNotes,
                protocolSteps: $this->protocolStepReader->forSession($existing),
                status: (string) $existing->status->value,
                completedAt: $existing->completed_at,
                editedAt: $existing->edited_at,
            );
        });

        $this->getSession->invalidate($actor->getKey(), $orgId, $session->getKey());
        file_put_contents(storage_path('logs/medical-session-perf.log'), 'medical_session.performance '.json_encode([
            'phase' => 'update_total',
            'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 1),
            'session_id' => (int) $session->getKey(),
            'test_count' => count($command->testResults ?? []),
        ], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);

        return $result;
    }

    private function validateCommand(UpdateSessionCommand $command): void
    {
        foreach ([
            'pain' => $command->pain,
            'tests' => $command->tests,
            'observations' => $command->observations,
            'therapist_notes' => $command->therapistNotes,
            'subjective_feelings' => $command->subjectiveFeelings,
            'visual_posture_diagnostics' => $command->visualPostureDiagnostics,
            'root_cause_hypothesis' => $command->rootCauseHypothesis,
            'protocol' => $command->protocol,
            'result' => $command->result,
        ] as $field => $value) {
            if ($value !== null && mb_strlen($value) > MedicalSessionFieldLimits::MaxTextLength) {
                throw ValidationException::withMessages([
                    $field => 'Поле превышает максимальную длину в '.MedicalSessionFieldLimits::MaxTextLength.' символов.',
                ]);
            }
        }

        if ($command->painVas !== null && ($command->painVas < 0 || $command->painVas > 10)) {
            throw ValidationException::withMessages([
                'pain_vas' => 'Укажите значение боли от 0 до 10.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $previous
     * @return list<string>
     */
    private function diffUpdatedFieldNames(array $previous, UpdateSessionCommand $command, ?int $painVas): array
    {
        $fields = [];

        if ($previous['pain'] !== $command->pain) {
            $fields[] = 'pain';
        }
        if ($previous['tests'] !== $command->tests) {
            $fields[] = 'tests';
        }
        if ($previous['observations'] !== $command->observations) {
            $fields[] = 'observations';
        }
        if ($previous['subjective_feelings'] !== ($command->shouldUpdateSubjectiveFeelings() ? $command->subjectiveFeelings : $previous['subjective_feelings'])) {
            $fields[] = 'subjective_feelings';
        }
        if ($previous['visual_posture_diagnostics'] !== ($command->shouldUpdateVisualPostureDiagnostics() ? $command->visualPostureDiagnostics : $previous['visual_posture_diagnostics'])) {
            $fields[] = 'visual_posture_diagnostics';
        }
        if ($previous['root_cause_hypothesis'] !== $command->rootCauseHypothesis) {
            $fields[] = 'root_cause_hypothesis';
        }
        if ($previous['protocol'] !== $command->protocol) {
            $fields[] = 'protocol';
        }
        if ($previous['result'] !== $command->result) {
            $fields[] = 'result';
        }
        if ($previous['pain_vas'] !== $painVas) {
            $fields[] = 'pain_vas';
        }
        if ($command->painsProvided) {
            $fields[] = 'pains';
        }
        if ($command->testResultsProvided) {
            $fields[] = 'test_results';
        }
        if ($command->rootCausesProvided) {
            $fields[] = 'root_causes';
        }
        if ($command->causesProvided || $command->causesManualOverrideProvided) {
            $fields[] = 'causes';
        }
        if ($command->protocolStepsProvided) {
            $fields[] = 'protocol_steps';
        }

        return $fields;
    }

    private function painVas(?string $value): ?int
    {
        return $value !== null && preg_match('/^-?\d+$/D', $value) === 1 ? (int) $value : null;
    }

    /** @return array<string, mixed>|null */
    private function decodeMeasurements(?string $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<int, mixed> $testResults */
    private function syncTest18SafetyMarker(User $actor, MedicalSession $session, array $testResults): void
    {
        $definitionId = MedicalTestDefinition::query()
            ->where('organization_id', $session->organization_id)
            ->where('key', 'medical_test_018')
            ->value('id');
        if ($definitionId === null) {
            return;
        }

        foreach ($testResults as $result) {
            if (! is_array($result) || (int) ($result['test_id'] ?? 0) !== (int) $definitionId) {
                continue;
            }
            $structured = $result['structured'] ?? $result['structured_payload'] ?? null;
            if (is_array($structured)) {
                $this->test18SafetyMarker->handleFromResult($actor, $session, $structured);
            }

            return;
        }
    }
}
