<?php

use App\Services\Settings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The client's pricing rules: company prices are never altered; wholesale buyers get a discount
 * within limits set by quantity, kept apart from the price so it can be totalled at month end.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('price_group', 20)->default('wholesale')->after('type');
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('discount_percent', 5, 2)->nullable();
        });
        // Selling at another price is switched off; the Owner can switch it back on in Settings.
        foreach (DB::table('businesses')->pluck('id') as $business) {
            app(Settings::class)->set($business, 'price_override', false);
        }
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('discount_percent'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('price_group'));
    }
};
