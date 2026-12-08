<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A cart put aside to be paid for later. It is not a sale: no stock or money moves.
        Schema::create('saved_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('total');
            $table->json('cart');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_sales');
    }
};
