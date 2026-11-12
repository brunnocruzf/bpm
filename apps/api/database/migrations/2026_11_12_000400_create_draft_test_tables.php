<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Testar rascunho: o teste roda numa cópia oculta do rascunho (status `test`), implantada como {key}__teste.
        // A cópia repete o número da versão do rascunho, então o unique (catalog_id, version) passa a valer só fora dela.
        Schema::table('process_definition_version', function (Blueprint $table) {
            $table->uuid('test_of_version_id')->nullable()->index();
        });
        Schema::table('process_definition_version', function (Blueprint $table) {
            $table->dropUnique(['catalog_id', 'version']);
        });
        DB::statement("CREATE UNIQUE INDEX process_definition_version_catalog_version_unique ON process_definition_version (catalog_id, version) WHERE status <> 'test'");

        // Solicitações de teste ficam fora de /tasks, relatórios, monitor, catálogo e busca.
        Schema::table('process_instance', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->index();
        });

        Schema::create('draft_test', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('catalog_id')->constrained('process_catalog')->cascadeOnDelete();
            $table->foreignUuid('draft_version_id')->constrained('process_definition_version')->cascadeOnDelete();
            $table->foreignUuid('snapshot_version_id')->constrained('process_definition_version')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('process_instance_id')->nullable()->constrained('process_instance')->nullOnDelete();
            // preparing | ready | processing | running | paused_ax | waiting_timer | completed | stopped | failed
            $table->string('status', 20)->default('preparing');
            $table->string('draft_hash', 64);
            $table->boolean('reused_deployment')->default(false);
            $table->json('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->index(['catalog_id', 'user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('draft_test');
        Schema::table('process_instance', function (Blueprint $table) {
            $table->dropIndex(['is_test']);
            $table->dropColumn('is_test');
        });
        DB::statement('DROP INDEX process_definition_version_catalog_version_unique');
        Schema::table('process_definition_version', function (Blueprint $table) {
            $table->unique(['catalog_id', 'version']);
            $table->dropIndex(['test_of_version_id']);
            $table->dropColumn('test_of_version_id');
        });
    }
};
