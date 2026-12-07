<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Client's rule: the store keeper records returned crates.
 * Roles are stored per business, so businesses that already exist need updating here.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('roles')->where('is_system', true)->where('name', 'Store Keeper')->pluck('id') as $id) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission' => 'crates.manage']);
        }
    }

    public function down(): void
    {
        // Left as is: an owner may have changed this role since.
    }
};
