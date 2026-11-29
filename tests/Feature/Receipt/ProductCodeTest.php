<?php

declare(strict_types=1);

namespace Tests\Feature\Receipt;

use App\DataObjects\ParsedItem;
use App\DataObjects\ParsedReceipt;
use App\Models\Category;
use App\Models\History;
use App\Models\Product;
use App\Models\ProductCode;
use App\Models\Shop;
use App\Repositories\ProductRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Shop::create(['name' => 'Lidl']);
        Shop::create(['name' => 'PRISMA']);
        Category::create(['name' => 'default']);
    }

    public function test_a_code_is_remembered_for_the_product(): void
    {
        $this->save('Lidl', 'lidl:1', 'Fazer Puikula täysjyväruis', '6413467282508');

        $code = ProductCode::sole();
        $this->assertSame('6413467282508', $code->code);
        $this->assertSame('Fazer Puikula täysjyväruis', $code->product->name);
        $this->assertSame(Shop::where('name', 'Lidl')->value('id'), $code->shop_id);
    }

    public function test_a_renamed_product_with_the_same_code_stays_one_product(): void
    {
        $this->save('Lidl', 'lidl:1', 'Fazer Puikula täysjyväruis', '6413467282508');
        $this->save('Lidl', 'lidl:2', 'Puikula täysjyvä 9kpl', '6413467282508');

        $this->assertSame(1, Product::count());
        $this->assertSame(2, History::where('product_id', Product::sole()->id)->count());
    }

    public function test_a_shop_number_means_nothing_at_another_shop(): void
    {
        // Lidl's own number for bananas is not a code at Prisma.
        $this->save('Lidl', 'lidl:1', 'Banaani RFA', '50005');
        $this->save('PRISMA', 'p:1', 'Kurkku', '50005');

        $this->assertSame(2, Product::count());
        $this->assertSame(2, ProductCode::count());
    }

    public function test_lines_without_a_code_are_matched_by_name_as_before(): void
    {
        $this->save('PRISMA', 'p:1', 'RAEJUUSTO', null);
        $this->save('PRISMA', 'p:2', 'RAEJUUSTO', null);

        $this->assertSame(1, Product::count());
        $this->assertSame(0, ProductCode::count());
    }

    private function save(string $shop, string $filename, string $name, ?string $code): void
    {
        (new ProductRepository)->saveReceipt(new ParsedReceipt($shop, CarbonImmutable::parse('2026-11-27'), 1.0, [
            new ParsedItem(name: $name, category: 'default', unit: 'kpl', amount: 1, unitPrice: 1.0, price: 1.0, code: $code),
        ]), $filename);
    }
}
