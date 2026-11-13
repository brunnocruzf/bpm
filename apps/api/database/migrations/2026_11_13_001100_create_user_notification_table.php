<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // N08: central de notificações (sino). Guarda só título, tipo e referência: nunca dado de formulário.
        Schema::create('user_notification', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('title', 200);
            $table->string('subtitle', 300)->nullable();
            $table->foreignUuid('process_instance_id')->constrained('process_instance')->cascadeOnDelete();
            $table->foreignUuid('task_projection_id')->nullable()->constrained('task_projection')->cascadeOnDelete();
            $table->string('dedupe_key', 220)->nullable()->unique();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('expires_at')->index();
            // canal opcional do Teams: null = não se aplica; queued | sent | failed
            $table->string('teams_state', 10)->nullable();
            $table->string('teams_error', 200)->nullable();
            $table->timestamp('teams_sent_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'read_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notification');
    }
};
