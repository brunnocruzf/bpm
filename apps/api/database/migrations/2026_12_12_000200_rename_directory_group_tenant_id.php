<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // directory_group.tenant_id era o tenant EXTERNO do Entra (tid). O nome tenant_id passa a ser, em todas as tabelas, o tenant
        // INTERNO do BPM (isolamento); confundir os dois é o primeiro erro a evitar (roadmap multi-tenant). O índice único acompanha.
        if (Schema::hasColumn('directory_group', 'tenant_id') && ! Schema::hasColumn('directory_group', 'entra_tenant_id')) {
            Schema::table('directory_group', fn (Blueprint $table) => $table->renameColumn('tenant_id', 'entra_tenant_id'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('directory_group', 'entra_tenant_id') && ! Schema::hasColumn('directory_group', 'tenant_id')) {
            Schema::table('directory_group', fn (Blueprint $table) => $table->renameColumn('entra_tenant_id', 'tenant_id'));
        }
    }
};
