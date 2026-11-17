<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
            $table->uuid('archived_by')->nullable();
            $table->string('archived_by_name', 200)->nullable();
        });
        Schema::create('user_pinned_flows', function (Blueprint $table) {
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('catalog_id')->constrained('process_catalog')->cascadeOnDelete();
            $table->timestamp('pinned_at');
            $table->primary(['user_id', 'catalog_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_pinned_flows');
        Schema::table('process_catalog', fn (Blueprint $table) => $table->dropColumn(['archived_at', 'archived_by', 'archived_by_name']));
    }
};
