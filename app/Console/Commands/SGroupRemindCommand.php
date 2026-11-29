<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SGroupSession;
use Carbon\CarbonImmutable;
use DefStudio\Telegraph\Models\TelegraphChat;
use Illuminate\Console\Command;

/**
 * A nudge to log in again: S-ryhmä receipts cannot be fetched without the
 * user, so after `sgroup.remind_after_days` without a fetch the chat that last
 * sent a login is reminded. Scheduled weekly in routes/console.php, which is
 * also why it needs no "already reminded" state — it fires at most once a week.
 */
class SGroupRemindCommand extends Command
{
    protected $signature = 'sgroup:remind';

    protected $description = 'Remind in Telegram to fetch S-ryhmä receipts when none were fetched recently';

    public function handle(): int
    {
        $days = (int) config('sgroup.remind_after_days');
        $latest = SGroupSession::latest('id')->first();

        // Never set up, or switched off: nothing to remind about.
        if ($days <= 0 || ! $latest?->telegraph_chat_id) {
            return self::SUCCESS;
        }

        $last = SGroupSession::max('last_ok_at');

        if ($last && CarbonImmutable::parse($last)->gt(now()->subDays($days))) {
            return self::SUCCESS;
        }

        TelegraphChat::find($latest->telegraph_chat_id)?->message(
            "Time to fetch S-ryhmä receipts.\n"
            ."Log in at s-etukortti.fi, copy the sessionId and xsrf-token cookies and send:\n"
            .'/sgroup &lt;sessionId&gt; &lt;xsrf-token&gt;'
        )->send();

        $this->info('Reminder sent.');

        return self::SUCCESS;
    }
}
