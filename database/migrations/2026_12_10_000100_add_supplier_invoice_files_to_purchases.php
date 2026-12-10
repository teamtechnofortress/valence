<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The supplier's own invoice, photographed or scanned: [{id, name, by, at}].
        Schema::table('purchases', fn (Blueprint $table) => $table->json('files')->nullable());
    }

    public function down(): void
    {
        Schema::table('purchases', fn (Blueprint $table) => $table->dropColumn('files'));
    }
};
