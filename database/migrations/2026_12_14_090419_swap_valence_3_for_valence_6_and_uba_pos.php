<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A saved list of enabled payment methods overrides the defaults, so businesses that already
 * saved one still offer "Moniepoint - Valence 3" and miss "Moniepoint - Valence 6" and "UBA POS".
 * The bank details typed in for Valence 3 are left in place, just no longer offered.
 */
return new class extends Migration
{
    public function up(): void
    {
        $old = 'Moniepoint - Valence 3';
        $add = ['Moniepoint - Valence 6', 'UBA POS'];

        foreach (DB::table('settings')->where('key', 'enabled_payment_methods')->get() as $row) {
            $list = json_decode((string) $row->value, true);
            if (! is_array($list)) {
                continue;
            }
            $list = array_values(array_diff($list, [$old]));
            foreach ($add as $method) {
                if (! in_array($method, $list, true)) {
                    $list[] = $method;
                }
            }
            DB::table('settings')->where('id', $row->id)->update(['value' => json_encode($list)]);
        }
    }

    public function down(): void {}
};
