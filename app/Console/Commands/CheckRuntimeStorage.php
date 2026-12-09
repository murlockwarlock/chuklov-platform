<?php

namespace App\Console\Commands;

use App\Support\RuntimeStorageMaintenance;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('storage:health')]
#[Description('Check free space for the application storage and emit operational diagnostics.')]
final class CheckRuntimeStorage extends Command
{
    public function handle(RuntimeStorageMaintenance $maintenance): int
    {
        $health = $maintenance->health();
        $this->table(['Показатель', 'Значение'], [
            ['Статус', $health['status']],
            ['Свободно, байт', $health['free_bytes'] ?? 'неизвестно'],
            ['Всего, байт', $health['total_bytes'] ?? 'неизвестно'],
            ['Путь', $health['path']],
        ]);

        return in_array($health['status'], ['ok', 'warning'], true) ? self::SUCCESS : self::FAILURE;
    }
}
