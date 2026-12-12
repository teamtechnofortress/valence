<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** The key a signed-in phone sends with every request. */
class ApiToken extends Model
{
    /** A phone left unused this long must sign in again. */
    public const IDLE_DAYS = 30;

    protected $guarded = ['id'];

    protected $casts = ['last_used_at' => 'datetime'];

    public static function issue(User $user, string $device): string
    {
        $plain = Str::random(64);
        static::create(['user_id' => $user->id, 'device' => Str::limit($device, 90, ''), 'token_hash' => hash('sha256', $plain), 'last_used_at' => now()]);

        return $plain;
    }

    public static function findLive(?string $plain): ?self
    {
        if (! $plain) {
            return null;
        }

        return static::where('token_hash', hash('sha256', $plain))
            ->where('last_used_at', '>', now()->subDays(self::IDLE_DAYS))->first();
    }
}
