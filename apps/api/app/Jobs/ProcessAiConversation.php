<?php

namespace App\Jobs;

use App\Ai\AiAgentService;
use App\Models\AiConversation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Pedido ao agente de BPMN (ADR-0030), na fila própria "ai": o cliente acompanha por polling. */
class ProcessAiConversation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly string $conversationId)
    {
        // acima do timeout HTTP do provedor, para a resposta lenta chegar antes de o worker matar o job
        $this->timeout = (int) config('bpm.ai.request_timeout_seconds') + 60;
    }

    public function handle(AiAgentService $service): void
    {
        $service->process($this->conversationId);
    }

    public function failed(Throwable $e): void
    {
        AiConversation::whereKey($this->conversationId)->where('status', AiConversation::PREPARING)
            ->update(['status' => AiConversation::PROVIDER_UNAVAILABLE, 'error_code' => 'provider_error', 'updated_at' => now()]);
    }
}
