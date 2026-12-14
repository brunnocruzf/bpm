<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Política de integrações DO TENANT (roadmap, seção 5; ADR-0049): hosts que ele pode alcançar, sempre dentro do teto global
        // BPM_INTEGRATION_ALLOWED_HOSTS, e a legal entity (DataAreaId) do AX 2012 R3. Uma linha por tenant.
        Schema::create('tenant_integration', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained('tenant')->restrictOnDelete();
            $table->json('allowed_hosts')->nullable();
            $table->string('ax_data_area_id', 20)->nullable();
            $table->timestamps();
        });

        if (DB::getDriverName() === 'pgsql') {
            $expr = "(tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid or current_setting('app.rls_bypass', true) = 'on')";
            DB::statement('ALTER TABLE tenant_integration ENABLE ROW LEVEL SECURITY');
            DB::statement("CREATE POLICY tenant_isolation ON tenant_integration USING {$expr} WITH CHECK {$expr}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_integration');
    }
};
