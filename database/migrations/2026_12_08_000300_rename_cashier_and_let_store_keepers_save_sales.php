<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Client's rules: the Cashier is called Accountant, and the store keeper makes up a sale and
 * saves it for the accountant to complete. Roles are stored per business.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('roles')->where('is_system', true)->where('name', 'Cashier')->get() as $role) {
            if (DB::table('roles')->where('business_id', $role->business_id)->where('name', 'Accountant')->exists()) {
                continue; // the owner already made a role with that name
            }
            DB::table('roles')->where('id', $role->id)->update([
                'name' => 'Accountant',
                'description' => 'Takes payment: create, load and complete sales, view own sales. No price alteration by default.',
            ]);
        }

        foreach (DB::table('roles')->where('is_system', true)->where('name', 'Store Keeper')->pluck('id') as $id) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission' => 'sales.create']);
        }
    }

    public function down(): void
    {
        // Left as is: an owner may have changed these roles since.
    }
};
