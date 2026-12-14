<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rodada de aprovação múltipla (N11): uma por passagem da solicitação pela etapa.
        // pending = aprovadores definidos ao enviar dados ao motor; open = o motor criou a primeira tarefa; decided = regra satisfeita.
        Schema::create('approval_round', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('process_instance_id');
            $table->uuid('stage_version_id');
            $table->string('stage_key', 63);
            $table->string('stage_name', 120);
            $table->string('status', 12);
            $table->string('mode', 12); // parallel | sequential
            $table->jsonb('rule'); // {type: all|majority|first|min, min?: int, rejectEndsNow: bool}
            $table->boolean('show_who')->default(true);
            $table->string('decision_field', 63);
            $table->jsonb('approvers'); // ids de usuário, em ordem, congelados ao definir a rodada
            $table->unsignedSmallInteger('total');
            $table->unsignedSmallInteger('approvals')->default(0);
            $table->unsignedSmallInteger('rejections')->default(0);
            $table->string('result', 12)->nullable(); // aprovado | reprovado
            $table->timestamp('created_at');
            $table->timestamp('decided_at')->nullable();
            $table->index(['process_instance_id', 'stage_version_id', 'status'], 'approval_round_lookup_idx');
        });

        Schema::create('approval_vote', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('approval_round_id')->index();
            $table->uuid('task_projection_id')->index();
            $table->unsignedSmallInteger('position');
            $table->uuid('user_id');
            $table->string('user_name', 200);
            $table->string('vote', 8); // approve | reject
            $table->text('justification')->nullable();
            $table->timestamp('voted_at');
            $table->foreign('approval_round_id')->references('id')->on('approval_round')->cascadeOnDelete();
        });

        // A tarefa de cada aprovador guarda a rodada e a posição ("Aprovação 2 de 3").
        Schema::table('task_projection', function (Blueprint $table) {
            $table->uuid('approval_round_id')->nullable()->index();
            $table->unsignedSmallInteger('approval_position')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('task_projection', function (Blueprint $table) {
            $table->dropColumn(['approval_round_id', 'approval_position']);
        });
        Schema::dropIfExists('approval_vote');
        Schema::dropIfExists('approval_round');
    }
};
