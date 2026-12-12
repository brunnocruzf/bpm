<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Agente de BPMN (ADR-0030): conversa por autor e rascunho. O texto do pedido fica só aqui (nunca na auditoria).
        Schema::create('ai_conversation', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('definition_version_id')->constrained('process_definition_version')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 24);
            $table->string('provider', 24);
            $table->text('prompt');
            $table->text('response_text')->nullable();
            $table->json('proposal')->nullable();
            $table->integer('base_revision')->default(0);
            $table->json('stale_by')->nullable();
            $table->json('applied')->nullable();
            $table->string('error_code', 32)->nullable();
            $table->uuid('adjustment_of')->nullable();
            $table->uuid('regenerated_of')->nullable();
            $table->timestamp('counted_at')->nullable();   // resultado válido do provedor: conta no limite do dia
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['definition_version_id', 'user_id']);
            $table->index('counted_at');
            $table->index('expires_at');
        });

        Schema::create('ai_consent', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->timestamp('accepted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_consent');
        Schema::dropIfExists('ai_conversation');
    }
};
