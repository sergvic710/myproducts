<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gate in front of the Telegram webhook.
 *
 * 1. Secret: Telegram sends the token registered with setWebhook in the
 *    X-Telegram-Bot-Api-Secret-Token header. Without it, anyone who learns the
 *    webhook URL can post fake updates. A wrong or missing header is a 403.
 * 2. Chats: only the chat ids in telegraph.security.allowed_chats get through.
 *    Anything else — a stranger who found the bot, an update with no chat — is
 *    answered 204 and dropped: a 2xx, so Telegram does not keep retrying it.
 *
 * Either check is skipped while its setting is empty, so deploying this
 * changes nothing until the .env values are set.
 */
class VerifyTelegramWebhook
{
    /** Where an update keeps its chat, by update type. */
    private const CHAT_PATHS = [
        'message.chat.id',
        'edited_message.chat.id',
        'channel_post.chat.id',
        'edited_channel_post.chat.id',
        'callback_query.message.chat.id',
        'my_chat_member.chat.id',
        'chat_member.chat.id',
        'chat_join_request.chat.id',
        'message_reaction.chat.id',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('telegraph.webhook.secret_token');

        if ($secret !== '' && ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            abort(403);
        }

        $allowed = array_map('strval', (array) config('telegraph.security.allowed_chats', []));

        if ($allowed !== [] && ! in_array($this->chatId($request), $allowed, true)) {
            return response()->noContent();
        }

        return $next($request);
    }

    private function chatId(Request $request): ?string
    {
        foreach (self::CHAT_PATHS as $path) {
            $id = $request->input($path);

            if ($id !== null && $id !== '') {
                return (string) $id;
            }
        }

        return null;
    }
}
