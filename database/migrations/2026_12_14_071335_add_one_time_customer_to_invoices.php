<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A one-time customer is typed in on the invoice and kept nowhere else: no customer record, no debt.
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
            $table->string('buyer_name', 120)->nullable();
            $table->string('buyer_phone', 40)->nullable();
            $table->string('buyer_address', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['buyer_name', 'buyer_phone', 'buyer_address']));
    }
};
