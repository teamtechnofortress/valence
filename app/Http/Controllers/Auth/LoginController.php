<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\AuthorizationCodes;
use App\Services\SignIn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class LoginController extends Controller
{
    public function __construct(private AuthorizationCodes $codes, private SignIn $signIn) {}

    public function show()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'mode' => ['nullable', 'in:email,username'],
            'identifier' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);
        $user = $this->signIn->check($data['mode'] ?? (str_contains($data['identifier'], '@') ? 'email' : 'username'), $data['identifier'], $data['password'], $request->ip());

        // Optional one-time code at sign-in (Section 16: master toggle + sign-in sub-toggle).
        if ($this->codes->required($user, 'signin')) {
            $request->session()->put('login.pending', ['id' => $user->id, 'remember' => $request->boolean('remember'), 'at' => now()->timestamp]);
            $this->codes->issue($user, 'signin');

            return redirect()->route('login.code');
        }

        return $this->completeLogin($request, $user, $request->boolean('remember'));
    }

    public function codeForm(Request $request)
    {
        abort_unless($request->session()->has('login.pending'), 404);

        return view('auth.code');
    }

    public function codeVerify(Request $request)
    {
        $pending = $request->session()->get('login.pending');
        abort_unless($pending, 404);
        $request->validate(['code' => ['required', 'digits:6']]);

        $user = User::withoutGlobalScope('business')->findOrFail($pending['id']);

        if (! $this->codes->verify($user, 'signin', $request->input('code'))) {
            ActivityLogger::log('sign-in failed', 'Auth', 'Failed sign-in: wrong or expired authorization code', $user, 'failed');

            return back()->withErrors(['code' => 'That code is wrong or has expired. Request a new one.']);
        }
        $request->session()->forget('login.pending');

        return $this->completeLogin($request, $user, (bool) $pending['remember']);
    }

    public function resendCode(Request $request)
    {
        $pending = $request->session()->get('login.pending');
        abort_unless($pending, 404);
        $this->codes->issue(User::withoutGlobalScope('business')->findOrFail($pending['id']), 'signin');

        return back()->with('status', 'A new code has been emailed to you.');
    }

    private function completeLogin(Request $request, User $user, bool $remember)
    {
        RateLimiter::clear(Str::lower($user->email).'|'.$request->ip());
        Auth::login($user, $remember); // "Keep me signed in" => remember-me cookie
        $request->session()->regenerate();
        ActivityLogger::log('sign-in', 'Auth', 'Signed in', $user);

        // Always the Dashboard (or the first page the role may open), never the page that was open when the session ended.
        return redirect()->route('home');
    }

    public function logout(Request $request)
    {
        if ($user = $request->user()) {
            ActivityLogger::log('sign-out', 'Auth', 'Signed out', $user);
            $user->forceFill(['last_seen_at' => null])->saveQuietly(); // no longer "Online"
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
