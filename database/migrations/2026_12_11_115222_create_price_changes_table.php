<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a drink cost and sold for before each change, in kobo, so an old price is never lost.
        Schema::create('price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->bigInteger('old_cost');
            $table->bigInteger('new_cost');
            $table->bigInteger('old_price');
            $table->bigInteger('new_price');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_changes');
    }
};
