<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unsold drinks a salesman brought back that are kept aside for him (not put back in stock).
 * Their value stays on his debt; nothing moves until they are returned to stock or marked sold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('held_loads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('name');
            $table->decimal('quantity', 15, 3);
            $table->decimal('stocked_quantity', 15, 3)->default(0);
            $table->decimal('sold_quantity', 15, 3)->default(0);
            $table->bigInteger('value'); // kobo, for the whole quantity held
            $table->timestamp('held_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_loads');
    }
};
