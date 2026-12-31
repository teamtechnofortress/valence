<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Some drinks are bought in cartons but sold in smaller packs (canned drinks: a carton of 24 is 4 packs of 6).
 * Recording a purchase of 100 cartons then puts 100 × 4 on the shelf. 1 means bought in the same unit it is sold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedSmallInteger('purchase_pack_size')->default(1)->after('unit');
            $table->string('purchase_pack_unit', 50)->nullable()->after('purchase_pack_size');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['purchase_pack_size', 'purchase_pack_unit']);
        });
    }
};
