<?php

namespace App\Modules\ClientPortal\Application;

use App\Modules\Identity\Application\ListPublishedLegalDocuments;
use App\Modules\Identity\Application\RecordPortalClientConsents;
use App\Modules\Identity\Application\ResolvePatientClinicalClient;
use App\Modules\Identity\Domain\Enums\ConsentSubject;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Identity\Domain\Models\LegalDocument;
use App\Modules\MedicalProfiles\Application\ClinicalQuestionnaire;
use App\Modules\MedicalProfiles\Application\DTOs\UpdateMedicalProfileCommand;
use App\Modules\MedicalProfiles\Application\UpdateMedicalProfile;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProfilePain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class UpdateClientMedicalProfile
{
    public function __construct(
        private ClientPortalContext $context,
        private UpdateMedicalProfile $update,
        private ClinicalQuestionnaire $questionnaire,
        private ListPublishedLegalDocuments $legalDocuments,
        private RecordPortalClientConsents $recordConsents,
        private ResolvePatientClinicalClient $patients,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(array $data, ?int $patientId = null): void
    {
        $fields = Validator::make($data, [
            'expected_snapshot' => ['required', 'string', 'size:64'],
            'complaints' => ['nullable', 'string', 'max:10000'],
            'goals' => ['required', 'string', 'max:10000'],
            'chronic_conditions' => ['nullable', 'string', 'max:10000'],
            'operations' => ['nullable', 'string', 'max:10000'],
            'injuries' => ['nullable', 'string', 'max:10000'],
            'medicines' => ['nullable', 'string', 'max:10000'],
            'supplements' => ['nullable', 'string', 'max:10000'],
            'answers' => ['required', 'array'],
            'pains' => ['sometimes', 'array', 'max:50'],
            'history_entries' => ['sometimes', 'array', 'max:100'],
            'history_entries.*' => ['array'],
            'consents' => ['present', 'array'],
            'consents.*' => ['required', 'array:legal_document_id,granted'],
            'consents.*.legal_document_id' => ['required', 'integer', 'min:1'],
            'consents.*.granted' => ['required', 'boolean'],
        ], [], [
            'complaints' => __('Жалобы'), 'goals' => __('Задачи по здоровью'), 'chronic_conditions' => __('Хронические заболевания'),
            'operations' => __('Операции'), 'injuries' => __('Травмы'), 'medicines' => __('Лекарственные препараты'), 'supplements' => __('Нутрицевтики и БАДы'),
        ])->validate();
        $answers = $this->questionnaire->validate($fields['answers'], false, true);
        $subject = $this->patients->handle($this->context->client(), $patientId);
        $hasStructuredComplaint = collect(is_array($fields['pains'] ?? null) ? $fields['pains'] : [])
            ->contains(static fn (mixed $pain): bool => is_array($pain) && (filled($pain['complaint_definition_id'] ?? null) || filled($pain['name'] ?? null)));
        $hasPersistedStructuredComplaint = MedicalProfilePain::query()
            ->where('organization_id', $subject->organization_id)
            ->where('client_id', $subject->getKey())
            ->exists();
        if (trim((string) ($fields['complaints'] ?? '')) === '' && $answers['symptoms'] === []
            && ! $hasStructuredComplaint && ! $hasPersistedStructuredComplaint) {
            throw ValidationException::withMessages(['complaints' => 'Выберите симптомы или опишите жалобы.']);
        }
        if (! $answers['had_operations']) {
            $answers['operation_year'] = null;
        }
        if (! $answers['had_injuries']) {
            $answers['injury_year'] = null;
        }
        if ($answers['no_chronic_conditions']) {
            $fields['chronic_conditions'] = null;
        }
        $consents = $this->requiredConsents($subject, $fields['consents']);
        $historyEntriesProvided = array_key_exists('history_entries', $fields);
        DB::transaction(function () use ($answers, $consents, $fields, $historyEntriesProvided, $subject): void {
            $this->recordConsents->handle($subject, $consents, $this->context->client());
            $this->update->handle($this->context->client(), $subject, new UpdateMedicalProfileCommand(
                expectedSnapshot: $fields['expected_snapshot'],
                complaints: $fields['complaints'] ?? null,
                goals: $fields['goals'],
                medicines: $fields['medicines'] ?? null,
                supplements: $fields['supplements'] ?? null,
                chronicConditions: $fields['chronic_conditions'] ?? null,
                clinicalAnswers: json_encode($answers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                anamnesisProvided: false,
                complaintsGoalsProvided: false,
                operationsInjuriesProvided: false,
                medicinesProvided: true,
                supplementsProvided: true,
                complaintsProvided: true,
                goalsProvided: true,
                chronicConditionsProvided: true,
                clinicalAnswersProvided: true,
                confirmCurrentData: true,
                pains: array_key_exists('pains', $fields) ? $fields['pains'] : null,
                painsProvided: array_key_exists('pains', $fields),
                historyEntries: $historyEntriesProvided ? $fields['history_entries'] : null,
                historyEntriesProvided: $historyEntriesProvided,
            ));
        });
    }

    /** @param array<int, mixed> $submitted */
    private function requiredConsents(Client $client, array $submitted): array
    {
        $documents = $this->legalDocuments->handle($client->language);
        $requiredDocuments = $documents->filter(static fn (LegalDocument $document): bool =>
            ConsentSubject::tryFrom($document->document_type)?->isRequired() === true
        )->values();
        $requiredTypes = [
            ConsentSubject::Privacy->value,
            ConsentSubject::Offer->value,
            ConsentSubject::MedicalDisclaimer->value,
        ];
        $publishedTypes = $requiredDocuments->pluck('document_type')->all();
        $missingTypes = array_values(array_diff($requiredTypes, $publishedTypes));
        if ($missingTypes !== []) {
            throw ValidationException::withMessages([
                'legal_configuration' => 'CONFIGURATION REQUIRED: publish the required privacy, offer, and medical disclaimer documents before confirmation.',
            ]);
        }

        $submittedById = [];
        foreach ($submitted as $consent) {
            if (is_array($consent)) {
                $submittedById[(int) ($consent['legal_document_id'] ?? 0)] = (bool) ($consent['granted'] ?? false);
            }
        }
        $answers = [];
        foreach ($requiredDocuments as $document) {
            $documentId = (int) $document->getKey();
            if (($submittedById[$documentId] ?? false) !== true) {
                throw ValidationException::withMessages([
                    'consents' => 'Accept the published privacy policy, offer, and medical disclaimer before confirmation.',
                ]);
            }
            $answers[] = ['legal_document_id' => $documentId, 'granted' => true];
        }

        return $answers;
    }
}
