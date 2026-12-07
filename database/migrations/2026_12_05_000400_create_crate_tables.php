<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Empty crate tracking (spec Section 14). Balances are always added up from the ledger, never stored. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crate_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->bigInteger('deposit_value')->default(0); // kobo; ₦0 until the client confirms deposits
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('crate_type_id')->nullable()->constrained('crate_types')->nullOnDelete();
        });

        Schema::create('crate_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('crate_type_id')->constrained('crate_types');
            $table->foreignId('sale_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('sale_return_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained(); // recorded by
            $table->integer('crates_out')->default(0);   // below zero: crates that came back with returned drinks
            $table->unsignedInteger('crates_returned')->default(0);
            $table->unsignedInteger('crates_damaged')->default(0);
            $table->date('entry_date');
            $table->string('note', 500)->nullable();
            $table->string('client_token', 64)->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->index(['business_id', 'customer_id', 'crate_type_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crate_ledger');
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('crate_type_id');
        });
        Schema::dropIfExists('crate_types');
    }
};
