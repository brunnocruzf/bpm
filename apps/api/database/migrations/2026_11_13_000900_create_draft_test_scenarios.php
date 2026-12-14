<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // M04: cenário de teste = uma execução de "Testar rascunho" guardada para repetir sem digitar tudo de novo.
        // Pertence ao fluxo (vale para as próximas versões). steps: respostas de cada etapa, respostas/falhas simuladas das
        // integrações e avanços de tempo; expected: caminho esperado e resultado final.
        Schema::create('draft_test_scenario', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('catalog_id')->constrained('process_catalog')->cascadeOnDelete();
            $table->string('name', 120);
            $table->json('start');
            $table->json('steps');
            $table->json('expected');
            $table->unsignedInteger('source_version')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_name', 160)->nullable();
            $table->timestamps();
            $table->unique(['catalog_id', 'name']);
        });
        // Uma reexecução de um cenário contra um rascunho. queued | running | passed | failed | outdated | error
        Schema::create('draft_test_scenario_run', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('scenario_id')->constrained('draft_test_scenario')->cascadeOnDelete();
            $table->foreignUuid('draft_version_id')->constrained('process_definition_version')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('draft_test_id')->nullable();
            $table->string('status', 12)->default('queued');
            $table->unsignedInteger('cursor')->default(0);
            $table->unsignedInteger('ticks')->default(0);
            $table->boolean('started')->default(false);
            $table->json('actual')->nullable();
            $table->json('diff')->nullable();
            $table->string('message', 600)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['scenario_id', 'draft_version_id']);
            $table->index(['status', 'user_id']);
        });
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->boolean('block_publish_on_failing_scenarios')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->dropColumn('block_publish_on_failing_scenarios');
        });
        Schema::dropIfExists('draft_test_scenario_run');
        Schema::dropIfExists('draft_test_scenario');
    }
};
