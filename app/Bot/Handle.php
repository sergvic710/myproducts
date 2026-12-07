<?php

declare(strict_types=1);

namespace App\Bot;

use App\DataObjects\DueProduct;
use App\DataObjects\ReconciliationReport;
use App\DataObjects\ShoppingList;
use App\DataObjects\WalletExpense;
use App\Exceptions\WalletException;
use App\Jobs\ProcessReceipt;
use App\Jobs\SyncLidlReceipts;
use App\Models\History;
use App\Models\LidlAccount;
use App\Models\SGroupSession;
use App\Services\Lidl\LidlPlusClient;
use App\Services\Lidl\LidlSync;
use App\Services\PriceLookup;
use App\Services\SGroup\LoginParser;
use App\Services\SGroup\SGroupSync;
use App\Services\ShoppingListService;
use App\Services\Wallet\BudgetBakersClient;
use App\Services\Wallet\ReconciliationService;
use Carbon\CarbonImmutable;
use DefStudio\Telegraph\DTO\Photo;
use DefStudio\Telegraph\Handlers\WebhookHandler;
use DefStudio\Telegraph\Keyboard\Button;
use DefStudio\Telegraph\Keyboard\Keyboard;
use DefStudio\Telegraph\Keyboard\ReplyButton;
use DefStudio\Telegraph\Keyboard\ReplyKeyboard;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable;
use Throwable;

class Handle extends WebhookHandler
{
    /**
     * The labels on the menu under the message box.
     *
     * A reply keyboard sends its label as an ordinary message, not a command,
     * so these strings are matched in handleChatMessage(). Changing one here
     * changes what the button does, which is why they are constants.
     */
    private const MENU_SHOPLIST = 'Shopping list';

    private const MENU_RECEIPT = 'Receipt';

    private const MENU_CHECK = 'Check history';

    private const MENU_FAV = 'Favorites';

    /**
     * Also where the menu gets installed: a reply keyboard arrives attached to
     * a message and then stays in the chat until it is replaced.
     */
    public function start(): void
    {
        $this->chat
            ->message('Hello. Send me a receipt as a PDF file or as a photo, or use the menu below.')
            ->replyKeyboard($this->menu())
            ->send();
    }

    /**
     * Ask for a receipt.
     *
     * Uploading works without this — a PDF or photo sent to the bot is read
     * whether or not anything was typed first. The command exists so that the
     * feature is discoverable from the menu rather than being folklore.
     */
    public function receipt(string $parameter = ''): void
    {
        if (! $this->isKnownChat()) {
            $this->reply('Unknown command. Send me a receipt as a PDF file or as a photo.');

            return;
        }

        $this->chat
            ->message('Send the receipt now — a PDF file or a photo of it. I will read it and save what is on it.')
            ->replyKeyboard($this->menu())
            ->send();
    }

    /**
     * What the purchase history says is running out.
     *
     * The string parameter is not optional decoration: Telegraph calls a
     * command with the text after it ("/shoplist please"), so a method with no
     * parameter is a fatal error waiting for someone to type one.
     */
    public function shoplist(string $parameter = ''): void
    {
        if (! $this->isKnownChat()) {
            $this->reply('Unknown command. Send me a receipt as a PDF file or as a photo.');

            return;
        }

        $this->render(app(ShoppingListService::class)->due());
    }

    /**
     * Dismiss one item until its next predicted due date.
     *
     * This is the button's callback action. Telegraph can only dispatch a
     * callback to a public method, which means /snooze also exists as a typed
     * command — that is a side effect of the package, not an intention. It is
     * harmless: the id is validated and the chat guard applies either way.
     *
     * Callback parameters arrive as strings, hence the signature.
     */
    public function snooze(string $p = ''): void
    {
        if (! $this->isKnownChat()) {
            $this->reply('Unknown command. Send me a receipt as a PDF file or as a photo.');

            return;
        }

        if (! ctype_digit($p)) {
            $this->reply('Nothing to skip. Send /shoplist to see what is due.');

            return;
        }

        $service = app(ShoppingListService::class);
        $snoozed = $service->snooze((int) $p);

        $this->reply($snoozed === null
            ? 'That item is gone.'
            : sprintf('Skipped %s until %s.', $snoozed->name, $snoozed->dueDate->format('j M')));

        $this->render($service->due());
    }

