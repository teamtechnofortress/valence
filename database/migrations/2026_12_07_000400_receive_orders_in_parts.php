<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Client's rule: an order stays open until everything has arrived, so it can be received more than once. */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL keeps the foreign key on an index, so the plain one goes in before the unique one comes out.
        Schema::table('purchases', fn (Blueprint $table) => $table->index('purchase_order_id'));
        Schema::table('purchases', fn (Blueprint $table) => $table->dropUnique(['purchase_order_id']));
    }

    public function down(): void
    {
        // Fails if any order has been received in parts, which is right: those purchases are real.
        Schema::table('purchases', fn (Blueprint $table) => $table->unique('purchase_order_id'));
        Schema::table('purchases', fn (Blueprint $table) => $table->dropIndex(['purchase_order_id']));
    }
};
