<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "Excise Tax Nigeria" on the supplier's invoice, in kobo: per unit on each line, and added up on the purchase.
        Schema::table('purchase_items', fn (Blueprint $table) => $table->bigInteger('excise_each')->default(0));
        Schema::table('purchases', fn (Blueprint $table) => $table->bigInteger('excise')->default(0));
    }

    public function down(): void
    {
        Schema::table('purchase_items', fn (Blueprint $table) => $table->dropColumn('excise_each'));
        Schema::table('purchases', fn (Blueprint $table) => $table->dropColumn('excise'));
    }
};
