<?php

declare(strict_types=1);

namespace App\Services\SGroup;

use Carbon\CarbonImmutable;

/**
 * Pulls the two S-Etukortti cookies out of whatever the user pasted after
 * /sgroup. People paste what DevTools gives them, so all of these work:
 *
 *   /sgroup abc123 def456                                  two bare values
 *   /sgroup sessionId=abc123; xsrf-token=def456;           the Cookie header
 *   /sgroup curl 'https://api.s-etukortti.fi/…' -H '…' -b 'sessionId=…'   a whole "Copy as cURL"
 *
 * plus an optional start date (YYYY-MM-DD) as a word of its own anywhere.
 * A date inside the pasted URL (startDate=…) is not a word of its own, so it
 * is never mistaken for one.
 */
class LoginParser
{
    /**
     * @return array{session_id: string, xsrf_token: string, from: ?CarbonImmutable}|null
     */
    public function parse(string $text): ?array
    {
        $from = null;

        if (preg_match('/(?:^|\s)(\d{4}-\d{2}-\d{2})(?=\s|$)/', $text, $m)) {
            $from = CarbonImmutable::parse($m[1]);
            $text = str_replace($m[1], ' ', $text);
        }

        // Named: a Cookie header or a whole cURL command.
        $sessionId = $this->named($text, '/(?<![\w-])sessionId=([^;\s\'"\\\\]+)/');
        $xsrf = $this->named($text, '/(?<![\w-])xsrf-token=([^;\s\'"\\\\]+)/i')
            ?? $this->named($text, '/x-csrf-token:\s*([^;\s\'"\\\\]+)/i');

        if ($sessionId !== null && $xsrf !== null) {
            return ['session_id' => $sessionId, 'xsrf_token' => $xsrf, 'from' => $from];
        }

        // Positional: two values, forgiving the bits that come along with a copy.
        $parts = array_values(array_filter(array_map(
            fn (string $part): string => (string) preg_replace('/^(sessionId|xsrf-token)=/i', '', trim($part, " \t\n\r'\";,")),
            preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        )));

        if (count($parts) !== 2) {
            return null;
        }

        return ['session_id' => $parts[0], 'xsrf_token' => $parts[1], 'from' => $from];
    }

    private function named(string $text, string $pattern): ?string
    {
        return preg_match($pattern, $text, $m) ? $m[1] : null;
    }
}
