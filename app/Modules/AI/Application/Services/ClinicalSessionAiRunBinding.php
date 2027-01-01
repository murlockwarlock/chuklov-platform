<?php

namespace App\Modules\AI\Application\Services;

use App\Modules\AI\Domain\Models\AiRun;

final class ClinicalSessionAiRunBinding
{
    public static function matches(AiRun $run, int $sessionId): bool
    {
        $sessions = collect((array) $run->input_references)
            ->filter(static fn (mixed $reference): bool => is_array($reference)
                && ($reference['type'] ?? null) === 'medical_session'
                && is_numeric($reference['id'] ?? null)
                && (int) $reference['id'] > 0)
            ->map(static fn (array $reference): int => (int) $reference['id'])
            ->unique()
            ->values();
        $key = $run->idempotency_key;
        if (is_string($key) && $key !== '') {
            return preg_match('/\Aclinical_session_draft:([1-9][0-9]*):[a-f0-9]{64}(?::(?:rerun|retry):[a-z0-9]+)?\z/D', $key, $matches) === 1
                && (int) $matches[1] === $sessionId
                && $sessions->containsStrict($sessionId);
        }

        return $sessions->count() === 1 && $sessions->first() === $sessionId;
    }
}
