<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Client's rule: the store keeper records returns; the manager only views them.
 * Roles are stored per business, so businesses that already exist need updating here.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = fn (string $name) => DB::table('roles')->where('is_system', true)->where('name', $name)->pluck('id');

        foreach ($roles('Store Keeper') as $id) {
            foreach (['returns.view', 'returns.create'] as $permission) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission' => $permission]);
            }
        }

        DB::table('role_permissions')->whereIn('role_id', $roles('Manager'))->where('permission', 'returns.create')->delete();
    }

    public function down(): void
    {
        // Left as is: an owner may have changed these roles since.
    }
};
