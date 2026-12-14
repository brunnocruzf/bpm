<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ferramentas de leitura do agente (ADR-0030, B10): só números e nomes de ferramenta; nunca argumentos nem resultados.
        Schema::table('ai_conversation', function (Blueprint $table) {
            $table->unsignedSmallInteger('tool_calls')->default(0);
            $table->json('tool_names')->nullable();
            $table->boolean('tools_fallback')->default(false);
        });
        Schema::table('ai_usage_daily', function (Blueprint $table) {
            $table->unsignedInteger('tool_calls')->default(0);
            $table->json('tools')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_daily', fn (Blueprint $table) => $table->dropColumn(['tool_calls', 'tools']));
        Schema::table('ai_conversation', fn (Blueprint $table) => $table->dropColumn(['tool_calls', 'tool_names', 'tools_fallback']));
    }
};
