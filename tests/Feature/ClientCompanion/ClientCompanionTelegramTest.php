<?php

namespace Tests\Feature\ClientCompanion;

use App\Modules\ClientCompanion\Application\Actions\AcceptCompanionMessage;
use App\Modules\ClientCompanion\Domain\Enums\CompanionFailureCode;
use App\Modules\ClientCompanion\Domain\Enums\CompanionTurnAttemptStatus;
use App\Modules\ClientCompanion\Domain\Enums\CompanionTurnStatus;
use App\Modules\ClientCompanion\Domain\Models\CompanionTurn;
use App\Modules\ClientCompanion\Domain\Models\CompanionTurnAttempt;
use App\Modules\Conversations\Application\RecordCompanionMessage;
use App\Modules\Conversations\Domain\Enums\ConversationAuthorType;
use App\Modules\Conversations\Domain\Enums\ConversationDirection;
use App\Modules\Conversations\Domain\Models\Conversation;
use App\Modules\Conversations\Domain\Models\ConversationMessage;
use App\Modules\Identity\Domain\Enums\ChannelIdentityStatus;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Identity\Domain\Models\ClientChannelIdentity;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Models\Organization;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\TestCase;

final class ClientCompanionTelegramTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::factory()->create();
        $this->client = Client::factory()->forOrganization($this->organization)->create();
        config()->set('tenancy.default_organization_id', $this->organization->getKey());
        Queue::fake();
    }

    public function test_verified_private_text_goes_directly_to_one_companion_conversation_without_a_button(): void
    {
        $this->verifyTelegram('810001');
        $bot = $this->fakeBot(810001, ChatType::PRIVATE, 910001);

        $bot->hearMessage(['message_id' => 101, 'text' => 'Привет'])->reply();
        Carbon::setTestNow(now()->addSeconds(2));
        $bot->hearMessage(['message_id' => 102, 'text' => 'После массажа шея тянет'])->reply();
        Carbon::setTestNow();

        self::assertSame(1, Conversation::query()->where('client_id', $this->client->getKey())->count());
        self::assertSame(2, CompanionTurn::query()->where('client_id', $this->client->getKey())->count());
        self::assertSame(2, ConversationMessage::query()->where('client_id', $this->client->getKey())->count());
        $bot->assertCalled('sendMessage', 0);
    }

    public function test_verified_private_text_refreshes_a_telegram_username_without_replacing_the_identity(): void
    {
        $this->verifyTelegram('810004');
        $bot = $this->fakeBot(810004, ChatType::PRIVATE, 910004, 'known_client');

        $bot->hearMessage(['message_id' => 401, 'text' => 'Проверка профиля'])->reply();

        self::assertSame('known_client', ClientChannelIdentity::query()->sole()->external_username);
    }

    public function test_unverified_private_text_uses_the_safe_link_path_and_never_creates_ai_state(): void
    {
        $bot = $this->fakeBot(810002, ChatType::PRIVATE, 910002);

        $bot->hearMessage(['message_id' => 201, 'text' => 'Расскажите про боль'])->reply();

        self::assertSame(0, CompanionTurn::query()->count());
        $bot->assertCalled('sendMessage');
        $history = array_values($bot->getRequestHistory());
        $body = json_decode((string) array_values($history[0])[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('подключите Telegram', (string) ($body['text'] ?? ''));
    }

    public function test_commands_are_not_forwarded_and_group_or_channel_text_is_ignored(): void
    {
        $this->verifyTelegram('810003');
        $bot = $this->fakeBot(810003, ChatType::PRIVATE, 910003, 'start_client');

        $bot->hearText('/help')->reply();
        $bot->hearText('/start')->reply();
        self::assertSame(0, CompanionTurn::query()->count());
        self::assertSame('start_client', ClientChannelIdentity::query()->sole()->external_username);

        $groupBot = $this->fakeBot(810003, ChatType::GROUP, -910003);
        $groupBot->hearMessage(['message_id' => 301, 'text' => 'Сообщение из группы'])->reply();
        $channelBot = $this->fakeBot(810003, ChatType::CHANNEL, -910004);
        $channelBot->hearMessage(['message_id' => 302, 'text' => 'Сообщение из канала'])->reply();

        self::assertSame(0, CompanionTurn::query()->count());
    }

    public function test_companion_callbacks_are_registered_for_all_safe_actions(): void
    {
        $bot = $this->fakeBot(810005, ChatType::PRIVATE, 910005);

        foreach ([
            'cc:feedback:helpful:1',
            'cc:feedback:not_helpful:1',
            'cc:human:1',
            'cc:retry:1',
            'cc:reinspect:1',
        ] as $callbackData) {
            $bot->hearCallbackQueryData($callbackData)->reply();
            $bot->assertCalled('answerCallbackQuery');
        }
    }

    public function test_retry_callback_uses_verified_identity_and_replay_creates_one_new_attempt(): void
    {
        $this->verifyTelegram('810006');
        app(OrganizationContext::class)->set($this->organization);
        $turn = app(AcceptCompanionMessage::class)->handle(
            client: $this->client,
            channel: 'telegram',
            body: 'Повторить исходное сообщение',
            idempotencyKey: null,
            originExternalId: 'retry-callback-message',
            transportChatId: '910006',
            locale: 'ru',
        );
        $conversation = Conversation::query()->findOrFail($turn->conversation_id);
        $failure = app(RecordCompanionMessage::class)->handle(
            organizationId: $this->organization->getKey(),
            client: $this->client,
            conversation: $conversation,
            channel: 'telegram',
            direction: ConversationDirection::Outbound,
            authorType: ConversationAuthorType::Ai,
            body: 'Не получилось подготовить ответ.',
            contextEpoch: $turn->context_epoch,
            metadata: ['message_type' => 'terminal_failure', 'locale' => 'ru', 'transport' => 'telegram', 'safe_actions' => 'retry_failed_turn,request_human'],
        );
        $turn->update([
            'status' => CompanionTurnStatus::Failed,
            'failure_code' => CompanionFailureCode::ProviderUnavailable,
            'outbound_message_id' => $failure->getKey(),
            'failed_at' => now(),
        ]);
        CompanionTurnAttempt::query()->create([
            'organization_id' => $this->organization->getKey(),
            'turn_id' => $turn->getKey(),
            'attempt_number' => 1,
            'execution_key' => 'retry-callback-attempt',
            'status' => CompanionTurnAttemptStatus::Failed,
            'failure_code' => CompanionFailureCode::ProviderUnavailable,
            'output_message_id' => $failure->getKey(),
            'completed_at' => now(),
        ]);

        $bot = $this->fakeBot(810006, ChatType::PRIVATE, 910006);
        $callback = 'cc:retry:'.$failure->getKey();
        $bot->hearCallbackQueryData($callback)->reply();
        $bot->assertReply('answerCallbackQuery', ['text' => 'Повторяю запрос…'], 1);
        $bot->hearCallbackQueryData($callback)->reply();
        $bot->assertReply('answerCallbackQuery', ['text' => 'Запрос уже обрабатывается.'], 4);

        self::assertSame(CompanionTurnStatus::Pending, $turn->fresh()->status);
        self::assertSame(2, CompanionTurnAttempt::query()->where('turn_id', $turn->getKey())->count());
        self::assertSame(1, ConversationMessage::query()
            ->where('conversation_id', $turn->conversation_id)
            ->where('author_type', ConversationAuthorType::Client)
            ->count());
    }

    private function verifyTelegram(string $externalId): void
    {
        ClientChannelIdentity::factory()->forClient($this->client)->create([
            'channel' => 'telegram',
            'external_id' => $externalId,
            'verification_status' => ChannelIdentityStatus::Verified->value,
            'verified_at' => now(),
        ]);
    }

    private function fakeBot(int $userId, ChatType $chatType, int $chatId, ?string $username = null): Nutgram
    {
        config()->set('nutgram.token', FakeNutgram::TOKEN);
        app()->forgetInstance(Nutgram::class);
        $bot = app(Nutgram::class);
        $bot->setCommonUser(User::make(
            id: $userId,
            is_bot: false,
            first_name: 'Client',
            username: $username,
            language_code: 'ru',
        ));
        $bot->setCommonChat(Chat::fromArray([
            'id' => $chatId,
            'type' => $chatType->value,
        ]));

        return $bot;
    }
}
