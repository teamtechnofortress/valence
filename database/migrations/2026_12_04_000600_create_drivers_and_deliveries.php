<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Drivers and Deliveries (spec Section 14). Drivers are not login users. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drivers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('vehicle')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->unique()->constrained()->cascadeOnDelete(); // its invoice, if any, hangs off the sale
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('status', 20)->default('pending');
            $table->date('delivery_date');
            $table->string('address', 500)->nullable();
            $table->string('note', 500)->nullable();
            // Copied when delivered, so a later edit to the driver does not rewrite what happened.
            $table->string('driver_name')->nullable();
            $table->string('vehicle')->nullable();
            $table->dateTime('out_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status']);
            $table->index(['business_id', 'delivery_date']);
        });

        // The driver picked on a draft invoice, until it is issued and a delivery exists.
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('draft_driver_id')->nullable()->constrained('drivers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('draft_driver_id');
        });
        Schema::dropIfExists('deliveries');
        Schema::dropIfExists('drivers');
    }
};