    /**
     * Groceries paid for in Wallet with no receipt saved here.
     *
     * The parameter is Telegraph's, not ours — a command is always called with
     * whatever was typed after it. The range comes from the buttons.
     */
    public function checkhistory(string $parameter = ''): void
    {
        if (! $this->isKnownChat()) {
            $this->reply('Unknown command. Send me a receipt as a PDF file or as a photo.');

            return;
        }

        $this->chat
            ->message('Wallet against receipts — how far back should I look?')
            ->keyboard($this->rangeKeyboard())
            ->send();
    }

    /**
     * The range buttons' callback action.
     *
     * Public because Telegraph dispatches callbacks to public methods, which
     * means /checkdays exists as a typed command too — the same quirk as
     * /snooze, and harmless for the same reasons. It is not advertised.
     */
    public function checkdays(string $d = ''): void
    {
        if (! $this->isKnownChat()) {
            $this->reply('Unknown command. Send me a receipt as a PDF file or as a photo.');

            return;
        }

        $days = (int) $d;

        // An allowlist rather than a cast, so a button left over from an older
        // message cannot ask for a decade of records.
        if (! in_array($days, $this->ranges(), true)) {
            $this->reply('That range is no longer offered. Send /checkhistory.');

            return;
        }

        // Answer the tap before going near the network, or the button sits
        // there spinning for as long as Wallet takes.
        $this->reply('Checking Wallet…');

        $this->runCheck($days);
    }

    /**
     * Hand the bot an S-Etukortti login, or ask when receipts were last fetched.
     *
     *   /sgroup                          status
     *   /sgroup &lt;sessionId&gt; &lt;xsrf-token&gt; download every new receipt now
     *   /sgroup &lt;sessionId&gt; &lt;xsrf-token&gt; 2025-01-01   …starting from that date
     *
     * The two values are the `sessionId` and `xsrf-token` cookies of a browser
     * logged in at s-etukortti.fi. They are a working login to the S-ryhmä
     * account, so the message carrying them is deleted once they are stored.
     *
     * A session lives only 30–45 minutes, so this is the whole sync: one login,
     * one download, then the session is left to expire.
     */
    public function sgroup(string $parameter = ''): void
    {
        if (! $this->isKnownChat()) {
            $this->reply('Unknown command. Send me a receipt as a PDF file or as a photo.');

            return;
        }

        // The raw message, not Telegraph's $parameter: that one is cut after the
        // first "@", which a pasted cURL command can contain.
        $text = (string) preg_replace('/^\/sgroup(@\S+)?/i', '', trim((string) ($this->message?->text() ?? $parameter)));

        if (trim($text) === '') {
            $this->chat->message($this->sgroupStatus())->send();

            return;
        }

        $login = app(LoginParser::class)->parse($text);

        if ($login === null) {
            $this->forgetMessage();
            $this->chat->message(
                "I could not find both cookies in that. Send either\n/sgroup &lt;sessionId&gt; &lt;xsrf-token&gt;\n"
                ."or /sgroup followed by the whole \"Copy as cURL\" of a request to api.s-etukortti.fi.\n"
                .'Add a date (YYYY-MM-DD) to fetch older receipts too.'
            )->send();

            return;
        }

        $from = $login['from'];

        $session = SGroupSession::create([
            'session_id' => $login['session_id'],
            'xsrf_token' => $login['xsrf_token'],
            'telegraph_chat_id' => $this->chat->id,
        ]);

        $this->forgetMessage();

        $sync = app(SGroupSync::class);

        // Inside the webhook: an exception here would make Telegram retry the
        // whole update, and with it the cookies, so any failure is a reply.
        // Only one cheap request runs here; the download itself is queued.
        try {
            if (($refused = $sync->check($session)) !== null) {
                $this->chat->message("S-Etukortti did not accept that session ({$refused}).\n"
                    ."Log in again and send fresh cookies.\n"
                    .'Copy them from DevTools → Network → a request to api.s-etukortti.fi → Copy as cURL, '
                    .'not URL-decoded from the Cookies panel.')->send();

                return;
            }

            $from ??= $sync->defaultStart();
            $sync->queue($session, $from, $this->chat->id);
        } catch (Throwable $e) {
            Log::warning('S-Etukortti download after /sgroup failed.', ['error' => $e->getMessage()]);
            $this->chat->message('S-Etukortti did not answer properly: '.$e->getMessage()
                ."\nTry /sgroup again in a few minutes.")->send();

            return;
        }

        $this->chat->message("Session accepted. Downloading S-ryhmä receipts since {$from->toDateString()}…")->send();
    }

