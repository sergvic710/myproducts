<?php

declare(strict_types=1);

namespace App\Console\Commands;

use DefStudio\Telegraph\Models\TelegraphChat;
use Illuminate\Console\Command;

/**
 * Every chat that has written to the bot, to find your own id for
 * TELEGRAM_ALLOWED_CHATS — and to see whether anyone else found the bot.
 */
class BotChatsCommand extends Command
{
    protected $signature = 'bot:chats';

    protected $description = 'List the Telegram chats the bot knows, and which are allowed';

    public function handle(): int
    {
        $allowed = array_map('strval', (array) config('telegraph.security.allowed_chats', []));

        $rows = TelegraphChat::query()->orderBy('created_at')->get()->map(fn (TelegraphChat $chat): array => [
            $chat->chat_id,
            $chat->name,
            (string) $chat->created_at,
            $allowed === [] ? 'yes (no allowlist)' : (in_array((string) $chat->chat_id, $allowed, true) ? 'yes' : 'no'),
        ])->all();

        if ($rows === []) {
            $this->warn('No chats yet. Write anything to the bot first.');

            return self::SUCCESS;
        }

        $this->table(['Chat id', 'Name', 'First seen', 'Allowed'], $rows);

        if ($allowed === []) {
            $this->line('Anyone can use the bot. Put your chat id in TELEGRAM_ALLOWED_CHATS to stop that.');
        }

        return self::SUCCESS;
    }
}
