@if ($error !== null)
    <p class="text-sm text-red-600 dark:text-red-400">{{ $error }}</p>
@else
    @livewire(
        \App\Livewire\ClinicalTestEditor::class,
        ['sessionId' => $sessionId, 'testId' => $testId],
        key("clinical-test-editor-{$sessionId}-{$testId}")
    )
@endif
