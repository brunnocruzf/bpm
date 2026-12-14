<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tabelas da PLATAFORMA (sem escopo de tenant): tenant_id aqui é o tenant ALVO da exportação ou da exclusão (ADR-0050).
        Schema::create('tenant_export', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->string('profile', 20)->default('delivery'); // delivery (para o cliente, sem segredos) | restore (backup interno, completo)
            $table->string('status', 20)->default('queued'); // queued | running | completed | failed
            $table->string('path', 500)->nullable();
            $table->string('sha256', 64)->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->unsignedInteger('total_rows')->nullable();
            $table->unsignedInteger('blobs')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->text('error')->nullable();
            $table->uuid('requested_by');
            $table->string('requested_by_name', 200);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('tenant_purge_request', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->string('status', 20)->default('pending'); // pending | approved | executed | cancelled
            $table->uuid('requested_by');
            $table->string('requested_by_name', 200);
            $table->uuid('approved_by')->nullable();
            $table->string('approved_by_name', 200)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->unsignedInteger('rows_deleted')->nullable();
            $table->timestamps();
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_purge_request');
        Schema::dropIfExists('tenant_export');
    }
};
