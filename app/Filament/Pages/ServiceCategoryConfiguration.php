<?php

namespace App\Filament\Pages;

use App\Filament\Support\LocalizedPage;
use App\Models\User;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Application\SetOrganizationSetting;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Organizations\Domain\Enums\OrganizationSettingKey;
use App\Modules\Services\Application\ServiceCategoryCatalog;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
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
use Illuminate\Validation\ValidationException;
use LogicException;
use UnitEnum;

/** @property-read Schema $form */
final class ServiceCategoryConfiguration extends LocalizedPage
{
    protected static ?string $title = 'Категории услуг';
    protected static ?string $navigationLabel = 'Категории услуг';
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;
    protected static string|UnitEnum|null $navigationGroup = 'Услуги';
    protected static ?int $navigationSort = 15;
    protected string $view = 'filament.pages.service-category-configuration';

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
        $this->form->fill(['categories' => array_map(static fn (string $name): array => ['name' => $name], app(ServiceCategoryCatalog::class)->values(app(OrganizationContext::class)->organization()))]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Категории услуг'))
                ->description(__('Эти значения доступны администраторам при создании и изменении услуги. Удаление категории не переписывает уже сохранённые услуги.'))
                ->schema([
                    \Filament\Forms\Components\Repeater::make('categories')
                        ->label(__('Категории'))
                        ->schema([TextInput::make('name')->label(__('Название'))->required()->maxLength(120)])
                        ->defaultItems(0)
                        ->reorderable()
                        ->addActionLabel(__('Добавить категорию'))
                        ->columnSpanFull(),
                ]),
        ])->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getFormContentComponent()]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('service-category-configuration-form')
            ->livewireSubmitHandler('save')
            ->footer([Actions::make([Action::make('save')->label(__('Сохранить категории'))->submit('save')])]);
    }

    public function save(): void
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        $values = [];
        foreach ((array) ($this->form->getState()['categories'] ?? []) as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name !== '') {
                $values[] = $name;
            }
        }
        $values = array_values(array_unique($values));
        if ($values === []) {
            throw ValidationException::withMessages(['categories' => __('Оставьте хотя бы одну категорию.')]);
        }
        app(SetOrganizationSetting::class)->handle($actor, OrganizationSettingKey::ServiceCategories, json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        Notification::make()->success()->title(__('Категории услуг сохранены'))->send();
    }
}
