<?php

namespace App\Http\Controllers;

use App\Rules\NigerianPhone;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

class AccountController extends Controller
{
    public function edit(Request $request)
    {
        return view('account', ['user' => $request->user()->load('role', 'business')]);
    }

    public function updateProfile(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', new NigerianPhone],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', 'in:male,female,other'],
        ]);
        $data['phone'] = NigerianPhone::normalize($data['phone'] ?? null);
        $request->user()->update($data);
        ActivityLogger::log('update', 'Account', 'Updated own profile');

        return back()->with('success', 'Profile updated.');
    }

    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(config('wholesale.min_password_length')), 'different:current_password'],
        ]);
        $request->user()->update(['password' => $data['password']]);
        ActivityLogger::log('password change', 'Account', 'Changed own password');

        return back()->with('success', 'Password changed.');
    }
}
