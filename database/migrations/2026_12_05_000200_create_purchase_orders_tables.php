<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Purchase orders (spec Section 10). An order moves no stock; receiving it creates a purchase. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('client_token', 64);
            $table->string('number')->nullable();
            $table->string('order_to', 20); // supplier | warehouse | business
            $table->foreignId('supplier_id')->nullable()->constrained(); // none for the warehouse
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->text('notes')->nullable();
            $table->bigInteger('subtotal');
            $table->decimal('tax_rate', 6, 3)->default(0);
            $table->bigInteger('tax')->default(0);
            $table->bigInteger('total');
            $table->string('status', 20)->default('ordered');
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->unique(['business_id', 'number']);
            $table->index(['business_id', 'status']);
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('unit');
            $table->unsignedInteger('units_per_bulk')->default(1); // kept here: editing a product replaces its pack sizes
            $table->decimal('quantity', 15, 3);
            $table->bigInteger('unit_cost');
            $table->bigInteger('line_total');
            $table->decimal('received_quantity', 15, 3)->nullable(); // null until the order is received
            $table->timestamps();
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->foreignId('purchase_order_id')->nullable()->after('supplier_id')->constrained();
            $table->unique('purchase_order_id'); // an order is received once
        });
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropForeign(['purchase_order_id']);
            $table->dropUnique(['purchase_order_id']);
            $table->dropColumn('purchase_order_id');
        });
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
    }
};
