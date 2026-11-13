<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_escalation', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('task_projection_id')->constrained('task_projection')->cascadeOnDelete();
            $table->unsignedTinyInteger('level');
            $table->string('action', 20);
            $table->jsonb('details')->default('{}');
            $table->timestamp('triggered_at');
            $table->timestamps();
            $table->unique(['task_projection_id', 'level']);
        });
        Schema::table('task_projection', function (Blueprint $table) {
            $table->index(['process_instance_id', 'stage_key', 'completed_at'], 'task_projection_analytics_idx');
        });
    }

    public function down(): void
    {
        Schema::table('task_projection', fn (Blueprint $table) => $table->dropIndex('task_projection_analytics_idx'));
        Schema::dropIfExists('task_escalation');
    }
};
