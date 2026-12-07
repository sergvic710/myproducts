# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

GrociesApp is a grocery expense tracking system for Finnish stores (Prisma, Lidl). It combines a Laravel web UI, a Telegram bot for receipt uploads, multiple receipt parsers (PDF + OCR), optional AI-powered extraction (Mistral via Prism), and Google Drive sync.

## Development Commands

```bash
# Start everything concurrently (server, queue, logs, vite)
composer dev

# Individual services
php artisan serve
php artisan queue:listen
npm run dev
npm run build

# Database
php artisan migrate
php artisan tinker

# Tests (sqlite in-memory, no DB service needed)
php artisan test
php artisan test --filter=Receipt        # receipt pipeline only

# Read one receipt by hand (needs ANTHROPIC_API_KEY)
php artisan receipt:parse path/to/receipt.pdf
php artisan receipt:parse path/to/receipt.pdf --save

# Code style
./vendor/bin/pint

# Telegram bot (needs a public HTTPS url, see TELEGRAPH_WEBHOOK_URL)
php artisan telegraph:new-bot        # register a bot token
php artisan telegraph:set-webhook    # point Telegram at this app
php artisan telegraph:debug-webhook  # ask Telegram what it sees
php artisan telegraph:unset-webhook
php artisan bot:commands             # advertise the commands in the client command menu
php artisan bot:chats                # who has written to the bot, and who is allowed

# S-ryhmä receipts from S-Etukortti — normally just send /sgroup to the bot.
# A login lasts ~30-45 min, so these only work right after a /sgroup:
php artisan sgroup:sync                                  # download new receipts with the newest session
php artisan sgroup:sync --from=2025-01-01 --quiet-chat   # backfill without a Telegram message per receipt
php artisan sgroup:remind                                # the weekly "time to fetch" nudge (scheduled)

# Lidl Plus receipts — connect once with /lidl in the bot, then they sync every 4 hours
php artisan lidl:sync                                    # queue new receipts now (scheduled)
php artisan lidl:sync --from=2025-01-01 --quiet-chat     # backfill without a Telegram message per receipt

# Start over: wipe history, products and categories (back the DB up first)
php artisan receipts:reset --dry-run                     # show what would go
php artisan receipts:reset                               # asks before deleting

# Product groups for the shopping list are set by hand in the panel.
# Automatic grouping is off (RECEIPT_GROUP_PRODUCTS=false); this runs the model over every ungrouped product anyway:
php artisan products:group

# BudgetBakers Wallet
php artisan wallet:accounts          # list Wallet accounts + check each shop's settings
php artisan wallet:accounts --category=Groceries
```

## Docker Setup

The app runs in Docker with MariaDB. The DB host is `db`, user `superuser`. Use `docker-compose up` to start all services (app on :80, phpMyAdmin on :8080).

## Deployment (CI/CD)

`.github/workflows/deploy.yml` runs on every push to `main` (and by hand via *Run workflow*):

