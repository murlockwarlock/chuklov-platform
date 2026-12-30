<?php

namespace Tests\Feature;

use App\Filament\Livewire\DatabaseNotifications;
use App\Filament\Pages\FeedbackConfiguration;
use App\Filament\Pages\SchedulingConfiguration;
use App\Filament\Resources\Bookings\Pages\ListBookings;
use App\Filament\Resources\BroadcastCampaigns\Pages\CreateBroadcastCampaign;
use App\Filament\Resources\BroadcastCampaigns\Pages\ListBroadcastCampaigns;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\LegalDocuments\Pages\ListLegalDocuments;
use App\Filament\Resources\NotificationTemplates\Pages\ListNotificationTemplates;
use App\Filament\Resources\ScenarioActions\Pages\ListScenarioActions;
use App\Filament\Resources\ScenarioRules\Pages\CreateScenarioRule;
use App\Filament\Support\TimezoneOptions;
use App\Filament\Widgets\AnalyticsKpiWidget;
use App\Models\User;
use App\Modules\Channels\Application\NotificationChannelRegistry;
use App\Modules\Feedback\Domain\Models\FeedbackTheme;
use App\Modules\Identity\Domain\Enums\ChannelIdentityStatus;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Identity\Domain\Models\ClientChannelIdentity;
use App\Modules\Identity\Domain\Models\OrganizationChannelIdentity;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationFeature;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\Models\OrganizationFeatureFlag;
use App\Modules\Scenarios\Application\AppointmentReminderScheduler;
use App\Modules\Scenarios\Application\RecordScenarioEvent;
use App\Modules\Scenarios\Domain\Enums\ScenarioRulePurpose;
use App\Modules\Scenarios\Domain\Models\NotificationTemplate;
use App\Modules\Scenarios\Domain\Models\NotificationTemplateVersion;
use App\Modules\Scenarios\Domain\Models\ScenarioAction;
use App\Modules\Scenarios\Domain\ValueObjects\ScenarioTemplateVariableCatalog;
use App\Modules\Scheduling\Domain\Enums\BookingStatus;
use App\Modules\Scheduling\Domain\Enums\VisitFormat;
use App\Modules\Scheduling\Domain\Models\Booking;
use App\Modules\Services\Domain\Models\Service;
use App\Modules\Specialists\Domain\Models\Specialist;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\RichEditor;
use Filament\Schemas\Components\Image as SchemaImage;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Enums\RecordActionsPosition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\RecordingNotificationChannel;
use Tests\TestCase;

