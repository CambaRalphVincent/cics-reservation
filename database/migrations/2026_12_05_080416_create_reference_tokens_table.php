<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('reference_tokens', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->id();
            $table->foreignId('group_id')->constrained('reservation_groups')->restrictOnDelete();
            $table->foreignId('occurrence_id')->nullable();
            $hash = $table->char('token_hash', 64);
            if (Schema::getConnection()->getDriverName() === 'mysql') {
                $hash->charset('ascii')->collation('ascii_bin');
            }
            $table->unique('token_hash');
            $table->dateTime('expires_at', 6);
            $table->dateTime('revoked_at', 6)->nullable();

            $table->foreign(['occurrence_id', 'group_id'])
                ->references(['id', 'group_id'])->on('reservation_occurrences')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reference_tokens');
    }
};
