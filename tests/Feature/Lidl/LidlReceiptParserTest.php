<?php

declare(strict_types=1);

namespace Tests\Feature\Lidl;

use App\Services\Lidl\LidlParseResult;
use App\Services\Lidl\LidlReceiptParser;
use Tests\TestCase;

/**
 * Two real Finnish receipts (tests/Fixtures/lidl, card details removed), both
 * of which the parser must read to the cent without the LLM.
 */
class LidlReceiptParserTest extends TestCase
{
    public function test_a_receipt_with_a_count_and_a_discount(): void
    {
        $result = $this->parse('receipt-456.html');

        $this->assertTrue($result->certain);
        $this->assertSame(4.56, $result->total);
        $this->assertCount(4, $result->items);

        // The full name from the attribute, not the cut-off printed one.
        $puikula = $this->item($result, 'Fazer Puikula täysjyväruis');
        $this->assertSame('6413467282508', $puikula['ean']);
        $this->assertSame(1.45, $puikula['unit_price']);
        $this->assertSame(0.99, $puikula['price']);
        $this->assertSame(0.46, $puikula['discount']);

        // "3 x 0,59 EUR" on the next line is the same article, not a fourth one.
        $pasteija = $this->item($result, 'Lihapasteija');
        $this->assertSame(3.0, $pasteija['amount']);
        $this->assertSame('kpl', $pasteija['unit']);
        $this->assertSame(1.77, $pasteija['price']);
    }

    public function test_weights_item_discounts_and_a_basket_coupon(): void
    {
        $result = $this->parse('receipt-2969.html');

        $this->assertTrue($result->certain, json_encode($result->unknown));
        $this->assertSame(29.69, $result->total);
        $this->assertCount(17, $result->items);
        $this->assertSame(29.69, round(array_sum(array_column($result->items, 'price')), 2));

        $banana = $this->item($result, 'Banaani RFA');
        $this->assertSame('kg', $banana['unit']);
        $this->assertSame(0.834, $banana['amount']);
        $this->assertSame(1.29, $banana['unit_price']);
        $this->assertSame(1.08, $banana['price']);

        $this->assertSame(5.39, $this->item($result, 'Kanamestari kanan fil.m.suol')['price']);
        $this->assertSame(1.32, $this->item($result, 'Croissant voi')['price']);

        // Bonuskuponki applies to the whole receipt: its own negative line.
        $coupon = $this->item($result, 'Bonuskuponki');
        $this->assertTrue($coupon['basket']);
        $this->assertSame(-1.0, $coupon['price']);
        $this->assertSame(1.0, $coupon['discount']);
    }

    public function test_an_unknown_line_makes_it_uncertain(): void
    {
        $html = str_replace(
            '<span id="purchase_list_line_36">',
            '<span id="purchase_list_line_99">Jotain outoa 1,00</span>'."\n".'<span id="purchase_list_line_36">',
            $this->fixture('receipt-2969.html'),
        );

        $result = (new LidlReceiptParser)->parse($html);

        $this->assertFalse($result->certain);
        $this->assertSame(['Jotain outoa 1,00'], $result->unknown);
    }

    public function test_lines_that_do_not_add_up_are_uncertain(): void
    {
        $html = str_replace('YHTEENS&Auml;                           4,56', 'YHTEENS&Auml;                           5,56', $this->fixture('receipt-456.html'));

        $this->assertFalse((new LidlReceiptParser)->parse($html)->certain);
    }

    public function test_one_product_on_two_lines_is_one_item(): void
    {
        // ProductRepository keys a line on the product: two rows would keep only the last.
        $line = '<span id="purchase_list_line_12" class="article" data-art-id="50832" data-unit-price="0,59" data-tax-type="B" data-art-description="Lihapasteija">Lihapasteija                       0,59  B</span>'."\n";
        $html = str_replace('</span><span class="purchase_summary">', $line.'</span><span class="purchase_summary">', $this->fixture('receipt-456.html'));
        $html = str_replace('4,56</span>', '5,15</span>', $html);

        $result = (new LidlReceiptParser)->parse($html);

        $this->assertTrue($result->certain);
        $this->assertSame(4.0, $this->item($result, 'Lihapasteija')['amount']);
        $this->assertSame(2.36, $this->item($result, 'Lihapasteija')['price']);
    }

    public function test_plain_text_for_the_llm(): void
    {
        $text = (new LidlReceiptParser)->plainText($this->fixture('receipt-456.html'));

        $this->assertStringContainsString('Fazer Puikula täysjyväru', $text);
        $this->assertStringContainsString('YHTEENSÄ', $text);
        $this->assertStringNotContainsString('<span', $text);
    }

    private function parse(string $name): LidlParseResult
    {
        return (new LidlReceiptParser)->parse($this->fixture($name));
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/lidl/{$name}"));
    }

    /** @return array<string, mixed> */
    private function item(LidlParseResult $result, string $name): array
    {
        foreach ($result->items as $item) {
            if ($item['name'] === $name) {
                return $item;
            }
        }

        $this->fail("No item {$name}");
    }
}
