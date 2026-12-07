<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Client's rule: damaged stock waits for the owner or manager. Earlier records have already left stock. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('damaged_stock', function (Blueprint $table) {
            $table->string('status', 20)->default('approved')->index(); // pending | approved | rejected
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->dateTime('decided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('damaged_stock', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by');
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'decided_at']);
        });
    }
};
