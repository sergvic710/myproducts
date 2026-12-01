<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Wipe the purchase history, products and categories, to reload receipts from
 * the shop APIs on a clean slate.
 *
 * Kept: shops (with their Wallet settings), units, the Lidl Plus and
 * S-Etukortti logins, users and the bot's chats, and the receipt files under
 * storage/app/private/bot/docs. Recreated: the categories in
 * config('receipts.categories') plus the fallback.
 *
 * Irreversible: back the database up first. --dry-run only counts.
 */
class ResetReceiptsCommand extends Command
{
    protected $signature = 'receipts:reset
                            {--dry-run : Only show what would be deleted}
                            {--force : Do not ask for confirmation}';

    protected $description = 'Delete all purchase history, products and categories, and recreate the category list';

    /** Tables wiped, in an order the foreign keys allow. */
    private const TABLES = ['product_snoozes', 'histories', 'product_codes', 'wallet_records', 'products', 'product_groups', 'categories'];

    public function handle(): int
    {
        $tables = array_values(array_filter(self::TABLES, fn (string $t): bool => Schema::hasTable($t)));
        $media = Media::whereIn('model_type', [(new Product)->getMorphClass(), (new Category)->getMorphClass()]);
        $categories = $this->categories();

        $this->table(['What', 'Rows'], [
            ...array_map(fn (string $t): array => [$t, DB::table($t)->count()], $tables),
            ['product and category images', (clone $media)->count()],
        ]);
        $this->line('Categories afterwards: '.implode(', ', $categories));

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing deleted.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Delete all of the above? This cannot be undone — is the database backed up?')) {
            $this->warn('Cancelled.');

            return self::FAILURE;
        }

        // One by one, so Media Library removes each image's files too.
        (clone $media)->each(fn (Media $m) => $m->delete());

        DB::transaction(function () use ($tables, $categories): void {
            foreach ($tables as $table) {
                DB::table($table)->delete();
            }

            foreach ($categories as $name) {
                Category::create(['name' => $name]);
            }
        });

        $this->info('Done. Now reload the receipts, for example:');
        $this->line('  Lidl:     php artisan lidl:sync --from=2026-06-01 --quiet-chat   (or /lidl … 2026-06-01 in the bot)');
        $this->line('  S-ryhmä:  /sgroup <Copy as cURL> 2026-06-01 in the bot');
        $this->line('  Others:   send their receipt photos or PDFs to the bot again');

        return self::SUCCESS;
    }

    /** @return array<int, string> */
    private function categories(): array
    {
        $names = array_map('trim', (array) config('receipts.categories'));
        $names[] = (string) config('receipts.fallback_category');

        return array_values(array_unique(array_filter($names, fn (string $n): bool => $n !== '')));
    }
}