    private function sgroupStatus(): string
    {
        $how = "Log in at s-etukortti.fi, copy the sessionId and xsrf-token cookies and send:\n"
            .'/sgroup &lt;sessionId&gt; &lt;xsrf-token&gt;';

        $last = SGroupSession::max('last_ok_at');

        if (! $last) {
            return "S-ryhmä receipts have not been fetched yet.\n".$how;
        }

        $when = CarbonImmutable::parse($last)->timezone(config('app.display_timezone'))->format('j M H:i');

        return "S-ryhmä receipts last fetched {$when}.\n"
            ."A login lasts only about half an hour, so each fetch needs a fresh one:\n".$how;
    }

    /**
     * Remove the message that carried the session cookies. A bot may delete
     * messages in a private chat; if Telegram refuses, say so instead.
     */
    private function forgetMessage(): void
    {
        try {
            $this->chat->deleteMessage($this->messageId)->send();
        } catch (Throwable $e) {
            $this->chat->message('Saved, but I could not delete your message — please delete it yourself, it contains your login.')->send();
        }
    }

    /**
     * Connect Lidl Plus, or ask how the sync is doing.
     *
     *   /lidl                      status, or a login link when not connected
     *   /lidl login                a fresh login link
     *   /lidl <location>           finish the login with the redirect the browser got
     *   /lidl <location> 2025-01-01   …and fetch older receipts from that date
     *
     * The login is the Lidl Plus app's own (OAuth with PKCE). Its last step is a
     * redirect to com.lidlplus.app://callback?code=…, which a computer cannot
     * open, so the user copies that address from DevTools and sends it here.
     * The PKCE verifier waits in the cache, per chat, until then.
     */
    public function lidl(string $parameter = ''): void
    {
        if (! $this->isKnownChat()) {
            $this->reply('Unknown command. Send me a receipt as a PDF file or as a photo.');

            return;
        }

        // The raw message: Telegraph's $parameter is cut after the first "@".
        $text = trim((string) preg_replace('/^\/lidl(@\S+)?/i', '', trim((string) ($this->message?->text() ?? $parameter))));
        $cacheKey = "lidl.login.{$this->chat->id}";

        if ($text === '' || mb_strtolower($text) === 'login') {
            $account = LidlAccount::active();

            if ($text === '' && $account) {
                $last = $account->last_ok_at?->timezone(config('app.display_timezone'))->format('j M H:i') ?? 'not yet';
                $this->chat->message("Lidl Plus is connected. Last successful fetch: {$last}.\n"
                    ."New receipts are fetched every four hours.\nSend /lidl login to connect again.")->send();

                return;
            }

            $login = LidlPlusClient::newLogin();
            cache()->put($cacheKey, $login['verifier'], now()->addMinutes(30));

            $this->chat->html(
                "1. On a computer, open DevTools → Network (filter: All), then open this link and log in:\n"
                .'<a href="'.htmlspecialchars($login['url']).'">Log in to Lidl Plus</a>'."\n\n"
                ."2. At the end the browser offers to open the Lidl Plus app — press Cancel.\n\n"
                .'3. In Network press Ctrl+F, search <code>lidlplus.app</code> and copy the <code>location</code> value '
                ."(<code>com.lidlplus.app://callback?code=…</code>). Firefox shows it in the address bar instead.\n\n"
                ."4. Within 5 minutes send: /lidl &lt;that address&gt;\n"
                .'Add a date (YYYY-MM-DD) at the end to fetch older receipts too.'
            )->send();

            return;
        }

        $from = preg_match('/(?:^|\s)(\d{4}-\d{2}-\d{2})(?=\s|$)/', $text, $m) ? CarbonImmutable::parse($m[1]) : null;
        $code = preg_match('/code=([0-9A-Za-z_\-]+)/', $text, $m) || preg_match('/^([0-9A-Fa-f]{32,})\b/', $text, $m)
            ? $m[1]
            : null;
        $verifier = cache()->get($cacheKey);

        if ($code === null) {
            $this->chat->message('I could not find the code in that. Send /lidl to get a login link, then /lidl followed by the com.lidlplus.app://callback?code=… address.')->send();

            return;
        }

        if (! is_string($verifier)) {
            $this->chat->message('That login link has expired. Send /lidl for a new one.')->send();

            return;
        }

        // Inside the webhook: an exception here would make Telegram resend the
        // update, so every failure becomes a reply. Only the token exchange runs
        // here; the sync is queued.
        try {
            $tokens = LidlPlusClient::exchangeCode($code, $verifier);
        } catch (Throwable $e) {
            Log::warning('Lidl Plus login failed.', ['error' => $e->getMessage()]);
            $this->chat->message(htmlspecialchars($e->getMessage())."\nSend /lidl for a new link and finish within 5 minutes.")->send();

            return;
        }

        cache()->forget($cacheKey);

        LidlAccount::create([
            'refresh_token' => $tokens['refresh_token'],
            'access_token' => $tokens['access_token'],
            'access_expires_at' => now()->addSeconds($tokens['expires_in']),
            'telegraph_chat_id' => $this->chat->id,
        ]);

        $from ??= app(LidlSync::class)->defaultStart();

        SyncLidlReceipts::dispatch($from->toDateString(), $this->chat->id);

        $this->chat->message("Lidl Plus connected. Fetching receipts since {$from->toDateString()}…")->send();
    }

