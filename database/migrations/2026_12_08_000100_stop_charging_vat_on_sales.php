<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Client's rule: no VAT on sales. The rate is only switched off, so an owner can turn it
 * back on in Settings. Sales already made keep the VAT they were charged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tax_rates')->where('scope', 'business')->update(['is_active' => false]);
    }

    public function down(): void
    {
        // Left as is: an owner may have changed the rate since.
    }
};
