<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * N37 (Back-end 1): documentação do fluxo (uma linha por documento) e documentação por elemento do diagrama.
 * Prefixo `flow_doc`: `Doc*` e `App\Docs` são da Base de conhecimento. A descrição de cada elemento mora no XML
 * (bpmn:documentation) e é espelhada em `data.description` para busca, comparação e para a documentação sem elemento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flow_doc_profile', function (Blueprint $table) {
            $table->uuid('id')->primary();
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
            $table->foreignUuid('catalog_id')->constrained('process_catalog')->cascadeOnDelete();
            $table->string('element_id', 128); // id do elemento no XML
            $table->jsonb('data')->default('{}'); // campos da documentação (FlowDocFields::ELEMENT)
            $table->jsonb('meta')->default('{}'); // último nome, tipo e raia conhecidos (mostra a órfã)
            $table->timestamp('orphaned_at')->nullable(); // o elemento saiu do desenho; a documentação fica até fechar revisão
            $table->timestamps();
            $table->unique(['catalog_id', 'element_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_doc_element');
        Schema::dropIfExists('flow_doc_profile');
    }
};
