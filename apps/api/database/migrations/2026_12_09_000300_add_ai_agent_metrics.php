<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Medição do agente (ADR-0030, B01): só números e rótulos; nenhum texto de pedido ou de resposta.
        Schema::table('ai_conversation', function (Blueprint $table) {
            $table->string('model', 80)->nullable();
            $table->string('prompt_version', 16)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedTinyInteger('attempts')->default(1);
        });

        // Acúmulo diário que sobrevive à limpeza das conversas (bpm:ai-purge). Uma linha por dia local, provedor, modelo e
        // versão do prompt. `latency_buckets` e `rejections` são contadores; os motivos de recusa entram normalizados.
        Schema::create('ai_usage_daily', function (Blueprint $table) {
            $table->date('day');
            $table->string('provider', 24);
            $table->string('model', 80)->default('');
            $table->string('prompt_version', 16)->default('');
            foreach (['requests', 'answered', 'proposals', 'applied', 'discarded', 'undone', 'text_only', 'unsupported', 'invalid', 'provider_unavailable', 'limit_reached', 'cancelled', 'stale', 'latency_count'] as $counter) {
                $table->unsignedInteger($counter)->default(0);
            }
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('latency_sum_ms')->default(0);
            $table->json('latency_buckets')->nullable();
            $table->json('rejections')->nullable();
            $table->primary(['day', 'provider', 'model', 'prompt_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_daily');
        Schema::table('ai_conversation', fn (Blueprint $table) => $table->dropColumn(['model', 'prompt_version', 'input_tokens', 'output_tokens', 'latency_ms', 'attempts']));
    }
};
