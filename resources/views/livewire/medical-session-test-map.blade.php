@php
    $allTests = array_merge($testGroups['main'] ?? [], $testGroups['specialized'] ?? []);
    $afterTests = array_values(array_filter(
        $allTests,
        static fn (array $test): bool => (bool) ($test['has_result'] ?? false)
            && ((bool) ($test['has_before'] ?? false) || (bool) ($test['has_after'] ?? false)),
    ));
    $visibleAfterTests = $showAllAfterTests ? $allTests : $afterTests;
@endphp

<div class="min-w-0 space-y-6 overflow-x-hidden" data-testid="medical-session-test-map">
    <section class="grid min-w-0 grid-cols-2 gap-3 md:grid-cols-5" data-testid="medical-session-counters">
        @foreach ([
            'before' => __('Нарушения до'),
            'after' => __('Нарушения после'),
            'resolved' => __('Устранено'),
            'new' => __('Новых'),
            'filled' => __('Заполнено'),
        ] as $counter => $label)
            <div class="min-w-0 rounded-xl border border-gray-200 bg-white px-3 py-3 dark:border-white/10 dark:bg-white/5">
                <div class="break-words text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div>
                <div class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">
                    {{ (int) ($counters[$counter] ?? 0) }}
                    @if ($counter === 'filled')
                        <span class="text-xs font-normal text-gray-500 dark:text-gray-400">/ {{ (int) ($counters['total'] ?? 0) }}</span>
                    @endif
                </div>
            </div>
        @endforeach
    </section>

    @if ($recommendations !== [])
        <section
            class="min-w-0 rounded-xl border border-sky-200 bg-sky-50 p-4 dark:border-sky-400/30 dark:bg-sky-400/10"
            data-testid="medical-session-recommendations"
        >
            <div class="flex min-w-0 flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h3 class="text-base font-semibold text-sky-950 dark:text-sky-100">{{ __('Что проверить дальше') }}</h3>
                    <p class="mt-1 text-sm text-sky-800 dark:text-sky-200">
                        {{ __('Откройте предложенный тест, чтобы проверить его в текущем сеансе.') }}
                    </p>
                </div>
                <div class="flex min-w-0 flex-wrap gap-2">
                    @foreach ($recommendations as $recommendation)
                        <button
                            type="button"
                            class="max-w-full rounded-lg border border-sky-300 bg-white px-3 py-2 text-left text-sm font-medium text-sky-900 hover:bg-sky-100 dark:border-sky-300/40 dark:bg-white/10 dark:text-sky-100 dark:hover:bg-white/20"
                            wire:click="openSuggestedTest({{ (int) $recommendation['target_test_id'] }})"
                            wire:loading.attr="disabled"
                            wire:target="openSuggestedTest({{ (int) $recommendation['target_test_id'] }})"
                        >
                            <span class="block break-words">{{ $recommendation['target_test_name'] }}</span>
                            @if ($recommendation['reason'] !== '')
                                <span class="mt-1 block break-words text-xs font-normal text-sky-700 dark:text-sky-200">{{ $recommendation['reason'] }}</span>
                            @endif
                            <span class="mt-2 block text-xs underline">{{ __('Открыть тест') }}</span>
                        </button>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section
        class="min-w-0 rounded-xl border border-violet-200 bg-violet-50/40 p-4 dark:border-violet-400/30 dark:bg-violet-400/10"
        data-testid="medical-session-root-cause-tiers"
    >
        <div class="flex min-w-0 flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <h3 class="break-words text-base font-semibold text-gray-950 dark:text-white">{{ __('Эшелоны первопричин') }}</h3>
                <p class="mt-1 break-words text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Выберите несколько причин в каждом эшелоне. Эшелон 1 является началом работы, 2 и 3 отмечают более глубокие уровни. Медицинская интерпретация не добавляется автоматически.') }}
                </p>
            </div>
            @if ($rootCauseSaveStatus !== 'conflict')
                <button
                    type="button"
                    class="shrink-0 rounded-lg bg-violet-600 px-3 py-2 text-sm font-medium text-white hover:bg-violet-500 disabled:opacity-50"
                    wire:click="saveRootCauseTiers"
                    wire:loading.attr="disabled"
                    wire:target="saveRootCauseTiers"
                >
                    {{ __('Сохранить эшелоны') }}
                </button>
            @endif
        </div>
        <div class="mt-4 grid min-w-0 grid-cols-1 gap-3 md:grid-cols-3">
            @foreach ([1, 2, 3] as $tier)
                <div
                    class="min-w-0 rounded-lg border border-violet-200 bg-white p-3 dark:border-violet-300/20 dark:bg-white/5"
                    data-testid="medical-session-root-cause-tier-{{ $tier }}"
                >
                    <div class="flex min-w-0 items-center justify-between gap-2">
                        <span class="break-words text-sm font-medium text-gray-900 dark:text-white">
                            {{ __('Эшелон :tier', ['tier' => $tier]) }}
                        </span>
                        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('Выбрано: :count', ['count' => count($rootCauseSelections[$tier] ?? [])]) }}
                        </span>
                    </div>
                    <div class="mt-2 space-y-2">
                        @forelse ($rootCauseOptions as $option)
                            <label class="flex min-w-0 items-start gap-2 rounded-md px-1 py-1 hover:bg-violet-50 dark:hover:bg-white/10">
                                <input
                                    type="checkbox"
                                    class="mt-0.5 rounded border-gray-300 text-violet-600 focus:ring-violet-500 dark:border-white/20"
                                    wire:model="rootCauseSelections.{{ $tier }}"
                                    value="{{ $option['key'] }}"
                                >
                                <span class="min-w-0 break-words text-sm text-gray-800 dark:text-gray-200">{{ $option['label'] }}</span>
                            </label>
                        @empty
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Нет доступных первопричин для выбора.') }}</p>
                        @endforelse
                    </div>
                </div>
            @endforeach
        </div>
        @if ($rootCauseSaveStatus === 'dirty')
            <p class="mt-3 text-sm text-amber-700 dark:text-amber-300">{{ __('Есть несохранённые изменения эшелонов.') }}</p>
        @endif
        @if ($rootCauseSaveStatus === 'error' && $rootCauseSaveError !== '')
            <p class="mt-3 break-words text-sm text-red-700 dark:text-red-300">{{ $rootCauseSaveError }}</p>
        @endif
        @if ($rootCauseSaveStatus === 'conflict' && $rootCauseSaveError !== '')
            <p class="mt-3 break-words text-sm text-red-700 dark:text-red-300">{{ $rootCauseSaveError }}</p>
        @endif
        @if ($rootCauseSaveStatus === 'conflict')
            <button
                type="button"
                class="mt-3 rounded-lg border border-red-300 px-3 py-2 text-sm font-medium text-red-800 hover:bg-red-50 dark:border-red-300/40 dark:text-red-200 dark:hover:bg-white/10"
                wire:click="discardRootCauseChanges"
                wire:loading.attr="disabled"
                wire:target="discardRootCauseChanges"
            >
                {{ __('Загрузить актуальные эшелоны') }}
            </button>
        @endif
        @if ($rootCauseSummary !== [])
            <div class="mt-4 grid min-w-0 grid-cols-1 gap-2 md:grid-cols-3">
                @foreach ($rootCauseSummary as $tier)
                    <div class="min-w-0 rounded-lg bg-white/70 p-3 text-sm dark:bg-white/5">
                        <div class="font-medium text-gray-900 dark:text-white">{{ $tier['label'] }}</div>
                        <div class="mt-1 break-words text-gray-700 dark:text-gray-300">{{ implode(', ', $tier['names']) }}</div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    @forelse ($testGroups as $group => $tests)
        @php
            $isMainGroup = $group === 'main';
            $groupTitle = $isMainGroup ? __('Основные тесты') : __('Специализированные тесты');
            $groupClasses = $isMainGroup
                ? 'border-orange-200 bg-orange-50/40 dark:border-orange-400/30 dark:bg-orange-400/10'
                : 'border-indigo-200 bg-indigo-50/30 dark:border-indigo-400/30 dark:bg-indigo-400/10';
        @endphp
        <section
            wire:key="medical-test-group-{{ $group }}"
            class="min-w-0 space-y-3 rounded-xl border p-4 {{ $groupClasses }}"
            data-testid="medical-test-group-{{ $group }}"
        >
            <div class="flex min-w-0 flex-wrap items-center justify-between gap-3">
                <h3 class="break-words text-base font-semibold text-gray-950 dark:text-white">{{ $groupTitle }}</h3>
                <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ count($tests) }}</span>
            </div>

            @if ($tests === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('В этой группе пока нет активных тестов.') }}
                </p>
            @else
                <div class="min-w-0 space-y-2">
                    @foreach ($tests as $test)
                        @php
                            $testId = (int) $test['test_id'];
                            $isExpanded = in_array($testId, $expandedTestIds, true);
                            $isMounted = in_array($testId, $mountedTestIds, true);
                        @endphp
                        <article
                            wire:key="medical-test-row-{{ $testId }}"
                            class="min-w-0 overflow-hidden rounded-lg border bg-white dark:border-white/10 dark:bg-white/5 {{ $isExpanded ? 'border-sky-400 ring-2 ring-sky-200 dark:border-sky-300 dark:ring-sky-400/20' : 'border-gray-200' }}"
                            data-testid="medical-test-row-{{ $testId }}"
                        >
                            <button
                                type="button"
                                class="flex min-w-0 w-full items-start justify-between gap-3 px-4 py-3 text-left hover:bg-gray-50 dark:hover:bg-white/10"
                                wire:click="toggleTest({{ $testId }})"
                                wire:loading.attr="disabled"
                                wire:target="toggleTest({{ $testId }})"
                                aria-expanded="{{ $isExpanded ? 'true' : 'false' }}"
                            >
                                <span class="min-w-0">
                                    <span class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-sm font-semibold text-gray-950 dark:text-white">
                                        <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ $test['ordinal'] }}</span>
                                        @if ($test['display_code'] !== '')
                                            <span class="shrink-0 rounded bg-gray-100 px-1.5 py-0.5 text-xs dark:bg-white/10">{{ $test['display_code'] }}</span>
                                        @endif
                                        <span class="break-words">{{ $test['name'] }}</span>
                                        @if ($test['section'] !== '')
                                            <span class="break-words font-normal text-gray-500 dark:text-gray-400">({{ $test['section'] }})</span>
                                        @endif
                                    </span>
                                    <span class="mt-1 block break-words text-xs text-gray-500 dark:text-gray-400">
                                        {{ $test['collapsed_summary'] }}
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

                            <div class="grid min-w-0 grid-cols-1 gap-3 border-t border-gray-100 px-4 py-3 text-sm dark:border-white/10 md:grid-cols-2">
                                <div class="min-w-0">
                                    <div class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Итог') }}</div>
                                    <div class="mt-1 break-words text-gray-800 dark:text-gray-200">{{ $test['collapsed_summary'] }}</div>
                                </div>
                                <div class="min-w-0">
                                    <div class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Причины') }}</div>
                                    <div class="mt-1 space-y-1 break-words text-gray-800 dark:text-gray-200">
                                        @forelse ($test['cause_labels'] as $cause)
                                            <div>{{ $cause }}</div>
                                        @empty
                                            <div class="text-gray-500 dark:text-gray-400">{{ __('Не указаны') }}</div>
                                        @endforelse
                                    </div>
                                </div>
                            </div>

                            @if ($isMounted)
                                <div
                                    class="{{ $isExpanded ? '' : 'hidden' }} min-w-0 border-t border-gray-200 p-4 dark:border-white/10"
                                    wire:key="medical-test-editor-{{ $testId }}"
                                    aria-hidden="{{ $isExpanded ? 'false' : 'true' }}"
                                >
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

    @if ($visibleAfterTests !== [])
        <section
            class="min-w-0 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/5"
            data-testid="medical-session-after-summary"
        >
            <div class="flex min-w-0 flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h3 class="break-words text-base font-semibold text-gray-950 dark:text-white">{{ __('После сеанса') }}</h3>
                    <p class="mt-1 break-words text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Проведённые до сеанса тесты и их изменения доступны в сводке.') }}
                    </p>
                </div>
                <button
                    type="button"
                    class="shrink-0 text-sm font-medium text-primary-600 underline hover:text-primary-500"
                    wire:click="$set('showAllAfterTests', {{ $showAllAfterTests ? 'false' : 'true' }})"
                >
                    {{ $showAllAfterTests ? __('Показать только проведённые') : __('Показать все тесты') }}
                </button>
            </div>
            <div class="mt-4 min-w-0 space-y-2">
                @foreach ($visibleAfterTests as $test)
                    <button
                        type="button"
                        class="flex min-w-0 w-full flex-wrap items-start justify-between gap-2 rounded-lg border border-gray-200 px-3 py-2 text-left hover:bg-gray-50 dark:border-white/10 dark:hover:bg-white/10"
                        wire:click="toggleTest({{ (int) $test['test_id'] }})"
                    >
                        <span class="min-w-0 break-words text-sm font-medium text-gray-900 dark:text-white">
                            @if ($test['display_code'] !== ''){{ $test['display_code'] }} · @endif{{ $test['name'] }}
                        </span>
                        <span class="max-w-full break-words text-xs text-gray-500 dark:text-gray-400">{{ $test['collapsed_summary'] }}</span>
                    </button>
                @endforeach
            </div>
        </section>
    @endif
</div>
