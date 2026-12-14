<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Regra de decisão (N13): identidade, rascunho em edição e ponteiro da versão publicada.
        Schema::create('decision_table', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120)->unique();
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('published_version')->nullable();
            $table->unsignedInteger('draft_version')->nullable();
            $table->jsonb('draft')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();
        });

        // Versões publicadas: imutáveis, à parte da versão do fluxo.
        Schema::create('decision_table_version', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('decision_table_id');
            $table->unsignedInteger('version');
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->jsonb('inputs');
            $table->jsonb('output');
            $table->jsonb('rows');
            $table->jsonb('default_row');
            $table->uuid('published_by')->nullable();
            $table->string('published_by_name', 200)->nullable();
            $table->timestamp('published_at');
            $table->unique(['decision_table_id', 'version']);
            $table->foreign('decision_table_id')->references('id')->on('decision_table')->cascadeOnDelete();
        });

        // Decisão tomada numa solicitação: a versão e a linha que decidiram ficam gravadas aqui.
        Schema::create('decision_evaluation', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('process_instance_id')->index();
            $table->uuid('stage_version_id');
            $table->string('stage_key', 63);
            $table->string('kind', 20); // assignment | gateway
            $table->uuid('decision_table_id');
            $table->unsignedInteger('version');
            $table->string('table_name', 120);
            $table->string('row_id', 64)->nullable();
            $table->unsignedInteger('row_number')->nullable(); // null = linha padrão
            $table->text('result');
            $table->jsonb('inputs');
            $table->timestamp('created_at');
            $table->timestamp('applied_at')->nullable(); // gateway: marcado quando o caminho é percorrido
            $table->index(['process_instance_id', 'stage_version_id', 'applied_at'], 'decision_evaluation_pending_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('decision_evaluation');
        Schema::dropIfExists('decision_table_version');
        Schema::dropIfExists('decision_table');
    }
};
