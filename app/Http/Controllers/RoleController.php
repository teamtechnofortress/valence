<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Services\ActivityLogger;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Roles (/roles, /roles/create) — spec Sections 4 and 15. */
class RoleController extends Controller
{
    public function index()
    {
        return view('roles.index', ['roles' => Role::withCount('users')->orderBy('id')->get()]);
    }

    public function create()
    {
        return view('roles.form', ['role' => new Role, 'groups' => Permissions::groups(), 'granted' => [], 'readonly' => false, 'myPermissions' => $this->mine()]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $role = Role::create(['name' => $data['name'], 'description' => $data['description'] ?? null]);
        $role->syncPermissions($data['permissions']);
        ActivityLogger::log('create', 'Roles', "Created role {$role->name} with ".count($data['permissions']).' permissions');

        return redirect()->route('roles.index')->with('success', "Role {$role->name} created.");
    }

    public function show(Role $role)
    {
        return view('roles.form', ['role' => $role, 'groups' => Permissions::groups(), 'granted' => $role->permissionKeys(), 'readonly' => true, 'myPermissions' => null]);
    }

    public function edit(Role $role)
    {
        if ($role->is_owner) {
            return redirect()->route('roles.show', $role)->with('error', 'The Owner role has every permission and cannot be restricted.');
        }

        return view('roles.form', ['role' => $role, 'groups' => Permissions::groups(), 'granted' => $role->permissionKeys(), 'readonly' => false, 'myPermissions' => $this->mine()]);
    }

    public function update(Request $request, Role $role)
    {
        abort_if($role->is_owner, 403, 'The Owner role cannot be changed.');
        $data = $this->validated($request, $role);

        $before = $role->permissionKeys();
        $role->fill(['description' => $data['description'] ?? null]);
        if (! $role->is_system) {
            $role->name = $data['name'];
        }
        $role->save();

        // A non-owner can't see (or remove) permissions they don't hold themselves: keep those as they were.
        if ($mine = $this->mine()) {
            $data['permissions'] = array_values(array_unique(array_merge($data['permissions'], array_diff($before, $mine))));
        }
        $role->syncPermissions($data['permissions']);

        $added = array_diff($data['permissions'], $before);
        $removed = array_diff($before, $data['permissions']);
        ActivityLogger::log('update', 'Roles', sprintf(
            'Changed permissions of role %s (+%d added%s, -%d removed%s)', $role->name,
            count($added), $added ? ': '.implode(', ', array_slice($added, 0, 8)) : '',
            count($removed), $removed ? ': '.implode(', ', array_slice($removed, 0, 8)) : '',
        ));

        return redirect()->route('roles.index')->with('success', "Role {$role->name} updated.");
    }

    public function destroy(Role $role)
    {
        if ($role->is_system) {
            return back()->withErrors(['role' => 'Seeded system roles cannot be deleted.']);
        }
        if ($role->users()->exists()) {
            return back()->withErrors(['role' => 'Reassign this role\'s members before deleting it.']);
        }
        $role->delete();
        ActivityLogger::log('delete', 'Roles', "Deleted role {$role->name}");

        return redirect()->route('roles.index')->with('success', 'Role deleted.');
    }

    /** Permissions the signed-in user holds (null = owner, unrestricted). */
    private function mine(): ?array
    {
        $u = auth()->user();

        return $u->isOwner() ? null : $u->permissions();
    }

    private function validated(Request $request, ?Role $role): array
    {
        $v = $request->validate([
            'name' => [$role?->is_system ? 'nullable' : 'required', 'string', 'max:80',
                Rule::unique('roles', 'name')->where('business_id', $request->user()->business_id)->ignore($role?->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);
        $perms = array_values(array_unique($v['permissions'] ?? []));

        // Privilege-escalation guard: you cannot grant what you don't have.
        if ($mine = $this->mine()) {
            $beyond = array_diff($perms, $mine);
            if ($beyond) {
                abort(403, 'You cannot grant permissions you do not hold yourself: '.implode(', ', array_map([Permissions::class, 'label'], $beyond)));
            }
        }
        $v['permissions'] = $perms;
        $v['name'] ??= $role?->name;

        return $v;
    }
}
