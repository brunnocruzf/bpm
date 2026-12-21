<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * N37 (Back-end 1): documentação do fluxo (uma linha por documento) e documentação por elemento do diagrama.
 * Prefixo `flow_doc`: `Doc*` e `App\Docs` são da Base de conhecimento. A descrição de cada elemento mora no XML
 * (bpmn:documentation) e é espelhada em `data.description` para busca, comparação e para a documentação sem elemento.
 *
 * Multiempresa: as duas tabelas são DE TENANT (o documento é um process_catalog do tenant). tenant_id NOT NULL, política
 * tenant_isolation (RLS) e FK composta (tenant_id, coluna) gêmea de cada FK simples, como exige `bpm:tenancy verify-fks`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flow_doc_profile', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->foreignUuid('catalog_id')->unique()->constrained('process_catalog')->cascadeOnDelete();
            $table->foreignUuid('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('data')->default('{}'); // objetivo, escopo, sistemas, riscos, glossário... (FlowDocFields::PROFILE)
            $table->string('code', 40)->nullable(); // cópia de data.code, para buscar sem varrer o JSON
            $table->text('tags_text')->nullable(); // etiquetas separadas por espaço, para a busca da lista
            $table->timestamps();
            $table->index('code');
        });
        Schema::create('flow_doc_element', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->foreignUuid('catalog_id')->constrained('process_catalog')->cascadeOnDelete();
            $table->string('element_id', 128); // id do elemento no XML
            $table->jsonb('data')->default('{}'); // campos da documentação (FlowDocFields::ELEMENT)
            $table->jsonb('meta')->default('{}'); // último nome, tipo e raia conhecidos (mostra a órfã)
            $table->timestamp('orphaned_at')->nullable(); // o elemento saiu do desenho; a documentação fica até fechar revisão
            $table->timestamps();
            $table->unique(['catalog_id', 'element_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            $expr = "(tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid or current_setting('app.rls_bypass', true) = 'on')";
            foreach (['flow_doc_profile', 'flow_doc_element'] as $table) {
                DB::statement("ALTER TABLE \"{$table}\" ENABLE ROW LEVEL SECURITY");
                DB::statement("CREATE POLICY tenant_isolation ON \"{$table}\" USING {$expr} WITH CHECK {$expr}");
            }
            foreach ([['flow_doc_profile', 'catalog_id', 'process_catalog'], ['flow_doc_profile', 'owner_id', 'users'], ['flow_doc_element', 'catalog_id', 'process_catalog']] as [$child, $col, $parent]) {
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS \"{$parent}_tenant_id_id_unique\" ON \"{$parent}\" (tenant_id, id)");
                DB::statement("ALTER TABLE \"{$child}\" ADD CONSTRAINT \"{$child}_{$col}_tenant_fk\" FOREIGN KEY (tenant_id, \"{$col}\") REFERENCES \"{$parent}\" (tenant_id, id)");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_doc_element');
        Schema::dropIfExists('flow_doc_profile');
    }
};
