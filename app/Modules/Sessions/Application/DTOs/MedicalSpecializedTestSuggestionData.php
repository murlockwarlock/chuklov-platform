<?php

namespace App\Modules\Sessions\Application\DTOs;

final readonly class MedicalSpecializedTestSuggestionData
{
    /** @param list<string> $hypotoniaSourceNames */
    public function __construct(
        public int $targetTestId,
        public string $targetTestName,
        public string $energySourceName,
        public int|float $energyValue,
        public int|float $energyThreshold,
        public string $energyPhase,
        public array $hypotoniaSourceNames,
        public string $hypotoniaPhase,
        public string $problemTagName,
        public ?string $reason = null,
    ) {}
}
