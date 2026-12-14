<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tour guiado (ADR-0031): progresso por pessoa, sem texto digitado.
        Schema::create('tour_progress', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('state', 16)->default('not_started');
            $table->unsignedTinyInteger('part')->nullable();
            $table->string('step', 8)->nullable();
            $table->json('completed_parts');
            $table->unsignedTinyInteger('snooze_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('example_used_at')->nullable(); // último uso do exemplo: a limpeza de 14 dias parte daqui
            $table->timestamps();
        });

        // Exemplo isolado: um fluxo oculto por pessoa (dono único).
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->uuid('tour_owner_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('process_catalog', fn (Blueprint $table) => $table->dropColumn('tour_owner_id'));
        Schema::dropIfExists('tour_progress');
    }
};
