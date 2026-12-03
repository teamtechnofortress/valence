<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales History (spec Sections 8 and 21): refunds, plus marking sales brought in by CSV. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->string('source')->default('pos');   // pos | import
            $table->string('external_ref')->nullable(); // the sale number in an imported file
            $table->unique(['business_id', 'external_ref']);
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->unique()->constrained()->cascadeOnDelete(); // a sale is refunded once
            $table->foreignId('user_id')->constrained();
            $table->bigInteger('amount');         // money handed back, kobo
            $table->string('method')->nullable(); // null when nothing had been paid
            $table->string('reason', 500);
            $table->timestamp('refunded_at');
            $table->timestamps();
            $table->index(['business_id', 'refunded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
        Schema::table('sales', function (Blueprint $table) {
            $table->dropUnique(['business_id', 'external_ref']);
            $table->dropColumn(['source', 'external_ref']);
        });
    }
};
