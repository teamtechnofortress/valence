<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DashboardStats;
use App\Services\Settings;
use Illuminate\Http\Request;

/** Dashboard — /dashboard (spec Section 6). The first screen after signing in. */
class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardStats $stats)
    {
        $user = $request->user();
        $business = $user->business;

        return view('dashboard', [
            'user' => $user,
            'business' => $business,
            'store' => $user->store(),
            'memberCount' => User::count(),
            'tagline' => app(Settings::class)->get($business, 'dashboard_tagline'),
            'profileIncomplete' => ! ($business->street && $business->city && $business->state),
            'stats' => $user->hasPermission('dashboard.view') ? $stats->for($user) : null,
        ]);
    }
}