    protected function handleUnknownCommand(Stringable $message): void
    {
        $this->reply('Unknown command. Send me a receipt as a PDF file or as a photo.');
    }

    /**
     * Save the attached receipt and hand it to the queue.
     *
     * Nothing is parsed here: reading a receipt takes longer than the ~60s
     * after which Telegram retries the webhook.
     */
    protected function handleChatMessage(Stringable $message): void
    {
        // A reply-keyboard tap is an ordinary message whose text is the label.
        switch (trim((string) $message)) {
            case self::MENU_SHOPLIST:
                $this->shoplist();

                return;
            case self::MENU_RECEIPT:
                $this->receipt();

                return;
            case self::MENU_CHECK:
                $this->checkhistory();

                return;
            case self::MENU_FAV:
                $this->fav();

                return;
        }

        $document = $this->message?->document();
        // photos() holds the same picture in several sizes, largest last.
        $photo = $this->message?->photos()->last();
        $attachment = $document ?? $photo;

        if ($attachment === null) {
            // Plain text is a price question: standing in a shop, type
            // "kurkku" or "огурец" and get what it cost last time.
            $this->lookupPrice((string) $message);

            return;
        }

        $disk = Storage::disk((string) config('receipts.disk'));
        $directory = $disk->path((string) config('receipts.path'));

        // A document carries its own name, which is the same every time the
        // same file is sent, so it can be checked before spending a download.
        if ($document !== null) {
            $filename = $this->filename($document->filename(), $document->id());

            if (History::where('filename', $filename)->exists()) {
                $this->chat->message('This receipt is already saved.')->send();

                return;
            }

            $storedPath = $this->bot->store($attachment, $directory, $filename);
        } else {
            $filename = $this->storePhoto($attachment, $directory);

            if ($filename === null) {
                $this->chat->message('This receipt is already saved.')->send();

                return;
            }

            $storedPath = $directory.'/'.$filename;
        }

        $this->chat->message('Receipt received. Reading it now…')->send();

        ProcessReceipt::dispatch($storedPath, $filename, $this->chat->id);
    }

