<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Reports & Escalations: an official, time-stamped record of what staff report, and what was done about it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('escalations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('number', 20)->nullable();
            $table->string('client_token', 64);
            $table->foreignId('user_id')->constrained();                  // who reported it
            $table->string('title', 150);
            $table->string('category', 40);
            $table->string('priority', 20);
            $table->date('incident_date');
            $table->string('location', 60);
            $table->text('description');
            $table->boolean('owner_only')->default(false);                // only the Owner may read it
            $table->string('status', 20)->default('new');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->json('files')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'client_token']);
            $table->index(['business_id', 'status']);
        });

        // Append-only: what happened to a report, who did it and when. Nothing here is edited or deleted.
        Schema::create('escalation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('escalation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('type', 20);                                   // submitted | seen | comment | status | assigned
            $table->text('body')->nullable();
            $table->string('detail', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['escalation_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('escalation_events');
        Schema::dropIfExists('escalations');
    }
};
