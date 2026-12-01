<?php

declare(strict_types=1);

namespace Tests\Feature\Lidl;

use App\Jobs\SyncLidlReceipts;
use App\Models\LidlAccount;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use DefStudio\Telegraph\Facades\Telegraph;
use DefStudio\Telegraph\Models\TelegraphBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LidlBotCommandTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-token';

    private const CHAT_ID = 424242;

    private const CODE = 'EFF95767C51EA10F067D4863A87EC6152D172C168A0F798BA6C113465BBD105B';

    private int $chatRowId;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-11-29 18:00:00');
        Telegraph::fake();
        Queue::fake([SyncLidlReceipts::class]);
        Shop::create(['name' => 'Lidl']);

        $bot = TelegraphBot::create(['token' => self::TOKEN, 'name' => 'test']);
        $this->chatRowId = $bot->chats()->create(['chat_id' => (string) self::CHAT_ID, 'name' => 'owner'])->id;
    }

    public function test_lidl_alone_sends_a_login_link_and_keeps_the_verifier(): void
    {
        $this->command('/lidl');

        Telegraph::assertSent('accounts.lidl.com/connect/authorize?client_id=LidlPlusNativeClient', exact: false);
        Telegraph::assertSent('code_challenge_method=S256', exact: false);
        $this->assertIsString(cache()->get("lidl.login.{$this->chatRowId}"));
    }

    public function test_the_redirect_address_finishes_the_login(): void
    {
        Http::fake(['accounts.lidl.com/connect/token' => Http::response([
            'access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 1200,
        ])]);

        $this->command('/lidl');
        $verifier = cache()->get("lidl.login.{$this->chatRowId}");

        $this->command('/lidl com.lidlplus.app://callback?code='.self::CODE.'&scope=openid%20profile 2025-01-01');

        Http::assertSent(fn (Request $r): bool => $r['grant_type'] === 'authorization_code'
            && $r['code'] === self::CODE
            && $r['code_verifier'] === $verifier
            && $r['redirect_uri'] === 'com.lidlplus.app://callback');

        $account = LidlAccount::sole();
        $this->assertSame('refresh-1', $account->refresh_token);
        $this->assertSame($this->chatRowId, $account->telegraph_chat_id);
        $this->assertNull(cache()->get("lidl.login.{$this->chatRowId}"));

        Queue::assertPushed(SyncLidlReceipts::class, fn (SyncLidlReceipts $job): bool => $job->from === '2025-01-01');
        Telegraph::assertSent('Lidl Plus connected. Fetching receipts since 2025-01-01…');
    }

    public function test_a_bare_code_works_too(): void
    {
        Http::fake(['accounts.lidl.com/connect/token' => Http::response([
            'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 1200,
        ])]);

        $this->command('/lidl');
        $this->command('/lidl '.self::CODE);

        $this->assertSame(1, LidlAccount::count());
    }

    public function test_a_refused_code_is_reported_and_nothing_is_stored(): void
    {
        Http::fake(['accounts.lidl.com/connect/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->command('/lidl');
        $this->command('/lidl code='.self::CODE);

        $this->assertSame(0, LidlAccount::count());
        Telegraph::assertSent('Lidl refused the login (invalid_grant).', exact: false);
        Queue::assertNotPushed(SyncLidlReceipts::class);
    }

    public function test_a_code_without_a_link_first_is_refused(): void
    {
        Http::fake();

        $this->command('/lidl code='.self::CODE);

        Telegraph::assertSent('That login link has expired. Send /lidl for a new one.');
        Http::assertNothingSent();
    }

    public function test_when_connected_lidl_alone_reports_the_status(): void
    {
        // Stored in UTC; shown in Helsinki time (UTC+2 in winter).
        LidlAccount::create(['refresh_token' => 'r', 'telegraph_chat_id' => $this->chatRowId, 'last_ok_at' => '2026-11-29 21:19:00']);

        $this->command('/lidl');

        Telegraph::assertSent('Lidl Plus is connected. Last successful fetch: 29 Nov 23:19.', exact: false);
        $this->assertNull(cache()->get("lidl.login.{$this->chatRowId}"));
    }

    private function command(string $text): void
    {
        $this->postJson('/telegraph/'.self::TOKEN.'/webhook', [
            'update_id' => random_int(1, 1_000_000),
            'message' => [
                'message_id' => random_int(1, 1_000_000),
                'from' => ['id' => self::CHAT_ID, 'is_bot' => false, 'first_name' => 'Owner'],
                'chat' => ['id' => self::CHAT_ID, 'type' => 'private'],
                'date' => now()->timestamp,
                'text' => $text,
            ],
        ])->assertNoContent();
    }
}
