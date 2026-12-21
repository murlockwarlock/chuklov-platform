@livewire(
    \App\Livewire\MedicalSessionTestMap::class,
    ['sessionId' => $sessionId],
    key("medical-session-test-map-{$sessionId}")
)
