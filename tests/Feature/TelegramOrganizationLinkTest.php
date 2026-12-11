<?php

namespace Tests\Feature;

use App\Filament\Auth\EditProfile;
use App\Filament\Resources\Specialists\Pages\CreateSpecialist as CreateSpecialistPage;
use App\Filament\Resources\Specialists\Pages\EditSpecialist;
use App\Filament\Resources\Specialists\Pages\ViewSpecialist;
use App\Models\User;
use App\Modules\Identity\Application\ConnectTelegramOrganizationIdentity;
use App\Modules\Identity\Application\InitiateTelegramOrganizationLink;
use App\Modules\Identity\Application\InvalidTelegramLinkToken;
use App\Modules\Identity\Application\VerifiedChannelIdentity;
use App\Modules\Identity\Domain\Enums\ChannelIdentityStatus;
use App\Modules\Identity\Domain\Models\OrganizationChannelIdentity;
use App\Modules\Identity\Domain\Models\OrganizationChannelLinkToken;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationRole;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\Models\OrganizationMembership;
use App\Modules\Specialists\Application\CreateSpecialist;
use App\Modules\Specialists\Domain\Models\Specialist;
use App\Modules\Specialists\Domain\ValueObjects\SpecialistNotificationSettings;
use App\Support\SupportedLocale;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\TestCase;

