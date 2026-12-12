<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-0029 (visibilidade da etapa): a entrada de busca de um campo preenchido numa etapa restrita leva a chave da etapa.
 * Nula nas demais (a regra só olha as restritas), então nada precisa ser preenchido para as solicitações que já existem:
 * nenhuma etapa tinha visibilidade antes desta versão.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instance_search', function (Blueprint $table) {
            $table->string('stage_key', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('instance_search', function (Blueprint $table) {
            $table->dropIndex(['stage_key']);
            $table->dropColumn('stage_key');
        });
    }
};
