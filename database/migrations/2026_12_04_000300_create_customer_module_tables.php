<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Customers (spec Sections 11 and 16): the full record, customer groups and custom fields. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('customer_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('label');
            $table->string('type');               // see CustomerField::TYPES
            $table->json('options')->nullable();  // dropdown choices
            $table->boolean('is_required')->default(false);
            $table->boolean('show_on_list')->default(false);
            $table->boolean('print_on_receipt')->default(false);
            $table->timestamps();
            $table->unique(['business_id', 'label']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('code')->nullable();
            $table->string('email')->nullable();
            $table->string('address', 500)->nullable();
            $table->foreignId('group_id')->nullable()->constrained('customer_groups')->nullOnDelete();
            $table->json('custom')->nullable();   // customer_fields id => value
        });

        foreach (DB::table('customers')->pluck('id') as $id) {
            DB::table('customers')->where('id', $id)->update(['code' => 'CUS-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);
        }
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('group_id');
            $table->dropColumn(['code', 'email', 'address', 'custom']);
        });
        Schema::dropIfExists('customer_fields');
        Schema::dropIfExists('customer_groups');
    }
};
