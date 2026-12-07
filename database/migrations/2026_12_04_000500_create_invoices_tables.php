<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Invoices and Delivery Notes (spec Section 8). Money and quantities live on the linked sale. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('sale_id')->nullable()->constrained(); // null = draft: nothing has moved
            $table->string('client_token', 64);
            $table->string('number')->nullable();
            $table->string('order_channel');
            $table->date('invoice_date');
            $table->date('due_date');
            $table->string('delivery_address', 500)->nullable();     // null = collected at the shop
            $table->string('terms', 500)->nullable();
            $table->text('notes')->nullable();
            $table->json('draft_items')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['business_id', 'client_token']);
            $table->unique(['business_id', 'number']);
        });

        Schema::create('delivery_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('number')->nullable();
            $table->date('noted_on');
            $table->string('delivery_address', 500)->nullable();
            $table->string('terms', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['business_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_notes');
        Schema::dropIfExists('invoices');
    }
};
