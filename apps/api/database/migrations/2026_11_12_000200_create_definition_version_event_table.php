<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Histórico de alterações do rascunho (ADR-0024, fase B): um evento por mutação, na mesma transação dela.
        // `before`/`after` guardam só as entidades que mudaram (etapa, formulário, rota, ordem), o mínimo para desfazer.
        // Desfazer nunca apaga: é um evento novo. O histórico some com a versão (cascade) e fica legível depois da publicação.
        Schema::create('definition_version_event', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('definition_version_id')->constrained('process_definition_version')->cascadeOnDelete();
            $table->unsignedInteger('seq');
            $table->timestamp('at');
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('area', 12);   // stage | form | diagram | edit | history
            $table->string('kind', 32);
            $table->string('target_key', 80)->nullable();
            $table->string('target_label', 200)->nullable();
            $table->text('summary');
            $table->json('touches');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->uuid('reverts_event_id')->nullable();
            $table->uuid('undone_by_event_id')->nullable();
            $table->json('context')->nullable();
            $table->unique(['definition_version_id', 'seq']);
            $table->index(['definition_version_id', 'area']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('definition_version_event');
    }
};
