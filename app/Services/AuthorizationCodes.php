<?php

namespace App\Services;

use App\Mail\AuthorizationCodeMail;
use App\Models\AuthorizationCode;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Optional 6-digit one-time codes, 15-minute expiry, emailed (spec Sections 4 and 16).
 * Purposes: signin | credit_sale | credit_payment | purchase.
 */
class AuthorizationCodes
{
    public const PURPOSES = [
        'signin' => ['setting' => 'auth_signin', 'label' => 'sign-in'],
        'credit_sale' => ['setting' => 'auth_credit_sale', 'label' => 'a credit sale'],
        'credit_payment' => ['setting' => 'auth_credit_payment', 'label' => 'a credit payment'],
        'purchase' => ['setting' => 'auth_purchase', 'label' => 'a purchase'],
    ];

    private const MAX_ATTEMPTS = 5;

    public function __construct(private Settings $settings) {}

    /** Is a code required for this purpose for this user's business? (master toggle AND sub-toggle) */
    public function required(User $user, string $purpose): bool
    {
        return (bool) $this->settings->get($user->business_id, 'auth_enabled')
            && (bool) $this->settings->get($user->business_id, self::PURPOSES[$purpose]['setting']);
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, config('app.key'));
    }

    public function issue(User $user, string $purpose): void
    {
        AuthorizationCode::where('user_id', $user->id)->where('purpose', $purpose)->whereNull('used_at')
            ->update(['used_at' => now()]); // supersede earlier codes

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $ttl = config('wholesale.authorization_code_ttl_minutes');
        AuthorizationCode::create([
            'user_id' => $user->id, 'purpose' => $purpose,
            'code_hash' => $this->hash($code), 'expires_at' => now()->addMinutes($ttl),
        ]);

        Mail::to($user->email)->send(new AuthorizationCodeMail($code, self::PURPOSES[$purpose]['label'], $ttl));
    }

    public function verify(User $user, string $purpose, string $code): bool
    {
        $record = AuthorizationCode::where('user_id', $user->id)->where('purpose', $purpose)
            ->whereNull('used_at')->where('expires_at', '>', now())->latest('id')->first();

        if (! $record || $record->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }
        $record->increment('attempts');

        if (! hash_equals($record->code_hash, $this->hash(trim($code)))) {
            return false;
        }
        $record->update(['used_at' => now()]);

        return true;
    }
}
