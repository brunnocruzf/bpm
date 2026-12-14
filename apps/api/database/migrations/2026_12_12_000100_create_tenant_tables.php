<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fase 1 do roadmap multi-tenant: só cadastro de tenants e domínios. Aditiva e inerte: nenhuma tabela de negócio muda
        // e a aplicação não lê estas tabelas com BPM_MULTI_TENANT_ENABLED=false (padrão).
        Schema::create('tenant', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 63);
            $table->string('name', 200);
            $table->string('status', 20)->default('provisioning');
            // shared = schema compartilhado com tenant_id; dedicated = banco próprio (rota de escape híbrida)
            $table->string('strategy', 20)->default('shared');
            // referência de conexão do banco dedicado (nome lógico, nunca credencial)
            $table->string('connection_ref', 100)->nullable();
            $table->timestamps();
        });
        // slug único sem diferenciar maiúsculas (índice em lower(): portável entre PostgreSQL e SQLite)
        DB::statement('CREATE UNIQUE INDEX tenant_slug_lower_unique ON tenant (lower(slug))');

        Schema::create('tenant_domain', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            // armazenado normalizado (minúsculas, sem porta, sem ponto final, punycode)
            $table->string('hostname', 253);
            $table->boolean('is_primary')->default(false);
            $table->string('status', 20)->default('pending');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index('tenant_id');
        });
        DB::statement('CREATE UNIQUE INDEX tenant_domain_hostname_lower_unique ON tenant_domain (lower(hostname))');
        // um domínio primário por tenant (índice único parcial, o mesmo padrão de 2026_12_01_000100)
        DB::statement('CREATE UNIQUE INDEX tenant_domain_one_primary ON tenant_domain (tenant_id) WHERE is_primary');
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_domain');
        Schema::dropIfExists('tenant');
    }
};