final class CrmUxRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 9, 2, 10, 0, 0, 'UTC'));
        $this->app->instance(NotificationChannelRegistry::class, new NotificationChannelRegistry([new RecordingNotificationChannel]));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_broadcast_and_auto_message_forms_use_operator_language_and_direct_message_defaults(): void
    {
        [$organization, $admin] = $this->fixture();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $broadcast = Livewire::actingAs($admin)->test(CreateBroadcastCampaign::class);
        $broadcast
            ->assertSuccessful()
            ->assertFormFieldExists('audience_type')
            ->assertFormFieldExists('selected_client_ids')
            ->assertFormFieldExists('message_mode')
            ->assertFormFieldExists('message_body')
            ->assertFormFieldDoesNotExist('media_alt')
            ->assertSee('Выбрать клиентов')
            ->assertSee('Написать сообщение')
            ->assertSee('Добавить данные')
            ->assertSee('Получателей');

        self::assertSame('Клиенты', $broadcast->instance()->getSchemaComponent('form.selected_client_ids')->getLabel());
        self::assertTrue($broadcast->instance()->getSchemaComponent('form.selected_client_ids')->isMultiple());
        self::assertTrue($broadcast->instance()->getSchemaComponent('form.selected_client_ids')->isSearchable());

        $messageEditor = $broadcast->instance()->getSchemaComponent('form.message_body');
        self::assertInstanceOf(RichEditor::class, $messageEditor);
        self::assertSame(
            ScenarioTemplateVariableCatalog::labelsForPurpose(ScenarioRulePurpose::Marketing),
            $messageEditor->getMergeTags(),
        );
        self::assertSame('😊 Смайлик', $messageEditor->getTools()['emoji']->getLabel());
        self::assertFalse($messageEditor->getTools()['emoji']->isLabelHidden());
        self::assertContains('emoji', array_merge(...$messageEditor->getToolbarButtons()));
        self::assertStringContainsString('ChuklovRichTextEditor', $messageEditor->getExtraInputAttributes()['x-on:keydown']);
        self::assertFalse($messageEditor->getTools()['mergeTags']->isLabelHidden());
        self::assertSame(Heroicon::OutlinedTag, $messageEditor->getTools()['mergeTags']->getIcon());
        self::assertTrue($broadcast->instance()->getSchemaComponent('form.message_mode')->isInline());
        self::assertStringContainsString('fi-fo-rich-editor-tool-with-label', $broadcast->html());

        $broadcastPreview = collect($broadcast->instance()->getSchema('form')?->getFlatComponents(withHidden: true))
            ->first(fn (mixed $component): bool => $component instanceof SchemaImage);
        self::assertInstanceOf(SchemaImage::class, $broadcastPreview);

        Livewire::actingAs($admin)
            ->test(CreateScenarioRule::class)
            ->assertSuccessful()
            ->assertSee('1. Когда?')
            ->assertSee('Перед визитом')
            ->assertSee('2. Кому?')
            ->assertSee('3. Что отправить?')
            ->assertSee('4. Включить?')
            ->assertSee('Дополнительные настройки');
    }

    public function test_russian_table_result_count_does_not_render_a_translation_key(): void
    {
        $previousLocale = app()->getLocale();
        app()->setLocale('ru');

        try {
            self::assertSame('2 результата', trans_choice('filament-tables::table.result_count', 2, ['count' => 2]));
        } finally {
            app()->setLocale($previousLocale);
        }
    }

    public function test_admin_network_failures_have_human_retry_guidance(): void
    {
        $feedback = (string) file_get_contents(resource_path('js/filament/network-feedback.ts'));
        $viteConfig = (string) file_get_contents(base_path('vite.config.ts'));

        self::assertStringContainsString('Livewire.interceptRequest', $feedback);
        self::assertStringContainsString('onFailure', $feedback);
        self::assertStringContainsString('onError', $feedback);
        self::assertStringContainsString('Введённые значения формы останутся на экране', $feedback);
        self::assertStringContainsString('resources/js/filament/network-feedback.ts', $viteConfig);
    }

    public function test_dashboard_lazy_widgets_show_a_visible_loading_state(): void
    {
        $placeholder = app(AnalyticsKpiWidget::class)->placeholder()->render();

        self::assertStringContainsString('Показатели загружаются', $placeholder);
        self::assertStringContainsString('aria-busy="true"', $placeholder);
    }

    public function test_database_notification_center_humanizes_legacy_technical_messages(): void
    {
        $component = app(DatabaseNotifications::class);
        $notification = DatabaseNotification::make([
            'id' => '00000000-0000-0000-0000-000000000001',
            'created_at' => now(),
            'data' => [
                'format' => 'filament',
                'title' => 'Сбой AI-компаньона',
                'body' => 'AI-компаньон не смог подготовить ответ клиенту #298. Причина: AI-провайдер временно недоступен (попытка 1). Проверьте настройки AI: https://example.test/admin/ai-monitoring-overview. Диалог: https://example.test/admin/messages?client=298.',
            ],
        ]);

        $rendered = $component->getNotification($notification);

        self::assertStringContainsString('сервис AI временно недоступен', (string) $rendered->getBody());
        self::assertStringNotContainsString('#298', (string) $rendered->getBody());
        self::assertStringNotContainsString('попытка', (string) $rendered->getBody());
        self::assertStringNotContainsString('https://example.test', (string) $rendered->getBody());
    }

    public function test_content_order_uses_reordering_controls_instead_of_numeric_inputs(): void
    {
        $table = (string) file_get_contents(app_path('Filament/Resources/ContentSections/Tables/ContentSectionsTable.php'));
        $form = (string) file_get_contents(app_path('Filament/Resources/ContentSections/Schemas/ContentSectionForm.php'));

        self::assertStringContainsString("->reorderable('sort_order')", $table);
        self::assertStringNotContainsString("TextColumn::make('sort_order')", $table);
        self::assertStringNotContainsString("TextInput::make('sort_order')", $form);
        self::assertStringContainsString('->reorderable()', $form);
    }

    public function test_configuration_order_uses_human_reordering_and_filament_actions_are_localized(): void
    {
        $tracker = (string) file_get_contents(app_path('Filament/Pages/TrackerSettings.php'));
        $frequency = (string) file_get_contents(app_path('Filament/Pages/MedicalFrequencyConfiguration.php'));

        foreach ([$tracker, $frequency] as $source) {
            self::assertStringContainsString("Hidden::make('sort_order')->dehydrated(true)", $source);
            self::assertStringNotContainsString("TextInput::make('sort_order')", $source);
            self::assertStringContainsString('->reorderableWithButtons()', $source);
        }

        self::assertSame('Удалить выбранный формат', trans('filament-forms::components.select.actions.remove_option.label'));
        self::assertSame('Развернуть раздел', trans('filament-schemas::components.section.actions.expand.label'));
    }

    public function test_crm_timezone_labels_do_not_expose_iana_keys(): void
    {
        $options = TimezoneOptions::options(current: 'Asia/Almaty', organization: 'Asia/Almaty');

        self::assertSame('Алматы (UTC+05:00)', $options['Asia/Almaty']);
        self::assertStringNotContainsString('Asia/Almaty', $options['Asia/Almaty']);
    }

    public function test_timezone_values_in_operational_surfaces_use_human_labels(): void
    {
        foreach ([
            app_path('Filament/Resources/WorkingLocations/Tables/WorkingLocationsTable.php'),
            app_path('Filament/Resources/LocationDays/Tables/LocationDaysTable.php'),
            app_path('Filament/Resources/BroadcastCampaigns/BroadcastCampaignResource.php'),
            app_path('Filament/Pages/ReferralRewardConfiguration.php'),
        ] as $path) {
            self::assertStringContainsString('TimezoneOptions', (string) file_get_contents($path));
        }
    }

    public function test_common_numeric_and_url_validation_messages_are_human(): void
    {
        self::assertSame('Значение должно быть не меньше 1.', trans('validation.min.numeric', ['min' => 1]));
        self::assertSame('Укажите корректную ссылку.', trans('validation.url'));
        self::assertStringNotContainsString('validation.', trans('validation.min.numeric', ['min' => 1]));
    }

    public function test_operational_tables_keep_primary_actions_compact_and_human(): void
    {
        [$organization, $admin, $client, $specialist, $service] = $this->fixture(includePeople: true);
        $booking = Booking::factory()
            ->forOrganization($organization)
            ->forClient($client)
            ->forSpecialist($specialist)
            ->forService($service)
            ->create([
                'status' => BookingStatus::Confirmed->value,
                'visit_format' => VisitFormat::Office->value,
                'starts_at' => CarbonImmutable::now()->addDays(2),
                'ends_at' => CarbonImmutable::now()->addDays(2)->addHour(),
                'blocking_ends_at' => CarbonImmutable::now()->addDays(2)->addHour(),
            ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $clients = Livewire::actingAs($admin)->test(ListClients::class)->assertSuccessful();
        $clientView = $clients->instance()->getTable()->getAction('view');
        $clientEdit = $clients->instance()->getTable()->getAction('edit');
        self::assertNotNull($clientView);
        self::assertNotNull($clientEdit);
        self::assertSame(Heroicon::OutlinedEye, $clientView->getIcon());
        self::assertSame(Heroicon::OutlinedPencil, $clientEdit->getIcon());
        $clientIdColumn = $clients->instance()->getTable()->getColumn('id');
        self::assertNotNull($clientIdColumn);
        self::assertTrue($clientIdColumn->isToggleable());
        self::assertTrue($clientIdColumn->isToggledHiddenByDefault());
        self::assertFalse($clients->instance()->getTable()->getColumn('full_name')->canWrap());
        self::assertSame('xl', $clients->instance()->getTable()->getColumn('timezone')->getVisibleFrom());

        $bookings = Livewire::actingAs($admin)
            ->test(ListBookings::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$booking]);
        $bookingAttentionColumn = $bookings->instance()->getTable()->getColumn('needs_attention');
        self::assertNotNull($bookingAttentionColumn);
        self::assertTrue($bookingAttentionColumn->isToggleable());
        self::assertTrue($bookingAttentionColumn->isToggledHiddenByDefault());
        $bookingView = $bookings->instance()->getTable()->getAction('view');
        self::assertNotNull($bookingView);
        self::assertSame(Heroicon::OutlinedEye, $bookingView->getIcon());
        self::assertSame(RecordActionsPosition::BeforeColumns, $bookings->instance()->getTable()->getRecordActionsPosition());

        $broadcasts = Livewire::actingAs($admin)->test(ListBroadcastCampaigns::class)->assertSuccessful();
        $broadcastName = $broadcasts->instance()->getTable()->getColumn('name');
        $broadcastResult = $broadcasts->instance()->getTable()->getColumn('delivery_summary');
        self::assertNotNull($broadcastName);
        self::assertNotNull($broadcastResult);
        self::assertSame(48, $broadcastName->getCharacterLimit());
        self::assertSame('16rem', $broadcastName->getWidth());
        self::assertSame(48, $broadcastResult->getCharacterLimit());
        self::assertSame('14rem', $broadcastResult->getWidth());
    }

    public function test_booking_workspace_excludes_archived_clients(): void
    {
        [$organization, $admin, $client, $specialist, $service] = $this->fixture(includePeople: true);
        $booking = Booking::factory()
            ->forOrganization($organization)
            ->forClient($client)
            ->forSpecialist($specialist)
            ->forService($service)
            ->create([
                'status' => BookingStatus::Cancelled->value,
                'visit_format' => VisitFormat::Office->value,
                'starts_at' => CarbonImmutable::now()->addDay(),
                'ends_at' => CarbonImmutable::now()->addDay()->addHour(),
                'blocking_ends_at' => CarbonImmutable::now()->addDay()->addHour(),
            ]);
        $client->forceFill(['archived_at' => CarbonImmutable::now()])->save();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::actingAs($admin)->test(ListBookings::class)->assertSuccessful();

        self::assertNotContains($booking->getKey(), $component->instance()->getTableRecords()->pluck('id')->all());
    }

    public function test_broadcast_client_selector_preloads_clients_and_keeps_search_available(): void
    {
        [$organization, $admin, $client] = $this->fixture(includePeople: true);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::actingAs($admin)->test(CreateBroadcastCampaign::class)->assertSuccessful();
        $field = $component->instance()->getSchemaComponent('form.selected_client_ids');
        $options = $field->getOptions();

        self::assertArrayHasKey($client->getKey(), $options);
        self::assertStringContainsString('Aikhana', $options[$client->getKey()]);
        self::assertArrayHasKey($client->getKey(), $field->getSearchResults('Aikhana'));
    }

    public function test_legal_documents_screen_offers_creation_when_empty(): void
    {
        [$organization, $admin] = $this->fixture();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(ListLegalDocuments::class)
            ->assertSuccessful()
            ->assertActionExists('create')
            ->assertSee('Добавить документ')
            ->assertSee('Документов пока нет');
    }

    public function test_scheduling_page_exposes_first_class_reminders_and_default_address(): void
    {
        [$organization, $admin] = $this->fixture(includePeople: true);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(SchedulingConfiguration::class)
            ->assertSuccessful()
            ->assertSee('Здесь настраиваются общие параметры для всего расписания')
            ->assertDontSee('Удалить всё рабочее расписание')
            ->assertSee('B2B-встречи')
            ->assertSee('Длительность вводной B2B-встречи (минуты)')
            ->assertSee('Используется только для B2B-встреч. Длительность обычной консультации задаётся в самой услуге.')
            ->assertSee('После результатов теста')
            ->assertSee('Консультация после результатов теста')
            ->assertSee('Эта услуга предлагается клиенту после завершения теста.')
            ->assertDontSee('защищённое подключение')
            ->assertSee('Адрес приёма по умолчанию')
            ->assertSee('Напоминания о записи')
            ->assertSee('Клиенту')
            ->assertSee('Себе / специалисту')
            ->assertSee('Добавить напоминание')
            ->assertSee('задним числом не отправляется');
    }

    public function test_standard_create_actions_use_save_copy(): void
    {
        [, $admin] = $this->fixture();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::actingAs($admin)->test(CreateBroadcastCampaign::class);
        $page = $component->instance();
        $method = new \ReflectionMethod($page, 'getFormActions');
        $method->setAccessible(true);
        $actions = collect($method->invoke($page))->keyBy(fn ($action): string => $action->getName());

        self::assertSame('Сохранить', $actions['create']->getLabel());
        self::assertSame('Сохранить и создать ещё', $actions['createAnother']->getLabel());
        self::assertSame('Отмена', $actions['cancel']->getLabel());
    }

    public function test_feedback_rule_controls_use_full_width_without_label_overflow(): void
    {
        [$organization, $admin] = $this->fixture();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::actingAs($admin)
            ->test(FeedbackConfiguration::class)
            ->assertSuccessful()
            ->assertSee('Требовать текст для низкой оценки')
            ->assertSee('Будем благодарны за ваш положительный отзыв.')
            ->assertSee('Фраза после положительной оценки (RU)')
            ->assertSee('We would be grateful for your positive review.')
            ->assertSee('Фраза после высокой оценки редактируется выше отдельно для RU и EN');

        self::assertSame('full', $component->instance()->getSchemaComponent('form.positive_threshold')->getColumnSpan('default'));
        self::assertSame('full', $component->instance()->getSchemaComponent('form.low_score_feedback_required')->getColumnSpan('default'));
    }

    public function test_feedback_editor_does_not_present_inactive_historical_themes(): void
    {
        [$organization, $admin] = $this->fixture();
        $theme = new FeedbackTheme;
        $theme->forceFill([
            'organization_id' => $organization->getKey(),
            'name' => 'Архивная тема',
            'is_active' => false,
            'sort_order' => 1,
        ])->save();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::actingAs($admin)
            ->test(FeedbackConfiguration::class)
            ->assertSuccessful();
        $data = $component->instance()->data;

        self::assertIsArray($data);
        self::assertFalse(collect($data['feedback_themes'] ?? [])->contains('name', 'Архивная тема'));
    }

    public function test_history_table_uses_human_columns_and_hides_technical_rule_keys(): void
    {
        [$organization, $admin, $client, $specialist, $service] = $this->fixture(includePeople: true);
        $booking = Booking::factory()
            ->forOrganization($organization)
            ->forClient($client)
            ->forSpecialist($specialist)
            ->forService($service)
            ->create([
                'status' => BookingStatus::Confirmed->value,
                'visit_format' => VisitFormat::Office->value,
                'starts_at' => CarbonImmutable::now()->addDays(2),
                'ends_at' => CarbonImmutable::now()->addDays(2)->addHour(),
                'blocking_ends_at' => CarbonImmutable::now()->addDays(2)->addHour(),
            ]);
        $event = app(RecordScenarioEvent::class)->bookingConfirmed($booking, 'history-test', CarbonImmutable::now());
        app(AppointmentReminderScheduler::class)->schedule($booking, $event);
        $action = ScenarioAction::query()->where('booking_id', $booking->getKey())->where('recipient_type', 'client')->firstOrFail();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(ListScenarioActions::class)
            ->assertTableColumnExists('activity_at')
            ->assertTableColumnExists('message_summary')
            ->assertTableColumnExists('recipient_summary')
            ->assertTableColumnExists('status_summary')
            ->assertTableColumnDoesNotExist('rule_key')
            ->assertSee('Напоминание о визите')
            ->assertSee('Запланировано')
            ->assertDontSee('appointment-reminder');
        $history = Livewire::actingAs($admin)->test(ListScenarioActions::class)->assertSuccessful();
        $historyView = $history->instance()->getTable()->getAction('view');
        self::assertNotNull($historyView);
        self::assertSame(Heroicon::OutlinedEye, $historyView->getIcon());
    }

    public function test_templates_are_newest_first_with_preview_and_compact_actions(): void
    {
        [$organization, $admin] = $this->fixture();
        $older = NotificationTemplate::factory()->forOrganization($organization)->create([
            'name' => 'Старое сообщение',
            'locale' => 'ru',
        ]);
        NotificationTemplateVersion::factory()->forTemplate($older)->create(['body' => 'Старый текст']);
        $newer = NotificationTemplate::factory()->forOrganization($organization)->create([
            'name' => 'Новое сообщение',
            'locale' => 'ru',
        ]);
        NotificationTemplateVersion::factory()->forTemplate($newer)->create(['body' => '<p><strong>Новый</strong> текст</p>']);
        $timestamp = CarbonImmutable::create(2026, 9, 1, 10, 0, 0, 'UTC');
        DB::table('notification_templates')->where('id', $older->getKey())->update(['created_at' => $timestamp, 'updated_at' => $timestamp]);
        DB::table('notification_templates')->where('id', $newer->getKey())->update(['created_at' => $timestamp, 'updated_at' => $timestamp]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::actingAs($admin)->test(ListNotificationTemplates::class);

        self::assertSame([$newer->getKey(), $older->getKey()], $component->instance()->getTableRecords()->pluck('id')->all());
        $component
            ->assertSee('Новый текст')
            ->assertSee('Предпросмотр')
            ->assertSee('Для чего');
        self::assertStringNotContainsString('<p><strong>Новый</strong> текст</p>', $component->html());
        $view = $component->instance()->getTable()->getAction('view');
        $edit = $component->instance()->getTable()->getAction('edit');
        self::assertNotNull($view);
        self::assertNotNull($edit);
        self::assertSame(Heroicon::OutlinedEye, $view->getIcon());
        self::assertSame(Heroicon::OutlinedPencil, $edit->getIcon());
    }

    public function test_legacy_broadcast_templates_are_not_shown_as_reusable_messages(): void
    {
        [$organization, $admin] = $this->fixture();
        $internal = NotificationTemplate::factory()->forOrganization($organization)->create([
            'template_key' => 'broadcast-campaign-legacy',
            'name' => 'Одноразовая рассылка',
        ]);
        NotificationTemplateVersion::factory()->forTemplate($internal)->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::actingAs($admin)->test(ListNotificationTemplates::class)->assertSuccessful();

        self::assertNotContains($internal->getKey(), $component->instance()->getTableRecords()->pluck('id')->all());
        $component->assertDontSee('Одноразовая рассылка');
    }

    /** @return array{Organization, User, Client|null, Specialist|null, Service|null} */
    private function fixture(bool $includePeople = false): array
    {
        $organization = Organization::factory()->create(['timezone' => 'UTC']);
        $admin = User::factory()->forOrganization($organization)->create();
        app(OrganizationContext::class)->set($organization);

        if (! $includePeople) {
            return [$organization, $admin, null, null, null];
        }

        OrganizationFeatureFlag::factory()->forOrganization($organization)->create([
            'feature_key' => OrganizationFeature::ClientRecords->value,
            'enabled' => true,
        ]);

        $client = Client::factory()->forOrganization($organization)->create([
            'full_name' => 'Aikhana',
            'language' => 'ru',
            'timezone' => 'UTC',
        ]);
        ClientChannelIdentity::factory()->forClient($client)->create([
            'channel' => 'telegram',
            'external_id' => 'client-'.$client->getKey(),
            'verification_status' => ChannelIdentityStatus::Verified->value,
            'verification_method' => 'test',
            'verified_at' => now(),
        ]);
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create(['name' => 'Евгений Чуклов']);
        OrganizationChannelIdentity::factory()->forUser($staff)->verified()->create(['external_id' => 'staff-'.$staff->getKey()]);
        $specialist = Specialist::factory()->forOrganization($organization)->create([
            'display_name' => 'Евгений Чуклов',
            'staff_user_id' => $staff->getKey(),
        ]);
        $service = Service::factory()->forOrganization($organization)->create(['name' => 'Массаж тела']);

        return [$organization, $admin, $client, $specialist, $service];
    }
}
