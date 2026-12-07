<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expenses (spec Section 12) and Incoming Supply (Section 10). A supply from the warehouse
 * adds no stock until the store accepts it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('client_token', 64);
            $table->string('category', 40);
            $table->bigInteger('amount'); // kobo
            $table->date('expense_date');
            $table->text('note')->nullable();
            $table->string('reference', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['business_id', 'client_token']);
            $table->index(['business_id', 'expense_date']);
        });

        Schema::create('supplies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete(); // receiving store
            $table->foreignId('purchase_order_id')->constrained();
            $table->foreignId('user_id')->constrained(); // who sent it
            $table->string('client_token', 64);
            $table->string('number')->nullable();
            $table->string('from_name', 100);
            $table->date('sent_date');
            $table->text('note')->nullable();
            $table->bigInteger('total');
            $table->string('status', 20)->default('sent'); // sent | accepted | rejected
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->unique(['business_id', 'number']);
            $table->index(['business_id', 'status']);
        });

        Schema::create('supply_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supply_id')->constrained('supplies')->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('unit');
            $table->unsignedInteger('units_per_bulk')->default(1);
            $table->decimal('quantity', 15, 3);
            $table->decimal('base_units', 15, 3);
            $table->bigInteger('unit_cost');
            $table->bigInteger('line_total');
            $table->string('batch_no')->nullable();
            $table->date('expiry_date')->nullable();
            $table->timestamps();
        });

        // A batch can now come from a supply as well as from a purchase.
        Schema::table('batches', function (Blueprint $table) {
            $table->unsignedBigInteger('purchase_id')->nullable()->change();
            $table->unsignedBigInteger('purchase_item_id')->nullable()->change();
            $table->foreignId('supply_id')->nullable()->after('purchase_item_id')->constrained('supplies')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('batches', function (Blueprint $table) {
            $table->dropForeign(['supply_id']);
            $table->dropColumn('supply_id');
        });
        DB::table('batches')->whereNull('purchase_id')->delete();
        Schema::table('batches', function (Blueprint $table) {
            $table->unsignedBigInteger('purchase_id')->nullable(false)->change();
            $table->unsignedBigInteger('purchase_item_id')->nullable(false)->change();
        });
        Schema::dropIfExists('supply_items');
        Schema::dropIfExists('supplies');
        Schema::dropIfExists('expenses');
    }
};
