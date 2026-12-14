<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The supplier's invoice quantity stays in "quantity"; what really arrived is "received_quantity" (null = all of it).
        // A promo is what the supplier took off each unit's price, in kobo.
        Schema::table('purchase_items', function (Blueprint $table) {
            $table->decimal('received_quantity', 15, 3)->nullable()->after('quantity');
            $table->bigInteger('promo')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('purchase_items', fn (Blueprint $table) => $table->dropColumn(['received_quantity', 'promo']));
    }
};
