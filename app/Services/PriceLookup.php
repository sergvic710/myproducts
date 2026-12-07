<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\History;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Prism;
use Prism\Prism\Schema\ArraySchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Throwable;

/**
 * "What did cucumbers cost last time?" — for standing in a shop.
 *
 * The query is matched against product names and group names as typed. When
 * that finds nothing — typically a query in Russian or English against names
 * printed in Finnish ("огурец" vs "KURKKU") — the receipt model turns it into
 * a few receipt-style search words, once per query (cached), and those are
 * matched instead. A failed request just means "nothing found".
 *
 * For each matching product the answer is the most recent purchase in each
 * shop: what one unit actually cost (line total / amount, so a discount is in
 * it), its unit, and the date.
 */
class PriceLookup
{
    /** Products shown; past this the query is too broad to read in a chat. */
    public const MAX_PRODUCTS = 8;

    /**
     * @return array{terms: list<string>, products: list<array{name: string, unit: string, group: ?string, shops: list<array{shop: string, price: float, date: CarbonImmutable, sale: bool}>}>, more: int}
     */
    public function find(string $query): array
    {
        $query = trim($query);
        $terms = $query === '' ? [] : [$query];
        $ids = $this->match($terms);

        if ($ids === [] && $query !== '') {
            $terms = $this->translate($query);
            $ids = $this->match($terms);
        }

        $products = $this->latestPrices($ids);

        return [
            'terms' => $terms,
            'products' => array_slice($products, 0, self::MAX_PRODUCTS),
            'more' => max(0, count($products) - self::MAX_PRODUCTS),
        ];
    }

    /**
     * Products whose name or group name contains any of the terms, plus every
     * product of a matching group — "Cucumbers" brings in Minikurkku too.
     *
     * @param  list<string>  $terms
     * @return list<int>
     */
    private function match(array $terms): array
    {
        $terms = array_values(array_filter(array_map(fn (string $t): string => mb_strtolower(trim($t)), $terms), fn (string $t): bool => mb_strlen($t) >= 2));

        if ($terms === []) {
            return [];
        }

        return Product::query()
            ->leftJoin('product_groups', 'product_groups.id', '=', 'products.product_group_id')
            ->where(function ($q) use ($terms): void {
                foreach ($terms as $term) {
                    $like = '%'.addcslashes($term, '%_\\').'%';
                    $q->orWhereRaw('LOWER(products.name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(product_groups.name) LIKE ?', [$like]);
                }
            })
            ->pluck('products.id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Favorite products, A–Z by name, each with its last price per shop.
     *
     * @return array{products: list<array{name: string, unit: string, group: ?string, shops: list<array{shop: string, price: float, date: CarbonImmutable, sale: bool}>}>, more: int}
     */
    public function favorites(int $limit = 30): array
    {
        $ids = Product::where('favorite', true)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $products = $this->latestPrices($ids);

        usort($products, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return [
            'products' => array_slice($products, 0, $limit),
            'more' => max(0, count($products) - $limit),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return list<array{name: string, unit: string, group: ?string, shops: list<array{shop: string, price: float, date: CarbonImmutable, sale: bool}>}>
     */
    private function latestPrices(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        // Positive lines only: a deposit refund or a discount row is no price.
        /** @var Collection<int, History> $rows */
        $rows = History::query()
            ->with(['shop', 'product.unit', 'product.group'])
            ->whereIn('product_id', $ids)
            ->where('total', '>', 0)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $products = [];

        foreach ($rows as $row) {
            $productId = (int) $row->product_id;
            $shop = (string) ($row->shop?->name ?? '?');

            $products[$productId] ??= [
                'name' => (string) $row->product?->name,
                'unit' => (string) ($row->product?->unit?->name ?? ''),
                'group' => $row->product?->group?->name,
                'shops' => [],
            ];

            if (isset($products[$productId]['shops'][$shop])) {
                continue; // an older purchase in a shop already answered
            }

            $amount = (float) $row->amount;

            $products[$productId]['shops'][$shop] = [
                'shop' => $shop,
                'price' => $amount > 0 ? (float) $row->total / $amount : (float) $row->price,
                'date' => CarbonImmutable::parse(substr((string) $row->date, 0, 10)),
                'sale' => (bool) $row->is_discount,
            ];
        }

        // Rows came newest first, so products and shops are already in order
        // of their last purchase.
        return array_values(array_map(function (array $p): array {
            $p['shops'] = array_values($p['shops']);

            return $p;
        }, $products));
    }

    /**
     * Receipt-style search words for a query in any language.
     *
     * @return list<string>
     */
    private function translate(string $query): array
    {
        $key = 'price-lookup.terms.'.md5(mb_strtolower($query));
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        // A failure is not cached, so the next try asks again.
        $terms = $this->ask($query);

        if ($terms !== []) {
            Cache::put($key, $terms, now()->addDays(30));
        }

        return $terms;
    }

    /**
     * @return list<string>
     */
    private function ask(string $query): array
    {
        try {
            $provider = Provider::from((string) config('receipts.provider'));

            $request = Prism::structured()
                ->using($provider, (string) config('receipts.model'))
                ->withSchema(new ObjectSchema(
                    name: 'search',
                    description: 'Search words for a grocery product.',
                    properties: [new ArraySchema('terms', 'Search words, lowercase.', new StringSchema('term', 'One search word.'))],
                    requiredFields: ['terms'],
                ))
                ->withPrompt(
                    "A shopper in Finland wants to look up the price of a product they typed: \"{$query}\".\n"
                    ."Give 1 to 5 short lowercase words to search grocery receipt lines from Prisma, S-market\n"
                    ."and Lidl. Receipts are printed in Finnish, sometimes Swedish or English. Prefer word stems\n"
                    ."that match as substrings: огурец → kurkku, cucumber; молоко → maito, milk;\n"
                    .'сыр → juusto, cheese; хлеб → leipä, bread.'
                )
                ->withMaxTokens(300);

            if ($provider === Provider::Anthropic) {
                $request->withProviderOptions(['use_tool_calling' => true]);
            }

            $terms = $request->asStructured()->structured['terms'] ?? [];

            return array_values(array_filter(array_map('strval', is_array($terms) ? $terms : [])));
        } catch (Throwable $e) {
            Log::warning('Price lookup could not translate the query.', ['query' => $query, 'error' => $e->getMessage()]);

            return [];
        }
    }
}
