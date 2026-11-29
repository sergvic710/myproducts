<?php

declare(strict_types=1);

namespace App\Services\Lidl;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Reads the line items out of a Lidl Plus receipt (`htmlPrintedReceipt`).
 *
 * The receipt is the till printout in a <pre>, one <span> per printed line,
 * and the item lines carry their values as attributes, so nothing is guessed
 * from the text:
 *
 *   span.article   data-art-description  full product name (the text is cut off)
 *                  data-art-id           EAN or Lidl article number
 *                  data-art-quantity     a count ("3") or kilograms ("0,834"); absent = 1
 *                  data-unit-price       price per piece or per kg
 *                  text                  …ends with the line total ("1,08  B")
 *   span.article   a second line of the same article, "3 x 0,49 EUR" — skipped
 *   span           "0,834 kg x 1,29 EUR/kg" under a weighed article — skipped
 *   span.discount  label and "−0,60": a discount on the article above it
 *   span           "Bonuskuponki −1,00": a discount on the whole receipt
 *   span           "Välisumma" / "30,69": the subtotal — skipped
 *   purchase_summary  "YHTEENSÄ 29,69": the total
 *
 * Measured on two Finnish receipts, both to the cent. It only claims a receipt
 * it fully understands: an unknown line, a discount with no article above it,
 * or lines that do not add up to YHTEENSÄ make the result uncertain, and the
 * caller hands the receipt to the LLM instead.
 */
class LidlReceiptParser
{
    private const AMOUNT = '\d+,\d{2}';

    private const MINUS = '[−\-]';

    public function parse(string $html): LidlParseResult
    {
        $xpath = $this->xpath($html);

        /** @var array<int, array{name: string, ean: string, unit: string, amount: float, unit_price: float, price: float, discount: float, basket: bool}> $items */
        $items = [];
        $last = null;
        $certain = true;
        $unknown = [];

        foreach ($xpath->query("//span[starts-with(@id, 'purchase_list_line_')]") ?: [] as $span) {
            /** @var DOMElement $span */
            $classes = preg_split('/\s+/', trim($span->getAttribute('class'))) ?: [];
            $text = $this->text($span->textContent);

            if (in_array('currency', $classes, true)) {
                continue;
            }

            if (in_array('article', $classes, true) && $span->hasAttribute('data-art-description')) {
                // "3 x 0,49 EUR": the second printed line of the article above.
                if (preg_match('/^\d+(?:[.,]\d+)?\s*(?:x|kg)\b/iu', $text)) {
                    continue;
                }

                $quantity = trim($span->getAttribute('data-art-quantity')) ?: '1';
                $amount = self::number($quantity);
                $unitPrice = self::number($span->getAttribute('data-unit-price'));
                $price = preg_match('/(-?'.self::AMOUNT.')\s*[A-Z]?\s*$/u', $text, $m)
                    ? self::number($m[1])
                    : round($amount * $unitPrice, 2);

                $items[] = [
                    'name' => $this->text($span->getAttribute('data-art-description')),
                    'ean' => trim($span->getAttribute('data-art-id')),
                    // A weight is printed with decimals, a count never is.
                    'unit' => preg_match('/[.,]/', $quantity) ? 'kg' : 'kpl',
                    'amount' => $amount,
                    'unit_price' => $unitPrice,
                    'price' => $price,
                    'discount' => 0.0,
                    'basket' => false,
                ];
                $last = array_key_last($items);

                continue;
            }

            if (in_array('discount', $classes, true)) {
                // The label spans ("Lidl Plus -säästösi") and blanks carry no amount.
                if (preg_match('/^'.self::MINUS.'\s*('.self::AMOUNT.')$/u', $text, $m)) {
                    if ($last === null || $items[$last]['basket']) {
                        $certain = false;
                        $unknown[] = $text;

                        continue;
                    }

                    $saved = self::number($m[1]);
                    $items[$last]['price'] = round($items[$last]['price'] - $saved, 2);
                    $items[$last]['discount'] = round($items[$last]['discount'] + $saved, 2);
                }

                continue;
            }

            if ($text === '' || preg_match('/^[-=\s]+$/u', $text)) {
                continue;
            }

            // "0,834 kg x 1,29 EUR/kg" under a weighed article.
            if (preg_match('/^\d+(?:,\d+)?\s*kg\s*x/iu', $text)) {
                continue;
            }

            // The subtotal, printed as a label span and an amount span.
            if (preg_match('/^välisumma\b/iu', $text) || preg_match('/^'.self::AMOUNT.'$/u', $text)) {
                continue;
            }

            // "Bonuskuponki −1,00": a discount on the whole receipt, its own line.
            if (preg_match('/^(?<label>.*?\S)\s+'.self::MINUS.'\s*(?<amount>'.self::AMOUNT.')$/u', $text, $m)) {
                $saved = self::number($m['amount']);
                $items[] = [
                    'name' => $m['label'],
                    'ean' => '',
                    'unit' => 'kpl',
                    'amount' => 1.0,
                    'unit_price' => -$saved,
                    'price' => -$saved,
                    'discount' => $saved,
                    'basket' => true,
                ];
                $last = array_key_last($items);

                continue;
            }

            $certain = false;
            $unknown[] = $text;
        }

        $total = null;

        foreach ($xpath->query("//span[starts-with(@id, 'purchase_summary_')]") ?: [] as $span) {
            if (preg_match('/^YHTEENSÄ\s+(-?'.self::AMOUNT.')/iu', $this->text($span->textContent), $m)) {
                $total = self::number($m[1]);

                break;
            }
        }

        $items = $this->merge($items);
        $sum = round(array_sum(array_column($items, 'price')), 2);

        if ($items === [] || $total === null || abs($sum - $total) > 0.001) {
            $certain = false;
        }

        return new LidlParseResult($items, $total, $certain, $unknown);
    }

    /**
     * The receipt as plain text, for the LLM when the parser is not certain.
     */
    public function plainText(string $html): string
    {
        $xpath = $this->xpath($html);
        $pre = $xpath->query('//pre')?->item(0);

        return trim(html_entity_decode((string) ($pre?->textContent ?? strip_tags($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * One row per product: ProductRepository keys a receipt line on the product,
     * so a product printed on two lines would otherwise keep only the second.
     * The same article code is the same product even under two names.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function merge(array $items): array
    {
        $merged = [];

        foreach ($items as $item) {
            $key = $item['ean'] !== '' ? 'code:'.$item['ean'] : 'name:'.mb_strtolower($item['name']);

            if (! isset($merged[$key])) {
                $merged[$key] = $item;

                continue;
            }

            $merged[$key]['amount'] = round($merged[$key]['amount'] + $item['amount'], 3);
            $merged[$key]['price'] = round($merged[$key]['price'] + $item['price'], 2);
            $merged[$key]['discount'] = round($merged[$key]['discount'] + $item['discount'], 2);
        }

        return array_values($merged);
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // The XML declaration makes libxml read the bytes as UTF-8.
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($doc);
    }

    private function text(string $value): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $value));
    }

    private static function number(string $value): float
    {
        return (float) str_replace([',', ' '], ['.', ''], trim($value));
    }
}
