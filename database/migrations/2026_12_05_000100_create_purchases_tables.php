<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchases (spec Section 10). Money is integer kobo. What is still owed is
 * total − returned_total − amount_paid; below zero means the supplier owes the shop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('supplier_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('client_token', 64);
            $table->string('number')->nullable();     // ours
            $table->string('invoice_no')->nullable(); // the supplier's
            $table->date('purchase_date');
            $table->date('due_date')->nullable();
            $table->text('notes')->nullable();
            $table->bigInteger('subtotal');
            $table->decimal('tax_rate', 6, 3)->default(0);
            $table->bigInteger('tax')->default(0);
            $table->bigInteger('total');
            $table->bigInteger('amount_paid')->default(0);    // net of money the supplier gave back
            $table->bigInteger('returned_total')->default(0); // value of goods sent back
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->unique(['business_id', 'number']);
            $table->index(['business_id', 'purchase_date']);
        });

        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('unit');
            $table->unsignedInteger('units_per_bulk')->default(1);
            $table->decimal('quantity', 15, 3);
            $table->decimal('base_units', 15, 3);          // what went on the shelf
            $table->bigInteger('unit_cost');
            $table->bigInteger('selling_price');           // of the same unit, on the day
            $table->bigInteger('line_total');
            $table->decimal('returned_quantity', 15, 3)->default(0);
            $table->string('batch_no')->nullable();
            $table->date('expiry_date')->nullable();
            $table->timestamps();
        });

        Schema::create('batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_item_id')->constrained()->cascadeOnDelete();
            $table->string('batch_no')->nullable();
            $table->decimal('quantity', 15, 3); // base units received, less any sent back
            $table->date('expiry_date')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('client_token', 64);
            $table->bigInteger('amount'); // negative = the supplier gave money back
            $table->string('method');
            $table->string('reference')->nullable();
            $table->dateTime('paid_at');
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
        });

        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('client_token', 64);
            $table->string('number')->nullable();
            $table->string('reason');
            $table->string('note', 500)->nullable();
            $table->bigInteger('value')->default(0);
            $table->dateTime('returned_at');
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
        });

        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_item_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 15, 3);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['purchase_return_items', 'purchase_returns', 'purchase_payments', 'batches', 'purchase_items', 'purchases'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
