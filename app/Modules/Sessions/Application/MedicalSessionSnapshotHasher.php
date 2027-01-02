<?php

namespace App\Modules\Sessions\Application;

use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalSessionPain;
use App\Modules\Sessions\Domain\Models\MedicalSessionProtocolStep;
use App\Modules\Sessions\Domain\Models\MedicalSessionRootCause;
use App\Modules\Sessions\Domain\Models\MedicalSessionTestResult;

final class MedicalSessionSnapshotHasher
{
    public function forSession(MedicalSession $session): string
    {
        return $this->hashSession($session, includeTestResults: true);
    }

    public function forSessionWithoutTestResults(MedicalSession $session): string
    {
        return $this->hashSession($session, includeTestResults: false);
    }

    public function forTest(MedicalSession $session, int $testId): string
    {
        $result = $session->testResults()
            ->where('medical_test_definition_id', $testId)
            ->with('causes:id')
            ->first();

        return hash('sha256', json_encode([
            'session_id' => (int) $session->getKey(),
            'organization_id' => (int) $session->organization_id,
            'client_id' => (int) $session->client_id,
            'test_id' => $testId,
            'result' => $result instanceof MedicalSessionTestResult ? [
                'id' => (int) $result->getKey(),
                'medical_test_definition_id' => (int) $result->medical_test_definition_id,
                'before_value_id' => $result->before_value_id === null ? null : (int) $result->before_value_id,
                'after_value_id' => $result->after_value_id === null ? null : (int) $result->after_value_id,
                'structured_payload' => $result->getRawOriginal('structured_payload'),
                'structured_payload_key_version' => $result->structured_payload_key_version === null ? null : (int) $result->structured_payload_key_version,
                'before_violation_count' => (int) $result->before_violation_count,
                'after_violation_count' => (int) $result->after_violation_count,
                'review_again' => (bool) $result->review_again,
                'is_priority' => (bool) $result->is_priority,
                'priority_regions' => $result->getRawOriginal('priority_regions'),
                'priority_regions_key_version' => $result->priority_regions_key_version === null ? null : (int) $result->priority_regions_key_version,
                'is_stabilized' => (bool) $result->is_stabilized,
                'is_complex_case' => (bool) $result->is_complex_case,
                'new_cause_ids' => $result->getRawOriginal('new_cause_ids'),
                'new_cause_ids_key_version' => $result->new_cause_ids_key_version === null ? null : (int) $result->new_cause_ids_key_version,
                'cause_ids' => $result->causes->pluck('id')->map(static fn (mixed $id): int => (int) $id)->sort()->values()->all(),
            ] : null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function hashSession(MedicalSession $session, bool $includeTestResults): string
    {
        return hash('sha256', json_encode([
            'id' => (int) $session->getKey(),
            'organization_id' => (int) $session->organization_id,
            'client_id' => (int) $session->client_id,
            'specialist_id' => (int) $session->specialist_id,
            'booking_id' => $session->booking_id === null ? null : (int) $session->booking_id,
            'pain' => $session->getRawOriginal('pain'),
            'pain_vas' => $session->getRawOriginal('pain_vas'),
            'tests' => $session->getRawOriginal('tests'),
            'observations' => $session->getRawOriginal('observations'),
            'therapist_notes' => $session->getRawOriginal('therapist_notes'),
            'subjective_feelings' => $session->getRawOriginal('subjective_feelings'),
            'visual_posture_diagnostics' => $session->getRawOriginal('visual_posture_diagnostics'),
            'measurements' => $session->getRawOriginal('measurements'),
            'root_cause_hypothesis' => $session->getRawOriginal('root_cause_hypothesis'),
            'protocol' => $session->getRawOriginal('protocol'),
            'result' => $session->getRawOriginal('result'),
            'status' => $session->status->value,
            'completed_at' => $session->getRawOriginal('completed_at'),
            'edited_at' => $session->getRawOriginal('edited_at'),
            'causes_manual_override' => (bool) $session->causes_manual_override,
            'encryption_key_version' => (int) $session->encryption_key_version,
            'pains' => MedicalSessionPain::query()
                ->where('organization_id', $session->organization_id)
                ->where('medical_session_id', $session->getKey())
                ->orderBy('sort_order')
                ->orderBy('id')
                ->with('problemTags:id,organization_id,name')
                ->get(['id', 'lineage_key', 'name', 'medical_complaint_definition_id', 'frequency_mode', 'frequency_count', 'frequency_period_unit', 'time_of_day', 'before_score', 'after_score', 'needs_confirmation', 'state', 'encryption_key_version'])
                ->map(static fn (MedicalSessionPain $pain): array => [
                    ...$pain->getAttributes(),
                    'tag_ids' => $pain->problemTags->modelKeys(),
                ])
                ->all(),
            'protocol_steps' => MedicalSessionProtocolStep::query()
                ->where('organization_id', $session->organization_id)
                ->where('medical_session_id', $session->getKey())
                ->orderBy('step_order')
                ->orderBy('id')
                ->get(['id', 'lineage_key', 'step_order', 'step_text', 'encryption_key_version'])
                ->map(static fn (MedicalSessionProtocolStep $step): array => $step->getAttributes())
                ->all(),
            'test_results' => $includeTestResults ? (MedicalSessionTestResult::query()
                ->where('organization_id', $session->organization_id)
                ->where('medical_session_id', $session->getKey())
                ->orderBy('medical_test_definition_id')
                ->get([
                    'id',
                    'medical_test_definition_id',
                    'before_value_id',
                    'after_value_id',
                    'structured_payload',
                    'structured_payload_key_version',
                    'before_violation_count',
                    'after_violation_count',
                    'review_again',
                    'is_priority',
                    'priority_regions',
                    'priority_regions_key_version',
                    'is_stabilized',
                    'is_complex_case',
                    'new_cause_ids',
                    'new_cause_ids_key_version',
                ])
                ->map(static fn (MedicalSessionTestResult $result): array => [
                    'id' => (int) $result->getKey(),
                    'medical_test_definition_id' => (int) $result->medical_test_definition_id,
                    'before_value_id' => $result->before_value_id === null ? null : (int) $result->before_value_id,
                    'after_value_id' => $result->after_value_id === null ? null : (int) $result->after_value_id,
                    'structured_payload' => $result->getRawOriginal('structured_payload'),
                    'structured_payload_key_version' => $result->structured_payload_key_version === null ? null : (int) $result->structured_payload_key_version,
                    'before_violation_count' => (int) $result->before_violation_count,
                    'after_violation_count' => (int) $result->after_violation_count,
                    'review_again' => (bool) $result->review_again,
                    'is_priority' => (bool) $result->is_priority,
                    'priority_regions' => $result->getRawOriginal('priority_regions'),
                    'priority_regions_key_version' => $result->priority_regions_key_version === null ? null : (int) $result->priority_regions_key_version,
                    'is_stabilized' => (bool) $result->is_stabilized,
                    'is_complex_case' => (bool) $result->is_complex_case,
                    'new_cause_ids' => $result->getRawOriginal('new_cause_ids'),
                    'new_cause_ids_key_version' => $result->new_cause_ids_key_version === null ? null : (int) $result->new_cause_ids_key_version,
                ])
                ->all()) : [],
            'root_causes' => MedicalSessionRootCause::query()
                ->where('organization_id', $session->organization_id)
                ->where('medical_session_id', $session->getKey())
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'medical_cause_definition_id', 'medical_problem_tag_id', 'free_text', 'encryption_key_version', 'is_primary', 'tier', 'status', 'region', 'influences', 'sort_order'])
                ->map(static fn (MedicalSessionRootCause $rootCause): array => $rootCause->getAttributes())
                ->all(),
            'causes' => $session->causes()
                ->orderBy('medical_cause_definitions.id')
                ->pluck('medical_cause_definitions.id')
                ->values()
                ->all(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
