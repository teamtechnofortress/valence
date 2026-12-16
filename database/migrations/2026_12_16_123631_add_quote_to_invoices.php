<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the customer was asked to pay, fixed when the invoice is made: nothing is sold until it is paid.
        Schema::table('invoices', function (Blueprint $table) {
            $table->json('quote')->nullable();
            $table->bigInteger('quoted_total')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['quote', 'quoted_total']);
        });
    }
};
