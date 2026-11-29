<?php

declare(strict_types=1);

namespace Tests\Feature\SGroup;

use App\Jobs\PushReceiptToWallet;
use App\Models\Category;
use App\Models\History;
use App\Models\SGroupSession;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use DefStudio\Telegraph\Facades\Telegraph;
use DefStudio\Telegraph\Models\TelegraphBot;
use DefStudio\Telegraph\Models\TelegraphChat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Prism\Prism\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Tests\TestCase;

/**
 * /sgroup end to end. The queue is `sync` in tests, so the whole download
 * chain runs inside the webhook call; only the Wallet push is faked.
 */
class SGroupBotCommandTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-token';

    private const CHAT_ID = 424242;

    private TelegraphChat $chat;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-10-31 12:00:00');

        Telegraph::fake();
        Queue::fake([PushReceiptToWallet::class]);

        $bot = TelegraphBot::create(['token' => self::TOKEN, 'name' => 'test']);
        $this->chat = $bot->chats()->create(['chat_id' => (string) self::CHAT_ID, 'name' => 'owner']);

        Shop::create(['name' => 'S-Market']);
        Category::create(['name' => 'default']);
    }

    public function test_a_session_is_stored_for_the_chat_and_the_message_deleted(): void
    {
        $this->fakeApi(receipts: []);

        $this->command('/sgroup sid-value xsrf-value');

        $session = SGroupSession::sole();
        $this->assertSame('sid-value', $session->session_id);
        $this->assertSame('xsrf-value', $session->xsrf_token);
        $this->assertSame($this->chat->id, $session->telegraph_chat_id);

        // The message carried a login; it must not stay in the chat history.
        Telegraph::assertSentData(\DefStudio\Telegraph\Telegraph::ENDPOINT_DELETE_MESSAGE, ['message_id' => 100], exact: false);

        Telegraph::assertSent('Session accepted. Downloading S-ryhmä receipts since', exact: false);
        Telegraph::assertSent('S-Etukortti: no new receipts since', exact: false);
    }

    public function test_new_receipts_are_downloaded_saved_and_summarised(): void
    {
        $this->fakeApi();
        Prism::fake([StructuredResponseFake::make()->withStructured(['products' => []])]);

        $this->command('/sgroup sid xsrf 2026-10-01');

        $this->assertSame(11, History::where('filename', 's-etukortti:2195275_64051211')->count());
        Telegraph::assertSent('S-Etukortti: 1 new receipt(s) downloaded', exact: false);
        Telegraph::assertSent('S-Etukortti: saved 11 items', exact: false);
    }

    public function test_a_start_date_fetches_older_receipts(): void
    {
        $this->fakeApi(receipts: []);

        $this->command('/sgroup sid xsrf 2026-08-20');

        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'startDate=2026-08-20'));
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'startDate=2026-09-01'));
        Telegraph::assertSent('since 2026-08-20', exact: false);
    }

    public function test_a_session_the_api_refuses_is_reported_at_once(): void
    {
        Http::fake(['*' => Http::response('', 401)]);

        $this->command('/sgroup stale-sid stale-xsrf');

        $this->assertNotNull(SGroupSession::sole()->expired_at);
        Telegraph::assertSent('S-Etukortti did not accept that session (HTTP 401)', exact: false);
        Telegraph::assertNotSent('Session accepted.', exact: false);
    }

    public function test_the_refusal_says_what_the_api_answered(): void
    {
        Http::fake(['*' => Http::response(['data' => null, 'status' => 'ERROR', 'correlationId' => 'x', 'errors' => [[
            'code' => 'INTERNAL_ERROR', 'field' => null, 'fieldErrorCode' => null,
            'errorMessage' => 'Failed to decrypt the string',
        ]]], 500)]);

        $this->command('/sgroup mangled xsrf');

        Telegraph::assertSent('(HTTP 500: Failed to decrypt the string)', exact: false);
    }

    public function test_a_block_page_is_shown_as_text(): void
    {
        Http::fake(['*' => Http::response('<html><body><h1>Access denied</h1></body></html>', 403)]);

        $this->command('/sgroup sid xsrf');

        Telegraph::assertSent('(HTTP 403: Access denied)', exact: false);
    }

    public function test_a_session_that_dies_mid_download_is_reported(): void
    {
        $ok = ['data' => ['receipts' => []], 'errors' => null, 'status' => 'OK'];
        $dead = ['data' => null, 'status' => 'ERROR', 'correlationId' => 'x', 'errors' => [[
            'code' => 'BAD_REQUEST', 'field' => null, 'fieldErrorCode' => null,
            'errorMessage' => 'Failed to get session by id',
        ]]];

        // check() passes, then the first month already finds the session gone.
        Http::fake(['*' => Http::sequence()->push($ok)->push($dead, 400)]);

        $this->command('/sgroup sid xsrf 2026-09-15');

        Telegraph::assertSent('the session expired before the download finished', exact: false);
        // September failed and October was skipped without a request.
        Http::assertSentCount(2);
    }

    public function test_without_arguments_it_explains_what_to_send(): void
    {
        $this->command('/sgroup');

        Telegraph::assertSent('S-ryhmä receipts have not been fetched yet.', exact: false);
        // Messages go out as Telegram HTML: a bare <sessionId> is an unknown tag and Telegram refuses the message.
        Telegraph::assertSent('/sgroup &lt;sessionId&gt; &lt;xsrf-token&gt;', exact: false);
        $this->assertSame(0, SGroupSession::count());
    }

    public function test_a_pasted_curl_command_is_understood(): void
    {
        $this->fakeApi(receipts: []);

        $this->command("/sgroup curl 'https://api.s-etukortti.fi/api/v1/receipts?startDate=2026-10-01' "
            ."-b '_ga=GA1.1.2; sessionId=sid@value; xsrf-token=xsrf-value' -H 'x-csrf-token: xsrf-value'");

        $this->assertSame('sid@value', SGroupSession::sole()->session_id);
        Http::assertSent(fn (Request $r): bool => $r->header('Cookie')[0] === 'sessionId=sid@value; xsrf-token=xsrf-value');
        Telegraph::assertSent('Session accepted.', exact: false);
    }

    public function test_one_value_is_not_enough(): void
    {
        $this->command('/sgroup only-one');

        $this->assertSame(0, SGroupSession::count());
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $receipts
     */
    private function fakeApi(?array $receipts = null): void
    {
        $receipts ??= [[
            'receiptId' => '2195275_64051211',
            'placeOfBusinessCode' => '653462903',
            'placeOfBusinessName' => 'S-market Söderkulla',
            'transactionStart' => '2026-10-22T19:20:50+03:00',
            'totalAmount' => 27.95,
        ]];

        Http::fake([
            'api.s-etukortti.fi/api/v1/receipts/*' => Http::response(
                json_decode((string) file_get_contents(base_path('tests/Fixtures/sgroup_receipt.json')), true)
            ),
            // The whole list for any range: the receipt is deduped after the first month that has it.
            'api.s-etukortti.fi/api/v1/receipts?*' => Http::response([
                'data' => ['receipts' => $receipts], 'correlationId' => '', 'errors' => null, 'status' => 'OK',
            ]),
        ]);
    }

    private function command(string $text): void
    {
        $this->postJson('/telegraph/'.self::TOKEN.'/webhook', [
            'update_id' => random_int(1, 1_000_000),
            'message' => [
                'message_id' => 100,
                'from' => ['id' => self::CHAT_ID, 'is_bot' => false, 'first_name' => 'Owner'],
                'chat' => ['id' => self::CHAT_ID, 'type' => 'private'],
                'date' => now()->timestamp,
                'text' => $text,
            ],
        ])->assertNoContent();
    }
}
