<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('draft_edit_watch', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->foreignUuid('definition_version_id')->constrained('process_definition_version')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['definition_version_id', 'user_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            $expr = "(tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid or current_setting('app.rls_bypass', true) = 'on')";
            DB::statement('ALTER TABLE "draft_edit_watch" ENABLE ROW LEVEL SECURITY');
            DB::statement("CREATE POLICY tenant_isolation ON \"draft_edit_watch\" USING {$expr} WITH CHECK {$expr}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('draft_edit_watch');
    }
};
