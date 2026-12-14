<?php

namespace App\Engine;

use App\Models\Tenant;
use App\Support\Correlation;
use App\Support\Masker;
use App\Tenancy\TenancyConfig;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente service-to-service do Flowable REST (rede interna, credencial técnica).
 * Nunca exposto ao browser; identidade do usuário final não é repassada como credencial.
 */
class FlowableRestClient
{
    /** Tenant fixado explicitamente (redeploy do legado, operações administrativas); null = segue o contexto. */
    private ?string $forcedTenant = null;

    /** Cópia do cliente que fala SEMPRE com este tenant, independente da chave e do contexto. */
    public function asTenant(string $tenantId): self
    {
        $clone = clone $this;
        $clone->forcedTenant = $tenantId;

        return $clone;
    }

    /** @return array{deploymentId:string,definitionId:string} */
    public function deploy(string $deploymentName, string $fileName, string $xml): array
    {
        // deploymentName precisa ir na query string (campo multipart é ignorado pelo Flowable 7.2);
        // é a chave usada na reconciliação do deploy.
        $response = $this->send(fn () => $this->http()
            ->withQueryParameters($this->withTenant(['deploymentName' => $deploymentName]))
            ->attach('file', $xml, $fileName, ['Content-Type' => 'text/xml'])
            ->post('service/repository/deployments'));
        $this->assertOk($response, 'deploy');
        $deploymentId = (string) $response->json('id');

        return ['deploymentId' => $deploymentId, 'definitionId' => $this->definitionForDeployment($deploymentId)];
    }

    /** @return array{deploymentId:string,definitionId:string}|null */
    public function findDeploymentByName(string $deploymentName): ?array
    {
        $response = $this->send(fn () => $this->http()->get('service/repository/deployments', $this->withTenant(['name' => $deploymentName])));
        $this->assertOk($response, 'deployments');
        $id = $response->json('data.0.id');

        return $id ? ['deploymentId' => (string) $id, 'definitionId' => $this->definitionForDeployment((string) $id)] : null;
    }

    /** @param array<string,mixed> $variables */
    public function startProcess(string $definitionId, string $businessKey, array $variables): string
    {
        $response = $this->send(fn () => $this->http()->post('service/runtime/process-instances', [
            'processDefinitionId' => $definitionId,
            'businessKey' => $businessKey,
            'variables' => self::toVariables($variables),
            'returnVariables' => false,
        ]));
        $this->assertOk($response, 'start');

        return (string) $response->json('id');
    }

    /** Encerra uma instância em andamento pela REST do Flowable (usado só pelo "Testar rascunho"). Já encerrada: ok. */
    public function deleteProcessInstance(string $processInstanceId, string $reason): void
    {
        $response = $this->send(fn () => $this->http()->delete('service/runtime/process-instances/'.rawurlencode($processInstanceId).'?deleteReason='.rawurlencode($reason)));
        if ($response->status() === 404) {
            return;
        }
        $this->assertOk($response, 'delete-process-instance');
    }

    /** Remove uma implantação de teste ("Testar rascunho"), com suas instâncias encerradas. Já removida: ok. */
    public function deleteDeployment(string $deploymentId): void
    {
        $response = $this->send(fn () => $this->http()->delete('service/repository/deployments/'.rawurlencode($deploymentId).'?cascade=true'));
        if ($response->status() === 404) {
            return;
        }
        $this->assertOk($response, 'delete-deployment');
    }

