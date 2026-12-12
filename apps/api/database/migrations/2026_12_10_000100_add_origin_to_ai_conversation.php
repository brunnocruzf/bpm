<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Agente de BPMN (ADR-0030, B08): `editor` (pedido dentro do editor, padrão) ou `new_flow` (fluxo recém-criado e ainda em branco).
        Schema::table('ai_conversation', function (Blueprint $table) {
            $table->string('origin', 16)->default('editor');
        });
    }

    public function down(): void
    {
        Schema::table('ai_conversation', fn (Blueprint $table) => $table->dropColumn('origin'));
    }
};
