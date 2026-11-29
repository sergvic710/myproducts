<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\SGroupSessionExpiredException;
use App\Models\SGroupSession;
use App\Services\SGroup\SGroupSync;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Downloads one month of S-Etukortti receipts. One link of the chain that
 * SGroupSync::queue() builds after /sgroup; see there for why it is per month.
 */
class FetchSGroupMonth implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 20;

    // Below the database queue's retry_after (90 s), so a slow month is never
    // reserved a second time while it still runs.
    public int $timeout = 80;

    public function __construct(
        public readonly int $sessionId,
        public readonly string $start,
        public readonly string $end,
        public readonly ?int $telegraphChatId,
        public readonly string $counterKey,
    ) {}

    public function handle(SGroupSync $sync): void
    {
        $session = SGroupSession::find($this->sessionId);

        // Expired earlier in the chain: the rest of the months are skipped and
        // ReportSGroupFetch says the download stopped early.
        if (! $session || $session->expired_at !== null) {
            return;
        }

        try {
            $queued = $sync->fetch(
                $session,
                CarbonImmutable::parse($this->start),
                CarbonImmutable::parse($this->end),
                $this->telegraphChatId,
            );
        } catch (SGroupSessionExpiredException) {
            $sync->expire($session);

            return;
        }

        cache()->increment($this->counterKey, $queued);
    }
}
