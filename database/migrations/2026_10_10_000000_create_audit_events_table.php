<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->id();
            $table->string('event_key', 64)->unique();
            // Only audited services may classify a missing actor as a system event.
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('subject_type', 80);
            $table->unsignedBigInteger('subject_id');
            $table->string('event_type', 80);
            // JSON null represents an absent snapshot; SQL NULL is not accepted.
            $table->json('before');
            $table->json('after');
            $table->text('reason')->nullable();
            $table->dateTime('recorded_at', 6);

            $table->index(['subject_type', 'subject_id', 'recorded_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
