<?php

namespace App\Modules\MedicalProfiles\Application;

use App\Modules\MedicalProfiles\Application\DTOs\MedicalProfileData;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ClinicalQuestionnaire
{
    public const SYMPTOMS = ['headache', 'neck', 'back', 'joints', 'swelling', 'digestion', 'weakness', 'insomnia', 'stress'];

    /** @param array<int, mixed> $historyEntries */
    public function validateCompletedProfile(MedicalProfileData $profile, array $historyEntries = []): void
    {
        try {
            $answers = json_decode($profile->clinicalAnswers ?? '', true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['answers' => 'Заполните медицинскую анкету.']);
        }
        if (! is_array($answers)) {
            throw ValidationException::withMessages(['answers' => 'Заполните медицинскую анкету.']);
        }
        $answers = $this->validate($answers, false);
        if (trim((string) $profile->goals) === '') {
            throw ValidationException::withMessages(['goals' => 'Укажите задачи по здоровью.']);
        }
        if (trim((string) $profile->complaints) === '' && $answers['symptoms'] === [] && $profile->pains === []) {
            throw ValidationException::withMessages(['complaints' => 'Выберите симптомы или опишите жалобы.']);
        }
        foreach (['operations' => 'operation', 'injuries' => 'injury'] as $field => $type) {
            $hasStructuredHistory = collect($historyEntries)->contains(
                static fn (mixed $entry): bool => is_array($entry)
                    && ($entry['type'] ?? null) === $type
                    && trim((string) ($entry['description'] ?? '')) !== '',
            );
            $description = $field === 'operations' ? $profile->operations : $profile->injuries;
            if ($answers[$field === 'operations' ? 'had_operations' : 'had_injuries']
                && trim((string) $description) === ''
                && ! $hasStructuredHistory) {
                throw ValidationException::withMessages([$field => 'Добавьте описание.']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    public function validate(array $answers, bool $requireLegacyYears = true, bool $requireSymptomScores = false): array
    {
        $operationYearRules = ['nullable', 'integer', 'between:1900,'.now()->year];
        $injuryYearRules = ['nullable', 'integer', 'between:1900,'.now()->year];
        if ($requireLegacyYears) {
            $operationYearRules[] = 'required_if:answers.had_operations,true';
            $injuryYearRules[] = 'required_if:answers.had_injuries,true';
        }

        $validated = Validator::make(['answers' => $answers], [
            'answers' => ['required', 'array:symptoms,symptom_scores,pain_vas,no_chronic_conditions,had_operations,operation_year,had_injuries,injury_year'],
            'answers.symptoms' => ['present', 'array', 'max:9'],
            'answers.symptoms.*' => ['string', Rule::in(self::SYMPTOMS), 'distinct'],
            'answers.symptom_scores' => ['sometimes', 'array:'.implode(',', self::SYMPTOMS)],
            'answers.symptom_scores.*' => ['nullable', 'integer', 'between:0,10'],
            'answers.pain_vas' => ['present', 'nullable', 'integer', 'between:0,10'],
            'answers.no_chronic_conditions' => ['required', 'boolean'],
            'answers.had_operations' => ['required', 'boolean'],
            'answers.operation_year' => $operationYearRules,
            'answers.had_injuries' => ['required', 'boolean'],
            'answers.injury_year' => $injuryYearRules,
        ])->validate()['answers'];
        $validated['pain_vas'] = $validated['pain_vas'] === null ? null : (int) $validated['pain_vas'];
        foreach (['no_chronic_conditions', 'had_operations', 'had_injuries'] as $field) {
            $validated[$field] = (bool) $validated[$field];
        }
        foreach (['operation_year', 'injury_year'] as $field) {
            $validated[$field] = isset($validated[$field]) ? (int) $validated[$field] : null;
        }
        $validated['symptoms'] = array_values($validated['symptoms']);
        $scores = is_array($validated['symptom_scores'] ?? null) ? $validated['symptom_scores'] : [];
        if ($requireSymptomScores) {
            foreach ($validated['symptoms'] as $symptom) {
                if (! array_key_exists($symptom, $scores) || $scores[$symptom] === null) {
                    throw ValidationException::withMessages([
                        'answers.symptom_scores.'.$symptom => 'Укажите оценку выбранной жалобы от 0 до 10.',
                    ]);
                }
            }
        }
        $validated['symptom_scores'] = [];
        foreach ($validated['symptoms'] as $symptom) {
            if (array_key_exists($symptom, $scores)) {
                $validated['symptom_scores'][$symptom] = $scores[$symptom] === null ? null : (int) $scores[$symptom];
            }
        }

        return $validated;
    }
}
