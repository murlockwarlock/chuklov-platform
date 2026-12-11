<?php

return [
    'free_space_warning_bytes' => max(1, (int) env('RUNTIME_STORAGE_FREE_SPACE_WARNING_BYTES', 536_870_912)),
    'free_space_critical_bytes' => max(1, (int) env('RUNTIME_STORAGE_FREE_SPACE_CRITICAL_BYTES', 268_435_456)),
];
