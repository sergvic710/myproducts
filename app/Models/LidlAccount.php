<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The Lidl Plus login the sync uses: the app's refresh token plus the current
 * short-lived access token. Only the newest row is used; a new /lidl login adds
 * one. The tokens give access to the Lidl Plus account, so they are encrypted
 * with APP_KEY and hidden from serialisation.
 *
 * @property string $refresh_token
 * @property string|null $access_token
 * @property Carbon|null $access_expires_at
 * @property int|null $telegraph_chat_id
 * @property Carbon|null $last_ok_at
 * @property Carbon|null $expired_at
 */
class LidlAccount extends Model
{
    protected $fillable = [
        'refresh_token', 'access_token', 'access_expires_at',
        'telegraph_chat_id', 'last_ok_at', 'expired_at',
    ];

    protected $hidden = ['refresh_token', 'access_token'];

    protected function casts(): array
    {
        return [
            'refresh_token' => 'encrypted',
            'access_token' => 'encrypted',
            'access_expires_at' => 'datetime',
            'last_ok_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    /** The login to use, or null when none was made or the newest one has expired. */
    public static function active(): ?self
    {
        $latest = static::latest('id')->first();

        return $latest && $latest->expired_at === null ? $latest : null;
    }
}
