<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // M16: relatório operacional enviado por e-mail (link, nunca anexo) toda semana ou todo mês.
        Schema::create('report_schedule', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('report_type', 40);
            $table->string('format', 8);
            $table->string('flow_key', 80)->nullable();
            $table->string('period', 20); // previous_week | previous_month | last_7_days | last_30_days
            $table->string('frequency', 10); // weekly | monthly
            $table->unsignedTinyInteger('weekday')->nullable(); // 1 = segunda … 7 = domingo (ISO)
            $table->unsignedTinyInteger('month_day')->nullable(); // 1 a 28
            $table->string('time', 5); // HH:MM no fuso da organização
            $table->jsonb('recipient_ids');
            $table->string('status', 10)->default('active'); // active | paused
            $table->timestamp('next_run_at')->nullable()->index();
            $table->timestamp('last_run_at')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->string('created_by_name', 200);
            $table->timestamps();
        });

        // Histórico: um envio por execução; cada destinatário com o report_job dele (gerado com a conta dele) e o e-mail.
        Schema::create('report_schedule_run', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('report_schedule_id')->constrained('report_schedule')->cascadeOnDelete();
            $table->timestamp('scheduled_for');
            $table->date('period_from');
            $table->date('period_to');
            $table->jsonb('recipients'); // [{userId, name, status: pending|sent|skipped|failed, reason?, reportJobId?, notificationId?}]
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();
            $table->unique(['report_schedule_id', 'scheduled_for']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedule_run');
        Schema::dropIfExists('report_schedule');
    }
};
