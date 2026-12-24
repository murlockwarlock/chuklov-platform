<?php

namespace App\Modules\Sessions\Application\DTOs;

final readonly class UpdateMedicalSessionTestCommand
{
    /**
     * @param  array<string, mixed>  $test
     */
    public function __construct(
        public int $testId,
        public array $test,
        public ?string $expectedSnapshot = null,
    ) {}
}
