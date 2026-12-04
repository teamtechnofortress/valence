<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Returns & Cancellations (spec Sections 8 and 21), with the client's rules: a debtor may be a
 * customer or a salesman, and money owed back can be kept as store credit.
 * Money is integer kobo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('type')->default('customer');       // customer | salesman
            $table->bigInteger('store_credit')->default(0);    // money we hold for them
        });

        // The sale keeps its original figures; what came back is counted beside them.
        Schema::table('sales', function (Blueprint $table) {
            $table->bigInteger('returned_total')->default(0);
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('returned_quantity', 15, 3)->default(0);
            $table->decimal('swapped_quantity', 15, 3)->default(0); // damaged, replaced free
        });

        Schema::table('credits', function (Blueprint $table) {
            $table->bigInteger('amount_returned')->default(0); // debt taken off by returns
        });

        Schema::create('sale_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('number')->nullable();
            $table->string('client_token', 64);                // stops a double click returning twice
            $table->string('reason');                          // damaged | wrong_item | customer_cancelled | other
            $table->string('note', 500)->nullable();
            $table->string('status');                          // returned | cancelled | swapped
            $table->bigInteger('value')->default(0);           // taken off the sale
            $table->bigInteger('debt_reduced')->default(0);
            $table->bigInteger('money_back')->default(0);
            $table->string('refund_method')->nullable();
            $table->bigInteger('store_credit')->default(0);
            $table->timestamp('returned_at')->useCurrent();
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->index(['business_id', 'returned_at']);
        });

        // Lines marked damaged are the Damaged Stock record until that screen is built.
        Schema::create('sale_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->decimal('quantity', 15, 3);                // in the unit sold
            $table->decimal('base_units', 15, 3)->default(0);
            $table->bigInteger('value')->default(0);           // before the sale's discount and tax
            $table->boolean('damaged')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_return_items');
        Schema::dropIfExists('sale_returns');
        Schema::table('credits', fn (Blueprint $table) => $table->dropColumn('amount_returned'));
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropColumn(['returned_quantity', 'swapped_quantity']));
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('returned_total'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['type', 'store_credit']));
    }
};
