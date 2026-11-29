<?php

declare(strict_types=1);

namespace App\Services\Lidl;

use App\Exceptions\LidlAuthException;
use App\Models\LidlAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The receipt API behind the Lidl Plus mobile app.
 *
 * Undocumented: these are the calls the app makes. Login is OAuth 2 with PKCE
 * against accounts.lidl.com as the app's own client ("LidlPlusNativeClient",
 * secret "secret", redirect com.lidlplus.app://callback). The access token
 * lives 20 minutes; the refresh token renews it and may itself be replaced on
 * every refresh, so the newest one is always stored.
 *
 * Measured on a Finnish account: the list is newest first, 25 a page; a
 * ticket's `date` is the till's local time even though it is labelled +00:00.
 */
class LidlPlusClient
{
    public function __construct(private readonly LidlAccount $account) {}

    /**
     * Start a login: the link to open in a browser and the PKCE verifier to
     * keep until the code comes back.
     *
     * @return array{url: string, verifier: string}
     */
    public static function newLogin(): array
    {
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $query = http_build_query([
            'client_id' => config('lidl.client_id'),
            'response_type' => 'code',
            'scope' => config('lidl.scope'),
            'redirect_uri' => config('lidl.redirect_uri'),
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'Country' => config('lidl.country'),
            'language' => config('lidl.language').'-'.config('lidl.country'),
        ], '', '&', PHP_QUERY_RFC3986);

        return ['url' => config('lidl.auth_url').'/connect/authorize?'.$query, 'verifier' => $verifier];
    }

    /**
     * Trade the code from the redirect for tokens.
     *
     * @return array{refresh_token: string, access_token: string, expires_in: int}
     *
     * @throws LidlAuthException
     */
    public static function exchangeCode(string $code, string $verifier): array
    {
        return self::token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => config('lidl.redirect_uri'),
            'code_verifier' => $verifier,
        ]);
    }

    /**
     * One page of receipt headers, newest first.
     *
     * @return array{page: int, size: int, totalCount: int, tickets: array<int, array<string, mixed>>}
     */
    public function tickets(int $page): array
    {
        $json = $this->get('/v2/'.config('lidl.country').'/tickets', ['pageNumber' => $page, 'onlyFavorite' => 'false']);

        return [
            'page' => (int) ($json['page'] ?? $page),
            'size' => (int) ($json['size'] ?? 25),
            'totalCount' => (int) ($json['totalCount'] ?? 0),
            'tickets' => array_values(array_filter($json['tickets'] ?? [], 'is_array')),
        ];
    }

    /**
     * One receipt with `htmlPrintedReceipt`, the receipt as printed.
     *
     * @return array<string, mixed>
     */
    public function ticket(string $id): array
    {
        return $this->get('/v3/'.config('lidl.country').'/tickets/'.rawurlencode($id));
    }

    /**
     * A valid access token, refreshed when it is about to run out.
     *
     * Under a lock: the refresh token may be single-use, and two jobs that
     * refreshed with the same one at once would leave one of them holding a
     * token Lidl has already replaced — read as a dead login.
     *
     * @throws LidlAuthException
     */
    public function accessToken(bool $force = false): string
    {
        return Cache::lock("lidl.token.{$this->account->id}", 30)->block(20, function () use ($force): string {
            $this->account->refresh();

            if ($this->account->expired_at !== null) {
                throw new LidlAuthException('The Lidl Plus login has expired.');
            }

            if (! $force && $this->account->access_token
                && $this->account->access_expires_at?->isAfter(now()->addMinute())) {
                return $this->account->access_token;
            }

            $tokens = self::token([
                'grant_type' => 'refresh_token',
                'refresh_token' => $this->account->refresh_token,
            ]);

            $this->account->forceFill([
                'refresh_token' => $tokens['refresh_token'],
                'access_token' => $tokens['access_token'],
                'access_expires_at' => now()->addSeconds($tokens['expires_in']),
            ])->save();

            return $tokens['access_token'];
        });
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $url = rtrim((string) config('lidl.tickets_url'), '/').$path;
        $response = $this->api($this->accessToken())->get($url, $query);

        // A token Lidl revoked before its time: renew once and retry.
        if ($response->status() === 401) {
            $response = $this->api($this->accessToken(force: true))->get($url, $query);
        }

        $json = $response->throw()->json();

        if (! is_array($json)) {
            throw new RuntimeException("Lidl Plus answered {$path} with no JSON.");
        }

        $this->account->forceFill(['last_ok_at' => now()])->save();

        return $json;
    }

    private function api(string $token): PendingRequest
    {
        return Http::withToken($token)
            ->withHeaders([
                'App-Version' => (string) config('lidl.app_version'),
                'Operating-System' => 'Android',
                'App' => 'com.lidl.eci.lidlplus',
                'Accept-Language' => (string) config('lidl.language'),
                'User-Agent' => 'okhttp/5.4.0',
                'Accept' => 'application/json',
            ])
            ->timeout((int) config('lidl.timeout'));
    }

    /**
     * @param  array<string, string>  $form
     * @return array{refresh_token: string, access_token: string, expires_in: int}
     *
     * @throws LidlAuthException
     */
    private static function token(array $form): array
    {
        $response = Http::asForm()
            ->withBasicAuth((string) config('lidl.client_id'), (string) config('lidl.client_secret'))
            ->timeout((int) config('lidl.timeout'))
            ->post(config('lidl.auth_url').'/connect/token', $form);

        $json = $response->json();

        // invalid_grant = a code that expired or was used, or a refresh token
        // Lidl no longer accepts. Both mean a new login.
        if ($response->status() === 400 || ! is_array($json) || empty($json['access_token'])) {
            if ($response->serverError()) {
                $response->throw();
            }

            $reason = is_array($json)
                ? trim(($json['error'] ?? '').': '.($json['error_description'] ?? ''), ': ')
                : "HTTP {$response->status()}";

            throw new LidlAuthException('Lidl refused the login ('.($reason ?: "HTTP {$response->status()}").').');
        }

        return [
            'access_token' => (string) $json['access_token'],
            // Keep the old one when Lidl does not send a new refresh token.
            'refresh_token' => (string) ($json['refresh_token'] ?? $form['refresh_token'] ?? ''),
            'expires_in' => (int) ($json['expires_in'] ?? 1200),
        ];
    }
}
