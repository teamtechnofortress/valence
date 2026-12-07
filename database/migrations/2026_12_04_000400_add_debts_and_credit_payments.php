<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Credit Sales & Debts (spec Section 8): standalone debts and the payments made against any debt. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credits', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained(); // who recorded a standalone debt
            $table->date('started_on')->nullable();
            $table->string('description')->nullable();               // "What was it for?"
            $table->text('notes')->nullable();
            $table->string('client_token', 64)->nullable();
            $table->unique(['business_id', 'client_token']);
        });

        Schema::create('credit_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('credit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('client_token', 64);
            $table->bigInteger('amount'); // kobo
            $table->string('method');
            $table->string('note')->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->index(['business_id', 'paid_at']);
        });

        // Debts that already exist are dated by their sale, in Nigerian time.
        $rows = DB::table('credits')->join('sales', 'sales.id', '=', 'credits.sale_id')->get(['credits.id', 'sales.sold_at']);
        foreach ($rows as $row) {
            DB::table('credits')->where('id', $row->id)
                ->update(['started_on' => Carbon::parse($row->sold_at, 'UTC')->setTimezone('Africa/Lagos')->toDateString()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_payments');
        Schema::table('credits', function (Blueprint $table) {
            $table->index('business_id'); // MySQL needs one left for the foreign key before the unique goes
            $table->dropUnique(['business_id', 'client_token']);
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['started_on', 'description', 'notes', 'client_token']);
        });
    }
};
