<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cash Register (spec Section 8): what a blind close records, and why cash was paid in or out. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registers', function (Blueprint $table) {
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->bigInteger('expected')->nullable(); // kobo, frozen at close
            $table->bigInteger('counted')->nullable();  // tomorrow's opening float
            $table->bigInteger('variance')->nullable(); // counted − expected
        });

        Schema::table('register_entries', function (Blueprint $table) {
            $table->string('note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('register_entries', fn (Blueprint $table) => $table->dropColumn('note'));

        Schema::table('registers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['closed_at', 'expected', 'counted', 'variance']);
        });
    }
};
