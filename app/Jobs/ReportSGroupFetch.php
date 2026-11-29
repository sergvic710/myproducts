<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\NotifiesTelegram;
use App\Models\SGroupSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The last link of the /sgroup download chain: one summary in Telegram, so a
 * login that finds nothing new still gets an answer.
 */
class ReportSGroupFetch implements ShouldQueue
{
    use NotifiesTelegram;
    use Queueable;

    public function __construct(
        public readonly int $sessionId,
        public readonly string $from,
        public readonly ?int $telegraphChatId,
        public readonly string $counterKey,
    ) {}

    public function handle(): void
    {
        $queued = (int) cache()->pull($this->counterKey, 0);
        $session = SGroupSession::find($this->sessionId);

        $message = match (true) {
            $session?->expired_at !== null => "S-Etukortti: the session expired before the download finished ({$queued} receipt(s) fetched).\n"
                .'Send /sgroup with a fresh login to fetch the rest.',
            $queued === 0 => "S-Etukortti: no new receipts since {$this->from}.",
            default => "S-Etukortti: {$queued} new receipt(s) downloaded, reading them now.",
        };

        $this->notify($message);
    }
}
