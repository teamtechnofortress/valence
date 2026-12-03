<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Rules\NigerianPhone;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Team (/users) — spec Section 15. */
class UserController extends Controller
{
    public function index(Request $request)
    {
        $users = User::with('role')
            ->when($request->filled('role'), fn ($q) => $q->where('role_id', $request->integer('role')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderBy('name')->get();

        return view('users.index', ['users' => $users, 'roles' => Role::orderBy('id')->get()]);
    }

    public function create(Request $request)
    {
        return view('users.form', $this->formData(new User(['status' => 'active']), $request));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);

        $business = $request->user()->business;
        $user = User::create($data['attrs'] + [
            'username' => User::makeUsername($business->code, $data['attrs']['name']),
            'password' => $request->input('password'),
        ]);
        ActivityLogger::log('create', 'Team', "Added team member {$user->name} ({$user->username}) as {$user->role->name}");

        return redirect()->route('users.index')->with('success', "{$user->name} added to the team.");
    }

    public function edit(Request $request, User $user)
    {
        return view('users.form', $this->formData($user, $request));
    }

    public function update(Request $request, User $user)
    {
        $data = $this->validated($request, $user);
        $oldRole = $user->role->name;

        if ($user->isOwner()) {                 // the owner's role and status are locked
            unset($data['attrs']['role_id'], $data['attrs']['status']);
        } elseif ($user->id === $request->user()->id && $data['attrs']['status'] !== 'active') {
            return back()->withInput()->withErrors(['status' => 'You cannot deactivate yourself.']);
        }

        $user->update($data['attrs'] + ($request->filled('password') ? ['password' => $request->input('password')] : []));
        $user->load('role');

        $note = $oldRole !== $user->role->name ? " (role {$oldRole} → {$user->role->name})" : '';
        ActivityLogger::log('update', 'Team', "Updated team member {$user->name}{$note}");

        return redirect()->route('users.index')->with('success', 'Team member updated.');
    }

    public function destroy(Request $request, User $user)
    {
        if ($user->isOwner()) {
            return back()->withErrors(['user' => 'The business owner cannot be deleted.']);
        }
        if ($user->id === $request->user()->id) {
            return back()->withErrors(['user' => 'You cannot delete yourself.']);
        }
        $user->delete();
        ActivityLogger::log('delete', 'Team', "Deleted team member {$user->name}");

        return redirect()->route('users.index')->with('success', 'Team member removed.');
    }

    /** Roles the signed-in user may hand out: never Owner, and never more than they hold themselves. */
    private function assignableRoles(Request $request)
    {
        $me = $request->user();

        return Role::where('is_owner', false)->orderBy('id')->get()->filter(
            fn (Role $r) => $me->isOwner() || ! array_diff($r->permissionKeys(), $me->permissions())
        )->values();
    }

    private function formData(User $user, Request $request): array
    {
        return ['member' => $user, 'roles' => $this->assignableRoles($request)];
    }

    private function validated(Request $request, ?User $editing): array
    {
        $assignable = $this->assignableRoles($request)->pluck('id')->all();
        $isOwnerRow = $editing?->isOwner();

        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($editing?->id)],
            'phone' => ['nullable', new NigerianPhone],
            'role_id' => $isOwnerRow ? ['nullable'] : ['required', Rule::in($assignable)],
            'status' => ['required', 'in:active,inactive'],
            'password' => [$editing ? 'nullable' : 'required', Password::min(config('wholesale.min_password_length'))],
        ];
        $v = $request->validate($rules);

        $attrs = [
            'name' => $v['name'], 'email' => strtolower($v['email']),
            'phone' => NigerianPhone::normalize($v['phone'] ?? null),
            'status' => $v['status'],
        ];
        if (! $isOwnerRow) {
            $attrs['role_id'] = (int) $v['role_id'];
        }

        return ['attrs' => $attrs];
    }
}
