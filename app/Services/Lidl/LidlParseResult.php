<?php

declare(strict_types=1);

namespace App\Services\Lidl;

/**
 * What LidlReceiptParser read. `certain` is false whenever anything on the
 * receipt was not understood; the items are then not to be trusted.
 */
final readonly class LidlParseResult
{
    /**
     * @param  array<int, array{name: string, ean: string, unit: string, amount: float, unit_price: float, price: float, discount: float, basket: bool}>  $items
     * @param  array<int, string>  $unknown  lines the parser could not place
     */
    public function __construct(
        public array $items,
        public ?float $total,
        public bool $certain,
        public array $unknown = [],
    ) {}
}
