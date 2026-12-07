<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Models\Category;
use App\Models\History;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Shop;
use App\Models\Unit;
use App\Services\PriceLookup;
use DefStudio\Telegraph\Facades\Telegraph;
use DefStudio\Telegraph\Models\TelegraphBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Prism\Prism\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Tests\TestCase;

class PriceLookupTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-token';

    private const CHAT_ID = 424242;

    private Shop $lidl;

    private Shop $prisma;

    private int $line = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Telegraph::fake();
        TelegraphBot::create(['token' => self::TOKEN, 'name' => 'test'])
            ->chats()->create(['chat_id' => (string) self::CHAT_ID, 'name' => 'owner']);

        $this->lidl = Shop::create(['name' => 'Lidl']);
        $this->prisma = Shop::create(['name' => 'Prisma']);
    }

    public function test_the_last_price_in_each_shop(): void
    {
        $kurkku = $this->product('KURKKU', 'kg');
        $this->buy($kurkku, $this->lidl, '2026-11-01', 0.5, 0.60);   // 1.20 €/kg, older
        $this->buy($kurkku, $this->lidl, '2026-11-20', 0.4, 0.60);   // 1.50 €/kg, latest at Lidl
        $this->buy($kurkku, $this->prisma, '2026-11-10', 1.0, 1.99); // 1.99 €/kg

        $result = app(PriceLookup::class)->find('kurkku');

        $this->assertCount(1, $result['products']);
        $shops = $result['products'][0]['shops'];
        $this->assertSame(['Lidl', 'Prisma'], array_column($shops, 'shop')); // latest first
        $this->assertEqualsWithDelta(1.50, $shops[0]['price'], 0.001);
        $this->assertSame('2026-11-20', $shops[0]['date']->toDateString());
        $this->assertEqualsWithDelta(1.99, $shops[1]['price'], 0.001);
    }

    public function test_a_group_name_brings_in_all_its_products(): void
    {
        $group = ProductGroup::create(['name' => 'Cucumbers']);
        $this->buy($this->product('KURKKU', 'kg', $group), $this->lidl, '2026-11-20', 1, 1.5);
        $this->buy($this->product('Minikurkku 250g', 'kpl', $group), $this->prisma, '2026-11-21', 1, 1.2);
        $this->buy($this->product('Maito 1l', 'kpl'), $this->prisma, '2026-11-21', 1, 1.0);

        $names = array_column(app(PriceLookup::class)->find('cucumber')['products'], 'name');

        $this->assertEqualsCanonicalizing(['KURKKU', 'Minikurkku 250g'], $names);
    }

    public function test_a_query_in_russian_is_translated_once_and_cached(): void
    {
        $this->buy($this->product('KEVYTMAITO 1L', 'kpl'), $this->lidl, '2026-11-20', 1, 0.99);

        Prism::fake([StructuredResponseFake::make()->withStructured(['terms' => ['maito', 'milk']])]);

        $this->assertSame('KEVYTMAITO 1L', app(PriceLookup::class)->find('молоко')['products'][0]['name']);
        // The second time comes from the cache — a second request would find
        // no fake response left and fail.
        $this->assertSame('KEVYTMAITO 1L', app(PriceLookup::class)->find('Молоко')['products'][0]['name']);
    }

    public function test_discount_and_deposit_lines_are_not_prices(): void
    {
        $pantti = $this->product('Pantti 0,15', 'kpl');
        $this->buy($pantti, $this->lidl, '2026-11-20', 1, -0.15);

        $this->assertSame([], app(PriceLookup::class)->find('pantti')['products']);
    }

    public function test_typing_a_name_in_the_chat_answers_with_prices(): void
    {
        $this->buy($this->product('KURKKU', 'kg'), $this->lidl, '2026-11-20', 0.4, 0.60, sale: true);

        $this->message('kurkku');

        Telegraph::assertSent("<b>KURKKU</b>\n  Lidl — 1.50 €/kg · 20.11.2026 · on sale");
    }

    public function test_the_price_command_does_the_same(): void
    {
        $this->buy($this->product('KURKKU', 'kg'), $this->lidl, '2026-11-20', 1, 1.5);

        $this->message('/price kurkku', command: true);

        Telegraph::assertSent('Lidl — 1.50 €/kg', exact: false);
    }

    public function test_names_are_escaped(): void
    {
        $this->buy($this->product('M&M <peanut>', 'kpl'), $this->lidl, '2026-11-20', 1, 2.0);

        $this->message('peanut');

        Telegraph::assertSent('M&amp;M &lt;peanut&gt;', exact: false);
    }

    public function test_fav_lists_favorites_a_to_z_with_last_prices(): void
    {
        $maito = $this->product('Maito 1l', 'kpl');
        $kurkku = $this->product('KURKKU', 'kg');
        $kahvi = $this->product('Kahvi', 'kpl');
        $maito->update(['favorite' => true]);
        $kurkku->update(['favorite' => true]);
        $this->buy($maito, $this->prisma, '2026-11-21', 1, 1.05);
        $this->buy($kurkku, $this->lidl, '2026-11-20', 1, 1.5);
        $this->buy($kahvi, $this->lidl, '2026-11-20', 1, 5.0); // not a favorite

        $this->message('/fav', command: true, length: 4);

        Telegraph::assertSent("⭐ <b>Favorites</b>\n\n<b>KURKKU</b>\n  Lidl — 1.50 €/kg · 20.11.2026\n<b>Maito 1l</b>\n  Prisma — 1.05 €/kpl · 21.11.2026");
    }

    public function test_the_favorites_menu_button_runs_it(): void
    {
        $this->message('Favorites');

        Telegraph::assertSent('No favorites yet', exact: false);
    }

    private function product(string $name, string $unit, ?ProductGroup $group = null): Product
    {
        return Product::create([
            'name' => $name,
            'category_id' => Category::firstOrCreate(['name' => 'default'])->id,
            'unit_id' => Unit::firstOrCreate(['name' => $unit])->id,
            'product_group_id' => $group?->id,
        ]);
    }

    private function buy(Product $product, Shop $shop, string $date, float $amount, float $total, bool $sale = false): void
    {
        History::create([
            'product_id' => $product->id,
            'shop_id' => $shop->id,
            'amount' => $amount,
            'price' => $amount > 0 ? $total / $amount : $total,
            'total' => $total,
            'is_discount' => $sale ? 1 : 0,
            'date' => $date,
            'filename' => 'r'.(++$this->line).'.pdf',
        ]);
    }

    private function message(string $text, bool $command = false, int $length = 6): void
    {
        $this->postJson('/telegraph/'.self::TOKEN.'/webhook', [
            'update_id' => 1,
            'message' => [
                'message_id' => 100,
                'from' => ['id' => self::CHAT_ID, 'is_bot' => false, 'first_name' => 'Owner'],
                'chat' => ['id' => self::CHAT_ID, 'type' => 'private'],
                'date' => now()->timestamp,
                'text' => $text,
                'entities' => $command ? [['offset' => 0, 'length' => $length, 'type' => 'bot_command']] : [],
            ],
        ])->assertNoContent();
    }
}
