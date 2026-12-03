<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS checkout records (spec Sections 3, 7, 21). Money is integer kobo; quantities are decimal.
 * Item names, units and costs are snapshots so later product edits never rewrite history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('status')->default('active'); // active | blocked
            $table->timestamps();
            $table->softDeletes();
            $table->index(['business_id', 'name']);
        });

        Schema::create('registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('opened_by')->constrained('users');
            $table->timestamp('opened_at');
            $table->bigInteger('opening_float')->nullable(); // set by the Cash Register module
            $table->string('status')->default('open');       // open | closed
            $table->timestamps();
            $table->index(['business_id', 'status']);
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained(); // null = Walk-in Customer
            $table->foreignId('user_id')->constrained();
            $table->string('number')->nullable();
            $table->string('client_token', 64);              // stops a double click creating two sales
            $table->timestamp('sold_at');
            $table->boolean('is_backdated')->default(false);
            $table->bigInteger('subtotal');
            $table->bigInteger('discount')->default(0);
            $table->bigInteger('tax')->default(0);
            $table->string('tax_name')->nullable();
            $table->decimal('tax_rate', 7, 3)->default(0);
            $table->string('tax_mode')->default('exclusive');
            $table->bigInteger('total');
            $table->bigInteger('amount_paid')->default(0);   // money applied to this sale
            $table->bigInteger('amount_tendered')->default(0);
            $table->bigInteger('change_given')->default(0);
            $table->string('payment_status');                // paid | partial | unpaid
            $table->string('status')->default('completed');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->unique(['business_id', 'number']);
            $table->index(['business_id', 'sold_at']);
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('service_id')->nullable()->constrained();
            $table->string('name');
            $table->decimal('quantity', 15, 3);             // in the unit sold (crates, pieces…)
            $table->string('bulk_unit')->nullable();
            $table->unsignedInteger('units_per_bulk')->default(1);
            $table->decimal('base_units', 15, 3)->default(0); // stock taken, in base units
            $table->bigInteger('list_price');
            $table->bigInteger('unit_price');
            $table->bigInteger('unit_cost')->default(0);     // per unit sold
            $table->bigInteger('line_total');
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('method');
            $table->bigInteger('amount');
            $table->timestamps();
        });

        Schema::create('register_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('register_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('type')->default('sale');
            $table->string('method');
            $table->bigInteger('amount');
            $table->timestamps();
        });

        Schema::create('credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained();
            $table->bigInteger('amount_owed');
            $table->bigInteger('amount_paid')->default(0);
            $table->date('due_date');
            $table->string('status')->default('open');
            $table->string('source')->default('credit_sale');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['credits', 'register_entries', 'payments', 'sale_items', 'sales', 'registers', 'customers'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
