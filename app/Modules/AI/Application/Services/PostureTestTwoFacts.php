<?php

namespace App\Modules\AI\Application\Services;

use App\Modules\Sessions\Application\MedicalSessionTestReader;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;

final readonly class PostureTestTwoFacts
{
    public const VARIABLE = 'posture_test_two_facts';

    public function __construct(private MedicalSessionTestReader $reader) {}

    public function forSession(MedicalSession $session): string
    {
        $definition = MedicalTestDefinition::query()
            ->where('organization_id', $session->organization_id)
            ->where('key', 'medical_test_002')
            ->orderBy('id')
            ->first();

        if ($definition === null) {
            return __('Визуальный тест №2: подтверждённые данные отсутствуют.');
        }

        $test = $this->reader->test($session, (int) $definition->getKey());
        if ($test === null) {
            return __('Визуальный тест №2: подтверждённые данные отсутствуют в этом сеансе.');
        }

        return __('Визуальный тест №2 (подтверждённые значения специалиста; только справочно): до: :before; после: :after.', [
            'before' => $this->value($test->beforeLabel, $test->structuredPayload, 'before'),
            'after' => $this->value($test->afterLabel, $test->structuredPayload, 'after'),
        ]);
    }

    public function withoutSession(): string
    {
        return __('Визуальный тест №2: сеанс не выбран.');
    }

    /** @param array<string, mixed>|null $structuredPayload */
    private function value(?string $label, ?array $structuredPayload, string $phase): string
    {
        if ($label !== null && trim($label) !== '') {
            return $label;
        }

        $indices = is_array($structuredPayload['general_index'] ?? null)
            ? $structuredPayload['general_index']
            : [];
        $value = $indices[$phase] ?? null;

        return is_int($value) || is_float($value) || is_string($value)
            ? (string) $value
            : __('не заполнено');
    }
}
