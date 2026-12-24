<div class="space-y-4">
    {{ $this->form }}

    <div class="flex items-center justify-end gap-3 border-t border-gray-200 pt-4 dark:border-white/10">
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
