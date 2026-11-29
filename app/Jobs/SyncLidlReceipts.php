<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\NotifiesTelegram;
use App\Services\Lidl\LidlSync;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The sync run right after a /lidl login, off the webhook, ending in one
 * summary so a login that finds nothing new still gets an answer. Listing is
 * one request per 25 receipts, so even the whole history stays far under the
 * queue's 90 s retry_after.
 */
class SyncLidlReceipts implements ShouldQueue
{
    use NotifiesTelegram;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(
        public readonly ?string $from,
        public readonly ?int $telegraphChatId,
    ) {}

    public function handle(LidlSync $sync): void
    {
        $from = $this->from ? CarbonImmutable::parse($this->from) : $sync->defaultStart();
        $result = $sync->run($from, $this->telegraphChatId);

        // null: the login failed and LidlSync::expire() has already said so.
        if ($result === null) {
            return;
        }

        $message = $result['queued'] === 0
            ? "Lidl Plus: no new receipts since {$from->toDateString()}."
            : "Lidl Plus: {$result['queued']} new receipt(s) since {$from->toDateString()}, reading them now.";

        if ($result['skipped'] > 0) {
            $message .= "\n{$result['skipped']} skipped: already saved from a PDF or photo with the same date and total.";
        }

        $this->notify($message."\nFrom now on new receipts are fetched automatically.");
    }
}
