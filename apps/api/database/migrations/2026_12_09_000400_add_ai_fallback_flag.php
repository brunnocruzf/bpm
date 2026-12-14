<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Provedor reserva (ADR-0030, B03): `provider` e `model` da conversa já são os de quem respondeu; esta marca diz que foi a reserva.
        Schema::table('ai_conversation', function (Blueprint $table) {
            $table->boolean('used_fallback')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('ai_conversation', fn (Blueprint $table) => $table->dropColumn('used_fallback'));
    }
};
