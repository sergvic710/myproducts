<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ProductGroup;
use App\Services\ProductGrouper;
use Illuminate\Console\Command;
use Throwable;

/**
 * Put every product not yet looked at into a group, in batches, right here.
 * New receipts do this on their own (AssignProductGroups); this is for the
 * products that existed before groups did, or to catch up after an outage.
 */
class GroupProductsCommand extends Command
{
    protected $signature = 'products:group
                            {--batch= : Products per request (default RECEIPT_GROUP_BATCH, 80)}';

    protected $description = 'Put products into groups (Bananas, Cucumbers…) for the shopping list';

    public function handle(ProductGrouper $grouper): int
    {
        $pending = $grouper->pending()->count();

        if ($pending === 0) {
            $this->info('Every product has been looked at already. Change groups in the admin panel.');

            return self::SUCCESS;
        }

        $this->line("{$pending} product(s) to look at.");
        $batch = $this->option('batch') !== null ? (int) $this->option('batch') : null;
        $done = 0;

        while (true) {
            try {
                $n = $grouper->next($batch);
            } catch (Throwable $e) {
                $this->error('The model request failed: '.$e->getMessage());
                $this->line("{$done} done; run the command again to continue.");

                return self::FAILURE;
            }

            if ($n === 0) {
                break;
            }

            $done += $n;
            $this->line("  {$done} / {$pending}");
        }

        $this->info(sprintf('Done: %d product(s) in %d group(s).', $done, ProductGroup::count()));

        return self::SUCCESS;
    }
}
