<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** M08: rascunho do formulário de abertura (um por usuário e por fluxo); anexos ligados a ele não são órfãos. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('start_draft', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('catalog_id')->constrained('process_catalog')->cascadeOnDelete();
            $table->foreignUuid('definition_version_id')->constrained('process_definition_version')->cascadeOnDelete();
            $table->jsonb('data')->default('{}');
            $table->timestamp('saved_at');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->unique(['user_id', 'catalog_id']);
        });
        Schema::table('attachment', function (Blueprint $table) {
            $table->foreignUuid('start_draft_id')->nullable()->constrained('start_draft')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attachment', fn (Blueprint $table) => $table->dropConstrainedForeignId('start_draft_id'));
        Schema::dropIfExists('start_draft');
    }
};
