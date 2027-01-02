<div
    class="min-w-0 space-y-4"
    x-data="{
        autosaveTimer: null,
        saving: false,
        queued: false,
        queuedForce: false,
        dirty: false,
        revision: 0,
        status: 'saved',
        error: '',
        conflict: false,
        markDirty() {
            this.revision++;
            this.dirty = true;
            if (! this.conflict && this.status !== 'offline') {
                this.status = 'dirty';
            }
            if (! this.conflict) {
                this.error = '';
                this.scheduleAutosave();
            }
        },
        scheduleAutosave() {
            clearTimeout(this.autosaveTimer);
            this.autosaveTimer = setTimeout(() => this.persist(), 700);
        },
        async persist(force = false, notify = false) {
            if (! this.dirty) {
                return;
            }
            if (this.conflict && ! force) {
                return;
            }
            if (! navigator.onLine) {
                this.status = 'offline';
                return;
            }
            if (this.saving) {
                this.queued = true;
                this.queuedForce = this.queuedForce || force;
                return;
            }
            const revision = this.revision;
            this.saving = true;
            this.status = 'saving';
            this.error = '';
            try {
                await $wire.save(notify);
                if (this.status !== 'error' && this.status !== 'conflict') {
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
                    const queuedForce = this.queuedForce;
                    this.queued = false;
                    this.queuedForce = false;
                    if (this.dirty && ! this.conflict && this.status !== 'error' && navigator.onLine) {
                        if (queuedForce) {
                            queueMicrotask(() => this.persist(true, true));
                        } else {
                            this.scheduleAutosave();
                        }
                    }
                }
            }
        },
        retry() {
            if (this.conflict) {
                return;
            }
            this.error = '';
            this.dirty = true;
            this.status = navigator.onLine ? 'dirty' : 'offline';
            if (navigator.onLine) {
                this.scheduleAutosave();
            }
        },
        handleSaveStatus(event) {
            const detail = event.detail || {};
            if (Number(detail.sessionId) !== Number(@js($sessionId)) || Number(detail.testId) !== Number(@js($testId))) {
                return;
            }
            if (detail.status === 'error') {
                this.conflict = false;
                this.status = 'error';
                this.error = detail.message || @js(__('Изменения не сохранены. Проверьте данные и повторите действие.'));
                return;
            }
            if (detail.status === 'conflict') {
                this.conflict = true;
                this.dirty = true;
                this.status = 'conflict';
                this.error = detail.message || @js(__('Сеанс изменён в другой вкладке. Проверьте данные и подтвердите сохранение вручную.'));
                clearTimeout(this.autosaveTimer);
                return;
            }
            if (detail.status === 'saved' && ! this.saving) {
                this.conflict = false;
                this.dirty = false;
                this.status = 'saved';
                this.error = '';
            }
        },
        handleOffline() {
            if (this.dirty && ! this.conflict) {
                this.status = 'offline';
            }
        },
        handleOnline() {
            if (this.dirty && this.conflict) {
                this.status = 'conflict';
                return;
            }
            if (this.dirty) {
                this.status = 'dirty';
                this.scheduleAutosave();
            }
        },
        manualSave() {
            clearTimeout(this.autosaveTimer);
            this.persist(true, true);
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
        <span x-show="saving && queued" x-cloak class="text-sm text-amber-700 dark:text-amber-300">
            {{ __('Изменение поставлено в очередь сохранения.') }}
        </span>
        <span x-show="status === 'conflict'" x-cloak class="max-w-full break-words text-sm text-red-700 dark:text-red-300" x-text="error"></span>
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
            x-on:click="manualSave()"
            x-bind:disabled="saving"
        >
            <span x-show="status !== 'conflict'">{{ __('Сохранить тест') }}</span>
            <span x-show="status === 'conflict'" x-cloak>{{ __('Проверил изменения, сохранить мои данные') }}</span>
        </x-filament::button>
    </div>

    <x-filament-actions::modals />
</div>
