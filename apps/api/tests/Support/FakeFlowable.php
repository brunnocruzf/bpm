<?php

namespace Tests\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Emulador mínimo do Flowable REST para testes de contrato do cliente/outbox.
 * Permite simular timeout (resposta perdida) depois de aplicar o comando.
 */
class FakeFlowable
{
    /** @var array<string, array{id:string,name:string}> */
    public array $deployments = [];

    /** @var array<string, array{id:string,businessKey:string,ended:bool}> */
    public array $instances = [];

    /** @var array<string, array<string,mixed>> tarefas ativas */
    public array $tasks = [];

    /** @var array<string, array<string,mixed>> tarefas concluídas */
    public array $history = [];

    public int $startCalls = 0;

    public int $completeCalls = 0;

    public int $changeStateCalls = 0;

    /** @var list<array{instanceId:string,to:string}> migrações (N14) pedidas ao motor */
    public array $migrations = [];

    /** @var list<string> operações que devem aplicar e depois "perder" a resposta */
    public array $loseResponseOnce = [];

    /** stage keys (taskDefinitionKey) criados após cada evento */
    public array $nextTasksOnStart = [];

    public array $nextTasksOnComplete = [];

    /** @var array<string,array<string,mixed>> jobs de service task (external worker), por id */
    public array $externalJobs = [];

    /** @var array<string,array<string,mixed>> timers pendentes, por id */
    public array $timers = [];

    /** Tarefas criadas quando um job externo é concluído ou um timer dispara. */
    public array $nextTasksOnContinue = [];

    public static function install(): self
    {
        $fake = new self;
        Http::fake(fn (Request $request) => $fake->handle($request));

        return $fake;
    }

