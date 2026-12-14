<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Edição exclusiva do rascunho (ADR-0024): uma linha por rascunho com a edição tomada. A edição é da aba
        // (session_id), não só do usuário. A linha some ao liberar, publicar ou descartar; expirada vale como livre.
        Schema::create('draft_edit_lock', function (Blueprint $table) {
            $table->foreignUuid('definition_version_id')->primary()->constrained('process_definition_version')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('session_id', 64);
            $table->string('previous_session_id', 64)->nullable(); // aba que perdeu a edição: recebe edit_lock_lost, não draft_locked
            $table->timestamp('acquired_at');
            $table->timestamp('last_activity_at');
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('draft_edit_lock');
    }
};
