<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Base de conhecimento (/docs): documentações (coleções) e páginas em Markdown, com versões e rascunho por pessoa.
        Schema::create('doc_collection', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 60)->unique();
            $table->string('name', 80);
            $table->string('description', 200)->default('');
            $table->string('icon', 40)->default('pi-book');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('doc_page', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('collection_id');
            $table->string('slug', 60);
            $table->string('previous_slug', 60)->nullable(); // último endereço antes de renomear: o link antigo informa o novo
            $table->string('title', 120);
            $table->string('group_name', 60)->default('');
            $table->unsignedInteger('position')->default(0);
            $table->text('body');
            $table->unsignedInteger('version')->default(1);
            $table->string('source_hash', 64)->nullable(); // importação: hash do texto de origem da versão 1
            $table->uuid('edited_by')->nullable();
            $table->string('edited_by_name', 200)->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->unique(['collection_id', 'slug']);
            $table->foreign('collection_id')->references('id')->on('doc_collection')->cascadeOnDelete();
        });

        // Versões publicadas: imutáveis. Restaurar cria uma versão nova; nada é apagado.
        Schema::create('doc_page_version', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('page_id');
            $table->unsignedInteger('version');
            $table->string('title', 120);
            $table->text('body');
            $table->string('note', 300)->nullable();
            $table->boolean('imported')->default(false);
            $table->uuid('author_id')->nullable();
            $table->string('author_name', 200)->nullable();
            $table->timestamp('created_at');
            $table->unique(['page_id', 'version']);
            $table->foreign('page_id')->references('id')->on('doc_page')->cascadeOnDelete();
        });

        // Rascunho por página e por pessoa (salvamento automático), com a versão em que a pessoa começou.
        Schema::create('doc_page_draft', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('page_id');
            $table->uuid('user_id');
            $table->unsignedInteger('base_version');
            $table->string('title', 120);
            $table->text('body');
            $table->timestamps();
            $table->unique(['page_id', 'user_id']);
            $table->foreign('page_id')->references('id')->on('doc_page')->cascadeOnDelete();
        });

        // Atalhos da home ("Comece pelo que você faz"): lista ordenada de {quem sou, página}.
        Schema::create('doc_shortcut', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedInteger('position');
            $table->string('label', 80);
            $table->uuid('page_id');
            $table->timestamps();
            $table->foreign('page_id')->references('id')->on('doc_page')->cascadeOnDelete();
        });

        // Imagens (PNG ou JPEG), servidas publicamente por endereço estável.
        Schema::create('doc_asset', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('disk', 40);
            $table->string('object_key', 200);
            $table->string('content_type', 40);
            $table->unsignedInteger('size');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->string('sha256', 64)->index();
            $table->string('source', 120)->nullable()->unique(); // importação: nome do arquivo de origem (idempotência)
            $table->string('av_status', 20)->default('not_scanned');
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        foreach (['doc_asset', 'doc_shortcut', 'doc_page_draft', 'doc_page_version', 'doc_page', 'doc_collection'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