    public function handle(Request $request)
    {
        if (! str_contains($request->url(), '/flowable-rest/')) {
            return null; // deixa outros fakes (Graph, Carbone...) responderem
        }
        $path = parse_url($request->url(), PHP_URL_PATH);
        $path = substr($path, strpos($path, '/flowable-rest/') + strlen('/flowable-rest/'));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $method = $request->method();

        if ($method === 'POST' && $path === 'service/repository/deployments') {
            $id = 'dep-'.Str::random(6);
            $this->deployments[$id] = ['id' => $id, 'name' => $query['deploymentName'] ?? 'x'];

            return $this->maybeLose('deploy', ['id' => $id, 'name' => $query['deploymentName'] ?? 'x']);
        }
        if ($method === 'GET' && $path === 'service/repository/deployments') {
            $found = array_values(array_filter($this->deployments, fn ($d) => $d['name'] === ($query['name'] ?? '')));

            return Http::response(['data' => $found, 'total' => count($found)]);
        }
        if ($method === 'GET' && $path === 'service/repository/process-definitions') {
            return Http::response(['data' => [['id' => 'def-'.($query['deploymentId'] ?? '')]]]);
        }
        if ($method === 'POST' && $path === 'service/runtime/process-instances') {
            $this->startCalls++;
            $id = 'pi-'.Str::random(6);
            $this->instances[$id] = ['id' => $id, 'businessKey' => $request['businessKey'], 'ended' => false];
            foreach ($this->nextTasksOnStart as $key) {
                $this->createTask($id, $key);
            }

            return $this->maybeLose('start', ['id' => $id, 'businessKey' => $request['businessKey'], 'ended' => false]);
        }
        if ($method === 'DELETE' && str_starts_with($path, 'service/repository/deployments/')) {
            $id = substr($path, strlen('service/repository/deployments/'));
            if (! isset($this->deployments[$id])) {
                return Http::response(['message' => 'not found'], 404);
            }
            unset($this->deployments[$id]);

            return Http::response(null, 204);
        }
        if ($method === 'DELETE' && str_starts_with($path, 'service/runtime/process-instances/')) {
            $id = substr($path, strlen('service/runtime/process-instances/'));
            if (! isset($this->instances[$id]) || $this->instances[$id]['ended']) {
                return Http::response(['message' => 'not found'], 404);
            }
            $this->endProcess($id, null, $query['deleteReason'] ?? 'deleted');

            return $this->maybeLose('delete', null, 204);
        }
        if ($method === 'POST' && preg_match('~^service/runtime/process-instances/([^/]+)/change-state$~', $path, $m)) {
            if (! isset($this->instances[$m[1]]) || $this->instances[$m[1]]['ended']) {
                return Http::response(['message' => 'not found'], 404);
            }
            $this->changeStateCalls++;
            foreach ($this->tasks as $id => $t) {
                if ($t['processInstanceId'] === $m[1] && in_array($t['taskDefinitionKey'], (array) $request['cancelActivityIds'], true)) {
                    unset($this->tasks[$id]);
                    $this->history[$id] = $t + ['endTime' => now()->toIso8601String(), 'deleteReason' => 'Change activity to '.implode(',', (array) $request['startActivityIds'])];
                }
            }
            foreach ((array) $request['startActivityIds'] as $key) {
                $this->createTask($m[1], $key);
            }

            return $this->maybeLose('change-state', null, 200);
        }
        if ($method === 'GET' && $path === 'service/runtime/process-instances') {
            $found = array_values(array_filter($this->instances, fn ($i) => $i['businessKey'] === ($query['businessKey'] ?? '') && ! $i['ended']));

            return Http::response(['data' => $found, 'total' => count($found)]);
        }
        if ($method === 'GET' && $path === 'service/history/historic-process-instances') {
            $found = array_values(array_filter($this->instances, fn ($i) => $i['businessKey'] === ($query['businessKey'] ?? '')));

            return Http::response(['data' => array_map(fn ($i) => $i + ['endTime' => $i['ended'] ? now()->toIso8601String() : null], $found)]);
        }
        if ($method === 'GET' && str_starts_with($path, 'service/history/historic-process-instances/')) {
            $id = substr($path, strlen('service/history/historic-process-instances/'));
            $i = $this->instances[$id] ?? null;

            return $i ? Http::response(['id' => $id, 'endTime' => $i['ended'] ? now()->toIso8601String() : null, 'endActivityId' => $i['ended'] ? ($i['endActivityId'] ?? 'fim') : null, 'deleteReason' => $i['deleteReason'] ?? null]) : Http::response([], 404);
        }
        if ($method === 'GET' && $path === 'service/runtime/tasks') {
            $list = array_values(array_filter($this->tasks, fn ($t) => $t['processInstanceId'] === ($query['processInstanceId'] ?? '')));

            return Http::response(['data' => $list, 'total' => count($list)]);
        }
        if (str_starts_with($path, 'service/runtime/tasks/')) {
            $id = substr($path, strlen('service/runtime/tasks/'));
            if (! isset($this->tasks[$id])) {
                return Http::response(['message' => 'not found'], 404);
            }
            if ($method === 'GET') {
                return Http::response($this->tasks[$id]);
            }
            if ($method === 'PUT') {
                $this->tasks[$id]['assignee'] = $request['assignee'];

                return Http::response($this->tasks[$id]);
            }
            if ($method === 'POST' && $request['action'] === 'complete') {
                $this->completeCalls++;
                $task = $this->tasks[$id];
                unset($this->tasks[$id]);
                $this->history[$id] = $task + ['endTime' => now()->toIso8601String(), 'deleteReason' => null];
                foreach ($this->nextTasksOnComplete as $key) {
                    $this->createTask($task['processInstanceId'], $key);
                }
                $this->nextTasksOnComplete = [];

                return $this->maybeLose('complete', null, 200);
            }
        }
        if ($method === 'GET' && str_starts_with($path, 'service/history/historic-task-instances/')) {
            $id = substr($path, strlen('service/history/historic-task-instances/'));

            return isset($this->history[$id]) ? Http::response($this->history[$id]) : Http::response([], 404);
        }
        if ($path === 'actuator/health') {
            return Http::response(['status' => 'UP']);
        }
        if ($method === 'GET' && $path === 'external-job-api/jobs') {
            $list = array_values(array_filter($this->externalJobs, fn ($j) => $j['topic'] === ($query['topic'] ?? '')));

            return Http::response(['data' => $list, 'total' => count($list)]);
        }
        if ($method === 'POST' && $path === 'external-job-api/acquire/jobs') {
            $free = array_values(array_filter($this->externalJobs, fn ($j) => $j['topic'] === $request['topic'] && $j['lockOwner'] === null));
            $free = array_slice($free, 0, (int) $request['numberOfTasks']);
            foreach ($free as $j) {
                $this->externalJobs[$j['id']]['lockOwner'] = $request['workerId'];
            }

            return Http::response($free);
        }
        if ($method === 'POST' && preg_match('~^external-job-api/acquire/jobs/([^/]+)/complete$~', $path, $m)) {
            $job = $this->externalJobs[$m[1]] ?? null;
            if (! $job || $job['lockOwner'] !== $request['workerId']) {
                return Http::response(['message' => 'not locked'], 409);
            }
            unset($this->externalJobs[$m[1]]);
            $this->continueProcess($job['processInstanceId']);

            return Http::response(null, 204);
        }
        if ($method === 'POST' && preg_match('~^service/runtime/process-instances/([^/]+)/migrate$~', $path, $m)) {
            if (! isset($this->instances[$m[1]])) {
                return Http::response(['message' => 'not found'], 404);
            }
            $this->migrations[] = ['instanceId' => $m[1], 'to' => $request['toProcessDefinitionId']];

            return Http::response(null, 204);
        }
        if ($method === 'GET' && preg_match('~^service/repository/process-definitions/([^/]+)$~', $path)) {
            return Http::response(['id' => 'def'], 200);
        }
        if ($method === 'POST' && preg_match('~^external-job-api/acquire/jobs/([^/]+)/fail$~', $path, $m)) {
            $job = $this->externalJobs[$m[1]] ?? null;
            if (! $job || $job['lockOwner'] !== $request['workerId']) {
                return Http::response(['message' => 'not locked'], 409);
            }
            // libera o job (o motor real só o devolve depois do retryTimeout) e guarda o último erro
            $this->externalJobs[$m[1]]['lockOwner'] = null;
            $this->externalJobs[$m[1]]['retries'] = (int) $request['retries'];
            $this->externalJobs[$m[1]]['exceptionMessage'] = $request['errorMessage'];

            return Http::response(null, 204);
        }
        if ($method === 'GET' && $path === 'service/management/timer-jobs') {
            $list = array_values(array_filter($this->timers, fn ($t) => $t['processInstanceId'] === ($query['processInstanceId'] ?? '')));

            return Http::response(['data' => $list, 'total' => count($list)]);
        }
        if ($method === 'POST' && str_starts_with($path, 'service/management/timer-jobs/')) {
            $id = substr($path, strlen('service/management/timer-jobs/'));
            if (! isset($this->timers[$id])) {
                return Http::response(['message' => 'not found'], 404);
            }
            $this->timers[$id]['moved'] = true;

            return Http::response(null, 204);
        }
        if ($method === 'GET' && $path === 'service/management/jobs') {
            $list = array_values(array_filter($this->timers, fn ($t) => $t['processInstanceId'] === ($query['processInstanceId'] ?? '') && ! empty($t['moved'])));

            return Http::response(['data' => $list, 'total' => count($list)]);
        }
        if ($method === 'POST' && str_starts_with($path, 'service/management/jobs/')) {
            $id = substr($path, strlen('service/management/jobs/'));
            $timer = $this->timers[$id] ?? null;
            if (! $timer || empty($timer['moved'])) {
                return Http::response(['message' => 'not found'], 404);
            }
            unset($this->timers[$id]);
            $this->continueProcess($timer['processInstanceId']);

            return Http::response(null, 204);
        }

        return Http::response(['message' => "Fake não implementa $method $path"], 501);
    }

