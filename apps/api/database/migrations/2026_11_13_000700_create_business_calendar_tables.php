<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_calendar', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('timezone', 64);
            $table->jsonb('weekdays');
            $table->jsonb('windows');
            $table->boolean('is_default')->default(false)->index();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('business_calendar_holiday', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_calendar_id')->constrained('business_calendar')->cascadeOnDelete();
            $table->date('date');
            $table->string('kind', 12);
            $table->string('name', 120);
            $table->timestamps();
            $table->index(['business_calendar_id', 'date']);
        });
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->foreignUuid('calendar_id')->nullable()->constrained('business_calendar')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('process_catalog', fn (Blueprint $table) => $table->dropConstrainedForeignId('calendar_id'));
        Schema::dropIfExists('business_calendar_holiday');
        Schema::dropIfExists('business_calendar');
    }
};