    /**
     * Download a photo and name it after what is in it, not where it came from.
     *
     * Telegram issues a fresh file id every time the same picture is sent, so a
     * name derived from the id makes a re-send look like a new receipt — that
     * is how two byte-identical Lidl photos ended up counted twice. Hashing the
     * bytes makes the name stable across re-sends, which in turn makes every
     * existing check work, since `filename` is already the dedupe key in
     * histories, wallet_records and ProcessReceipt.
     *
     * Returns null when this exact picture is already saved.
     */
    private function storePhoto(Photo $photo, string $directory): ?string
    {
        // Deterministic, so a retried webhook overwrites its own partial
        // download instead of littering the directory.
        $incoming = 'incoming_'.substr(sha1($photo->id()), 0, 16).'.jpg';
        $incomingPath = $this->bot->store($photo, $directory, $incoming);

        $hash = is_file($incomingPath) ? sha1_file($incomingPath) : false;

        if ($hash === false) {
            // Nothing to hash. Fall back to the old id-derived name rather than
            // dropping a receipt somebody just sent.
            return $this->filename(null, $photo->id());
        }

        $filename = 'photo_'.substr($hash, 0, 32).'.jpg';
        $finalPath = $directory.'/'.$filename;

        if (History::where('filename', $filename)->exists()) {
            @unlink($incomingPath);

            return null;
        }

        // The same bytes may already be on disk from an upload whose parse
        // never finished. Keep that copy and let this one go.
        if (is_file($finalPath)) {
            @unlink($incomingPath);

            return $filename;
        }

        rename($incomingPath, $finalPath);

        return $filename;
    }

    /**
     * Documents keep their own name.
     *
     * The file-id fallback is only reached when a photo cannot be hashed; see
     * storePhoto(), which names a picture after its contents.
     */
    private function filename(?string $documentName, string $fileId): string
    {
        $documentName = $documentName !== null ? trim($documentName) : '';

        if ($documentName !== '') {
            return substr(basename($documentName), -255);
        }

        return 'photo_'.substr(sha1($fileId), 0, 16).'.jpg';
    }

    /**
     * The shopping list is one chat that has used the bot before, not anyone
     * who finds it.
     *
     * Telegram chats are stored on first contact (see the security block in
     * config/telegraph.php), so by the time a command runs the row already
     * exists — what distinguishes a stranger is that it was created by this
     * very request. This stops a passer-by, not someone determined, who need
     * only send a second message. Tightening it further means an allowlist of
     * chat ids, and this is the one place that would change.
     */
    private function isKnownChat(): bool
    {
        return $this->chat->exists && ! $this->chat->wasRecentlyCreated;
    }

    /**
     * Show the list, replacing the previous one when this came from a button.
     *
     * A tap edits the message in place rather than sending another: the list is
     * one living thing, and five taps should not leave five copies of it in the
     * chat. messageId and callbackQueryId are typed properties that are only
     * initialised on the callback path, so isset() is the test, not null.
     */
    private function render(ShoppingList $list): void
    {
        $text = $this->format($list);
        $keyboard = $this->keyboard($list);

        if (isset($this->callbackQueryId)) {
            $this->chat->edit($this->messageId)->message($text)->keyboard($keyboard)->send();

            return;
        }

        $this->chat->message($text)->keyboard($keyboard)->send();
    }

