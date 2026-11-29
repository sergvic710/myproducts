<?php

declare(strict_types=1);

namespace App\Services\Lidl;

use App\Exceptions\LidlAuthException;
use App\Jobs\ImportLidlReceipt;
use App\Models\History;
use App\Models\LidlAccount;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use DefStudio\Telegraph\Models\TelegraphChat;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lists Lidl Plus receipts and queues the ones not saved yet.
 *
 * Unlike S-Etukortti this needs no one at the keyboard: the refresh token
 * renews the access, so it runs on a schedule (routes/console.php) as well as
 * right after a /lidl login. The list is newest first, so paging stops at the
 * first receipt older than the start date.
 */
class LidlSync
{
    /**
     * @return array{queued: int, skipped: int}|null null when there is no usable login
     */
    public function run(?CarbonImmutable $from = null, ?int $chatId = null): ?array
    {
        $account = LidlAccount::active();

        if (! $account || ! config('lidl.enabled')) {
            return null;
        }

        $from = ($from ?? $this->defaultStart())->startOfDay();
        $client = new LidlPlusClient($account);
        $queued = $skipped = 0;

        try {
            for ($page = 1; ; $page++) {
                $list = $client->tickets($page);

                foreach ($list['tickets'] as $ticket) {
                    $id = (string) ($ticket['id'] ?? '');
                    $date = LidlReceiptReader::date((string) ($ticket['date'] ?? ''));

                    if ($date->lt($from)) {
                        break 2;
                    }

                    if ($id === '' || ImportLidlReceipt::alreadySaved($id)) {
                        continue;
                    }

                    if ($this->looksUploaded($date, (float) ($ticket['totalAmount'] ?? 0))) {
                        $skipped++;

                        continue;
                    }

                    ImportLidlReceipt::dispatch($id, $chatId);
                    $queued++;
                }

                if ($list['tickets'] === [] || $page * max(1, $list['size']) >= $list['totalCount']) {
                    break;
                }
            }
        } catch (LidlAuthException $e) {
            $this->expire($account, $e->getMessage());

            return null;
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    /**
     * Mark the login dead and say so once, in the chat that made it. Unlike an
     * S-Etukortti session this is not routine: the refresh token should keep
     * working, so its end needs the user.
     */
    public function expire(LidlAccount $account, string $reason = ''): void
    {
        $account->refresh();

        if ($account->expired_at !== null) {
            return;
        }

        $account->forceFill(['expired_at' => now(), 'access_token' => null])->save();

        Log::warning('Lidl Plus login expired.', [
            'account' => $account->id,
            'last_ok_at' => $account->last_ok_at?->toIso8601String(),
            'reason' => $reason,
        ]);

        $chat = $account->telegraph_chat_id ? TelegraphChat::find($account->telegraph_chat_id) : null;

        try {
            $chat?->message(
                'The Lidl Plus login stopped working'.($reason !== '' ? ' ('.htmlspecialchars($reason).')' : '')
                .", so Lidl receipts are not being fetched.\nSend /lidl to log in again."
            )->send();
        } catch (Throwable $e) {
            Log::warning('Could not send the Telegram reply.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * A few days before the newest Lidl Plus receipt saved — a receipt can reach
     * the list after a later one. With none yet, the configured window, but
     * starting after the newest Lidl receipt saved some other way (a PDF or a
     * photo), so the first sync does not save those purchases again.
     */
    public function defaultStart(): CarbonImmutable
    {
        $prefix = config('lidl.filename_prefix');
        $latest = History::where('filename', 'like', $prefix.'%')->max('date');

        if ($latest) {
            return CarbonImmutable::parse(substr((string) $latest, 0, 10))->subDays((int) config('lidl.overlap_days'));
        }

        $start = CarbonImmutable::today()->subDays((int) config('lidl.initial_days'));
        $shopId = $this->shopId();
        $uploaded = $shopId
            ? History::where('shop_id', $shopId)->where('filename', 'not like', $prefix.'%')->max('date')
            : null;

        return $uploaded
            ? $start->max(CarbonImmutable::parse(substr((string) $uploaded, 0, 10))->addDay())
            : $start;
    }

    /**
     * The same purchase already saved from a PDF or photo: a Lidl receipt on the
     * same day whose lines add up to the same total. Only matters for a range
     * reaching back before the first sync (a /lidl with a date).
     */
    private function looksUploaded(CarbonImmutable $date, float $total): bool
    {
        $shopId = $this->shopId();

        if (! $shopId || $total <= 0) {
            return false;
        }

        return History::where('shop_id', $shopId)
            ->whereDate('date', $date->toDateString())
            ->where('filename', 'not like', config('lidl.filename_prefix').'%')
            ->get(['filename', 'total'])
            ->groupBy('filename')
            ->contains(fn ($lines): bool => abs((float) $lines->sum('total') - $total) < 0.015);
    }

    private function shopId(): ?int
    {
        $id = Shop::whereRaw('LOWER(name) = ?', [mb_strtolower((string) config('lidl.shop'))])->value('id');

        return $id === null ? null : (int) $id;
    }
}
