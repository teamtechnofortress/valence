<?php

namespace App\Http\Middleware;

use App\Services\ActivityLogger;
use App\Support\BusinessContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Binds the signed-in user's business (and selected store) to the request so all
 * tenant-owned queries are scoped. Signs out users who were deactivated or whose
 * business is no longer ACTIVE.
 */
class ResolveTenant
{
    public function __construct(private BusinessContext $context) {}

    public function handle(Request $request, Closure $next)
    {
        $this->context->clear();

        if ($user = Auth::user()) {
            if (! $user->isActive() || $user->business?->status !== 'ACTIVE') {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->withErrors(['identifier' => 'This account is not active. Contact your business owner.']);
            }
            // Single-store build: the business's one store is always the working store.
            $this->context->set($user->business_id, $user->store()?->id);

            // "Keep me signed in" brought them back without the sign-in screen: still a sign-in.
            if (Auth::viaRemember()) {
                ActivityLogger::log('sign-in', 'Auth', 'Signed in (kept signed in on this device)', $user);
            }

            if (! $user->last_seen_at || $user->last_seen_at->lt(now()->subMinute())) {
                $user->forceFill(['last_seen_at' => now()])->saveQuietly(); // presence (Team list "Online")
            }
        }

        return $next($request);
    }
}
