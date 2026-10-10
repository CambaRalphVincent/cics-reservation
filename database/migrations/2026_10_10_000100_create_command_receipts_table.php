<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('command_receipts', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('operation', 80);
            $idempotencyKey = $table->string('idempotency_key', 128);

            // Preserve opaque key distinctions, including case and trailing spaces.
            // SQLite's default BINARY comparison already preserves these distinctions.
            if (Schema::getConnection()->getDriverName() === 'mysql') {
                $idempotencyKey->collation('utf8mb4_0900_bin');
            }

            $table->char('payload_hash', 64);
            $table->json('result');
            $table->dateTime('committed_at', 6);

            $table->unique(['actor_id', 'operation', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('command_receipts');
    }
};
