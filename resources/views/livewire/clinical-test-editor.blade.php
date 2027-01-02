<div
    class="space-y-4"
    x-data="{ autosaveTimer: null, scheduleAutosave() { clearTimeout(this.autosaveTimer); this.autosaveTimer = setTimeout(() => $wire.save(), 700); } }"
    x-on:change="scheduleAutosave()"
    x-on:focusout="scheduleAutosave()"
>
    {{ $this->form }}

    <div class="flex items-center justify-end gap-3 border-t border-gray-200 pt-4 dark:border-white/10">
        <span wire:dirty class="text-sm text-amber-700 dark:text-amber-300">
            {{ __('Есть несохранённые изменения') }}
        </span>
        <span wire:dirty.remove class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('Изменения сохранены') }}
        </span>
        <span wire:loading wire:target="save" class="text-sm text-gray-600 dark:text-gray-300">
            {{ __('Сохраняем тест…') }}
        </span>
        <x-filament::button
            type="button"
            wire:click="save"
            wire:loading.attr="disabled"
            wire:target="save"
        >
            {{ __('Сохранить тест') }}
        </x-filament::button>
    </div>

    <x-filament-actions::modals />
</div>
