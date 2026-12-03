<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Server-side authorization (spec Section 4): `permission:sales.refund` or
 * `permission:a.b,c.d` (any of). Hiding menu items is cosmetic — this is the gate.
 */
class CheckPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions)
    {
        $user = $request->user();
        foreach ($permissions as $permission) {
            if ($user && $user->hasPermission($permission)) {
                return $next($request);
            }
        }
        abort(403, 'Your role does not have permission to do that.');
    }
}
