<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Grupo/raia arquivado: some dos seletores (nova escolha) e continua valendo para membros, atribuição,
        // login, sincronização e histórico. Aditiva: nenhum grupo existente muda.
        Schema::table('bpm_groups', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
            $table->uuid('archived_by')->nullable();
            $table->string('archived_by_name', 200)->nullable();
            // nome do grupo NA HORA do arquivamento: os registros antigos continuam legíveis mesmo depois de renomear
            $table->string('archived_name', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bpm_groups', fn (Blueprint $table) => $table->dropColumn(['archived_at', 'archived_by', 'archived_by_name', 'archived_name']));
    }
};
