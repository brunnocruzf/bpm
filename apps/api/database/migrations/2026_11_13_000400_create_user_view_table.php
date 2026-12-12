<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_view', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('screen', 24);
            $table->string('name', 60);
            $table->jsonb('filters');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->unique(['user_id', 'screen', 'name']);
            $table->index(['user_id', 'screen', 'is_default']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_view');
    }
};
