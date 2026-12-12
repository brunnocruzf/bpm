<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_conversation', function (Blueprint $table) {
            $table->uuid('thread_id')->nullable();
            $table->unsignedInteger('turn')->default(1);
            $table->string('mode', 8)->default('ask');
            $table->json('focus')->nullable();
            $table->unique(['thread_id', 'turn']);
        });
        DB::table('ai_conversation')->update(['thread_id' => DB::raw('id')]);
    }

    public function down(): void
    {
        Schema::table('ai_conversation', function (Blueprint $table) {
            $table->dropUnique(['thread_id', 'turn']);
            $table->dropColumn(['thread_id', 'turn', 'mode', 'focus']);
        });
    }
};
