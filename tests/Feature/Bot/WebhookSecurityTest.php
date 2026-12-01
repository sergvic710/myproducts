<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use DefStudio\Telegraph\Facades\Telegraph;
use DefStudio\Telegraph\Models\TelegraphBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WebhookSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-token';

    private const OWNER = 424242;

    private const STRANGER = 999001;

    protected function setUp(): void
    {
        parent::setUp();

        Telegraph::fake();
        $bot = TelegraphBot::create(['token' => self::TOKEN, 'name' => 'test']);
        $bot->chats()->create(['chat_id' => (string) self::OWNER, 'name' => 'owner']);
    }

    public function test_without_settings_everything_passes_as_before(): void
    {
        $this->start(self::STRANGER)->assertNoContent();

        Telegraph::assertSent('Hello', exact: false);
    }

    public function test_a_wrong_or_missing_secret_is_refused(): void
    {
        config(['telegraph.webhook.secret_token' => 'right-secret']);

        $this->start(self::OWNER)->assertForbidden();
        $this->start(self::OWNER, 'wrong-secret')->assertForbidden();

        Telegraph::assertNothingSent();
    }

    public function test_the_right_secret_passes(): void
    {
        config(['telegraph.webhook.secret_token' => 'right-secret']);

        $this->start(self::OWNER, 'right-secret')->assertNoContent();

        Telegraph::assertSent('Hello', exact: false);
    }

    public function test_a_chat_not_on_the_list_is_dropped_quietly(): void
    {
        config(['telegraph.security.allowed_chats' => [(string) self::OWNER]]);

        // 204, not an error: Telegram would otherwise keep retrying it.
        $this->start(self::STRANGER)->assertNoContent();

        Telegraph::assertNothingSent();
        $this->assertDatabaseMissing('telegraph_chats', ['chat_id' => (string) self::STRANGER]);
    }

    public function test_a_chat_on_the_list_is_answered(): void
    {
        config(['telegraph.security.allowed_chats' => [(string) self::OWNER]]);

        $this->start(self::OWNER)->assertNoContent();

        Telegraph::assertSent('Hello', exact: false);
    }

    public function test_a_button_tap_is_checked_by_the_chat_it_came_from(): void
    {
        config(['telegraph.security.allowed_chats' => [(string) self::OWNER]]);

        $this->postJson('/telegraph/'.self::TOKEN.'/webhook', [
            'update_id' => 2,
            'callback_query' => [
                'id' => 'cb1',
                'from' => ['id' => self::STRANGER, 'is_bot' => false, 'first_name' => 'X'],
                'message' => [
                    'message_id' => 5,
                    'chat' => ['id' => self::STRANGER, 'type' => 'private'],
                    'date' => now()->timestamp,
                    'text' => 'list',
                ],
                'data' => 'action:snooze;p:1',
            ],
        ])->assertNoContent();

        Telegraph::assertNothingSent();
    }

    public function test_the_secret_is_registered_with_the_webhook(): void
    {
        config(['telegraph.webhook.secret_token' => 'right-secret', 'telegraph.webhook.domain' => 'https://groceapp.example']);

        $this->artisan('telegraph:set-webhook')->assertSuccessful();

        Telegraph::assertRegisteredWebhook(['secret_token' => 'right-secret'], exact: false);
    }

    public function test_bot_chats_lists_who_wrote_and_who_is_allowed(): void
    {
        config(['telegraph.security.allowed_chats' => [(string) self::OWNER]]);

        $this->artisan('bot:chats')
            ->expectsTable(['Chat id', 'Name', 'First seen', 'Allowed'], [
                [(string) self::OWNER, 'owner', (string) TelegraphBot::first()->chats()->first()->created_at, 'yes'],
            ])
            ->assertSuccessful();
    }

    private function start(int $chatId, ?string $secret = null): TestResponse
    {
        $headers = $secret !== null ? ['X-Telegram-Bot-Api-Secret-Token' => $secret] : [];

        return $this->postJson('/telegraph/'.self::TOKEN.'/webhook', [
            'update_id' => 1,
            'message' => [
                'message_id' => 100,
                'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'User'],
                'chat' => ['id' => $chatId, 'type' => 'private'],
                'date' => now()->timestamp,
                'text' => '/start',
                'entities' => [['offset' => 0, 'length' => 6, 'type' => 'bot_command']],
            ],
        ], $headers);
    }
}