    /**
     * Same edit-in-place rule as render(), for output that is already a string.
     */
    private function renderText(string $text): void
    {
        if (isset($this->callbackQueryId)) {
            $this->chat->edit($this->messageId)->message($text)->keyboard($this->rangeKeyboard())->send();

            return;
        }

        $this->chat->message($text)->keyboard($this->rangeKeyboard())->send();
    }

    private function format(ShoppingList $list): string
    {
        if ($list->trackedCount === 0) {
            return 'No products are watched yet. Tick <b>Time to buy</b> for the products '
                .'you want reminders about, in Products on the site.';
        }

        if ($list->candidateCount === 0) {
            return 'Nothing to predict yet. I need three purchases of a product on three '
                .'different days before I can guess when it runs out.';
        }

        if ($list->isEmpty()) {
            $text = sprintf('Nothing is due right now. Tracking %d products.', $list->candidateCount);

            return $list->snoozedCount > 0
                ? $text.sprintf(' %d skipped for now.', $list->snoozedCount)
                : $text;
        }

        $lines = ['<b>Time to buy</b>'];
        $number = 0;

        if ($list->overdue !== []) {
            $lines[] = '';
            $lines[] = '<b>Overdue</b>';

            foreach ($list->overdue as $item) {
                $lines[] = $this->line(++$number, $item);
            }
        }

        if ($list->dueSoon !== []) {
            $lines[] = '';
            $lines[] = '<b>Due soon</b>';

            foreach ($list->dueSoon as $item) {
                $lines[] = $this->line(++$number, $item);
            }
        }

        $lines[] = '';
        $lines[] = 'Tap an item to skip it until next time.';

        if ($list->snoozedCount > 0) {
            $lines[] = sprintf('%d skipped for now.', $list->snoozedCount);
        }

        return implode("\n", $lines);
    }

    private function line(int $number, DueProduct $item): string
    {
        $when = $item->isOverdue()
            ? sprintf('%d days over', $item->daysOverdue())
            : sprintf('in %d days', $item->daysUntilDue());

        if ($item->isOverdue() && $item->daysOverdue() === 0) {
            $when = 'due today';
        }

        return sprintf(
            '%d. %s — %s, usually every %d',
            $number,
            $this->escape($item->name),
            $when,
            $item->intervalDays,
        );
    }

    /**
     * One button per item, then a Refresh that also keeps the keyboard from
     * ever being empty — an edit with no buttons is not a clean way to clear
     * one, and this way the empty list needs no special case.
     *
     * Only the product id travels in the callback data. Telegram allows 64
     * bytes; a name in there would both risk that limit and go stale.
     */
    private function keyboard(ShoppingList $list): Keyboard
    {
        $keyboard = Keyboard::make();
        $limit = (int) config('shoplist.name_limit');

        foreach ($list->all() as $index => $item) {
            // Button labels are not parsed as HTML, so the raw name goes here.
            $keyboard = $keyboard->row([
                Button::make(sprintf('%d. %s', $index + 1, Str::limit($item->name, $limit)))
                    ->action('snooze')
                    ->param('p', $item->productId),
            ]);
        }

        return $keyboard->row([Button::make('Refresh')->action('shoplist')]);
    }

    /**
     * The two buttons pinned under the message box.
     *
     * This is a reply keyboard, not the inline one the shopping list uses: it
     * belongs to the chat rather than to a message, so it survives every later
     * message and does not compete with the per-item buttons. A message can
     * carry only one of the two, which is why the list never re-sends this.
     */
    /**
     * /price kurkku — the last price of a product in each shop. Plain text
     * does the same; the command is there for the menu and for discoverability.
     */
    public function price(string $parameter = ''): void
    {
        $this->lookupPrice($parameter);
    }

