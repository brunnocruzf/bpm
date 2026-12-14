<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M18: por endpoint do catálogo, o cabeçalho de idempotência (opcional; o valor é o id da primeira execução, estável
 * entre tentativas) e a política de repetição automática (tentativas extras, espera e códigos que repetem).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_endpoint', function (Blueprint $table) {
            $table->string('idempotency_header', 64)->nullable();
            $table->json('retry_policy')->nullable(); // {attempts, waitSeconds, statuses[], onNoResponse}; null = padrão
        });
    }

    public function down(): void
    {
        Schema::table('integration_endpoint', function (Blueprint $table) {
            $table->dropColumn(['idempotency_header', 'retry_policy']);
        });
    }
};
