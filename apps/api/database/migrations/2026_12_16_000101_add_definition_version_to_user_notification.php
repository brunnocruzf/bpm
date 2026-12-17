<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('user_notification', function (Blueprint $table) {
            $table->foreignUuid('process_instance_id')->nullable()->change();
            $table->foreignUuid('definition_version_id')->nullable()->after('process_instance_id')->constrained('process_definition_version')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('user_notification', function (Blueprint $table) {
            $table->dropForeign(['definition_version_id']);
            $table->dropColumn('definition_version_id');
        });
    }
};
