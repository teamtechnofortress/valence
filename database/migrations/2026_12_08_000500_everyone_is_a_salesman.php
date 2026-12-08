<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Client's rule: there is no Customer / Salesman type any more; everyone on the list is a salesman. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('customers')->update(['type' => 'salesman']);
    }

    public function down(): void
    {
        // Which ones were customers before is not kept.
    }
};
