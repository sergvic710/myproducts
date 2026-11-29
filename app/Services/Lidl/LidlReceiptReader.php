<?php

declare(strict_types=1);

namespace App\Services\Lidl;

use App\DataObjects\ParsedItem;
use App\DataObjects\ParsedReceipt;
use App\Exceptions\ReceiptParseException;
use App\Services\Parser\AiReceiptParser;
use App\Services\SGroup\ProductCategorizer;
use App\Services\SGroup\ShopMatcher;
use Carbon\CarbonImmutable;

/**
 * Turns one Lidl Plus ticket into the same ParsedReceipt a PDF or photo
 * becomes, so ProductRepository, Wallet, analytics and /shoplist handle it
 * unchanged.
 *
 * Lines come from LidlReceiptParser when it is certain, otherwise from the LLM
 * reading the receipt's text. Discounts follow ParsedItem's rules: one printed
 * under an article comes off that article's price; a receipt-wide one
 * (Bonuskuponki) is its own line with a negative price.
 */
class LidlReceiptReader
{
    public function __construct(
        private readonly LidlReceiptParser $parser,
        private readonly ShopMatcher $shops,
        private readonly ProductCategorizer $categorizer,
        private readonly AiReceiptParser $ai,
    ) {}

    /**
     * @param  array<string, mixed>  $ticket  one ticket as LidlPlusClient::ticket() returns it
     */
    public function read(array $ticket): ParsedReceipt
    {
        $id = (string) ($ticket['id'] ?? '');
        $html = (string) ($ticket['htmlPrintedReceipt'] ?? '');

        if ($html === '') {
            throw new ReceiptParseException("Lidl Plus receipt {$id} has no printed receipt.");
        }

        $shop = $this->shops->match((string) config('lidl.shop'));
        $date = self::date((string) ($ticket['date'] ?? ''));
        $lines = $this->parser->parse($html);

        // The printed YHTEENSÄ is what was paid; the API field as a fallback.
        $total = round($lines->total ?? (float) ($ticket['totalAmount'] ?? 0), 2);

        if (! $lines->certain) {
            $ai = $this->ai->parseText($this->parser->plainText($html), "Lidl Plus receipt {$id}");

            return new ParsedReceipt($shop, $date, $total, $ai->items);
        }

        $categories = $this->categorizer->categorize(array_column($lines->items, 'name'));
        $fallback = (string) config('receipts.fallback_category');

        $items = array_map(fn (array $line): ParsedItem => new ParsedItem(
            name: $line['name'],
            category: $categories[$line['name']] ?? $fallback,
            unit: $line['unit'],
            amount: $line['amount'],
            unitPrice: $line['unit_price'],
            price: $line['price'],
            isDiscount: $line['discount'] > 0,
            discountPrice: $line['discount'],
            code: $line['ean'] !== '' ? $line['ean'] : null,
        ), $lines->items);

        return new ParsedReceipt($shop, $date, $total, $items);
    }

    /**
     * The purchase day. Lidl labels the till's local time "+00:00" — a receipt
     * printed 15:00 in Helsinki comes back as "15:00+00:00" — so the date is
     * read as written, never converted: converting would move a late-evening
     * purchase to the next day.
     */
    public static function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10))
            ?: throw new ReceiptParseException("Lidl Plus gave no usable date: {$value}");
    }
}
