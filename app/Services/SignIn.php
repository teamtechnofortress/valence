<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Who may sign in. The website and the Android app both ask here. */
class SignIn
{
    public function check(string $mode, string $identifier, string $password, ?string $ip): User
    {
        $mode = $mode === 'username' ? 'username' : 'email';
        $identifier = Str::lower(trim($identifier));
        $throttleKey = $identifier.'|'.$ip;

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $this->refuse('Too many sign-in attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.');
        }

        $user = User::withoutGlobalScope('business')->whereRaw("LOWER($mode) = ?", [$identifier])->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            RateLimiter::hit($throttleKey, 60);
            if ($user) {
                ActivityLogger::log('sign-in failed', 'Auth', 'Failed sign-in attempt (wrong password)', $user, 'failed');
            }
            $this->refuse('These credentials do not match our records.');
        }

        if (! $user->isActive() || $user->business->status !== 'ACTIVE') {
            ActivityLogger::log('sign-in blocked', 'Auth', 'Sign-in blocked: account inactive', $user, 'failed');
            $this->refuse('This account is not active. Contact your business owner.');
        }

        return $user;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['identifier' => $message]);
    }
}
