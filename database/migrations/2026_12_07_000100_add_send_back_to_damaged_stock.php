<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Damaged drinks that have since gone back to the supplier. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('damaged_stock', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->constrained();
            $table->date('sent_back_on')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('damaged_stock', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropColumn('sent_back_on');
        });
    }
};
