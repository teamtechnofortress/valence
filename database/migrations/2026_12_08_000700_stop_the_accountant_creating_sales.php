<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Client's rule: the Accountant only completes the sales the store keeper saved. Roles are stored per business. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('roles')->where('is_system', true)->where('name', 'Accountant')->pluck('id') as $id) {
            DB::table('role_permissions')->where('role_id', $id)->where('permission', 'sales.create')->delete();
            DB::table('roles')->where('id', $id)->update(['description' => 'Takes payment: completes saved sales, views own sales. Cannot create a new sale.']);
        }
    }

    public function down(): void
    {
        // Left as is: an owner may have changed this role since.
    }
};
