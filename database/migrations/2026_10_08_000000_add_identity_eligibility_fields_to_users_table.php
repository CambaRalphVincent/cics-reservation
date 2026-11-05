<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Existing accounts must not become eligible through a schema upgrade.
            $table->string('eligibility_state', 16)->default('pending');
            $table->foreignId('eligibility_confirmed_by')->nullable()
                ->constrained('users')->restrictOnDelete();
            $table->dateTime('eligibility_confirmed_at', 6)->nullable();
            $table->unsignedBigInteger('identity_revision')->default(0);
            $table->unsignedBigInteger('email_revision')->default(0);

            $table->index(['eligibility_state', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['eligibility_state', 'id']);
            // Column-based removal also supports Laravel's SQLite table rebuild.
            $table->dropForeign(['eligibility_confirmed_by']);
            $table->dropColumn([
                'eligibility_state',
                'eligibility_confirmed_by',
                'eligibility_confirmed_at',
                'identity_revision',
                'email_revision',
            ]);
        });
    }
};
