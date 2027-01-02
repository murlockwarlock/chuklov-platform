<div
    class="min-w-0 space-y-4"
    x-data="{
        autosaveTimer: null,
        saving: false,
        queued: false,
        dirty: false,
        revision: 0,
        status: 'saved',
        error: '',
        markDirty() {
            this.revision++;
            this.dirty = true;
            if (this.status !== 'offline') {
                this.status = 'dirty';
            }
            this.error = '';
            this.scheduleAutosave();
        },
        scheduleAutosave() {
            clearTimeout(this.autosaveTimer);
            this.autosaveTimer = setTimeout(() => this.persist(), 700);
        },
        async persist() {
            if (! this.dirty) {
                return;
            }
            if (! navigator.onLine) {
                this.status = 'offline';
                return;
            }
            if (this.saving) {
                this.queued = true;
                return;
            }
            const revision = this.revision;
            this.saving = true;
            this.status = 'saving';
            this.error = '';
            try {
                await $wire.save(false);
                if (this.status !== 'error') {
                    if (this.revision === revision) {
                        this.dirty = false;
                        this.status = 'saved';
                    } else {
                        this.status = 'dirty';
                        this.scheduleAutosave();
                    }
                }
            } catch (exception) {
                this.status = 'error';
                this.error = @js(__('Не удалось связаться с сервером. Введённые значения остались в форме.'));
            } finally {
                this.saving = false;
                if (this.queued) {
                    this.queued = false;
                    if (this.dirty && this.status !== 'error' && navigator.onLine) {
                        this.scheduleAutosave();
                    }
                }
            }
        },
        retry() {
            this.error = '';
            this.dirty = true;
            this.status = navigator.onLine ? 'dirty' : 'offline';
            if (navigator.onLine) {
                this.scheduleAutosave();
            }
        },
        handleSaveStatus(event) {
            const detail = event.detail || {};
            if (detail.status === 'error') {
                this.status = 'error';
                this.error = detail.message || @js(__('Изменения не сохранены. Проверьте данные и повторите действие.'));
                return;
            }
            if (detail.status === 'saved' && ! this.saving) {
                this.dirty = false;
                this.status = 'saved';
                this.error = '';
            }
        },
        handleOffline() {
            if (this.dirty) {
                this.status = 'offline';
            }
        },
        handleOnline() {
            if (this.dirty) {
                this.status = 'dirty';
                this.scheduleAutosave();
            }
        }
    }"
    x-on:input="markDirty()"
    x-on:change="markDirty()"
    x-on:focusout="markDirty()"
    x-on:click="
        const control = $event.target.closest('button[aria-pressed], [role=radio], input[type=checkbox], input[type=radio]');
        if (control) markDirty();
    "
    x-on:clinical-test-save-status.window="handleSaveStatus($event)"
    x-on:offline.window="handleOffline()"
    x-on:online.window="handleOnline()"
>
    <div class="min-w-0">
        {{ $this->form }}
    </div>

    <div class="flex min-w-0 flex-wrap items-center justify-end gap-3 border-t border-gray-200 pt-4 dark:border-white/10">
        <span x-show="status === 'dirty'" x-cloak class="text-sm text-amber-700 dark:text-amber-300">
            {{ __('Есть несохранённые изменения') }}
        </span>
        <span x-show="status === 'saving'" x-cloak class="text-sm text-gray-600 dark:text-gray-300">
            {{ __('Сохраняем тест...') }}
        </span>
        <span x-show="status === 'saved'" x-cloak class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('Изменения сохранены') }}
        </span>
        <span x-show="status === 'offline'" x-cloak class="text-sm text-amber-700 dark:text-amber-300">
            {{ __('Нет соединения. Введённые значения сохранены в форме.') }}
        </span>
        <span x-show="status === 'error'" x-cloak class="max-w-full break-words text-sm text-red-700 dark:text-red-300" x-text="error"></span>
        <button
            type="button"
            x-show="status === 'error' || status === 'offline'"
            x-cloak
            class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-white/20 dark:text-gray-100 dark:hover:bg-white/10"
            x-on:click="retry()"
        >
            {{ __('Повторить') }}
        </button>
        <x-filament::button
            type="button"
            wire:click="save(true)"
            wire:loading.attr="disabled"
            wire:target="save"
            x-on:click="clearTimeout(autosaveTimer)"
        >
            {{ __('Сохранить тест') }}
        </x-filament::button>
    </div>

    <x-filament-actions::modals />
</div>
