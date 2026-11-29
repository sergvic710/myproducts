<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\LidlAccount;
use App\Services\Lidl\LidlSync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Queue new Lidl Plus receipts. Scheduled every few hours in routes/console.php;
 * the refresh token from the last /lidl login keeps it working unattended.
 */
class LidlSyncCommand extends Command
{
    protected $signature = 'lidl:sync
                            {--from= : Start date (YYYY-MM-DD) instead of the last saved receipt}
                            {--quiet-chat : Do not report each imported receipt in Telegram}';

    protected $description = 'Fetch new receipts from Lidl Plus and queue them for import';

    public function handle(LidlSync $sync): int
    {
        $from = $this->option('from') ? CarbonImmutable::parse((string) $this->option('from')) : null;
        $chatId = $this->option('quiet-chat') ? null : LidlAccount::active()?->telegraph_chat_id;

        $result = $sync->run($from, $chatId);

        if ($result === null) {
            $this->warn('No working Lidl Plus login. Send /lidl to the bot.');

            // Not a failure: the scheduled run simply has nothing to do.
            return self::SUCCESS;
        }

        $this->info("Queued {$result['queued']} new receipt(s), skipped {$result['skipped']} already uploaded.");

        return self::SUCCESS;
    }
}
