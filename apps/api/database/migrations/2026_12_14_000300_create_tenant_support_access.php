<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Acesso de suporte (break-glass, ADR-0050): o operador da plataforma só opera DENTRO de um tenant com uma concessão justificada, aprovada
        // por outro operador e com validade. Tabela da plataforma (sem escopo de tenant): tenant_id aqui é o tenant ALVO do acesso.
        Schema::create('tenant_support_access', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->uuid('operator_id');
            $table->string('operator_name', 200);
            $table->text('justification');
            $table->unsignedSmallInteger('minutes');
            $table->string('status', 20)->default('pending'); // pending | approved | rejected | revoked
            $table->uuid('decided_by')->nullable();
            $table->string('decided_by_name', 200)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedInteger('uses')->default(0);
            $table->timestamps();
            $table->index(['operator_id', 'tenant_id', 'status']);
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_support_access');
    }
};
