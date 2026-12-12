<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\AuthorizationCodes;
use App\Services\SignIn;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/** The same sign-in as the website: email or username, password, and the emailed code when it is on. */
class AuthController extends Controller
{
    public function __construct(private AuthorizationCodes $codes) {}

    public function login(Request $request, SignIn $signIn): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device' => ['nullable', 'string', 'max:100'],
        ]);
        $mode = str_contains($data['identifier'], '@') ? 'email' : 'username';
        $user = $signIn->check($mode, $data['identifier'], $data['password'], $request->ip());

        if ($this->codes->required($user, 'signin')) {
            $this->codes->issue($user, 'signin');

            return response()->json(['needs_code' => true, 'challenge' => Crypt::encryptString(json_encode(['id' => $user->id, 'at' => now()->timestamp]))]);
        }

        return $this->signedIn($user, $data['device'] ?? 'Android');
    }

    public function code(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge' => ['required', 'string'],
            'code' => ['required', 'digits:6'],
            'device' => ['nullable', 'string', 'max:100'],
        ]);

        $user = $this->challenged($data['challenge']);
        if (! $this->codes->verify($user, 'signin', $data['code'])) {
            ActivityLogger::log('sign-in failed', 'Auth', 'Failed sign-in: wrong or expired authorization code', $user, 'failed');
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. Sign in again for a new one.']);
        }

        return $this->signedIn($user, $data['device'] ?? 'Android');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profile($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        ApiToken::findLive($request->bearerToken())?->delete();
        ActivityLogger::log('sign-out', 'Auth', 'Signed out on Android', $request->user());

        return response()->json(['ok' => true]);
    }

    private function challenged(string $challenge): User
    {
        try {
            $pending = json_decode(Crypt::decryptString($challenge), true);
        } catch (DecryptException) {
            $pending = null;
        }
        $user = $pending && $pending['at'] > now()->subMinutes(15)->timestamp
            ? User::withoutGlobalScope('business')->find($pending['id']) : null;

        if (! $user || ! $user->isActive()) {
            throw ValidationException::withMessages(['code' => 'That sign-in has expired. Start again.']);
        }

        return $user;
    }

    private function signedIn(User $user, string $device): JsonResponse
    {
        $token = ApiToken::issue($user, $device);
        ActivityLogger::log('sign-in', 'Auth', 'Signed in on Android', $user);

        return response()->json(['token' => $token] + $this->profile($user));
    }

    /** @return array<string, mixed> */
    private function profile(User $user): array
    {
        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->role->name, 'owner' => $user->isOwner()],
            'business' => ['name' => $user->business->name],
            'permissions' => $user->permissions(),
            'web_url' => rtrim(url('/'), '/'),
        ];
    }
}
