<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * N37: o catálogo passa a ter fluxos de documentação (`kind = documentation`), que nunca são executados.
 * Todo fluxo existente é `process` (padrão, sem backfill). O prefixo de número de solicitação é nulo para documento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->string('kind', 16)->default('process')->after('key'); // process | documentation (imutável)
            $table->index(['kind', 'category']);
        });
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->string('instance_prefix', 10)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Nunca transforma documentos em fluxos executáveis nem apaga dados num rollback silencioso.
        if (DB::table('process_catalog')->where('kind', 'documentation')->exists()) {
            throw new RuntimeException('Remova os documentos de processo antes de reverter o tipo do catálogo.');
        }
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->dropIndex(['kind', 'category']);
        });
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->dropColumn('kind');
            $table->string('instance_prefix', 10)->nullable(false)->change();
        });
    }
};
