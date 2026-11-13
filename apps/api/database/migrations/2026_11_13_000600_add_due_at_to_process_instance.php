<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_instance', function (Blueprint $table) {
            $table->timestamp('due_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('process_instance', function (Blueprint $table) {
            $table->dropIndex(['due_at']);
            $table->dropColumn('due_at');
        });
    }
};
