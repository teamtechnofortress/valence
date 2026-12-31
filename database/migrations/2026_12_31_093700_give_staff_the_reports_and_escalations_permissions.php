<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Everyone may send a report; the Manager also reviews them. Roles are stored per business, so existing ones are updated here. */
return new class extends Migration
{
    public function up(): void
    {
        $roles = fn (string $name) => DB::table('roles')->where('is_system', true)->where('name', $name)->pluck('id');
        $give = function ($ids, array $permissions) {
            foreach ($ids as $id) {
                foreach ($permissions as $permission) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission' => $permission]);
                }
            }
        };

        foreach (['Accountant', 'Store Keeper', 'Staff'] as $name) {
            $give($roles($name), ['escalations.create']);
        }
        $give($roles('Manager'), ['escalations.create', 'escalations.manage']);
    }

    public function down(): void
    {
        // Left as is: an owner may have changed these roles since.
    }
};
