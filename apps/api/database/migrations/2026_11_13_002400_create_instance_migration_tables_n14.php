<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Migração em lote das solicitações em andamento para a versão recém-publicada (N14).
        Schema::create('instance_migration', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('catalog_id')->index();
            $table->uuid('from_version_id');
            $table->uuid('to_version_id');
            $table->unsignedInteger('from_version');
            $table->unsignedInteger('to_version');
            $table->string('status', 12); // pending | running | done | undoing | undone
            $table->uuid('requested_by')->nullable();
            $table->string('requested_by_name', 200)->nullable();
            $table->timestamp('created_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('undone_at')->nullable();
        });

        Schema::create('instance_migration_item', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('migration_id')->index();
            $table->uuid('process_instance_id');
            $table->string('number', 40);
            $table->string('status', 16); // pending | migrated | migrated_draft | failed | undone | undo_failed
            $table->string('reason', 500)->nullable();
            $table->jsonb('tasks')->default('[]'); // [{id, oldStageVersionId}] para desfazer
            $table->boolean('had_draft')->default(false);
            $table->timestamp('processed_at')->nullable();
            $table->foreign('migration_id')->references('id')->on('instance_migration')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instance_migration_item');
        Schema::dropIfExists('instance_migration');
    }
};
