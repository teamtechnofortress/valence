<?php

use App\Models\SavedSale;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saved_sales', function (Blueprint $table) {
            $table->string('code', 12)->nullable()->after('business_id');
            $table->unique(['business_id', 'code']);
        });

        // Carts already waiting get a code too.
        foreach (DB::table('saved_sales')->whereNull('code')->get(['id', 'business_id']) as $row) {
            DB::table('saved_sales')->where('id', $row->id)->update(['code' => SavedSale::newCode($row->business_id)]);
        }
    }

    public function down(): void
    {
        Schema::table('saved_sales', function (Blueprint $table) {
            $table->dropUnique(['business_id', 'code']);
            $table->dropColumn('code');
        });
    }
};
