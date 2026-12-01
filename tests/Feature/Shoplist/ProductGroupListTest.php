<?php

declare(strict_types=1);

namespace Tests\Feature\Shoplist;

use App\Models\Category;
use App\Models\History;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\ProductSnooze;
use App\Models\Shop;
use App\Models\Unit;
use App\Services\ShoppingListService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One habit, many names: bananas from Lidl and from Prisma are one line.
 */
class ProductGroupListTest extends TestCase
{
    use RefreshDatabase;

    private ShoppingListService $service;

    private Shop $shop;

    private Category $category;

    private Unit $unit;

    private int $line = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new ShoppingListService;
        $this->shop = Shop::create(['name' => 'Prisma']);
        $this->category = Category::firstOrCreate(['name' => 'default']);
        $this->unit = Unit::create(['name' => 'kpl']);
    }

    public function test_purchases_of_a_group_add_up_to_one_habit(): void
    {
        $bananas = ProductGroup::create(['name' => 'Bananas']);
        // Neither has three purchases on its own; together they are weekly.
        $this->bought('BANAANI', ['2026-09-01', '2026-09-15'], $bananas);
        $this->bought('Banaani Chiquita', ['2026-09-08'], $bananas);

        $list = $this->service->due($this->day('2026-09-25'));

        $this->assertSame(1, $list->candidateCount);
        $this->assertCount(1, $list->overdue);
        $this->assertSame('Bananas', $list->overdue[0]->name);
        $this->assertSame(7, $list->overdue[0]->intervalDays);
        $this->assertSame($bananas->id, $list->overdue[0]->groupId);
    }

    public function test_buying_any_member_resets_the_group(): void
    {
        $bananas = ProductGroup::create(['name' => 'Bananas']);
        $this->bought('BANAANI', ['2026-09-01', '2026-09-08', '2026-09-15'], $bananas);

        $this->assertCount(1, $this->service->due($this->day('2026-09-25'))->overdue);

        // Bought a different brand yesterday: bananas are not due.
        $this->bought('Luomubanaani', ['2026-09-24'], $bananas);

        $this->assertTrue($this->service->due($this->day('2026-09-25'))->isEmpty());
    }

    public function test_the_button_carries_the_member_bought_last(): void
    {
        $bananas = ProductGroup::create(['name' => 'Bananas']);
        $this->bought('BANAANI', ['2026-09-01', '2026-09-08'], $bananas);
        $chiquita = $this->bought('Banaani Chiquita', ['2026-09-15'], $bananas);

        $this->assertSame($chiquita->id, $this->service->due($this->day('2026-09-25'))->overdue[0]->productId);
    }

    public function test_two_members_on_one_day_are_one_trip(): void
    {
        $tomatoes = ProductGroup::create(['name' => 'Tomatoes']);
        $this->bought('Tomaatti', ['2026-09-01', '2026-09-08', '2026-09-15'], $tomatoes);
        $this->bought('Kirsikkatomaatti', ['2026-09-08'], $tomatoes);

        $this->assertSame(7, $this->service->due($this->day('2026-09-25'))->overdue[0]->intervalDays);
    }

    public function test_ungrouped_products_are_still_predicted_alone(): void
    {
        $this->bought('Milk', ['2026-09-01', '2026-09-08', '2026-09-15']);

        $list = $this->service->due($this->day('2026-09-25'));

        $this->assertSame('Milk', $list->overdue[0]->name);
        $this->assertNull($list->overdue[0]->groupId);
    }

    public function test_snoozing_one_member_hides_the_whole_group(): void
    {
        $bananas = ProductGroup::create(['name' => 'Bananas']);
        $lidl = $this->bought('BANAANI', ['2026-09-01', '2026-09-15'], $bananas);
        $this->bought('Banaani Chiquita', ['2026-09-08'], $bananas);

        $snoozed = $this->service->snooze($lidl->id, $this->day('2026-09-25'));

        $this->assertSame('Bananas', $snoozed?->name);
        $this->assertSame(2, ProductSnooze::count());

        $list = $this->service->due($this->day('2026-09-28'));
        $this->assertTrue($list->isEmpty());
        $this->assertSame(1, $list->snoozedCount);
    }

    /**
     * @param  list<string>  $dates
     */
    private function bought(string $name, array $dates, ?ProductGroup $group = null): Product
    {
        $product = Product::create([
            'name' => $name,
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
            'shoplist' => true,
            'product_group_id' => $group?->id,
        ]);

        foreach ($dates as $date) {
            History::create([
                'product_id' => $product->id,
                'shop_id' => $this->shop->id,
                'amount' => 1,
                'price' => 1.5,
                'total' => 1.5,
                'date' => $date,
                'filename' => 'receipt_'.(++$this->line).'.pdf',
            ]);
        }

        return $product;
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date)->startOfDay();
    }
}
