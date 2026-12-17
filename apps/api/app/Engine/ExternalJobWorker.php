<?php

namespace App\Engine;

use App\Approval\ApprovalRounds;
use App\Backup\RuntimeState;
use App\CallFlow\CallFlowConfig;
use App\CallFlow\CallFlows;
use App\Decision\DecisionRuntime;
use App\Flow\StageCatalog;
use App\Integrations\IntegrationUnavailable;
use App\Integrations\OperationGateway;
use App\Jobs\SyncInstanceProjection;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Notifications\Notifier;
use App\PublicApi\WebhookOutbox;
use App\Support\AuditLogger;
use App\Support\Masker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Executa service tasks BPMN (Flowable external worker, tópico tmsa-integration).
 * O Flowable não chama o AX: o worker Laravel adquire o job, executa a operação
 * pelo adaptador (idempotente) e conclui/falha o job com retentativa limitada.
 */
class ExternalJobWorker
{
    public function __construct(
        private readonly FlowableRestClient $engine,
        private readonly OperationGateway $gateway,
        private readonly RuntimeState $state,
    ) {}

    public function run(int $max = 10): int
    {
        // depois de uma restauração, um job pode estar de volta mesmo já tendo escrito no sistema externo
        if ($this->state->holdsIntegrations()) {
            return 0;
        }
        $workerId = 'laravel-'.gethostname();
        $jobs = $this->engine->acquireJobs((string) config('bpm.engine.external_worker_topic'), $max, (string) config('bpm.engine.external_worker_lock'), $workerId);

        foreach ($jobs as $job) {
            $instance = ProcessInstance::where('engine_process_instance_id', $job['processInstanceId'] ?? '')->first();
            $stage = $instance ? ProcessStageVersion::where('definition_version_id', $instance->definition_version_id)->where('element_id', $job['elementId'] ?? '')->first() : null;
            if ($instance && $stage && CallFlowConfig::of($stage) !== null) {
                $this->callFlow($job, $instance, $stage, $workerId);

                continue;
            }
            $operation = $stage ? StageCatalog::serviceOperations()[(string) $stage->configValue('operation')] ?? null : null;

            if (! $instance || ! $operation) {
                // Consome uma tentativa; após esgotar, o job fica em dead-letter para análise.
                $this->engine->failJob((string) $job['id'], $workerId, 'Instância ou integração não encontrada no BPM.', max(0, ((int) ($job['retries'] ?? 1)) - 1), 'PT2M');

                continue;
            }

            try {
                $data = $instance->data ?? [];
                $stageInputMap = (array) $stage->configValue('inputMap', []);
                $input = [];
                foreach ($operation['inputs'] as $inputKey) {
                    $sourceKey = (string) ($stageInputMap[$inputKey] ?? $inputKey);
                    if (array_key_exists($sourceKey, $data)) {
                        $input[$inputKey] = $data[$sourceKey];
                    }
                }
                $key = implode(':', [$instance->id, $stage->element_id, $job['correlationId'] ?? $job['id']]);
                $result = $this->gateway->execute($operation['axOperation'], $input, $key, $instance->id);
                $outputs = array_intersect_key($result, array_flip($operation['outputs']));

                $decisions = [];
                DB::transaction(function () use ($instance, $outputs, $stage, &$decisions) {
                    $locked = ProcessInstance::whereKey($instance->id)->lockForUpdate()->first();
                    $locked->update(['data' => array_merge($locked->data ?? [], $outputs)]);
                    $decisions = app(DecisionRuntime::class)->gatewayVariables($locked) // N13: a saída da integração pode alimentar uma regra
                        + app(ApprovalRounds::class)->variablesFor($locked); // N11: ... ou o campo de aprovadores
                    AuditLogger::record('integration.completed', 'process_stage_version', $stage->id, ['operation' => $stage->configValue('operation'), 'outputs' => array_keys($outputs)], $instance->id);
                });
                $this->engine->completeJob((string) $job['id'], $workerId, $outputs + $decisions);
                $this->publishCompletion($instance, $stage, $job);
                // A continuação no Flowable é assíncrona: sincroniza depois e libera o reconciliador.
                $instance->forceFill(['synced_at' => null])->saveQuietly();
                SyncInstanceProjection::dispatch($instance->id)->onQueue('engine')->delay(now()->addSeconds(3));
            } catch (IntegrationUnavailable $e) {
                $retries = max(0, ((int) ($job['retries'] ?? 1)) - 1);
                $this->engine->failJob((string) $job['id'], $workerId, Masker::error($e), $retries, 'PT5M');
                AuditLogger::record('integration.failed', 'process_stage_version', $stage->id, ['operation' => $stage->configValue('operation'), 'reason' => $e->reason, 'retriesLeft' => $retries], $instance->id);
                if ($retries === 0) {
                    app(Notifier::class)->integrationStuck($instance, $stage->name, 'job:'.$job['id'], $stage->stage_key); // sem tentativas: o job foi para análise
                }
            } catch (Throwable $e) {
                Log::error('Falha no worker de integração', ['job' => $job['id'], 'error' => Masker::error($e)]);
            }
        }

        return count($jobs);
    }

    /** @param array<string,mixed> $job */
    private function publishCompletion(ProcessInstance $instance, ProcessStageVersion $stage, array $job): void
    {
        DB::transaction(fn () => app(WebhookOutbox::class)->publish('stage.completed', $instance,
            stage: $stage, executionId: (string) ($job['correlationId'] ?? $job['id'])));
    }

    /**
     * N12: etapa "Chamar fluxo". Enquanto a filha não termina o job volta ao motor sem gastar tentativas
     * (nova consulta em cerca de 10 s); falha de verdade gasta uma tentativa, como nas integrações.
     *
     * @param  array<string,mixed>  $job
     */
    private function callFlow(array $job, ProcessInstance $instance, ProcessStageVersion $stage, string $workerId): void
    {
        try {
            $result = app(CallFlows::class)->run($instance, $stage, $job);
            if (! $result['done']) {
                $this->engine->failJob((string) $job['id'], $workerId, (string) $result['message'], (int) ($job['retries'] ?? 3), 'PT10S');

                return;
            }
            $variables = [];
            DB::transaction(function () use ($instance, &$variables) {
                $locked = ProcessInstance::whereKey($instance->id)->lockForUpdate()->firstOrFail();
                $variables = app(DecisionRuntime::class)->gatewayVariables($locked) + app(ApprovalRounds::class)->variablesFor($locked);
            });
            $this->engine->completeJob((string) $job['id'], $workerId, $result['outputs'] + $variables);
            $this->publishCompletion($instance, $stage, $job);
            $instance->forceFill(['synced_at' => null])->saveQuietly();
            SyncInstanceProjection::dispatch($instance->id)->onQueue('engine')->delay(now()->addSeconds(3));
        } catch (Throwable $e) {
            $retries = max(0, ((int) ($job['retries'] ?? 1)) - 1);
            $this->engine->failJob((string) $job['id'], $workerId, Masker::error($e), $retries, 'PT2M');
            AuditLogger::record('integration.failed', 'process_stage_version', $stage->id, ['operation' => 'call_flow', 'reason' => Masker::error($e), 'retriesLeft' => $retries], $instance->id);
            if ($retries === 0) {
                app(Notifier::class)->callFlowFailed($instance, $stage->name, 'job:'.$job['id'], $stage->stage_key);
            }
        }
    }
}
