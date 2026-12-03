<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Phase 0 landing page: business summary + what the signed-in role can do.
 * Sales / stock stat cards belong to later phases (Section 22, Phase 4).
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $business = $user->business;

        return view('dashboard', [
            'user' => $user,
            'business' => $business,
            'store' => $user->store(),
            'memberCount' => User::count(),
            'profileIncomplete' => ! ($business->street && $business->city && $business->state),
            'permissionCount' => $user->isOwner() ? 'All' : count($user->permissions()),
        ]);
    }
}
