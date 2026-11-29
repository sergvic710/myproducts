<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\LidlAuthException;
use App\Jobs\Concerns\NotifiesTelegram;
use App\Models\History;
use App\Models\LidlAccount;
use App\Repositories\ProductRepository;
use App\Services\Lidl\LidlPlusClient;
use App\Services\Lidl\LidlReceiptReader;
use App\Services\Lidl\LidlSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Throwable;

/**
 * Fetches one Lidl Plus receipt, reads it and saves it — the Lidl counterpart
 * of ProcessReceipt, ending in the same repository and the same Wallet push.
 * Filename "lidl:<ticket id>", so every existing dedupe check applies.
 */
class ImportLidlReceipt implements ShouldBeUnique, ShouldQueue
{
    use NotifiesTelegram;
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public int $timeout = 80;

    public int $uniqueFor = 3600;

    public function __construct(
        public readonly string $ticketId,
        public readonly ?int $telegraphChatId = null,
    ) {}

    public function uniqueId(): string
    {
        return $this->ticketId;
    }

    public static function filename(string $ticketId): string
    {
        return config('lidl.filename_prefix').$ticketId;
    }

    public static function alreadySaved(string $ticketId): bool
    {
        return History::where('filename', self::filename($ticketId))->exists();
    }

    public function handle(LidlReceiptReader $reader, ProductRepository $repository, LidlSync $sync): void
    {
        if (self::alreadySaved($this->ticketId)) {
            return;
        }

        $account = LidlAccount::active();

        if (! $account) {
            // Logged out since the sync queued this; the next sync after /lidl lists it again.
            return;
        }

        try {
            $receipt = $reader->read((new LidlPlusClient($account))->ticket($this->ticketId));
        } catch (LidlAuthException $e) {
            $sync->expire($account, $e->getMessage());

            return;
        } catch (PrismRateLimitedException $e) {
            $this->release($e->retryAfter ?? 60);

            return;
        }

        $filename = self::filename($this->ticketId);
        $saved = $repository->saveReceipt($receipt, $filename);

        Log::info('Lidl Plus receipt saved.', [
            'filename' => $filename,
            'items' => $saved,
            'total' => $receipt->total,
        ]);

        PushReceiptToWallet::dispatch(
            $filename,
            $receipt->shop,
            $receipt->date->toDateString(),
            $receipt->total,
            $saved,
            $this->telegraphChatId,
        );

        $this->notify(sprintf(
            'Lidl Plus: saved %d items — %.2f EUR (%s)',
            $saved,
            $receipt->total,
            $receipt->date->toDateString(),
        ));
    }

    public function failed(?Throwable $e): void
    {
        Log::error('Lidl Plus receipt import failed.', ['ticket' => $this->ticketId, 'error' => $e?->getMessage()]);

        $this->notify("Could not import Lidl Plus receipt {$this->ticketId}: ".htmlspecialchars($e?->getMessage() ?? 'unknown error'));
    }
}
