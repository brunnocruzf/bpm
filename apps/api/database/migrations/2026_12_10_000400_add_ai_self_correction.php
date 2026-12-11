<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Autocorreção (ADR-0030, B11): se a resposta foi corrigida e, quando houve tentativa, o motivo, a frase curta e o resultado.
        // Nunca o texto do pedido nem o da resposta.
        Schema::table('ai_conversation', function (Blueprint $table) {
            $table->boolean('corrected')->default(false);
            $table->json('correction')->nullable();
        });
        Schema::table('ai_usage_daily', function (Blueprint $table) {
            $table->unsignedInteger('self_corrections')->default(0);
            $table->unsignedInteger('self_corrected')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_daily', fn (Blueprint $table) => $table->dropColumn(['self_corrections', 'self_corrected']));
        Schema::table('ai_conversation', fn (Blueprint $table) => $table->dropColumn(['corrected', 'correction']));
    }
};
