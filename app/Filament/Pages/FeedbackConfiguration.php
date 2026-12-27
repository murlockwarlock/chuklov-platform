<?php

namespace App\Filament\Pages;

use App\Filament\Support\LocalizedPage;
use App\Models\User;
use App\Modules\Feedback\Application\GetFeedbackConfiguration;
use App\Modules\Feedback\Application\SaveFeedbackConfiguration;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use Filament\Actions\Action;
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
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use LogicException;
use UnitEnum;

/** @property-read Schema $form */
final class FeedbackConfiguration extends LocalizedPage
{
    protected static ?string $title = 'Настройки обратной связи';

    protected static ?string $navigationLabel = 'Настройки обратной связи';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Коммуникации';

    protected static ?int $navigationSort = 3;

    /** @var array<string, mixed>|null */
    public ?array $data = null;

    protected string $view = 'filament.pages.feedback-configuration';

    public static function canAccess(): bool
    {
        $actor = Auth::user();

        if (! $actor instanceof User) {
            return false;
        }

        try {
            return app(OrganizationAuthorizer::class)->allows(
                $actor,
                app(OrganizationContext::class)->organization(),
                OrganizationPermission::ManageSettings,
            );
        } catch (LogicException) {
            return false;
        }
    }

    public function mount(): void
    {
        $settings = app(GetFeedbackConfiguration::class)->handle();
        $this->form->fill([
            'enabled' => $settings['enabled'],
            'positive_threshold' => $settings['positiveThreshold'],
            'low_score_feedback_required' => $settings['lowScoreFeedbackRequired'],
            'review_url_ru' => $settings['reviewLinks']['ru'],
            'review_url_en' => $settings['reviewLinks']['en'],
            'positive_review_text_ru' => $settings['positiveReviewText']['ru'],
            'positive_review_text_en' => $settings['positiveReviewText']['en'],
            'review_destinations' => $settings['reviewDestinations'],
            'feedback_themes' => array_values(array_map(static fn (array $theme): array => [
                'name' => $theme['name'],
                'group_name' => $theme['groupName'],
                'is_active' => $theme['isActive'],
                'sort_order' => $theme['sortOrder'],
            ], array_filter($settings['feedbackThemes'], static fn (array $theme): bool => (bool) $theme['isActive']))),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Правила оценки'))
                    ->schema([
                        Toggle::make('enabled')->label(__('Включить NPS/обратную связь'))->required()->columnSpanFull(),
                        TextInput::make('positive_threshold')
                            ->label(__('Порог положительной оценки'))
                            ->integer()
                            ->minValue(1)
                            ->maxValue(10)
                            ->required()
                            ->columnSpanFull(),
                        Toggle::make('low_score_feedback_required')
                            ->label(__('Требовать текст для низкой оценки'))
                            ->required()
                            ->columnSpanFull(),
                    ])
                    ->columns(1),
                Section::make(__('Внешние площадки'))
                    ->description(__('Ссылки и фраза показываются клиенту после положительной оценки. Запрос отзыва после завершённого визита настраивается в разделах «Шаблоны сообщений» и «Авто-сообщения».'))
                    ->schema([
                        TextInput::make('positive_review_text_ru')
                            ->label(__('Фраза после положительной оценки (RU)'))
                            ->helperText(__('По умолчанию: «Будем благодарны за ваш положительный отзыв.»'))
                            ->maxLength(500)
                            ->columnSpanFull(),
                        TextInput::make('positive_review_text_en')
                            ->label(__('Фраза после положительной оценки (EN)'))
                            ->helperText(__('По умолчанию: «We would be grateful for your positive review.»'))
                            ->maxLength(500)
                            ->columnSpanFull(),
                        Placeholder::make('feedback_template_path')
                            ->label(__('Где управлять отзывом и сообщением'))
                            ->content(__('Запрос после визита: откройте «Шаблоны сообщений» и найдите «Оценка визита», затем проверьте «Авто-сообщения» для события «После визита». Фраза после высокой оценки редактируется выше отдельно для RU и EN. Ссылки и площадки для отзыва настраиваются ниже.'))
                            ->columnSpanFull(),
                        TextInput::make('review_url_ru')->label(__('Ссылка на отзыв (RU)'))->url()->maxLength(2048),
                        TextInput::make('review_url_en')->label(__('Ссылка на отзыв (EN)'))->url()->maxLength(2048),
                        Repeater::make('review_destinations')
                            ->label(__('Площадки для оценки 8–10'))
                            ->helperText(__('Добавьте площадки, которые увидит клиент после оценки.'))
                            ->schema([
                                TextInput::make('label')->label(__('Название площадки'))->required()->maxLength(160),
                                TextInput::make('url')->label(__('Ссылка'))->url()->required()->maxLength(2048),
                                Toggle::make('isActive')->label(__('Показывать клиенту'))->default(true),
                                TextInput::make('sortOrder')->label(__('Порядок'))->integer()->minValue(0)->default(0),
                            ])
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                            ->defaultItems(0)
                            ->reorderable(false)
                            ->columnSpanFull(),
                    ])
                    ->columns(['default' => 1, 'sm' => 2]),
                Section::make(__('Темы обратной связи'))
                    ->description(__('Названия тем используются для ручной классификации комментариев и статистики. Исходный текст клиента сохраняется отдельно.'))
                    ->schema([
                        Repeater::make('feedback_themes')
                            ->label(__('Темы'))
                            ->schema([
                                TextInput::make('name')->label(__('Название темы'))->required()->maxLength(255),
                                TextInput::make('group_name')->label(__('Группа'))->maxLength(255),
                                Toggle::make('is_active')->label(__('Активна'))->default(true),
                                TextInput::make('sort_order')->label(__('Порядок'))->integer()->minValue(0)->default(0),
                            ])
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                            ->defaultItems(0)
                            ->reorderable()
                            ->addActionLabel(__('Добавить тему'))
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getFormContentComponent()]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('feedback-configuration-form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')->label(__('Сохранить настройки'))->submit('save'),
                ]),
            ]);
    }

    public function save(): void
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        $data = $this->form->getState();
        app(SaveFeedbackConfiguration::class)->handle(
            actor: $actor,
            enabled: (bool) ($data['enabled'] ?? false),
            positiveThreshold: (int) $data['positive_threshold'],
            lowScoreFeedbackRequired: (bool) ($data['low_score_feedback_required'] ?? false),
            reviewUrlRu: is_string($data['review_url_ru'] ?? null) ? $data['review_url_ru'] : null,
            reviewUrlEn: is_string($data['review_url_en'] ?? null) ? $data['review_url_en'] : null,
            reviewDestinations: is_array($data['review_destinations'] ?? null) ? $data['review_destinations'] : [],
            feedbackThemes: is_array($data['feedback_themes'] ?? null) ? $data['feedback_themes'] : [],
            positiveReviewTextRu: is_string($data['positive_review_text_ru'] ?? null) ? $data['positive_review_text_ru'] : null,
            positiveReviewTextEn: is_string($data['positive_review_text_en'] ?? null) ? $data['positive_review_text_en'] : null,
        );

        Notification::make()->success()->title(__('Настройки обратной связи сохранены'))->send();
    }
}
