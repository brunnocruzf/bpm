<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Chamada de fluxo (N12): liga a solicitação mãe, na etapa "Chamar fluxo", à solicitação filha.
        Schema::create('instance_link', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('parent_instance_id');
            $table->uuid('child_instance_id')->nullable()->unique();
            $table->uuid('stage_version_id');
            $table->string('stage_key', 63);
            $table->string('stage_name', 120);
            $table->string('job_key', 200); // idempotência: um job do motor abre uma filha só
            $table->string('child_flow_key', 63);
            $table->unsignedInteger('child_version');
            $table->boolean('wait')->default(true);
            $table->string('status', 12); // running | finished | cancelled
            $table->boolean('outputs_applied')->default(false);
            $table->timestamp('created_at');
            $table->timestamp('finished_at')->nullable();
            $table->unique(['parent_instance_id', 'job_key']);
            $table->index('parent_instance_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instance_link');
    }
};
