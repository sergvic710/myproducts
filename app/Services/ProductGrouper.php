<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Models\ProductGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Prism;
use Prism\Prism\Schema\ArraySchema;
use Prism\Prism\Schema\NumberSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

/**
 * Puts products into groups: "BANAANI", "Banaani Chiquita" and "Luomubanaani"
 * all become Bananas, so the shopping list sees one habit, not three.
 *
 * Only products never looked at (`grouped_at` null) are sent, a batch per text
 * request, with the existing group names so the model reuses them. Every
 * product in a batch that was answered is marked, the ones left without a
 * group too: "no group" is a decision, not something to ask about again.
 * A failed request throws and marks nothing, so the batch is simply tried
 * again next time.
 *
 * Groups set by hand are never touched: setting one marks the product.
 */
class ProductGrouper
{
    /** @return Builder<Product> */
    public function pending()
    {
        return Product::query()->whereNull('grouped_at')->orderBy('id');
    }

    /**
     * Group the next batch of pending products.
     *
     * @return int products looked at (0 = nothing pending)
     */
    public function next(?int $batch = null): int
    {
        $products = $this->pending()
            ->with('category')
            ->limit(max(1, $batch ?? (int) config('receipts.group_batch')))
            ->get();

        if ($products->isEmpty()) {
            return 0;
        }

        $this->group($products);

        return $products->count();
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    public function group(Collection $products): void
    {
        $answer = $this->ask($products);
        $now = now();

        foreach ($products as $product) {
            $name = trim((string) ($answer[$product->id] ?? ''));

            $product->forceFill([
                'product_group_id' => $name === '' ? null : ProductGroup::named($name)->id,
                'grouped_at' => $now,
            ])->save();
        }
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<int, string> product id => group name, '' for none
     */
    private function ask(Collection $products): array
    {
        $groups = ProductGroup::orderBy('name')->pluck('name')->all();
        $provider = Provider::from((string) config('receipts.provider'));

        $lines = $products
            ->map(fn (Product $p): string => sprintf('%d | %s | %s', $p->id, $p->name, $p->category?->name ?? '-'))
            ->implode("\n");

        $request = Prism::structured()
            ->using($provider, (string) config('receipts.model'))
            ->withSchema(new ObjectSchema(
                name: 'groups',
                description: 'A group for each product.',
                properties: [new ArraySchema('products', 'One entry per product given.', new ObjectSchema(
                    name: 'product',
                    description: 'A product and its group.',
                    properties: [
                        new NumberSchema('id', 'The product id exactly as given.'),
                        new StringSchema('group', 'The group name, or an empty string for none.'),
                    ],
                    requiredFields: ['id', 'group'],
                ))],
                requiredFields: ['products'],
            ))
            ->withPrompt($this->prompt($groups, $lines))
            ->withMaxTokens(6000);

        if ($provider === Provider::Anthropic) {
            $request->withProviderOptions(['use_tool_calling' => true]);
        }

        $answer = [];

        foreach ($request->asStructured()->structured['products'] ?? [] as $row) {
            if (is_array($row) && isset($row['id'])) {
                $answer[(int) $row['id']] = (string) ($row['group'] ?? '');
            }
        }

        return $answer;
    }

    /**
     * @param  list<string>  $groups
     */
    private function prompt(array $groups, string $lines): string
    {
        return "These are products from Finnish grocery receipts (Prisma, S-market, Lidl), in Finnish as printed.\n"
            ."Put each into a group: what the product is, at the level a shopping list would use, so the\n"
            ."same thing bought in different shops, brands or packs lands in one group.\n\n"
            ."Rules:\n"
            ."- Group names are short generic English nouns, plural where natural: Bananas, Cucumbers,\n"
            ."  Tomatoes, Milk, Eggs, Rye bread, Ground coffee, Minced meat.\n"
            ."- Varieties of the same thing go together: mini cucumbers with Cucumbers, cherry tomatoes with\n"
            ."  Tomatoes, organic (luomu) with regular, any brand with any other.\n"
            ."- Different things stay apart: Milk is not Cream or Yogurt; Cucumbers are not Pickled cucumbers.\n"
            ."- Reuse an existing group whenever one fits, spelled exactly as listed.\n"
            ."- Use an empty group for things that are not a product you buy again: deposits (pantti),\n"
            ."  discounts and coupons, carrier bags; and when you cannot tell what the product is.\n\n"
            .'Existing groups: '.($groups === [] ? '(none yet)' : implode(', ', $groups))."\n\n"
            ."Products (id | name | category):\n".$lines;
    }
}
