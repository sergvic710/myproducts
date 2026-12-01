<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\ProductGrouper;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Groups the products new receipts brought in. Dispatched after every saved
 * receipt that left an ungrouped product behind; unique, so a backfill of a
 * hundred receipts queues it once rather than a hundred times. Unique only
 * until it starts, so it can queue its own follow-up.
 *
 * One batch per run keeps it well inside the database queue's 90 s
 * retry_after; when more are pending it queues itself again. A failed request
 * is logged and dropped — the products stay pending and the next receipt
 * tries again, so a model outage never fails or delays a receipt.
 */
class AssignProductGroups implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function handle(ProductGrouper $grouper): void
    {
        try {
            $grouper->next();
        } catch (Throwable $e) {
            Log::warning('Could not group products; they stay pending.', ['error' => $e->getMessage()]);

            return;
        }

        if ($grouper->pending()->exists()) {
            self::dispatch();
        }
    }
}
