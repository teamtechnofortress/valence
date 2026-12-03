<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

class PasswordResetController extends Controller
{
    public function request()
    {
        return view('auth.forgot-password');
    }

    public function email(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);
        Password::sendResetLink(['email' => strtolower($request->input('email'))]);

        // Same answer whether or not the address exists (no account enumeration).
        return back()->with('status', 'If that email is registered, a password reset link is on its way.');
    }

    public function form(Request $request, string $token)
    {
        return view('auth.reset-password', ['token' => $token, 'email' => $request->query('email')]);
    }

    public function reset(Request $request)
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(config('wholesale.min_password_length'))],
        ]);

        $status = Password::reset(
            ['email' => strtolower($request->input('email')), 'password' => $request->input('password'),
                'password_confirmation' => $request->input('password_confirmation'), 'token' => $request->input('token')],
            function (User $user, string $password) {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                event(new PasswordReset($user));
                ActivityLogger::log('password reset', 'Auth', 'Password reset via email link', $user);
            }
        );

        return $status === Password::PasswordReset
            ? redirect()->route('login')->with('status', 'Your password has been reset. Sign in with the new password.')
            : back()->withInput($request->only('email'))->withErrors(['email' => 'This reset link is invalid or has expired.']);
    }
}