final class TelegramOrganizationLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('ru');
    }

    protected function tearDown(): void
    {
        app()->setLocale('ru');

        parent::tearDown();
    }

    public function test_employee_profile_saves_the_selected_crm_locale_for_the_current_session(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        $this->setOrganization($organization);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app()->setLocale('ru');

        $profile = Livewire::actingAs($admin)->test(EditProfile::class);
        self::assertSame('Язык CRM', $profile->instance()->getSchemaComponent('form.crm_locale')->getLabel());

        $profile
            ->fillForm([
                'name' => $admin->name,
                'email' => $admin->email,
                'crm_locale' => 'en',
            ])
            ->call('save')
            ->assertHasNoErrors();

        self::assertSame('en', session()->get(SupportedLocale::AdminSessionKey));
        self::assertSame('en', app()->getLocale());

        $englishProfile = Livewire::actingAs($admin)->test(EditProfile::class);
        self::assertSame('CRM language', $englishProfile->instance()->getSchemaComponent('form.crm_locale')->getLabel());
    }

    public function test_employee_profile_without_specialist_can_connect_reconnect_telegram_and_save_notifications(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        $this->setOrganization($organization);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $profile = Livewire::actingAs($admin)->test(EditProfile::class)
            ->assertActionVisible('telegramConnection')
            ->assertDontSee('Не подключён')
            ->assertDontSee('Подключён');

        $profile
            ->fillForm([
                'name' => $admin->name,
                'email' => $admin->email,
                'notifications_enabled' => false,
            ])
            ->call('save')
            ->assertHasNoErrors();

        self::assertFalse(OrganizationMembership::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $admin->getKey())
            ->sole()
            ->notifications_enabled);

        $firstLink = '';
        $profile
            ->mountAction('telegramConnection')
            ->assertActionDataSet(function (array $data) use (&$firstLink): bool {
                $firstLink = (string) ($data['link'] ?? '');

                return str_starts_with($firstLink, 'https://t.me/chuklov_test_bot?start=staff_');
            });
        app(ConnectTelegramOrganizationIdentity::class)->handle(
            $this->tokenFromUrl($firstLink),
            new VerifiedChannelIdentity('telegram', 'profile-first-id', $admin->name, 'ru'),
        );
        $profile->unmountAction()->call('$refresh')
            ->assertActionVisible('telegramConnection')
            ->assertDontSee('Подключён')
            ->assertSee('Перепривязать Telegram');

        $secondLink = '';
        $profile
            ->mountAction('telegramConnection')
            ->assertActionDataSet(function (array $data) use (&$secondLink): bool {
                $secondLink = (string) ($data['link'] ?? '');

                return str_starts_with($secondLink, 'https://t.me/chuklov_test_bot?start=staff_');
            });
        app(ConnectTelegramOrganizationIdentity::class)->handle(
            $this->tokenFromUrl($secondLink),
            new VerifiedChannelIdentity('telegram', 'profile-second-id', $admin->name, 'ru'),
        );

        self::assertSame('profile-second-id', OrganizationChannelIdentity::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $admin->getKey())
            ->sole()
            ->external_id);
    }

    public function test_staff_connection_requires_one_time_verified_link_and_rejects_reuse(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        config()->set('tenancy.default_organization_id', $organization->getKey());
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        app(OrganizationContext::class)->set($organization);

        $url = app(InitiateTelegramOrganizationLink::class)->handle($admin, $staff->getKey());
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $start = (string) ($query['start'] ?? '');
        self::assertStringStartsWith('staff_', $start);
        $token = substr($start, strlen('staff_'));
        $link = OrganizationChannelLinkToken::query()->sole();
        self::assertNotSame($token, $link->token_hash);
        self::assertSame(hash('sha256', $token), $link->token_hash);

        app(ConnectTelegramOrganizationIdentity::class)->handle(
            $token,
            new VerifiedChannelIdentity('telegram', '100200300', 'Иван Сотрудник', 'ru'),
        );

        $identity = OrganizationChannelIdentity::query()->sole();
        self::assertSame($staff->getKey(), $identity->user_id);
        self::assertSame(ChannelIdentityStatus::Verified, $identity->verification_status);
        self::assertSame('telegram_crm_link', $identity->verification_method);
        self::assertNull($identity->external_username);
        self::assertNotNull($link->fresh()->consumed_at);
        self::assertSame(1, DB::table('audit_events')
            ->where('action', 'organization.channel_identity.verified')
            ->where('organization_id', $organization->getKey())
            ->count());

        $this->expectException(InvalidTelegramLinkToken::class);
        app(ConnectTelegramOrganizationIdentity::class)->handle(
            $token,
            new VerifiedChannelIdentity('telegram', '100200300', 'Иван Сотрудник', 'ru'),
        );
    }

    public function test_staff_start_route_connects_identity_once_without_client_link_fallback(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        config()->set('tenancy.default_organization_id', $organization->getKey());
        $this->setOrganization($organization);

        $token = $this->tokenFromUrl(app(InitiateTelegramOrganizationLink::class)->handle($admin, $staff->getKey()));
        config()->set('nutgram.token', FakeNutgram::TOKEN);
        app()->forgetInstance(Nutgram::class);
        $bot = app(Nutgram::class);
        $bot->setCommonUser(TelegramUser::make(
            id: 100200300,
            is_bot: false,
            first_name: 'Иван',
            username: 'ivan_staff',
            language_code: 'ru',
        ));

        $bot->hearText('/start staff_'.$token)->reply();
        $bot->assertReply('sendMessage', ['text' => 'Telegram подключён к уведомлениям CRM.'], 0);

        self::assertCount(1, $bot->getRequestHistory());
        self::assertSame($staff->getKey(), OrganizationChannelIdentity::query()->sole()->user_id);
        self::assertSame('ivan_staff', OrganizationChannelIdentity::query()->sole()->external_username);
        self::assertNotNull(OrganizationChannelLinkToken::query()->sole()->consumed_at);

        $bot->hearText('/start staff_'.$token)->reply();
        $bot->assertReply('sendMessage', ['text' => 'Ссылка недействительна или уже использована.'], 0);
        self::assertSame(1, DB::table('audit_events')->where('action', 'organization.channel_identity.verified')->count());

        $alreadyConnectedToken = $this->tokenFromUrl(
            app(InitiateTelegramOrganizationLink::class)->handle($admin, $staff->getKey()),
        );
        $bot->hearText('/start staff_'.$alreadyConnectedToken)->reply();
        $bot->assertReply('sendMessage', ['text' => 'Telegram уже подключён.'], 0);
    }

    public function test_staff_start_shows_safe_expiry_conflict_and_inactive_membership_messages(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        $firstStaff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        $secondStaff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        $inactiveStaff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        config()->set('tenancy.default_organization_id', $organization->getKey());
        $this->setOrganization($organization);

        $expiredToken = $this->tokenFromUrl(
            app(InitiateTelegramOrganizationLink::class)->handle($admin, $firstStaff->getKey()),
        );
        OrganizationChannelLinkToken::query()->sole()->forceFill(['expires_at' => now()->subSecond()])->save();
        $expiredBot = $this->fakeTelegramBot(900001);
        $expiredBot->hearText('/start staff_'.$expiredToken)->reply();
        $expiredBot->assertReply('sendMessage', ['text' => 'Ссылка устарела. Создайте новую в CRM.'], 0);
        self::assertNull(OrganizationChannelLinkToken::query()->sole()->consumed_at);

        $validToken = $this->tokenFromUrl(
            app(InitiateTelegramOrganizationLink::class)->handle($admin, $firstStaff->getKey()),
        );
        app(ConnectTelegramOrganizationIdentity::class)->handle(
            $validToken,
            new VerifiedChannelIdentity('telegram', '700700', 'Первый сотрудник', 'ru', username: 'first_staff'),
        );

        $conflictToken = $this->tokenFromUrl(
            app(InitiateTelegramOrganizationLink::class)->handle($admin, $secondStaff->getKey()),
        );
        $conflictBot = $this->fakeTelegramBot(700700);
        $conflictBot->hearText('/start staff_'.$conflictToken)->reply();
        $conflictBot->assertReply('sendMessage', [
            'text' => 'Этот Telegram уже связан с другим аккаунтом CRM. Обратитесь к администратору.',
        ], 0);

        $inactiveToken = $this->tokenFromUrl(
            app(InitiateTelegramOrganizationLink::class)->handle($admin, $inactiveStaff->getKey()),
        );
        OrganizationMembership::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $inactiveStaff->getKey())
            ->update(['is_active' => false]);
        $inactiveBot = $this->fakeTelegramBot(900002);
        $inactiveBot->hearText('/start staff_'.$inactiveToken)->reply();
        $inactiveBot->assertReply('sendMessage', [
            'text' => 'Подключение сейчас недоступно. Обратитесь к администратору.',
        ], 0);
    }

    public function test_specialist_card_shows_verified_username_without_primary_telegram_id(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        $this->setOrganization($organization);
        $specialist = Specialist::factory()->forOrganization($organization)->create();
        $specialist->forceFill(['staff_user_id' => $staff->getKey()])->save();
        $identity = OrganizationChannelIdentity::factory()->forUser($staff)->verified()->create([
            'external_id' => '987654321',
            'external_username' => 'ivan_staff',
        ]);
        self::assertSame('ivan_staff', $identity->fresh()->external_username);
        self::assertSame('ivan_staff', $specialist->fresh()->telegramNotificationIdentity?->external_username);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $detail = Livewire::actingAs($admin)
            ->test(ViewSpecialist::class, ['record' => $specialist->getKey()])
            ->assertSuccessful();
        $detail
            ->assertSee('@ivan_staff')
            ->assertSee('Подключён')
            ->assertDontSee('987654321')
            ->assertDontSee('Telegram ID специалиста');
        self::assertStringContainsString('https://t.me/ivan_staff', $detail->html());

        $identity->forceFill(['external_username' => null])->save();
        Livewire::actingAs($admin)
            ->test(ViewSpecialist::class, ['record' => $specialist->getKey()])
            ->assertSee('Подключён')
            ->assertDontSee('@ivan_staff');

        $identity->forceFill(['verification_status' => ChannelIdentityStatus::Revoked])->save();
        Livewire::actingAs($admin)
            ->test(ViewSpecialist::class, ['record' => $specialist->getKey()])
            ->assertSee('Не подключён')
            ->assertDontSee('@ivan_staff')
            ->assertDontSee('987654321');
    }

    public function test_same_telegram_identity_cannot_be_linked_to_another_staff_member(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization, OrganizationRole::Administrator)->create();
        $firstStaff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        $secondStaff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        config()->set('tenancy.default_organization_id', $organization->getKey());
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        app(OrganizationContext::class)->set($organization);

        $firstUrl = app(InitiateTelegramOrganizationLink::class)->handle($admin, $firstStaff->getKey());
        $firstToken = $this->tokenFromUrl($firstUrl);
        app(ConnectTelegramOrganizationIdentity::class)->handle(
            $firstToken,
            new VerifiedChannelIdentity('telegram', '400500600', 'Первый сотрудник', 'ru'),
        );

        $secondUrl = app(InitiateTelegramOrganizationLink::class)->handle($admin, $secondStaff->getKey());
        $this->expectException(AuthorizationException::class);
        app(ConnectTelegramOrganizationIdentity::class)->handle(
            $this->tokenFromUrl($secondUrl),
            new VerifiedChannelIdentity('telegram', '400500600', 'Первый сотрудник', 'ru'),
        );

        self::assertSame($firstStaff->getKey(), OrganizationChannelIdentity::query()->sole()->user_id);
    }

    public function test_specialist_configuration_cannot_accept_an_arbitrary_telegram_id(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization)->create();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        app(OrganizationContext::class)->set($organization);

        $this->expectException(ValidationException::class);
        app(CreateSpecialist::class)->handle(
            actor: $admin,
            displayName: 'Неподтверждённый специалист',
            staffUserId: $staff->getKey(),
            notificationSettings: SpecialistNotificationSettings::from('123456789', true),
        );
    }

    public function test_specialist_creation_generates_a_staff_connection_link_for_the_selected_employee(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization)->create();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        $this->setOrganization($organization);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(CreateSpecialistPage::class)
            ->fillForm([
                'display_name' => 'Новый специалист',
                'timezone' => 'UTC',
                'viewer_timezone' => null,
                'staff_user_id' => $staff->getKey(),
                'is_active' => true,
                'notifications_enabled' => true,
            ])
            ->call('create')
            ->assertHasNoErrors();

        $specialist = Specialist::query()->sole();
        $linkToken = OrganizationChannelLinkToken::query()->sole();
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();
        $notifications = $mailbox->pull();

        self::assertSame($staff->getKey(), $specialist->staff_user_id);
        self::assertSame($staff->getKey(), $linkToken->user_id);
        self::assertIsArray($notifications);
        self::assertCount(1, $notifications);
        self::assertStringContainsString('Ссылка для привязки Telegram', (string) ($notifications[0]['body'] ?? ''));
        self::assertStringStartsWith('https://t.me/chuklov_test_bot?start=staff_', (string) ($notifications[0]['actions'][0]['url'] ?? ''));
    }

    public function test_specialist_creation_does_not_rebind_an_existing_staff_telegram_identity(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization)->create();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        $this->setOrganization($organization);
        $this->connectStaffTelegram($admin, $staff, 'existing-telegram-id');
        $tokenCount = OrganizationChannelLinkToken::query()->count();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(CreateSpecialistPage::class)
            ->fillForm([
                'display_name' => 'Подключённый специалист',
                'timezone' => 'UTC',
                'viewer_timezone' => null,
                'staff_user_id' => $staff->getKey(),
                'is_active' => true,
                'notifications_enabled' => true,
            ])
            ->call('create')
            ->assertHasNoErrors();

        self::assertSame('existing-telegram-id', OrganizationChannelIdentity::query()->sole()->external_id);
        self::assertSame($tokenCount, OrganizationChannelLinkToken::query()->count());
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();
        $notifications = $mailbox->pull();

        self::assertCount(1, $notifications);
        self::assertStringContainsString('уже подключён', (string) ($notifications[0]['body'] ?? ''));
    }

    public function test_specialist_card_can_generate_a_copyable_connection_link_for_an_unconnected_employee(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization)->create();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        $this->setOrganization($organization);
        $specialist = app(CreateSpecialist::class)->handle(
            actor: $admin,
            displayName: 'Карточка специалиста',
            staffUserId: $staff->getKey(),
        );
        OrganizationChannelIdentity::factory()->forUser($staff)->create([
            'external_id' => '1122334455',
        ]);
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(ViewSpecialist::class, ['record' => $specialist->getKey()])
            ->assertActionVisible('createTelegramLink')
            ->assertSee('Доступен')
            ->assertSee('Да')
            ->assertSee('Часовой пояс специалиста')
            ->assertSee('Часовой пояс CRM')
            ->assertSee('Email сотрудника')
            ->assertSee('Telegram')
            ->assertSee('Не подключён')
            ->assertDontSee('1122334455')
            ->assertSee('Рабочих интервалов')
            ->assertSee('Назначенных услуг')
            ->assertSee('Всего записей')
            ->mountAction('createTelegramLink')
            ->assertActionDataSet(fn (array $data): bool => str_starts_with((string) ($data['link'] ?? ''), 'https://t.me/chuklov_test_bot?start=staff_'));

        self::assertSame($staff->getKey(), OrganizationChannelLinkToken::query()->latest('id')->sole()->user_id);
    }

    public function test_specialist_edit_page_contains_the_telegram_connection_action_without_legacy_read_only_fields(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization)->create();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        $this->setOrganization($organization);
        $specialist = app(CreateSpecialist::class)->handle(
            actor: $admin,
            displayName: 'Редактирование Telegram',
            staffUserId: $staff->getKey(),
        );
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $edit = Livewire::actingAs($admin)
            ->test(EditSpecialist::class, ['record' => $specialist->getKey()])
            ->assertActionVisible('createTelegramLink')
            ->assertSee('Подключить Telegram')
            ->assertSee('Аккаунт CRM')
            ->assertSee('Внутренний аккаунт CRM для служебной работы. Его контакты не становятся публичными.')
            ->assertDontSee('Привязка Telegram сотрудника')
            ->assertDontSee('Подтверждённый Telegram ID')
            ->mountAction('createTelegramLink')
            ->assertActionDataSet(fn (array $data): bool => str_starts_with((string) ($data['link'] ?? ''), 'https://t.me/chuklov_test_bot?start=staff_'));

        self::assertSame($staff->getKey(), OrganizationChannelLinkToken::query()->latest('id')->sole()->user_id);
    }

    public function test_specialist_card_can_rebind_a_staff_telegram_identity_after_new_link_confirmation(): void
    {
        $organization = Organization::factory()->create();
        $admin = User::factory()->forOrganization($organization)->create();
        $staff = User::factory()->forOrganization($organization, OrganizationRole::Staff)->create();
        $this->setOrganization($organization);
        $specialist = app(CreateSpecialist::class)->handle(
            actor: $admin,
            displayName: 'Перепривязка Telegram',
            staffUserId: $staff->getKey(),
        );
        $this->connectStaffTelegram($admin, $staff, 'old-telegram-id');
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $generatedLink = '';

        Livewire::actingAs($admin)
            ->test(ViewSpecialist::class, ['record' => $specialist->getKey()])
            ->assertActionVisible('createTelegramLink')
            ->mountAction('createTelegramLink')
            ->assertActionDataSet(function (array $data) use (&$generatedLink): bool {
                $generatedLink = (string) ($data['link'] ?? '');

                return str_starts_with($generatedLink, 'https://t.me/chuklov_test_bot?start=staff_');
            });

        $token = OrganizationChannelLinkToken::query()->latest('id')->firstOrFail();
        $newToken = $this->tokenFromUrl($generatedLink);

        app(ConnectTelegramOrganizationIdentity::class)->handle(
            $newToken,
            new VerifiedChannelIdentity('telegram', 'new-telegram-id', $staff->name, 'ru'),
        );

        $identity = OrganizationChannelIdentity::query()->sole();
        self::assertSame('new-telegram-id', $identity->external_id);
        self::assertSame(1, OrganizationChannelIdentity::query()->count());
        self::assertSame(1, DB::table('audit_events')
            ->where('organization_id', $organization->getKey())
            ->where('action', 'organization.channel_identity.rebound')
            ->count());
        self::assertNotNull($token->fresh()->consumed_at);
    }

    private function tokenFromUrl(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $start = (string) ($query['start'] ?? '');

        return substr($start, strlen('staff_'));
    }

    private function connectStaffTelegram(User $admin, User $staff, string $externalId): void
    {
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');
        $url = app(InitiateTelegramOrganizationLink::class)->handle($admin, $staff->getKey());
        $token = $this->tokenFromUrl($url);

        app(ConnectTelegramOrganizationIdentity::class)->handle(
            $token,
            new VerifiedChannelIdentity('telegram', $externalId, $staff->name, 'ru'),
        );
    }

    private function setOrganization(Organization $organization): void
    {
        config()->set('tenancy.default_organization_id', $organization->getKey());
        app(OrganizationContext::class)->set($organization);
    }

    private function fakeTelegramBot(int $id): Nutgram
    {
        config()->set('nutgram.token', FakeNutgram::TOKEN);
        app()->forgetInstance(Nutgram::class);
        $bot = app(Nutgram::class);
        $bot->setCommonUser(TelegramUser::make(
            id: $id,
            is_bot: false,
            first_name: 'Сотрудник',
            username: 'staff_'.$id,
            language_code: 'ru',
        ));

        return $bot;
    }
}
