<?php

declare(strict_types=1);

namespace App\Services\SGroup;

use App\Exceptions\SGroupSessionExpiredException;
use App\Jobs\FetchSGroupMonth;
use App\Jobs\ImportSGroupReceipt;
use App\Jobs\ReportSGroupFetch;
use App\Models\History;
use App\Models\SGroupSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

/**
 * Downloads new S-Etukortti receipts while the session is still alive.
 *
 * An S-Etukortti session dies 30–45 minutes after the browser login and
 * requests do not extend it, so nothing here can run on a schedule. The flow
 * is one burst per login: /sgroup → every new receipt's text is downloaded at
 * once → reading and saving happen later on the queue, with no session.
 *
 * The download is cut into one job per calendar month, chained, so each job
 * stays well under the queue's retry_after (90 s) and a long backfill is never
 * picked up twice by the next minute's worker.
 */
class SGroupSync
{
    /**
     * One cheap request: is this session usable right now? A refused one is
     * marked expired.
     */
    /**
     * @return string|null null when usable, otherwise what the API answered
     */
    public function check(SGroupSession $session): ?string
    {
        try {
            (new SEtukorttiClient($session))->receipts(CarbonImmutable::today(), CarbonImmutable::today());

            return null;
        } catch (SGroupSessionExpiredException $e) {
            Log::warning('S-Etukortti refused a new session.', ['session' => $session->id, 'answer' => $e->getMessage()]);
            $this->expire($session);

            return $e->getMessage();
        }
    }

    /**
     * Queue the download as a chain of month jobs, ending in one Telegram
     * summary. Used by the bot, where the webhook must answer quickly.
     */
    public function queue(SGroupSession $session, ?CarbonImmutable $from = null, ?int $chatId = null): void
    {
        $from ??= $this->defaultStart();
        $key = $this->counterKey($session);

        cache()->put($key, 0, now()->addDay());

        $jobs = array_map(
            fn (array $range): FetchSGroupMonth => new FetchSGroupMonth(
                $session->id,
                $range[0]->toDateString(),
                $range[1]->toDateString(),
                $chatId,
                $key,
            ),
            $this->months($from),
        );

        Bus::chain([...$jobs, new ReportSGroupFetch($session->id, $from->toDateString(), $chatId, $key)])->dispatch();
    }

    /**
     * Download everything at once, in this process. Used by the artisan
     * command, where nothing limits how long a step may take.
     *
     * @return int|null receipts queued for import, or null when there is no usable session
     */
    public function run(?CarbonImmutable $from = null, bool $notify = true): ?int
    {
        $session = SGroupSession::active();

        if (! $session || ! config('sgroup.enabled')) {
            return null;
        }

        $chatId = $notify ? $session->telegraph_chat_id : null;
        $queued = 0;

        try {
            foreach ($this->months($from ?? $this->defaultStart()) as [$start, $end]) {
                $queued += $this->fetch($session, $start, $end, $chatId);
            }
        } catch (SGroupSessionExpiredException) {
            $this->expire($session);

            return null;
        }

        return $queued;
    }

    /**
     * List one range, download the text of every receipt not saved yet and
     * queue it for import. The import job needs no session.
     *
     * @throws SGroupSessionExpiredException
     */
    public function fetch(SGroupSession $session, CarbonImmutable $start, CarbonImmutable $end, ?int $chatId): int
    {
        $client = new SEtukorttiClient($session);
        $queued = 0;

        foreach ($client->receipts($start, $end) as $row) {
            $id = (string) ($row['receiptId'] ?? '');

            if ($id === '' || ImportSGroupReceipt::alreadySaved($id)) {
                continue;
            }

            ImportSGroupReceipt::dispatch($client->receipt($id), $chatId);
            $queued++;
        }

        return $queued;
    }

    /**
     * Mark the session dead. Quietly: with sessions this short, expiry is the
     * normal end of every login, not an event worth a message.
     */
    public function expire(SGroupSession $session): void
    {
        if ($session->expired_at !== null) {
            return;
        }

        $session->forceFill(['expired_at' => now()])->save();

        Log::info('S-Etukortti session expired.', [
            'session' => $session->id,
            'last_ok_at' => $session->last_ok_at?->toIso8601String(),
        ]);
    }

    public function defaultStart(): CarbonImmutable
    {
        // A few days before the newest S-Etukortti receipt already saved: a
        // receipt can reach the archive after a later one. With none saved
        // yet, the configured initial window.
        $latest = History::where('filename', 'like', config('sgroup.filename_prefix').'%')->max('date');

        return $latest
            ? CarbonImmutable::parse(substr((string) $latest, 0, 10))->subDays((int) config('sgroup.overlap_days'))
            : CarbonImmutable::today()->subDays((int) config('sgroup.initial_days'));
    }

    public function counterKey(SGroupSession $session): string
    {
        return "sgroup.fetch.{$session->id}";
    }

    /**
     * Calendar-month slices from $from to today, both ends inclusive.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function months(CarbonImmutable $from): array
    {
        $to = CarbonImmutable::today();
        $ranges = [];

        for ($start = $from->startOfDay(); $start->lte($to); $start = $start->startOfMonth()->addMonth()) {
            $ranges[] = [$start, $start->endOfMonth()->startOfDay()->min($to)];
        }

        return $ranges;
    }
}
