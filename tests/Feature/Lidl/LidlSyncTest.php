<?php

declare(strict_types=1);

namespace Tests\Feature\Lidl;

use App\Jobs\PushReceiptToWallet;
use App\Models\Category;
use App\Models\History;
use App\Models\LidlAccount;
use App\Models\Product;
use App\Models\ProductCode;
use App\Models\Shop;
use App\Models\Unit;
use App\Services\Lidl\LidlSync;
use Carbon\CarbonImmutable;
use DefStudio\Telegraph\Facades\Telegraph;
use DefStudio\Telegraph\Models\TelegraphBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Prism\Prism\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Tests\TestCase;

/**
 * The whole path against a faked Lidl Plus: token refresh → list → detail →
 * read → save → Wallet. The queue is `sync` in tests, so imports run inline;
 * only the Wallet push is faked.
 */
class LidlSyncTest extends TestCase
{
    use RefreshDatabase;

    private const NEW = '11000300622026112776966';

    private const OLD = '110003126120261105140665';

    private int $chatId;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-11-29 18:00:00');
        Queue::fake([PushReceiptToWallet::class]);
        Telegraph::fake();
        Prism::fake([StructuredResponseFake::make()->withStructured(['products' => []])]);

        Shop::create(['name' => 'Lidl']);
        Category::create(['name' => 'default']);

        $this->chatId = TelegraphBot::create(['token' => 't', 'name' => 'bot'])
            ->chats()->create(['chat_id' => '1', 'name' => 'owner'])->id;

        LidlAccount::create([
            'refresh_token' => 'refresh-1',
            'telegraph_chat_id' => $this->chatId,
        ]);
    }

    public function test_new_receipts_are_fetched_read_and_saved(): void
    {
        $this->fakeLidl();

        $result = app(LidlSync::class)->run(CarbonImmutable::parse('2026-11-25'), $this->chatId);

        // 27.11 is new; 5.11 is before the start date and stops the paging.
        $this->assertSame(['queued' => 1, 'skipped' => 0], $result);

        $lines = History::where('filename', 'lidl:'.self::NEW)->get();
        $this->assertCount(17, $lines);
        $this->assertSame(29.69, round((float) $lines->sum('total'), 2));
        $this->assertSame('2026-11-27', substr((string) $lines->first()->date, 0, 10));

        $banana = $lines->firstWhere('product_id', Product::where('name', 'Banaani RFA')->value('id'));
        $this->assertEqualsWithDelta(0.834, (float) $banana->amount, 0.0001);

        // Article codes are kept per shop: a real EAN and Lidl's own number for bananas.
        $this->assertSame('Banaani RFA', ProductCode::where('code', '50005')->sole()->product->name);
        $this->assertSame('Porkkana 1kg', ProductCode::where('code', '6415350000022')->sole()->product->name);
        $this->assertSame(16, ProductCode::count()); // every article; the coupon line has none

        Queue::assertPushed(PushReceiptToWallet::class, 1);
        Telegraph::assertSent('Lidl Plus: saved 17 items — 29.69 EUR (2026-11-27)');

        // The app's headers went out, with the refreshed token.
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'tickets.lidlplus.com/api/v3/FI/tickets/'.self::NEW)
            && $r->hasHeader('Authorization', 'Bearer access-2')
            && $r->hasHeader('App-Version', '16.43.4'));
    }

    public function test_the_refresh_token_lidl_hands_back_is_kept(): void
    {
        $this->fakeLidl();

        app(LidlSync::class)->run(CarbonImmutable::parse('2026-11-25'));

        $account = LidlAccount::sole();
        $this->assertSame('refresh-2', $account->refresh_token);
        $this->assertSame('access-2', $account->access_token);
        $this->assertNotNull($account->last_ok_at);

        // Stored encrypted.
        $this->assertNotSame('refresh-2', DB::table('lidl_accounts')->value('refresh_token'));

        // One refresh served the whole run: the access token is reused, not renewed per call.
        Http::assertSentCount(3); // one token refresh, the list, the receipt
    }

    public function test_a_saved_receipt_is_not_fetched_again(): void
    {
        $this->fakeLidl();

        app(LidlSync::class)->run(CarbonImmutable::parse('2026-11-25'));
        $this->assertSame(['queued' => 0, 'skipped' => 0], app(LidlSync::class)->run(CarbonImmutable::parse('2026-11-25')));
    }

    public function test_a_purchase_already_uploaded_as_a_photo_is_skipped(): void
    {
        $this->fakeLidl();

        $product = Product::create([
            'name' => 'Something', 'category_id' => Category::first()->id,
            'unit_id' => Unit::create(['name' => 'kpl'])->id, 'count' => 1,
        ]);
        History::create([
            'product_id' => $product->id, 'shop_id' => Shop::first()->id, 'date' => '2026-11-27',
            'price' => 29.69, 'amount' => 1, 'total' => 29.69, 'filename' => 'photo_abc.jpg',
        ]);

        $result = app(LidlSync::class)->run(CarbonImmutable::parse('2026-11-25'));

        $this->assertSame(['queued' => 0, 'skipped' => 1], $result);
        $this->assertSame(0, History::where('filename', 'lidl:'.self::NEW)->count());
    }

    public function test_the_first_sync_starts_after_the_newest_uploaded_lidl_receipt(): void
    {
        $product = Product::create([
            'name' => 'Something', 'category_id' => Category::first()->id,
            'unit_id' => Unit::create(['name' => 'kpl'])->id, 'count' => 1,
        ]);
        History::create([
            'product_id' => $product->id, 'shop_id' => Shop::first()->id, 'date' => '2026-11-20',
            'price' => 1, 'amount' => 1, 'total' => 1, 'filename' => 'lidl-receipt.pdf',
        ]);

        $this->assertSame('2026-11-21', app(LidlSync::class)->defaultStart()->toDateString());
    }

    public function test_a_refused_refresh_token_ends_the_login_and_says_so_once(): void
    {
        Http::fake(['accounts.lidl.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->assertNull(app(LidlSync::class)->run());
        $this->assertNull(app(LidlSync::class)->run());

        $this->assertNotNull(LidlAccount::sole()->expired_at);
        Telegraph::assertSent('The Lidl Plus login stopped working', exact: false);
        Telegraph::assertSent('Send /lidl to log in again.', exact: false);
        Http::assertSentCount(1);
    }

    private function fakeLidl(): void
    {
        Http::fake([
            'accounts.lidl.com/connect/token' => Http::response([
                'access_token' => 'access-2', 'refresh_token' => 'refresh-2',
                'expires_in' => 1200, 'token_type' => 'Bearer',
            ]),
            'tickets.lidlplus.com/api/v2/FI/tickets*' => Http::response([
                'page' => 1, 'size' => 25, 'totalCount' => 2,
                'tickets' => [
                    ['id' => self::NEW, 'date' => '2026-11-27T12:55:35.055+00:00', 'totalAmount' => 29.69],
                    ['id' => self::OLD, 'date' => '2026-11-05T13:54:54.682+00:00', 'totalAmount' => 8.47],
                ],
            ]),
            'tickets.lidlplus.com/api/v3/FI/tickets/'.self::NEW => Http::response([
                'id' => self::NEW,
                'date' => '2026-11-27T12:55:35.055',
                'totalAmount' => 29.69,
                'store' => ['id' => 'FI0300', 'name' => 'Helsinki'],
                'htmlPrintedReceipt' => file_get_contents(base_path('tests/Fixtures/lidl/receipt-2969.html')),
            ]),
        ]);
    }
}