    private function lookupPrice(string $query): void
    {
        if (! $this->isKnownChat()) {
            $this->reply('Send me a receipt as a PDF file or as a photo.');

            return;
        }

        $query = trim($query);

        if ($query === '') {
            $this->chat->message('Type a product to see what it cost last time, e.g. <code>maito</code> or <code>огурец</code>.')->send();

            return;
        }

        $result = app(PriceLookup::class)->find($query);

        if ($result['products'] === []) {
            $this->chat->message(sprintf(
                "Never bought anything like <b>%s</b>.\nTo save a receipt, send a PDF or a photo.",
                htmlspecialchars($query),
            ))->send();

            return;
        }

        $lines = $this->priceLines($result['products']);

        if ($result['more'] > 0) {
            $lines[] = sprintf('…and %d more. Type a more exact name to narrow it down.', $result['more']);
        }

        $this->chat->message(implode("\n", $lines))->send();
    }

    /**
     * /fav — favorite products with their last price in each shop.
     */
    public function fav(): void
    {
        if (! $this->isKnownChat()) {
            $this->reply('Send me a receipt as a PDF file or as a photo.');

            return;
        }

        $result = app(PriceLookup::class)->favorites();

        if ($result['products'] === []) {
            $this->chat->message('No favorites yet. Star products under <b>Favorite</b> in Products on the site.')->send();

            return;
        }

        $lines = array_merge(['⭐ <b>Favorites</b>', ''], $this->priceLines($result['products']));

        if ($result['more'] > 0) {
            $lines[] = sprintf('…and %d more.', $result['more']);
        }

        $this->chat->message(implode("\n", $lines))->send();
    }

    /**
     * @param  list<array{name: string, unit: string, group: ?string, shops: list<array{shop: string, price: float, date: CarbonImmutable, sale: bool}>}>  $products
     * @return list<string>
     */
    private function priceLines(array $products): array
    {
        $lines = [];

        foreach ($products as $product) {
            $unit = $product['unit'] !== '' ? '/'.$product['unit'] : '';
            $lines[] = '<b>'.htmlspecialchars($product['name']).'</b>'
                .($product['group'] !== null ? ' <i>('.htmlspecialchars($product['group']).')</i>' : '');

            foreach ($product['shops'] as $shop) {
                $lines[] = sprintf(
                    '  %s — %s €%s · %s%s',
                    htmlspecialchars($shop['shop']),
                    number_format($shop['price'], 2),
                    htmlspecialchars($unit),
                    $shop['date']->format('d.m.Y'),
                    $shop['sale'] ? ' · on sale' : '',
                );
            }
        }

        return $lines;
    }

    private function menu(): ReplyKeyboard
    {
        return ReplyKeyboard::make()
            // Two rows rather than three across: "Check history" is the long
            // label, and three on one line wraps to unreadable on a phone.
            ->row([
                ReplyButton::make(self::MENU_SHOPLIST),
                ReplyButton::make(self::MENU_RECEIPT),
            ])
            ->row([
                ReplyButton::make(self::MENU_FAV),
                ReplyButton::make(self::MENU_CHECK),
            ])
            ->resize()
            ->persistent();
    }

    /**
     * @return list<int>
     */
    private function ranges(): array
    {
        return array_values(array_map(intval(...), (array) config('checkhistory.ranges')));
    }

    private function rangeKeyboard(): Keyboard
    {
        return Keyboard::make()->row(array_map(
            static fn (int $days): Button => Button::make($days.' days')
                ->action('checkdays')
                ->param('d', $days),
            $this->ranges(),
        ));
    }

    /**
     * Note this asks isConfigured(), not budgetbakers.enabled. That flag turns
     * *pushing* off, and this reads — in fact a check is at its most useful
     * exactly when pushing is off, because then it is the only thing telling
     * you what Wallet knows that the app does not.
     */
    private function runCheck(int $days): void
    {
        if (! app(BudgetBakersClient::class)->isConfigured()) {
            $this->renderText('Wallet is not connected. Set BUDGETBAKERS_TOKEN.');

            return;
        }

        try {
            $report = app(ReconciliationService::class)->check($days);
        } catch (WalletException $e) {
            Log::warning('Could not check Wallet history.', ['error' => $e->getMessage()]);

            $this->renderText('Could not check Wallet: '.$this->escape($e->getMessage()));

            return;
        }

        $this->renderText($this->formatReport($report));
    }

