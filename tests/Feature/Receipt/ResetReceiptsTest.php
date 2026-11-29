<?php

declare(strict_types=1);

namespace Tests\Feature\Receipt;

use App\Models\Category;
use App\Models\History;
use App\Models\LidlAccount;
use App\Models\Product;
use App\Models\ProductCode;
use App\Models\Shop;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResetReceiptsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['receipts.categories' => ['Vegetables', 'Drinks']]);

        $shop = Shop::create(['name' => 'Lidl']);
        $old = Category::create(['name' => 'Coffe & Tee']);
        $unit = Unit::create(['name' => 'kpl']);
        $product = Product::create(['name' => 'Kahvi', 'category_id' => $old->id, 'unit_id' => $unit->id, 'count' => 1]);

        History::create([
            'product_id' => $product->id, 'shop_id' => $shop->id, 'date' => '2026-07-01',
            'price' => 5, 'amount' => 1, 'total' => 5, 'filename' => 'photo_x.jpg',
        ]);
        ProductCode::create(['product_id' => $product->id, 'shop_id' => $shop->id, 'code' => '123']);
        DB::table('product_snoozes')->insert(['product_id' => $product->id, 'snoozed_at' => '2026-07-02', 'created_at' => now(), 'updated_at' => now()]);
        LidlAccount::create(['refresh_token' => 'r']);
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        $categories = Category::pluck('name')->sort()->values()->all();

        $this->artisan('receipts:reset', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(1, History::count());
        $this->assertSame(1, Product::count());
        $this->assertSame($categories, Category::pluck('name')->sort()->values()->all());
    }

    public function test_it_wipes_history_products_and_categories_and_recreates_the_list(): void
    {
        $this->artisan('receipts:reset', ['--force' => true])->assertSuccessful();

        $this->assertSame(0, History::count());
        $this->assertSame(0, Product::count());
        $this->assertSame(0, ProductCode::count());
        $this->assertSame(0, DB::table('product_snoozes')->count());
        $this->assertEqualsCanonicalizing(['Vegetables', 'Drinks', 'default'], Category::pluck('name')->all());

        // Shops, units and the logins survive.
        $this->assertSame(1, Shop::count());
        $this->assertSame(1, Unit::count());
        $this->assertSame(1, LidlAccount::count());
    }

    public function test_it_asks_first(): void
    {
        $this->artisan('receipts:reset')
            ->expectsConfirmation('Delete all of the above? This cannot be undone — is the database backed up?', 'no')
            ->assertFailed();

        $this->assertSame(1, History::count());
    }
}
