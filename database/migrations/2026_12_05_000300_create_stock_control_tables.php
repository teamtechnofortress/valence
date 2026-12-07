<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Stock counts awaiting approval, and damaged stock (spec Section 9). Money is integer kobo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained(); // who counted
            $table->string('client_token', 64);
            $table->string('number')->nullable();
            $table->string('status', 20)->default('draft'); // draft | pending | approved | rejected
            $table->string('note', 500)->nullable();
            $table->bigInteger('variance_value')->default(0); // signed: below zero is stock missing
            $table->dateTime('counted_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->boolean('auto_approved')->default(false);
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->index(['business_id', 'status']);
        });

        Schema::create('stock_count_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('unit');
            $table->decimal('recorded', 15, 3);
            $table->decimal('counted', 15, 3);
            $table->decimal('variance', 15, 3);
            $table->bigInteger('unit_cost')->default(0);
            $table->bigInteger('value')->default(0); // variance × cost
            $table->timestamps();
        });

        Schema::create('damaged_stock', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_return_id')->nullable()->constrained()->nullOnDelete(); // swapped for a customer
            $table->string('client_token', 64)->nullable();
            $table->string('name');
            $table->string('unit');
            $table->unsignedInteger('units_per_bulk')->default(1);
            $table->decimal('quantity', 15, 3);
            $table->decimal('base_units', 15, 3);
            $table->bigInteger('value'); // lost, at cost
            $table->string('reason', 30);
            $table->string('note', 500)->nullable();
            $table->date('damaged_on');
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->index(['business_id', 'damaged_on']);
        });

        // Damaged drinks already swapped for customers belong in the same record.
        $swapped = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->join('products', 'products.id', '=', 'sale_return_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'sale_return_items.product_variant_id')
            ->where('sale_return_items.damaged', true)
            ->get(['sale_return_items.*', 'sale_returns.user_id', 'sale_returns.returned_at', 'products.unit',
                'products.cost', 'product_variants.cost as variant_cost']);

        foreach ($swapped as $row) {
            DB::table('damaged_stock')->insert([
                'business_id' => $row->business_id,
                'user_id' => $row->user_id,
                'product_id' => $row->product_id,
                'product_variant_id' => $row->product_variant_id,
                'sale_return_id' => $row->sale_return_id,
                'name' => $row->name,
                'unit' => $row->unit,
                'quantity' => $row->base_units,
                'base_units' => $row->base_units,
                'value' => (int) round((float) $row->base_units * ($row->variant_cost ?? $row->cost)),
                'reason' => 'customer_swap',
                'damaged_on' => substr((string) $row->returned_at, 0, 10),
                'created_at' => $row->returned_at,
                'updated_at' => $row->returned_at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('damaged_stock');
        Schema::dropIfExists('stock_count_items');
        Schema::dropIfExists('stock_counts');
    }
};