    private function formatReport(ReconciliationReport $report): string
    {
        $since = $report->since->format('j M');

        if ($report->total() === 0) {
            return sprintf('No Groceries expenses in Wallet since %s.', $since);
        }

        if ($report->isClean()) {
            return sprintf('All %d Groceries expenses since %s have a receipt.', $report->total(), $since);
        }

        $lines = [
            '<b>Wallet against receipts</b>',
            sprintf(
                'Since %s — %d Groceries expenses, %d with a receipt.',
                $since,
                $report->total(),
                count($report->matched),
            ),
        ];

        if ($report->missing !== []) {
            $lines[] = '';
            $lines[] = sprintf(
                '<b>No receipt (%d) — %.2f EUR</b>',
                count($report->missing),
                $report->missingTotal(),
            );

            $seen = [];
            $max = (int) config('checkhistory.max_lines');

            foreach (array_slice($report->missing, 0, $max) as $expense) {
                $key = $expense->shopId.'|'.$expense->date;
                $seen[$key] = ($seen[$key] ?? 0) + 1;

                $lines[] = $this->missingLine($expense, $seen[$key]);
            }

            if (count($report->missing) > $max) {
                $lines[] = sprintf('…and %d more.', count($report->missing) - $max);
            }
        }

        if ($report->unknownShop !== []) {
            $lines[] = '';
            $lines[] = sprintf('<b>Unknown payee (%d)</b>', count($report->unknownShop));

            foreach ($report->unknownByPayee() as $row) {
                $lines[] = sprintf(
                    '%s — %d expenses, %.2f EUR',
                    $this->escape($row['payee']),
                    $row['count'],
                    $row['total'],
                );
            }

            $lines[] = 'Set a Wallet payee on the matching shop, or add the shop.';
        }

        foreach ($report->ambiguousPayees as $payee) {
            $lines[] = sprintf('"%s" is claimed by two shops — check Shops.', $this->escape($payee));
        }

        if ($report->matched !== []) {
            $lines[] = '';
            $lines[] = sprintf('%d matched a receipt.', count($report->matched));
        }

        return $this->fit($lines);
    }

    private function missingLine(WalletExpense $expense, int $nthThatDay): string
    {
        return sprintf(
            '%s — %s — %.2f%s',
            CarbonImmutable::parse($expense->date)->format('j M'),
            $this->escape($expense->label()),
            $expense->amount,
            // Two expenses at one shop on one day is not a duplicate report,
            // it is a second trip. Saying so stops it reading as a bug.
            $nthThatDay > 1 ? sprintf(' (%d%s that day)', $nthThatDay, $this->ordinal($nthThatDay)) : '',
        );
    }

    private function ordinal(int $n): string
    {
        return match (true) {
            $n % 100 >= 11 && $n % 100 <= 13 => 'th',
            $n % 10 === 1 => 'st',
            $n % 10 === 2 => 'nd',
            $n % 10 === 3 => 'rd',
            default => 'th',
        };
    }

    /**
     * Telegram counts characters and max_lines counts lines, so the line cap
     * alone cannot promise anything — payee names are whatever Wallet holds.
     * Drop lines off the end until it fits, keeping the tail note honest.
     *
     * @param  list<string>  $lines
     */
    private function fit(array $lines): string
    {
        $limit = (int) config('checkhistory.char_limit');
        $text = implode("\n", $lines);

        while (mb_strlen($text) > $limit && count($lines) > 3) {
            array_splice($lines, -1);
            $text = implode("\n", $lines)."\n…trimmed to fit.";
        }

        return $text;
    }

    /**
     * Messages go out with HTML parse mode (config/telegraph.php), and product
     * names are whatever the receipt said — "Ben & Jerry's" is a 400 from
     * Telegram if it is not escaped. Button labels must NOT go through this.
     */
    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
