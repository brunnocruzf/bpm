<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Provedores de identidade (tenants do Entra) autorizados a entrar em CADA tenant do BPM (roadmap, seção 5; ADR-0049). Relação N:N:
        // um tenant do Entra pode atender dois clientes, e um cliente pode ter dois tenants do Entra (fusão). É a segunda trava do login: além
        // de iss/aud/tid contra a configuração do tenant, o tid precisa estar cadastrado aqui para o tenant do host.
        Schema::create('tenant_identity_provider', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->string('kind', 20)->default('entra');
            $table->string('external_tenant_id', 64);
            $table->string('issuer', 255)->nullable();
            $table->string('audience', 255)->nullable();
            $table->string('client_id', 64)->nullable();
            $table->string('authority_host', 120)->default('login.microsoftonline.com');
            $table->json('email_domains')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['tenant_id', 'kind', 'external_tenant_id']);
            $table->index('tenant_id');
        });

        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('tenant_identity_provider')) {
            $expr = "(tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid or current_setting('app.rls_bypass', true) = 'on')";
            DB::statement('ALTER TABLE tenant_identity_provider ENABLE ROW LEVEL SECURITY');
            DB::statement("CREATE POLICY tenant_isolation ON tenant_identity_provider USING {$expr} WITH CHECK {$expr}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_identity_provider');
    }
};