    public function createExternalJob(string $processInstanceId, string $elementId, string $topic): string
    {
        $id = 'job-'.Str::random(6);
        $this->externalJobs[$id] = ['id' => $id, 'processInstanceId' => $processInstanceId, 'elementId' => $elementId, 'topic' => $topic, 'retries' => 3, 'lockOwner' => null, 'correlationId' => $id];

        return $id;
    }

    public function createTimer(string $processInstanceId, string $elementId): string
    {
        $id = 'timer-'.Str::random(6);
        $this->timers[$id] = ['id' => $id, 'processInstanceId' => $processInstanceId, 'elementId' => $elementId, 'dueDate' => now()->addDay()->toIso8601String()];

        return $id;
    }

    private function continueProcess(string $processInstanceId): void
    {
        foreach ($this->nextTasksOnContinue as $key) {
            $this->createTask($processInstanceId, $key);
        }
        $this->nextTasksOnContinue = [];
    }

    /** Encerra a instância como o Flowable real: fim com terminate e cancelamento preenchem deleteReason. */
    public function endProcess(string $processInstanceId, ?string $endActivityId, ?string $deleteReason = null): void
    {
        $this->tasks = array_filter($this->tasks, fn ($t) => $t['processInstanceId'] !== $processInstanceId);
        $this->instances[$processInstanceId] = ['ended' => true, 'endActivityId' => $endActivityId, 'deleteReason' => $deleteReason] + $this->instances[$processInstanceId];
    }

    public function createTask(string $processInstanceId, string $key): string
    {
        $id = 'task-'.Str::random(6);
        $this->tasks[$id] = ['id' => $id, 'processInstanceId' => $processInstanceId, 'taskDefinitionKey' => $key, 'name' => $key, 'createTime' => now()->toIso8601String(), 'dueDate' => null, 'assignee' => null];

        return $id;
    }

    private function maybeLose(string $operation, ?array $body, int $status = 201)
    {
        if (in_array($operation, $this->loseResponseOnce, true)) {
            $this->loseResponseOnce = array_values(array_diff($this->loseResponseOnce, [$operation]));
            throw new ConnectionException('cURL error 28: Operation timed out (simulado após aplicar)');
        }

        return Http::response($body, $status);
    }
}
