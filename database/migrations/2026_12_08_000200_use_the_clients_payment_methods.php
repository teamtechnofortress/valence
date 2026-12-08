<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Client's rule: only the payment methods on their list. Saved choices are cleared so every
 * business gets the list in config/wholesale.php. Payments already recorded keep their names.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->whereIn('key', ['enabled_payment_methods', 'custom_payment_methods'])->delete();
    }

    public function down(): void {}
};
