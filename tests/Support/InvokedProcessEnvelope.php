<?php

namespace Tests\Support;

use Illuminate\Process\ProcessResult;
use RuntimeException;

final class InvokedProcessEnvelope
{
    public static function payload(ProcessResult $process, string $key): array
    {
        $marker = '@@LARAVEL-CONCURRENCY-V1@@';
        $output = $process->output();
        $length = strlen($output);
        $position = strrpos($output, $marker);

        while ($position !== false) {
            $offset = $position + strlen($marker);

            if (preg_match('/\G([A-Za-z0-9+\/=]+)@@([0-9a-f]{64})@@/', $output, $matches, 0, $offset) === 1
                && hash_equals(hash_hmac('sha256', $matches[1], $key), $matches[2])) {
                $encodedPayload = base64_decode($matches[1], true);
                $payload = is_string($encodedPayload) ? json_decode($encodedPayload, true) : null;

                if (is_array($payload) && array_key_exists('successful', $payload)) {
                    return $payload;
                }
            }

            $position = $position === 0
                ? false
                : strrpos($output, $marker, $position - $length - 1);
        }

        throw new RuntimeException('The concurrent process did not return a valid result envelope.');
    }
}
