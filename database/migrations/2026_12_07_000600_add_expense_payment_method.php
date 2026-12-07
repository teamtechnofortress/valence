<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How each expense was paid, and the cash register line a cash one made. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', fn (Blueprint $table) => $table->string('method', 100)->nullable()->after('amount'));
        Schema::table('register_entries', fn (Blueprint $table) => $table->foreignId('expense_id')->nullable()->after('sale_id')->constrained()->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('register_entries', fn (Blueprint $table) => $table->dropConstrainedForeignId('expense_id'));
        Schema::table('expenses', fn (Blueprint $table) => $table->dropColumn('method'));
    }
};
