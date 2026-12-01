<?php

declare(strict_types=1);

namespace Tests\Feature\Receipt;

use App\DataObjects\ParsedItem;
use App\DataObjects\ParsedReceipt;
use App\Jobs\AssignProductGroups;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Shop;
use App\Models\Unit;
use App\Repositories\ProductRepository;
use App\Services\ProductGrouper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Prism\Prism\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Tests\TestCase;

class ProductGrouperTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        Shop::create(['name' => 'Lidl']);
        $this->category = Category::firstOrCreate(['name' => 'default']);
        $this->unit = Unit::create(['name' => 'kpl']);
    }

    public function test_products_go_into_new_and_existing_groups(): void
    {
        $bananas = ProductGroup::create(['name' => 'Bananas']);
        $chiquita = $this->product('Banaani Chiquita');
        $kurkku = $this->product('Minikurkku');
        $pantti = $this->product('Pantti 0,15');

        Prism::fake([StructuredResponseFake::make()->withStructured(['products' => [
            ['id' => $chiquita->id, 'group' => 'bananas'], // case differs: still the existing group
            ['id' => $kurkku->id, 'group' => 'Cucumbers'],
            ['id' => $pantti->id, 'group' => ''],
        ]])]);

        $this->assertSame(3, app(ProductGrouper::class)->next());

        $this->assertSame($bananas->id, $chiquita->fresh()->product_group_id);
        $this->assertSame('Cucumbers', $kurkku->fresh()->group->name);
        $this->assertNull($pantti->fresh()->product_group_id);
        $this->assertSame(2, ProductGroup::count());

        // Every one was looked at, the deposit too: nothing is asked twice.
        $this->assertSame(0, app(ProductGrouper::class)->pending()->count());
        $this->assertSame(0, app(ProductGrouper::class)->next());
    }

    public function test_a_failed_request_leaves_the_products_pending(): void
    {
        $this->product('Banaani');
        // Any failure on the way to the model will do.
        config(['receipts.provider' => 'no-such-provider']);

        (new AssignProductGroups)->handle(app(ProductGrouper::class));

        $this->assertSame(1, app(ProductGrouper::class)->pending()->count());
    }

    public function test_a_group_set_by_hand_is_never_asked_about(): void
    {
        $product = $this->product('Banaani');
        $product->update(['product_group_id' => ProductGroup::create(['name' => 'Bananas'])->id]);

        $this->assertNotNull($product->fresh()->grouped_at);
        $this->assertSame(0, app(ProductGrouper::class)->pending()->count());
    }

    public function test_clearing_a_group_by_hand_is_a_decision_too(): void
    {
        $product = $this->product('Banaani');
        $product->forceFill(['product_group_id' => ProductGroup::create(['name' => 'Bananas'])->id, 'grouped_at' => null])->save();

        $product->update(['product_group_id' => null]);

        $this->assertNotNull($product->fresh()->grouped_at);
    }

    public function test_a_saved_receipt_queues_grouping_for_its_new_products(): void
    {
        config(['receipts.group_products' => true]);
        Bus::fake([AssignProductGroups::class]);

        $this->save('Banaani');

        Bus::assertDispatched(AssignProductGroups::class);
    }

    public function test_nothing_is_queued_when_every_product_is_grouped(): void
    {
        config(['receipts.group_products' => true]);
        Bus::fake([AssignProductGroups::class]);
        $this->product('Banaani')->update(['product_group_id' => ProductGroup::create(['name' => 'Bananas'])->id]);

        $this->save('Banaani');

        Bus::assertNotDispatched(AssignProductGroups::class);
    }

    public function test_the_command_works_through_every_batch(): void
    {
        $a = $this->product('Banaani');
        $b = $this->product('Kurkku');

        Prism::fake([
            StructuredResponseFake::make()->withStructured(['products' => [['id' => $a->id, 'group' => 'Bananas']]]),
            StructuredResponseFake::make()->withStructured(['products' => [['id' => $b->id, 'group' => 'Cucumbers']]]),
        ]);

        $this->artisan('products:group', ['--batch' => 1])
            ->expectsOutputToContain('Done: 2 product(s) in 2 group(s).')
            ->assertSuccessful();
    }

    public function test_reset_deletes_the_groups(): void
    {
        $this->product('Banaani')->update(['product_group_id' => ProductGroup::create(['name' => 'Bananas'])->id]);

        $this->artisan('receipts:reset', ['--force' => true])->assertSuccessful();

        $this->assertSame(0, ProductGroup::count());
    }

    private function product(string $name): Product
    {
        return Product::create(['name' => $name, 'category_id' => $this->category->id, 'unit_id' => $this->unit->id]);
    }

    private function save(string $name): void
    {
        (new ProductRepository)->saveReceipt(new ParsedReceipt('Lidl', CarbonImmutable::parse('2026-11-27'), 1.0, [
            new ParsedItem(name: $name, category: 'default', unit: 'kpl', amount: 1, unitPrice: 1.0, price: 1.0),
        ]), 'lidl:1');
    }
}
