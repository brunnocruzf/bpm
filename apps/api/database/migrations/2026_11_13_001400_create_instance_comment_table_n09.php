<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instance_comment', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('process_instance_id')->index();
            $table->uuid('author_id')->index();
            $table->string('author_name', 200);
            $table->text('body');
            $table->jsonb('mentioned_user_ids')->default('[]');
            $table->jsonb('attachment_ids')->default('[]');
            $table->timestamp('created_at');
            $table->timestamp('hidden_at')->nullable();
            $table->uuid('hidden_by')->nullable();
            $table->string('hidden_by_name', 200)->nullable();
            $table->string('hidden_reason', 500)->nullable();
            $table->index(['process_instance_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instance_comment');
    }
};
