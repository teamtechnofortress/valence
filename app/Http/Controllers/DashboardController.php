<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DashboardStats;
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
            'profileIncomplete' => ! ($business->street && $business->city && $business->state),
            'stats' => $user->hasPermission('dashboard.view') ? $stats->for($user) : null,
        ]);
    }
}