    /** @return array{id:string,ended:bool}|null */
    public function findProcessByBusinessKey(string $businessKey): ?array
    {
        $runtime = $this->send(fn () => $this->http()->get('service/runtime/process-instances', $this->withTenant(['businessKey' => $businessKey])));
        $this->assertOk($runtime, 'process-instances');
        if ($id = $runtime->json('data.0.id')) {
            return ['id' => (string) $id, 'ended' => false];
        }
        $history = $this->send(fn () => $this->http()->get('service/history/historic-process-instances', $this->withTenant(['businessKey' => $businessKey])));
        $this->assertOk($history, 'historic-process-instances');
        if ($id = $history->json('data.0.id')) {
            return ['id' => (string) $id, 'ended' => $history->json('data.0.endTime') !== null];
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    public function activeTasks(string $processInstanceId): array
    {
        $response = $this->send(fn () => $this->http()->get('service/runtime/tasks', $this->withTenant(['processInstanceId' => $processInstanceId, 'size' => 500])));
        $this->assertOk($response, 'tasks');

        return array_values((array) $response->json('data', []));
    }

    /**
     * Deployments do tenant (resumo para exportação).
     *
     * @return list<array<string, mixed>>
     */
    public function listDeployments(): array
    {
        $response = $this->send(fn () => $this->http()->get('service/repository/deployments', $this->withTenant(['size' => 500])));
        $this->assertOk($response, 'deployments');

        return array_values(array_map(fn ($d) => ['id' => $d['id'] ?? null, 'name' => $d['name'] ?? null, 'deploymentTime' => $d['deploymentTime'] ?? null, 'tenantId' => $d['tenantId'] ?? null], (array) $response->json('data', [])));
    }

    /**
     * Instâncias históricas do tenant (total e uma página), para o resumo da exportação.
     *
     * @return array{total: int, sample: list<array<string, mixed>>}
     */
    public function historicInstances(int $start, int $size): array
    {
        $response = $this->send(fn () => $this->http()->get('service/history/historic-process-instances', $this->withTenant(['start' => $start, 'size' => $size])));
        $this->assertOk($response, 'historic-process-instances');

        return ['total' => (int) $response->json('total', 0), 'sample' => array_values(array_map(fn ($i) => ['id' => $i['id'] ?? null, 'businessKey' => $i['businessKey'] ?? null, 'processDefinitionId' => $i['processDefinitionId'] ?? null, 'startTime' => $i['startTime'] ?? null, 'endTime' => $i['endTime'] ?? null], (array) $response->json('data', [])))];
    }

    /** @return array<string,mixed>|null */
    public function getTask(string $taskId): ?array
    {
        $response = $this->send(fn () => $this->http()->get('service/runtime/tasks/'.rawurlencode($taskId)));
        if ($response->status() === 404) {
            return null;
        }
        $this->assertOk($response, 'task');

        return $this->ownedByTenant($response->json());
    }

    /** @return array<string,mixed>|null */
    public function historicTask(string $taskId): ?array
    {
        $response = $this->send(fn () => $this->http()->get('service/history/historic-task-instances/'.rawurlencode($taskId)));
        if ($response->status() === 404) {
            return null;
        }
        $this->assertOk($response, 'historic-task');

        return $this->ownedByTenant($response->json());
    }

    public function assignTask(string $taskId, string $assignee): bool
    {
        $response = $this->send(fn () => $this->http()->put('service/runtime/tasks/'.rawurlencode($taskId), ['assignee' => $assignee]));
        if ($response->status() === 404) {
            return false;
        }
        $this->assertOk($response, 'assign');

        return true;
    }

    /** @param array<string,mixed> $variables */
    public function completeTask(string $taskId, array $variables): bool
    {
        $response = $this->send(fn () => $this->http()->post('service/runtime/tasks/'.rawurlencode($taskId), [
            'action' => 'complete',
            'variables' => self::toVariables($variables),
        ]));
        if ($response->status() === 404) {
            return false;
        }
        $this->assertOk($response, 'complete');

        return true;
    }

    /**
     * M09: move a instância de uma atividade para outra (changeState). 404 = instância não existe mais.
     *
     * @param  list<string>  $cancelActivityIds
     * @param  list<string>  $startActivityIds
     */
    public function changeState(string $processInstanceId, array $cancelActivityIds, array $startActivityIds): bool
    {
        $response = $this->send(fn () => $this->http()->post('service/runtime/process-instances/'.rawurlencode($processInstanceId).'/change-state', [
            'cancelActivityIds' => $cancelActivityIds,
            'startActivityIds' => $startActivityIds,
        ]));
        if ($response->status() === 404) {
            return false;
        }
        $this->assertOk($response, 'change-state');

        return true;
    }

    /** N14: a definição ainda existe no motor? */
    public function definitionExists(string $processDefinitionId): bool
    {
        $response = $this->send(fn () => $this->http()->get('service/repository/process-definitions/'.rawurlencode($processDefinitionId)));

        return $response->successful();
    }

    /**
     * N14: migra a instância em andamento para outra definição do mesmo processo (as etapas mantêm o id do elemento).
     * false = instância não encontrada.
     */
    public function migrateInstance(string $processInstanceId, string $toProcessDefinitionId): bool
    {
        $response = $this->send(fn () => $this->http()->post('service/runtime/process-instances/'.rawurlencode($processInstanceId).'/migrate', [
            'toProcessDefinitionId' => $toProcessDefinitionId,
        ]));
        if ($response->status() === 404) {
            return false;
        }
        $this->assertOk($response, 'migrate-instance');

        return true;
    }

    /** @return array<string,mixed>|null */
    public function historicProcess(string $processInstanceId): ?array
    {
        $response = $this->send(fn () => $this->http()->get('service/history/historic-process-instances/'.rawurlencode($processInstanceId)));
        if ($response->status() === 404) {
            return null;
        }
        $this->assertOk($response, 'historic-process');

        return $response->json();
    }

    /** @return list<array<string,mixed>> */
    public function acquireJobs(string $topic, int $count, string $lockDuration, string $workerId): array
    {
        $response = $this->send(fn () => $this->http()->post('external-job-api/acquire/jobs', [
            'topic' => $topic, 'lockDuration' => $lockDuration, 'numberOfTasks' => $count, 'workerId' => $workerId,
        ] + ($this->tenantId() !== null ? ['tenantId' => $this->tenantId()] : [])));
        $this->assertOk($response, 'acquire-jobs');

        return array_values((array) $response->json());
    }

    /** @param array<string,mixed> $variables */
    public function completeJob(string $jobId, string $workerId, array $variables): void
    {
        $response = $this->send(fn () => $this->http()->post('external-job-api/acquire/jobs/'.rawurlencode($jobId).'/complete', [
            'workerId' => $workerId, 'variables' => self::toVariables($variables),
        ]));
        $this->assertOk($response, 'complete-job');
    }

    public function failJob(string $jobId, string $workerId, string $message, int $retries, string $retryTimeout): void
    {
        $response = $this->send(fn () => $this->http()->post('external-job-api/acquire/jobs/'.rawurlencode($jobId).'/fail', [
            'workerId' => $workerId, 'errorMessage' => mb_substr($message, 0, 250), 'retries' => $retries, 'retryTimeout' => $retryTimeout,
        ]));
        $this->assertOk($response, 'fail-job');
    }

    /** @return list<array<string,mixed>> timers pendentes de uma instância ("Testar rascunho": Avançar o tempo) */
    public function timerJobs(string $processInstanceId): array
    {
        $response = $this->send(fn () => $this->http()->get('service/management/timer-jobs', ['processInstanceId' => $processInstanceId]));
        $this->assertOk($response, 'timer-jobs');

        return array_values((array) $response->json('data', []));
    }

    /**
     * Dispara um timer agora: move para executável e executa os jobs da instância (sem depender do executor
     * assíncrono do motor). Job que o motor já executou (404) é ignorado.
     */
    public function fireTimer(string $timerJobId, string $processInstanceId): void
    {
        $moved = $this->send(fn () => $this->http()->post('service/management/timer-jobs/'.rawurlencode($timerJobId), ['action' => 'move']));
        $this->assertOk($moved, 'move-timer');
        $jobs = $this->send(fn () => $this->http()->get('service/management/jobs', ['processInstanceId' => $processInstanceId]));
        $this->assertOk($jobs, 'jobs');
        foreach ((array) $jobs->json('data', []) as $job) {
            $run = $this->send(fn () => $this->http()->post('service/management/jobs/'.rawurlencode((string) $job['id']), ['action' => 'execute']));
            if ($run->status() !== 404) {
                $this->assertOk($run, 'execute-job');
            }
        }
    }

    public function health(): bool
    {
        try {
            return $this->http()->timeout(3)->get('actuator/health')->json('status') === 'UP';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Service tasks à espera do worker, sem adquirir nada; vazio quando o engine não responde.
     *
     * @return list<array<string,mixed>>
     */
    public function externalJobs(string $topic): array
    {
        try {
            return array_values((array) $this->http()->get('external-job-api/jobs', $this->withTenant(['topic' => $topic, 'size' => 200]))->json('data', []));
        } catch (\Throwable) {
            return [];
        }
    }

    /** Versão do engine para o manifesto dos backups; null quando ele não responde. */
    public function version(): ?string
    {
        try {
            return $this->http()->timeout(3)->get('service/management/engine')->json('version');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string,mixed>  $variables
     * @return list<array<string,mixed>>
     */
    public static function toVariables(array $variables): array
    {
        $out = [];
        foreach ($variables as $name => $value) {
            $out[] = match (true) {
                $value === null => ['name' => (string) $name, 'value' => null],
                is_bool($value) => ['name' => (string) $name, 'type' => 'boolean', 'value' => $value],
                is_int($value) => ['name' => (string) $name, 'type' => abs($value) <= 2147483647 ? 'integer' : 'long', 'value' => $value],
                is_float($value) => ['name' => (string) $name, 'type' => 'double', 'value' => $value],
                default => ['name' => (string) $name, 'type' => 'string', 'value' => (string) $value],
            };
        }

        return $out;
    }

    /**
     * Tenant do contexto quando a multiempresa está ligada (null desligada: comportamento de sempre). Sem contexto falha: nenhuma
     * chamada ao engine sai sem tenant. O tenantId do Flowable é só um atributo de dado, não uma fronteira: por isso todo filtro
     * leva o tenant e o REST nunca é exposto ao navegador (roadmap, seção 9).
     */
    private function tenantId(): ?string
    {
        return $this->forcedTenant ?? (TenancyConfig::fromConfig()->enabled ? app(TenantContext::class)->id() : null);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function withTenant(array $params): array
    {
        $tenant = $this->tenantId();

        return $tenant === null ? $params : $params + ['tenantId' => $tenant];
    }

    /**
     * Tarefa de outro tenant (ou sem tenant) é tratada como inexistente.
     *
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function ownedByTenant(?array $payload): ?array
    {
        $tenant = $this->tenantId();

        if ($tenant === null || $payload === null) {
            return $payload;
        }
        $owner = $payload['tenantId'] ?? null;

        // Dados que já existiam no engine antes da multiempresa não têm tenantId e a REST não permite reescrevê-lo: pertencem ao tenant legado (D6).
        return $owner === $tenant || ($owner === null && $tenant === $this->legacyTenantId()) ? $payload : null;
    }

    private function legacyTenantId(): ?string
    {
        $slug = TenancyConfig::fromConfig()->legacyKey;

        return $slug === '' ? null : Tenant::query()->whereRaw('lower(slug) = ?', [$slug])->value('id');
    }

    private function definitionForDeployment(string $deploymentId): string
    {
        $response = $this->send(fn () => $this->http()->get('service/repository/process-definitions', ['deploymentId' => $deploymentId]));
        $this->assertOk($response, 'process-definitions');
        $id = $response->json('data.0.id');
        if (! $id) {
            throw new EngineRejected('Deploy sem definição de processo executável.', 422);
        }

        return (string) $id;
    }

    private function http(): PendingRequest
    {
        $cfg = config('bpm.engine');

        return Http::baseUrl($cfg['base_url'])
            ->withBasicAuth((string) $cfg['username'], (string) $cfg['password'])
            ->acceptJson() // corpo JSON é o padrão; não forçar Content-Type (quebraria o multipart do deploy)
            ->connectTimeout($cfg['connect_timeout'])
            ->timeout($cfg['timeout'])
            ->withHeaders(['X-Correlation-Id' => Correlation::id()]);
    }

    /** @param callable(): Response $request */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            throw new EngineUnavailable('Engine indisponível: '.Masker::error($e));
        }
    }

    private function assertOk(Response $response, string $operation): void
    {
        if ($response->successful()) {
            return;
        }
        $detail = Masker::error((string) ($response->json('exception') ?? $response->json('message') ?? substr($response->body(), 0, 300)));
        if ($response->serverError()) {
            throw new EngineUnavailable("Flowable $operation HTTP {$response->status()}: $detail");
        }
        throw new EngineRejected("Flowable $operation HTTP {$response->status()}: $detail", $response->status());
    }
}
