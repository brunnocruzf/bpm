<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cache de prompt e tamanho do contexto (ADR-0030, B13): só números.
        Schema::table('ai_conversation', function (Blueprint $table) {
            $table->unsignedInteger('cache_read_tokens')->nullable();
            $table->unsignedInteger('cache_write_tokens')->nullable();
            $table->boolean('context_compacted')->default(false);
        });
        Schema::table('ai_usage_daily', function (Blueprint $table) {
            $table->unsignedBigInteger('cache_read_tokens')->default(0);
            $table->unsignedBigInteger('cache_write_tokens')->default(0);
            $table->unsignedInteger('compacted')->default(0);
            $table->unsignedInteger('input_count')->default(0);
            $table->unsignedBigInteger('input_max')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_daily', fn (Blueprint $table) => $table->dropColumn(['cache_read_tokens', 'cache_write_tokens', 'compacted', 'input_count', 'input_max']));
        Schema::table('ai_conversation', fn (Blueprint $table) => $table->dropColumn(['cache_read_tokens', 'cache_write_tokens', 'context_compacted']));
    }
};
