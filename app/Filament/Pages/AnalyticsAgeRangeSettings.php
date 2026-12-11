<?php

namespace App\Filament\Pages;

use App\Filament\Support\LocalizedPage;
use App\Models\User;
use App\Modules\Analytics\Application\ClientAgeRangeCatalog;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Application\SetOrganizationSetting;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Organizations\Domain\Enums\OrganizationSettingKey;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use LogicException;
use UnitEnum;

/** @property-read Schema $form */
final class AnalyticsAgeRangeSettings extends LocalizedPage
{
    protected static ?string $title = 'Возрастные диапазоны';

    protected static ?string $navigationLabel = 'Возрастные диапазоны';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Аналитика';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.analytics-age-range-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = null;

    public static function canAccess(): bool
    {
        $actor = Auth::user();
        if (! $actor instanceof User) {
            return false;
        }
        try {
            return app(OrganizationAuthorizer::class)->allows($actor, app(OrganizationContext::class)->organization(), OrganizationPermission::ManageSettings);
        } catch (LogicException) {
            return false;
        }
    }

    public function mount(): void
    {
        $this->form->fill(['ranges' => app(ClientAgeRangeCatalog::class)->rows(app(OrganizationContext::class)->id())]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Возрастные диапазоны'))
                ->description(__('Эти диапазоны используются в фильтрах аналитики. Владелец может изменить название и границы без выпуска новой версии программы. Если список пуст, аналитика по возрасту будет недоступна.'))
                ->schema([
                    Placeholder::make('ranges_empty')
                        ->label(__('Диапазоны пока не настроены'))
                        ->content(__('Добавьте первый диапазон, укажите границы возраста и сохраните список.'))
                        ->visible(fn (Get $get): bool => ! is_array($get('ranges')) || $get('ranges') === [])
                        ->columnSpanFull(),
                    Repeater::make('ranges')
                        ->label(__('Диапазоны'))
                        ->helperText(__('Пример: «18–30 лет». Перемещайте карточки кнопками или перетаскиванием; числовой порядок вводить не нужно.'))
                        ->schema([
                            Hidden::make('key')->default(fn (): string => 'age_'.Str::lower(Str::random(20)))->dehydrated(),
                            TextInput::make('label')->label(__('Название диапазона'))->placeholder(__('Например: 18–30 лет'))->required()->maxLength(80),
                            TextInput::make('min')->label(__('От'))->integer()->minValue(0)->maxValue(150)->required(),
                            TextInput::make('max')->label(__('До'))->integer()->minValue(0)->maxValue(150)->nullable(),
                            Toggle::make('active')->label(__('Использовать в аналитике'))->helperText(__('Отключённый диапазон не предлагается в новых фильтрах, но старые отчёты сохраняются.'))->default(true),
                            Hidden::make('sort_order')->dehydrated(true),
                        ])
                        ->columns(['default' => 1, 'sm' => 4])
                        ->defaultItems(0)
                        ->reorderable()
                        ->reorderableWithButtons()
                        ->collapsible()
                        ->collapsed()
                        ->itemLabel(fn (array $state): string => self::rangeItemLabel($state))
                        ->expandAction(fn (Action $action): Action => $action->label(__('Настроить')))
                        ->collapseAction(fn (Action $action): Action => $action->label(__('Свернуть')))
                        ->addActionLabel(__('Добавить диапазон'))
                        ->columnSpanFull(),
                ])->columnSpanFull(),
        ])->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getFormContentComponent()]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('analytics-age-range-settings-form')
            ->livewireSubmitHandler('save')
            ->footer([Actions::make([Action::make('save')->label(__('Сохранить диапазоны'))->submit('save')])]);
    }

    public function save(): void
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        $rows = [];
        $labels = [];
        $keys = [];
        foreach (array_values((array) ($this->form->getState()['ranges'] ?? [])) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? ''));
            $min = (int) ($row['min'] ?? 0);
            $max = ($row['max'] ?? '') === '' ? null : (int) $row['max'];
            if ($label === '' || ($max !== null && $max < $min)) {
                $this->notifyValidation(__('Проверьте название и границы возрастного диапазона.'));

                return;
            }
            if (isset($labels[mb_strtolower($label)])) {
                $this->notifyValidation(__('Названия возрастных диапазонов не должны повторяться.'));

                return;
            }
            $labels[mb_strtolower($label)] = true;
            $key = trim((string) ($row['key'] ?? ''));
            if ($key === '' || isset($keys[$key])) {
                do {
                    $key = 'age_'.Str::lower(Str::random(20));
                } while (isset($keys[$key]));
            }
            $keys[$key] = true;
            $rows[] = [
                'key' => $key,
                'label' => $label,
                'min' => $min,
                'max' => $max,
                'active' => (bool) ($row['active'] ?? true),
                'sort_order' => $index,
            ];
        }
        $activeRows = array_values(array_filter($rows, static fn (array $row): bool => $row['active']));
        foreach ($activeRows as $index => $row) {
            foreach (array_slice($activeRows, $index + 1) as $other) {
                $rowEnd = $row['max'] ?? PHP_INT_MAX;
                $otherEnd = $other['max'] ?? PHP_INT_MAX;
                if ($row['min'] <= $otherEnd && $other['min'] <= $rowEnd) {
                    $this->notifyValidation(__('Активные возрастные диапазоны не должны пересекаться.'));

                    return;
                }
            }
        }
        app(SetOrganizationSetting::class)->handle($actor, OrganizationSettingKey::AnalyticsAgeRanges, json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        Notification::make()->success()->title(__('Возрастные диапазоны сохранены'))->send();
    }

    private function notifyValidation(string $message): void
    {
        Notification::make()
            ->danger()
            ->title(__('Не удалось сохранить возрастные диапазоны'))
            ->body($message)
            ->send();
    }

    /** @param array<string, mixed> $state */
    private static function rangeItemLabel(array $state): string
    {
        $label = trim((string) ($state['label'] ?? ''));
        $label = $label !== '' ? $label : __('Новый диапазон');

        return $label.' · '.(($state['active'] ?? true) ? __('Активен') : __('Отключён'));
    }
}
