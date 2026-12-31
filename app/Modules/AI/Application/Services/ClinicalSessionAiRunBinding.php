<?php

namespace App\Modules\AI\Application\Services;

use App\Modules\AI\Domain\Models\AiRun;

final class ClinicalSessionAiRunBinding
{
    public static function matches(AiRun $run, int $sessionId): bool
    {
        // The first session reference is the focus; later references are history.
        $focusedSession = collect((array) $run->input_references)
            ->first(static fn (mixed $reference): bool => is_array($reference)
                && ($reference['type'] ?? null) === 'medical_session');

        return is_array($focusedSession)
            && (int) ($focusedSession['id'] ?? 0) === $sessionId;
    }
}
