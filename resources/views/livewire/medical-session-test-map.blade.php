<div class="space-y-6" data-testid="medical-session-test-map">
    @forelse ($testGroups as $group => $tests)
        <section
            wire:key="medical-test-group-{{ $group }}"
            class="space-y-3 rounded-xl border border-gray-200 p-4 dark:border-white/10"
            data-testid="medical-test-group-{{ $group }}"
        >
            <div class="flex items-center justify-between gap-3">
                <h3 class="text-base font-semibold text-gray-950 dark:text-white">
                    {{ $group === 'specialized' ? __('Специализированные тесты') : __('Основные тесты') }}
                </h3>
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ count($tests) }}</span>
            </div>

            @if ($tests === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('В этой группе пока нет активных тестов.') }}
                </p>
            @else
                <div class="space-y-2">
                    @foreach ($tests as $test)
                        @php
                            $testId = (int) $test['test_id'];
                            $isExpanded = in_array($testId, $expandedTestIds, true);
                            $summary = is_array($test['summary'] ?? null) ? $test['summary'] : [];
                            $summaryText = $test['has_result']
                                ? __('До: :before · После: :after · Причин: :causes', [
                                    'before' => (int) ($summary['before'] ?? 0),
                                    'after' => (int) ($summary['after'] ?? 0),
                                    'causes' => count($test['cause_ids'] ?? []),
                                ])
                                : __('Результат ещё не заполнен');
                        @endphp
                        <article
                            wire:key="medical-test-row-{{ $testId }}"
                            class="overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-white/10 dark:bg-white/5"
                        >
                            <button
                                type="button"
                                class="flex w-full items-center justify-between gap-4 px-4 py-3 text-left hover:bg-gray-50 dark:hover:bg-white/10"
                                wire:click="toggleTest({{ $testId }})"
                                wire:loading.attr="disabled"
                                wire:target="toggleTest({{ $testId }})"
                                aria-expanded="{{ $isExpanded ? 'true' : 'false' }}"
                            >
                                <span class="min-w-0">
                                    <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-semibold text-gray-950 dark:text-white">
                                        <span class="text-gray-500 dark:text-gray-400">{{ $test['ordinal'] }}</span>
                                        @if ($test['display_code'] !== '')
                                            <span>{{ $test['display_code'] }}</span>
                                        @endif
                                        <span>{{ $test['name'] }}</span>
                                        @if ($test['section'] !== '')
                                            <span class="font-normal text-gray-500 dark:text-gray-400">({{ $test['section'] }})</span>
                                        @endif
                                    </span>
                                    <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">
                                        {{ $summaryText }}
                                    </span>
                                </span>
                                <span class="flex shrink-0 items-center gap-2 text-xs">
                                    <span class="rounded-full px-2 py-1 {{ $test['review_again'] ? 'bg-amber-100 text-amber-800 dark:bg-amber-400/20 dark:text-amber-200' : 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300' }}">
                                        {{ $test['status_label'] }}
                                    </span>
                                    <x-filament::icon
                                        icon="heroicon-m-chevron-down"
                                        class="h-4 w-4 transition-transform {{ $isExpanded ? 'rotate-180' : '' }}"
                                    />
                                </span>
                            </button>

                            @if ($isExpanded)
                                <div class="border-t border-gray-200 p-4 dark:border-white/10" wire:key="medical-test-editor-{{ $testId }}">
                                    @livewire(
                                        \App\Livewire\ClinicalTestEditor::class,
                                        ['sessionId' => $sessionId, 'testId' => $testId],
                                        key("medical-test-editor-{$sessionId}-{$testId}")
                                    )
                                </div>
                            @endif
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    @empty
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('Каталог клинических тестов пока пуст. Настройте его перед заполнением протокола.') }}
        </p>
    @endforelse
</div>
