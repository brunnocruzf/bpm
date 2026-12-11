<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_preferences', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('auto_apply', 12);
        });
        Schema::table('ai_conversation', function (Blueprint $table) {
            $table->string('auto_apply_reason', 24)->nullable();
        });
        Schema::table('ai_usage_daily', function (Blueprint $table) {
            $table->unsignedInteger('auto_applied')->default(0);
            $table->unsignedInteger('auto_undone')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_daily', fn (Blueprint $table) => $table->dropColumn(['auto_applied', 'auto_undone']));
        Schema::table('ai_conversation', fn (Blueprint $table) => $table->dropColumn('auto_apply_reason'));
        Schema::dropIfExists('ai_preferences');
    }
};
