<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\BusinessContext;

/**
 * Activity Log entry: user, action, module, description, IP, timestamp (spec Section 2).
 * Phase 0 logs sign-ins (and failures), password changes, store/team/role/settings changes.
 */
class ActivityLogger
{
    public static function log(string $action, string $module, string $description, ?User $user = null, string $status = 'success', ?int $businessId = null): ActivityLog
    {
        $ctx = app(BusinessContext::class);
        $user ??= auth()->user();

        return ActivityLog::withoutGlobalScope('business')->create([
            'business_id' => $businessId ?? $user?->business_id ?? $ctx->businessId(),
            'user_id' => $user?->id,
            'store_id' => $ctx->storeId(),
            'action' => $action,
            'module' => $module,
            'status' => $status,
            'description' => $description,
            'ip_address' => request()?->ip(),
        ]);
    }
}
