<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

final class RuntimeStorageMaintenance
{
    /** @return array{status?: string, free_bytes: int|null, total_bytes: int|null, path: string, warning_bytes?: int, critical_bytes?: int} */
    public function health(): array
    {
        $path = storage_path();
        $freeBytes = @disk_free_space($path);
        $totalBytes = @disk_total_space($path);
        if ($freeBytes === false) {
            Log::error('runtime_storage.health_unavailable', [
                'path' => $path,
                'result' => 'unknown',
            ]);

            return [
                'status' => 'unknown',
                'free_bytes' => null,
                'total_bytes' => null,
                'path' => $path,
            ];
        }

        $freeBytes = (int) $freeBytes;
        $totalBytes = $totalBytes === false ? null : (int) $totalBytes;
        $critical = (int) config('runtime_storage.free_space_critical_bytes', 268_435_456);
        $warning = (int) config('runtime_storage.free_space_warning_bytes', 536_870_912);
        $status = $freeBytes <= $critical ? 'critical' : ($freeBytes <= $warning ? 'warning' : 'ok');
        $context = [
            'path' => $path,
            'free_bytes' => $freeBytes,
            'total_bytes' => $totalBytes,
            'warning_bytes' => $warning,
            'critical_bytes' => $critical,
            'status' => $status,
        ];
        if ($status === 'critical') {
            Log::error('runtime_storage.free_space_critical', $context);
        } elseif ($status === 'warning') {
            Log::warning('runtime_storage.free_space_warning', $context);
        }

        return ['path' => $path] + $context;
    }
}
