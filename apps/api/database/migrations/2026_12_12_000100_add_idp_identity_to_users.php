<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chave estável neutra da pessoa no provedor corporativo (ADR-0033). Hoje só o Google Workspace a usa:
 * idp_subject = "sub" do ID token (estável; nunca o e-mail) e idp_tenant = domínio do Workspace (claim "hd").
 * As colunas entra_oid/entra_tid seguem como estão — unificá-las é a migração D2 do roadmap, fora deste passo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('idp_subject', 255)->nullable();
            $table->string('idp_tenant', 255)->nullable();
            $table->unique(['idp_subject', 'idp_tenant']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['idp_subject', 'idp_tenant']);
            $table->dropColumn(['idp_subject', 'idp_tenant']);
        });
    }
};