1. **test** — PHP 8.3 (the server's version), the whole `php artisan test` suite.
2. **deploy** (only if tests pass, GitHub environment `production`) — builds Vite assets, rsyncs `public/build/` to the server, runs `scripts/deploy.sh <sha>` over SSH, then smoke-tests `<APP_URL>/up` (repository variable `APP_URL`, default `https://groceapp.codetandem.com`).

Production: https://groceapp.codetandem.com/

`scripts/deploy.sh` runs in the app checkout on the server: maintenance mode → `git reset --hard <sha>` → `composer install --no-dev` → `migrate --force` → `optimize` + `filament:optimize` → `storage:link` → `queue:restart` → up → `telegraph:set-webhook` (after up, a failure only warns). On failure it brings the app back up. It can also be run by hand: `bash scripts/deploy.sh` deploys `origin/main`.

Repository secrets: `SSH_HOST`, `SSH_USER`, `SSH_PRIVATE_KEY`, `DEPLOY_PATH` (absolute path of the checkout), optional `SSH_PORT` (default 22) and `SSH_KNOWN_HOSTS` (otherwise `ssh-keyscan` is used).

The server is managed by HestiaCP and runs PHP directly (no Docker); deploy as the Hestia user that owns the site (PHP-FPM runs as that user, so no permission fixes are needed). The server runs **PHP 8.3** — the only version installed there; `composer.lock` needs 8.3+ (one package requires `^8.3.0`), and CI tests on 8.3 to match. **Every PHP path on the server is `/usr/bin/php8.3`**: a cron line pointing at a PHP binary that is not installed fails every minute with "No such file", silent apart from the cron mail — that is how the scheduler once never ran. Hestia ships several PHP versions and a per-user Composer, so repository variables `PHP_BIN` (e.g. `/usr/bin/php8.3`) and `COMPOSER_BIN` (e.g. `/home/<user>/.composer/composer`) pin them; the defaults are `php` and `composer` from PATH. Run the queue worker as a Hestia cron job every minute: `cd <DEPLOY_PATH> && /usr/bin/php8.3 artisan queue:work --stop-when-empty --max-time=55`. One-time server setup: clone the repo to `DEPLOY_PATH` with a remote the server can `git fetch` (deploy key), create `.env` (`APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, DB, `QUEUE_CONNECTION=database`, …), add the CI public key to the deploy user's `authorized_keys`.

## Architecture

**Core domain objects:**
- `History` — a line item from a receipt (links Product, Shop, price, date, amount)
- `Product` — a grocery item with Category and Unit
- `Shop` — a store (Prisma, Lidl, …). Shops are looked up by name; the parser can only return a shop that already exists in the table.

**Receipt processing pipeline:**
1. Receipt arrives via Telegram bot (`app/Bot/Handle.php`, PDF or photo) or Google Drive sync (`app/Services/ImportHistoryService.php`). The file is stored and `ProcessReceipt` is dispatched — nothing is parsed in the web request.
2. `app/Jobs/ProcessReceipt.php` (queued) runs `app/Services/Parser/AiReceiptParser.php`, which sends the file to an LLM via Prism and gets back structured JSON. The model reads PDF and images natively, so one parser covers every shop.

   Provider and model live in `config/receipts.php` (`RECEIPT_PROVIDER` + `RECEIPT_MODEL`). Any Prism provider that supports documents, images and structured output works: `anthropic`, `gemini`, `mistral`. Switching is an `.env` change.
3. `app/Repositories/ProductRepository.php::saveReceipt()` writes the `ParsedReceipt` DTO to the DB inside a transaction.
4. `ProcessReceipt` then dispatches `app/Jobs/PushReceiptToWallet.php`, which creates one expense in BudgetBakers Wallet. It is a separate job on purpose: the receipt is already committed, so a Wallet outage, an expired token or an unconfigured shop can never fail or roll back a receipt that was read correctly.

**Constrained values:** the parser passes `Shop::pluck('name')` and `Category::pluck('name')` to Claude as JSON-schema enums, so the model can only return shops and categories that already exist. Unknown categories fall back to `default` (`config/receipts.php`); an unknown shop raises `ReceiptParseException`. Units (`kpl`/`kg`/`l`) are the one thing still auto-created.

**Idempotency:** `histories.filename` is the dedupe key. `Handle`, `ProcessReceipt`, and `ImportHistoryService::existRecord()` all check it, and `saveReceipt()` uses `updateOrCreate`.

A **photo is named after its contents** — `photo_<sha1 of the bytes, 32 chars>.jpg`, in `Handle::storePhoto()`. Telegram issues a fresh file id every time the same picture is sent, so the old id-derived name let one receipt be saved twice; hashing the bytes makes the name stable across re-sends and so fixes every check at once, since they all key on `filename`. The photo has to be downloaded before it can be hashed, so the duplicate is caught after the download rather than before it. Documents keep their own name, which is already stable — the residual gap is the same PDF arriving under two different names.

**Deprecated, still on disk:** `app/Services/Parser/Prisma.php` (pdfparser regex), `app/Services/Parser/Lidl.php` (OCR Space), `app/Services/AiService.php` (Mistral). Nothing calls them.

**Telegram bot** is powered by `defstudio/telegraph`. Messages go out as Telegram HTML (`telegraph.default_parse_mode`): a literal `<` in a message — `/sgroup <sessionId>` — is an unknown tag and Telegram rejects the whole message, so write `&lt;…&gt;` and `htmlspecialchars()` anything from outside (an API's error text). Times in messages are shown in `config('app.display_timezone')` (Europe/Helsinki); the app and its database stay in UTC. The webhook handler is `App\Bot\Handle`. Documents and photos sent to the bot are stored to `storage/app/private/bot/docs/` (the `local` disk is rooted at `storage/app/private`) and queued for reading.

**Webhook security** — `App\Http\Middleware\VerifyTelegramWebhook` (in `telegraph.webhook.middleware`) runs before Telegraph sees an update. *Secret*: `TELEGRAPH_WEBHOOK_SECRET` is registered by `telegraph:set-webhook` (deploy.sh runs it) and every request must carry it in `X-Telegram-Bot-Api-Secret-Token`, else 403 — Telegraph registers the token but never checks it, and its published config names the key `secret` while `registerWebhook()` reads `secret_token`, so the old setting did nothing. *Chats*: `TELEGRAM_ALLOWED_CHATS` (comma-separated ids, `bot:chats` lists them) — any other chat, or an update without one, gets 204 and is dropped (a 2xx, so Telegram does not retry). Each check is off while its env value is empty. Changing the secret needs `php artisan optimize` (config is cached) and `telegraph:set-webhook`; until both, Telegram's requests fail with 403 and are retried, not lost.

A command is simply a public method on `Handle` — nothing registers it. `bot:commands` only advertises the list to Telegram for autocomplete. Callback buttons dispatch the same way, to a public method named by the button's `action`, which is why `/snooze` also exists as a typed command.

**Two kinds of keyboard, and they do not mix.** The menu under the message box (`Handle::menu()`, buttons `Shopping list`, `Receipt`, `Favorites` and `Check history`) is a *reply* keyboard: it belongs to the chat, survives every later message, and its taps arrive as ordinary text equal to the label — which is why `handleChatMessage()` matches them against `MENU_*` constants rather than treating them as commands. The shopping list's per-item buttons are an *inline* keyboard, which belongs to one message. A message carries only one `reply_markup`, so the two can never ride together; the menu is installed by `/start` and `/receipt` and simply persists while the list uses its own buttons.

**Price lookup (`/price`, or any plain text)** — standing in a shop, type "kurkku" or "огурец" and the bot answers with the last price of each matching product in each shop where it was bought: line total ÷ amount (so a discount is in it, flagged "on sale"), per its unit, with the date. Plain text that is not a menu label and carries no file is a price question — it used to get the upload hint, which now ends the "nothing found" answer instead. `App\Services\PriceLookup` matches the query against product names **and group names** (a group brings in all its products — "cucumber" finds Minikurkku too); when that finds nothing, typically a Russian or English query against Finnish receipt names, the receipt model turns it into a few receipt-style search stems, cached 30 days per query (a failed request is not cached). Positive lines only, so deposits and discount rows are never a price. At most 8 products, newest purchase first. Known chats only.

**Favorites (`/fav`, menu button `Favorites`)** — `products.favorite`, starred in the Products table (toggle column, bulk *Add to / Remove from favorites*, filter) or the product form. `/fav` lists them A–Z with the same per-shop last prices as the price lookup (`PriceLookup::favorites()`, at most 30). Separate from `shoplist`: wanting a price at hand and wanting a reminder are different things.

`/receipt` only asks for a file. Uploading has never needed a command — a PDF or photo sent to the bot is read either way — so the command exists for discoverability, not to gate the pipeline.

**BudgetBakers Wallet** — one receipt becomes one expense transaction: amount is the receipt total (negative), date is the receipt date, payee and category come from the shop.

*Wallet exposes no template API.* Templates exist only inside the Wallet apps — the MCP server's 20 tools and the REST OpenAPI spec have no template tool and no `/templates` path. So the `shops` row **is** the template: `wallet_account`, `wallet_category`, `wallet_payee`, editable in the shop CRUD and the Filament panel. A shop with an empty `wallet_account` is saved as usual and simply never pushed — you get a Telegram warning, not a failure.

Wallet also runs an MCP server (`https://mcp.wallet.budgetbakers.com`), but it needs OAuth 2.1 + PKCE (no `client_credentials` grant, so a queue worker cannot mint its own token) or a JSON-RPC handshake to reach exactly the three calls we need. `app/Services/Wallet/BudgetBakersClient.php` uses the REST API instead — same data, same token, same permissions.

Setup: generate a personal token at `web.budgetbakers.com/settings/mcp-server` and **enable the `records.create` scope there** — tokens are read-only by default and every push otherwise comes back `create permission not granted for records`. Put it in `BUDGETBAKERS_TOKEN`; `BUDGETBAKERS_ENABLED=false` or an empty token turns the whole thing off. Requires a Wallet Premium subscription. Note Wallet's own sync lag is up to 15 minutes, so a new transaction may not reach the mobile app immediately.

`wallet_records` is the push ledger, one row per receipt keyed by the same `filename` as `histories`. The row is claimed before the API call, so a retried job can tell a receipt that already reached Wallet (`created`/`skipped`) from one that never did.

**Checking the other direction (`/checkhistory`)** — `app/Services/Wallet/ReconciliationService.php` pulls Groceries expenses out of Wallet and asks whether a receipt exists here for that date and shop. Missing ones are a receipt to upload; a payee matching no shop is a shop to configure, so they are reported apart.

*Two filter shapes on one endpoint.* `GET /v1/api/records` wants `categoryId` as a **bare uuid** and `recordDate` **prefixed** `gte.`. Prefix the category `eq.` and the API answers **200 with zero records** — silently, which reads as "you bought nothing". `recordType=expense` is bare too, and filtering it server-side is what stops a refund being reported as a forgotten receipt. `limit` caps at 200; page on `nextOffset`, and stop when it fails to advance as well as when it is null.

*The payee is the only link back to a shop.* The push writes `wallet_payee ?: name`, so the reverse map unions both columns, lowercased, in two passes — an explicit `wallet_payee` has to beat another shop's incidental name. Neither column is unique, so a collision goes to the lowest shop id and is reported rather than swallowed.

*Receipts are counted, not merely looked for.* A receipt is a distinct `filename` (`histories` is one row per line item), and each day's receipts are spent one per expense — two trips to one shop on one day with a single receipt saved is one receipt missing, which a plain `exists()` cannot see. Amounts are deliberately never compared.

`/checkhistory` gates on the token alone and **ignores `BUDGETBAKERS_ENABLED`**: that flag stops *writing*, and a read is at its most useful precisely when pushing is off.

*Beware `histories.date`* — the migration says `->date()` but the column is a `timestamp` holding midnight, and the model has no cast, so it reads back `"2026-09-09 00:00:00"`. Use `whereDate()` and `substr($v, 0, 10)`; do not "optimise" the grouping into a raw `GROUP BY DATE(...)`, which is MySQL-only and breaks the sqlite suite.

**S-ryhmä receipts from S-Etukortti (`/sgroup`)** — receipts from Prisma, S-market and the other S-ryhmä shops are fetched from the API behind www.s-etukortti.fi, with no file upload. It is *not* a documented public API: these are the calls the site's own front end makes, authorised by replaying a browser login. It may change or stop without notice.

- *Auth.* Two cookies, `sessionId` (the login) and `xsrf-token`, plus the xsrf value repeated in an `x-csrf-token` header (double-submit CSRF). There is no refresh token: the user logs in at s-etukortti.fi with S-tunnus (one-time email/SMS code) and sends both cookie values to the bot as `/sgroup <sessionId> <xsrf-token>` — or pastes the whole Cookie header or "Copy as cURL" after `/sgroup`; `LoginParser` finds the two values in any of those, and reads the raw message rather than Telegraph's `$parameter`, which is cut after the first `@`. A refusal is answered with the HTTP status and the API's own error text, so a mangled copy, a dead login and a blocked address can be told apart. The client sends **no `Origin` or `Referer`**: the API checks Origin against its CORS list and answers a wrong one (`https://www.s-etukortti.fi` was) with 403 "Invalid CORS request"; without one, like curl, it is let through. They are a working login to the S-ryhmä account, so `sgroup_sessions` stores them with the `encrypted` cast (APP_KEY) and the bot deletes the message that carried them.
- *A session lives 30–45 minutes from login, and requests do not extend it* — measured: polled every 15 minutes, a session still answered at +30 min and was gone at +45. **So there is no scheduled sync and there cannot be one**; each `/sgroup` is one burst that downloads everything new while the login lives, and the session is then left to die. Expiry is therefore normal and silent: it only sets `expired_at`. A dead session is answered not with 401/403 but with an error envelope — `BAD_REQUEST` "Failed to get session by id" — and a mangled `sessionId` (copied URL-decoded from the DevTools Cookies panel) with HTTP 500 `INTERNAL_ERROR` "Failed to decrypt the string"; `SEtukorttiClient` treats all of these as an expired session.
- *Endpoints.* `GET /api/v1/receipts?startDate=&endDate=` (headers only: `receiptId`, `placeOfBusinessName`, `transactionStart` with offset, `totalAmount`) and `GET /api/v1/receipts/{receiptId}`, which adds `receiptData` — the receipt **as printed**, plain text, no EAN. Every answer is wrapped in `{data, status, errors, correlationId}`; anything but `status: OK` is a failure even on HTTP 200.
- *Pipeline.* `/sgroup` makes one cheap request in the webhook (`SGroupSync::check()`) to reject bad cookies at once, then `SGroupSync::queue()` dispatches a `Bus::chain` of `FetchSGroupMonth` jobs — one calendar month each, from three days before the newest saved S-Etukortti receipt (or the date given as a third argument) — ending in `ReportSGroupFetch`, the one Telegram summary. Per month because the database queue's `retry_after` is 90 s: a single long download job would be reserved a second time by the next minute's worker. Each month job lists the range and **downloads the detail of every new receipt right away**, dispatching `ImportSGroupReceipt` with the receipt itself, so reading and saving need no session and may run long after it is dead (an LLM rate limit, a backlog). A session that dies mid-chain makes the remaining months no-ops and the summary says so. `SGroupReceiptReader` turns the receipt into the same `ParsedReceipt` a PDF becomes, so `ProductRepository::saveReceipt()` and `PushReceiptToWallet` run unchanged. `ImportSGroupReceipt` is `ShouldBeUnique` per receipt id (cache lock), so two quick `/sgroup`s cannot save one receipt twice.
- *Reading.* Store, date and total come from the API fields. Line items come from `ReceiptTextParser`, a deterministic reader of the printed layout — but only when it is `certain`: any negative line (a discount, whose owner is a judgement call), any line it cannot place, or lines that do not add up to the total send the text to `AiReceiptParser::parseText()` instead. Categories: a product already in the table keeps its category; only names never seen before go to the model (`ProductCategorizer`, one text request per receipt), and a failed request falls back to `default` rather than failing the receipt.
- *Shop.* `ShopMatcher` maps "Prisma Itäkeskus" / "S-market Söderkulla" to the shop whose name the store name starts with (case-insensitive, whole word, longest wins). An unknown chain raises `unknownShop`, like the AI parser.
- *Dedupe.* `filename = s-etukortti:<receiptId>`. The PDFs S-ryhmä hands out are named after the same id (`2195275_63931899.pdf`), so `ImportSGroupReceipt::alreadySaved()` checks both names — exact `whereIn`, not `LIKE`, because the id contains `_` and LIKE escaping differs between MariaDB and sqlite.
- *Reminder.* Since only the user can log in, `sgroup:remind` (scheduled Sundays 18:00 Helsinki) messages the chat of the last `/sgroup` when nothing was fetched for `SGROUP_REMIND_AFTER_DAYS` (default 7, 0 = off). The schedule only runs if cron calls the scheduler: add a second Hestia cron job every minute, `cd <DEPLOY_PATH> && /usr/bin/php8.3 artisan schedule:run`.
- *Backfill.* `/sgroup <sessionId> <xsrf-token> 2025-01-01`, or `php artisan sgroup:sync --from=2025-01-01 --quiet-chat` on the server within the half hour after a `/sgroup` (it downloads in-process with the newest session).

**Lidl Plus receipts (`/lidl`, `lidl:sync`)** — Lidl receipts come from the API behind the Lidl Plus mobile app. *Not* a documented public API: these are the app's own calls, and the login is the app's own OAuth client. It may change or stop without notice.

- *Login.* OAuth 2 with PKCE against `accounts.lidl.com` as client `LidlPlusNativeClient` (Basic secret `secret`), scope `openid profile offline_access lpprofile lpapis`, redirect `com.lidlplus.app://callback`. A computer cannot open that redirect, so `/lidl` sends a login link (the PKCE verifier waits in the cache per chat, 30 min) and the user sends back the `location` the browser got — `/lidl com.lidlplus.app://callback?code=…` — from DevTools → Network (filter **All**: Fetch/XHR hides it) or Firefox's address bar. The code is single-use and lives ~5 minutes. reCAPTCHA guards the login page, which is why a person does this step and no headless browser does.
- *Tokens.* The access token lives 20 minutes (`expires_in: 1200`); the refresh token renews it and Lidl may hand back a new one each time, so `LidlPlusClient::accessToken()` always stores the newest — **under a cache lock**, because two jobs refreshing with the same single-use token at once would leave one holding a token Lidl has replaced, which reads as a dead login. Both tokens live in `lidl_accounts` with the `encrypted` cast. A refused refresh (`invalid_grant`) marks the row `expired_at` and the chat is told once to send `/lidl` again. How long a refresh token lives without use is not yet measured; the 4-hourly sync keeps it in use.
- *Endpoints.* `GET tickets.lidlplus.com/api/v2/FI/tickets?pageNumber=N&onlyFavorite=false` (25 a page, newest first, `totalCount`) and `GET …/api/v3/FI/tickets/{id}` with `htmlPrintedReceipt`. Headers as the Android app: `App-Version` (a real one — `LIDL_APP_VERSION`, fake values are refused), `Operating-System: Android`, `App: com.lidl.eci.lidlplus`, `Accept-Language`, `User-Agent: okhttp/5.4.0`.
- *Dates.* A ticket's `date` is the till's **local** time labelled `+00:00` (printed 15:00 in Helsinki, API `15:00+00:00`), so `LidlReceiptReader::date()` takes the first ten characters and never converts — converting would push late purchases to the next day.
- *Reading.* `LidlReceiptParser` reads the HTML by its attributes, no LLM: `span.article` carries `data-art-description` (full name; the printed text is cut off), `data-art-id` (EAN), `data-art-quantity` (a count, or kg with a decimal comma → unit `kg`), `data-unit-price`, and the printed line total. A second `span.article` line "3 x 0,49 EUR" and the plain "0,834 kg x 1,29 EUR/kg" line are skipped. `span.discount` "−0,60" comes off the article above it (price after discount, `discount_price`); a plain line "Bonuskuponki −1,00" is a receipt-wide discount, its own negative line; "Välisumma" is skipped; `YHTEENSÄ` is the total. Note this treats "Lidl Plus -säästösi" as **per item**, where `AiReceiptParser`'s prompt calls it basket-wide — on a PDF or photo the owner is unclear, in the HTML it is not. One product printed on two lines is merged into one row, because `saveReceipt()` keys lines on the product. Uncertain (unknown line, sum ≠ total) → the receipt's text goes to `AiReceiptParser::parseText()`. Categories as for S-ryhmä (`ProductCategorizer`). Each article's `data-art-id` goes on as `ParsedItem::$code` (see *Product codes*); lines are merged by that code when there is one.
- *Sync.* `LidlSync` pages until the first ticket older than the start, queueing `ImportLidlReceipt` (`ShouldBeUnique` per ticket) for each new id; the job fetches the detail itself — the refresh token makes that safe at any time. Start: three days before the newest `lidl:` receipt; for the first sync, `LIDL_INITIAL_DAYS` (60) back but never before the day after the newest Lidl receipt saved from a PDF or photo. A ticket whose date and total match a non-`lidl:` Lidl receipt is skipped and counted, so a backfill does not double earlier uploads. `/lidl` queues `SyncLidlReceipts` (one Telegram summary); the schedule runs `lidl:sync` at 01:17, 05:17, … Helsinki time.
- *Shop.* Every receipt is saved under the shop named `LIDL_SHOP` (default `Lidl`), which must exist.

**Product codes (`product_codes`)** — article codes printed on receipts, per shop: `product_id`, `shop_id`, `code`, unique on (code, shop). Per shop rather than a column on `products`, because only some codes are real EANs (6413467282508 is the same everywhere) while Lidl's weighed goods, bakery and own lines carry short internal numbers (50005 bananas, 0121471 croissant) that mean something only at Lidl, and one product gathers several codes over time. `ProductRepository::product()` looks a line up by its code at that shop first, then by name as before, and remembers a new code for the product it lands on — so a product a shop renames on its receipts stays one product. Only Lidl Plus supplies codes; PDFs, photos and S-Etukortti receipts carry none (`ParsedItem::$code` stays null).

**Starting over (`receipts:reset`)** — deletes `product_snoozes`, `histories`, `product_codes`, `wallet_records`, `products` and `categories` (with their Media Library images), then creates `config('receipts.categories')` plus the fallback, since the parsers may only choose categories that exist. Keeps shops, units, the Lidl Plus and S-Etukortti logins, users, the bot's chats and the receipt files. `--dry-run` only counts; without `--force` it asks. Irreversible — back the database up first. Afterwards reload: `php artisan lidl:sync --from=… --quiet-chat`, `/sgroup <cURL> <date>`, other shops' photos again. **Do not run the Google Drive sync afterwards** (it has no button any more; only code calls it) unless that is meant: `ImportHistoryService::sync()` dedupes on filename only, so it would re-import every old file, including Lidl and S-ryhmä receipts the APIs have just loaded.

**Analytics** — `app/Services/MetricsService.php` aggregates spending by category for the current month.

**Time to buy (`/shoplist`)** — `app/Services/ShoppingListService.php` predicts what is running out from the gaps between purchases, and the bot lists it with a tap-to-skip button per item.

**Opt-in: only watched products are predicted** — `products.shoplist` (the *Time to buy* toggle in the Products table and form, bulk *Add to / Remove from Time to buy*, a ternary filter). Most lines on a receipt are not worth a reminder, so the default is off and a new product is never watched until a person ticks it. A group is watched when any of its products is. `ShoppingList::$trackedCount` (count of watched products) lets the bot and the dashboard tell "nothing watched yet" apart from "nothing predictable yet".

A product needs three purchases on *distinct dates* before it is predictable (`COUNT(DISTINCT date)`, so two lines of one receipt are one trip). Its interval is the **median of the recent gaps**, not the mean: grocery data is full of outliers, and a habit that changes should be followed rather than averaged with its own past. Items are dropped when the interval looks seasonal or the product looks abandoned — both rules are needed, and both are in `config/shoplist.php` along with every other threshold, which are guesses until they meet a year of receipts.

**No date arithmetic happens in SQL.** Production is MariaDB, tests are sqlite, and `DATEDIFF`/`julianday` each break the other engine — the database only groups and counts, Carbon does the rest.

Tapping a button writes a `product_snoozes` row and **never a `History` row**; the bot invents no purchases. Only the day of the tap is stored, and the hide window is derived at read time against the *current* interval — a stored `snoozed_until` would freeze the interval as it was at the tap and drift out of agreement with it. There is deliberately no invalidation code: a purchase on or after the tap moves the due date to at least the end of the snooze window, so a snooze can never outlive the receipt that makes it irrelevant.

**Product groups (`product_groups`)** — one habit, many names: "BANAANI" at Lidl, "Banaani Chiquita" at Prisma and "Luomubanaani" are all *Bananas*. `products.product_group_id` is optional; the shopping list predicts **per group** (dates of all members merged, still distinct per day, so cherry and plain tomatoes on one receipt are one trip) and per product for anything without a group. A grouped line shows the group's name; its button carries the member bought last, and snoozing it writes a snooze for **every member**, the latest of which hides the group. Groups are coarse on purpose — mini cucumbers are Cucumbers, cherry tomatoes are Tomatoes, organic goes with regular — because "out of cucumbers" does not care which kind.

*Who groups: a person.* Groups are set by hand — only a few products need one (Bananas, Tomatoes, Cucumbers, Eggs); bread or ham are fine predicted per product. Automatic grouping exists but is **off by default** (`RECEIPT_GROUP_PRODUCTS=false`): left on, the model grouped nearly everything and made far too many groups. When on, `ProductGrouper` sends products never looked at (`grouped_at` null) to the receipt model in one text request per batch (`RECEIPT_GROUP_BATCH`, 80), with the existing group names to reuse; an answered product is marked even when left without a group (deposits, coupons, unknowns), so nothing is asked twice. `saveReceipt()` queues `AssignProductGroups` after commit whenever an ungrouped product exists — unique until it starts, one batch per run, re-queues itself while more are pending, and a failed request only logs, so grouping can never fail a receipt. `products:group` does the same in-process for a backfill. phpunit.xml pins it off too, so the receipt suites' `Prism::fake` sequences stay as they are. *By hand*: the Filament product form, the products table's bulk *Set group*, and *Product groups* (rename, *Merge into…*, delete — products just lose the group). Setting or clearing `product_group_id` stamps `grouped_at` in `Product::booted()`, so the model never overrides a person. `receipts:reset` deletes the groups too.

`/shoplist` answers only chats that have used the bot before (`Handle::isKnownChat()`). Since unknown chats are allowed and auto-stored, that stops a passer-by, not someone determined — tightening it means an allowlist of chat ids, and that one method is where it would go.

**Web UI = the Filament panel, at the site root** (`AdminPanelProvider`, `path('')`, Filament's own `/login` and `/profile`, light mode only). There are no routes of our own in `routes/web.php`; the old Blade pages and Breeze auth (with its open `/register`) are gone. Only the user named in `User::canAccessPanel()` gets in.

- *Dashboard* — `App\Filament\Pages\Dashboard` with the widgets in `app/Filament/Widgets`, listed explicitly in `getWidgets()` so order is fixed and nothing arrives by discovery: `PipelineStatus` (last receipt, queue, failed jobs, Wallet), `SpendingOverview` (stats), `CategorySpending`, `TimeToBuy`, `LatestReceipts`. Data comes from `DashboardService`, `MetricsService` and `ShoppingListService`. Widgets are `$isLazy = false` — the queries are cheap, and lazy ones render as empty placeholders (also in tests).
- *Styling* — Filament v4 ships precompiled CSS containing only its own classes, and the app's Tailwind is v3 (a custom Filament theme needs v4). So the widget views use Filament components (`x-filament::section`, `x-filament::badge`) plus **inline styles** with Filament's palette variables (`var(--gray-500)`, `var(--danger-600)`); an arbitrary Tailwind class in them would silently do nothing.
- *Old pages* — the product price chart was ported as `ProductResource\Widgets\PriceHistory` on the product edit page. The Google Drive import button was deliberately not: `ImportHistoryService::sync()` stays in the code but has no button.

## Key Integrations

| Package | Purpose | Config |
|---|---|---|
| `defstudio/telegraph` | Telegram bot | `config/telegraph.php` |
| `cdsmths/laravel-ocr-space` | OCR for Lidl receipts | `config/ocr-space.php` |
| `prism-php/prism` | AI/LLM (Claude, via Anthropic) | `config/prism.php`, `config/receipts.php` |
| `spatie/laravel-medialibrary` | Product/category images | `config/media-library.php` |
| `yaza/laravel-google-drive-storage` | Cloud receipt sync | `config/filesystems.php` |
| `smalot/pdfparser` | Prisma PDF parsing | — |
| BudgetBakers Wallet REST API | Push receipts to Wallet | `config/budgetbakers.php` |

## Known Issues / Tech Debt

- `Product::$fillable` lists `shop_id` but the `products` table has no such column — passing it throws
- `MetricsService::getTotalSumByCategory()` only assigns `$dateStart`/`$dateEnd` inside `if (!$date)`, so passing a date errors
- Telegraph's own `allow_messages_from_unknown_chats` is still `true` (and unknown chats are stored); `TELEGRAM_ALLOWED_CHATS` is what actually keeps strangers out, so it must be set in production
- The tests need `pdo_sqlite`. Without it (`php -m | grep sqlite`) the whole suite errors with "could not find driver" — run them in Docker, or install the extension