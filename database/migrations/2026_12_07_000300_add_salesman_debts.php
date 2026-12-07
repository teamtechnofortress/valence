<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client's rules: what is unpaid at delivery is on the salesman; the cashier records the money the
 * salesmen bring; only the owner removes a wrong payment; the store keeper runs deliveries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credits', function (Blueprint $table) {
            $table->foreignId('driver_id')->nullable()->constrained()->nullOnDelete(); // answerable for what is unpaid
        });

        Schema::table('credit_payments', function (Blueprint $table) {
            $table->foreignId('driver_id')->nullable()->constrained()->nullOnDelete(); // the salesman who brought it
            $table->softDeletes();                                                     // removed as wrong
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('removed_reason')->nullable();
        });

        // Roles are stored per business, so businesses that already exist need updating here.
        foreach (DB::table('roles')->where('is_system', true)->where('name', 'Store Keeper')->pluck('id') as $role) {
            foreach (['deliveries.view', 'deliveries.manage'] as $permission) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission' => $permission]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('credit_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('removed_by');
            $table->dropConstrainedForeignId('driver_id');
            $table->dropColumn('removed_reason');
            $table->dropSoftDeletes();
        });
        Schema::table('credits', fn (Blueprint $table) => $table->dropConstrainedForeignId('driver_id'));
        // Roles are left as they are: an owner may have changed them since.
    }
};
