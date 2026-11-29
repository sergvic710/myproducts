<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\SGroup\SGroupSync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Download new S-ryhmä receipts from S-Etukortti, in this process, with the
 * session last sent to the bot. Not scheduled — a session lasts only 30–45
 * minutes — so it is for a run by hand right after a /sgroup, for example to
 * backfill a long range. `/sgroup <sid> <xsrf> <from>` does the same from Telegram.
 */
class SGroupSyncCommand extends Command
{
    protected $signature = 'sgroup:sync
                            {--from= : Start date (YYYY-MM-DD) instead of the last saved receipt}
                            {--quiet-chat : Do not report each imported receipt in Telegram}';

    protected $description = 'Fetch new S-ryhmä receipts from S-Etukortti and queue them for import';

    public function handle(SGroupSync $sync): int
    {
        $from = $this->option('from') ? CarbonImmutable::parse((string) $this->option('from')) : null;

        $queued = $sync->run($from, notify: ! $this->option('quiet-chat'));

        if ($queued === null) {
            $this->warn('No active S-Etukortti session. Send /sgroup <sessionId> <xsrf-token> to the bot.');

            return self::FAILURE;
        }

        $this->info("Queued {$queued} new receipt(s).");

        return self::SUCCESS;
    }
}
