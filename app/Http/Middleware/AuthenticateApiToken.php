<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Models\User;
use App\Support\BusinessContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The app's version of "signed in": the phone's key names the user, and every query is then
 * scoped to their business exactly as on the website.
 */
class AuthenticateApiToken
{
    public function __construct(private BusinessContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();

        $token = ApiToken::findLive($request->bearerToken());
        $user = $token ? User::withoutGlobalScope('business')->find($token->user_id) : null;

        if (! $user || ! $user->isActive() || $user->business?->status !== 'ACTIVE') {
            return response()->json(['message' => 'Please sign in again.'], 401);
        }

        Auth::setUser($user);
        $this->context->set($user->business_id, $user->store()?->id);

        if ($token->last_used_at->lt(now()->subMinute())) {
            $token->update(['last_used_at' => now()]);
            $user->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
