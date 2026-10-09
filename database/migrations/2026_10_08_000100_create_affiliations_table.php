<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliations', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->string('name', 160);
            $table->string('normalized_name', 160);
            $table->string('adviser_or_head_name', 160);
            // Activation must be a deliberate later administrative action.
            $table->boolean('active')->default(false);

            // Retired affiliations keep their name within the same kind.
            $table->unique(['kind', 'normalized_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliations');
    }
};
