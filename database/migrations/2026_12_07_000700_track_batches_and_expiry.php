<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Client's rule: batch numbers and expiry dates are tracked. Businesses that saved their preferences have the old value stored. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->whereIn('key', ['track_batches', 'track_expiry'])->update(['value' => json_encode(true), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Left as is: an owner may have changed this since.
    }
};
