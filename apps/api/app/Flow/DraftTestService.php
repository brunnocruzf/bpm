<?php

namespace App\Flow;

use App\Approval\ApprovalRounds;
use App\Decision\DecisionRuntime;
use App\Engine\EngineCommandDispatcher;
use App\Engine\FlowableRestClient;
use App\Engine\ProjectionSync;
use App\Jobs\SyncInstanceProjection;
use App\Models\DraftTest;
use App\Models\EngineCommand;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use App\Packages\IntegrationPackages;
use App\Runtime\InstanceService;
use App\Runtime\TaskService;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Correlation;
use App\Tenancy\TenantDB;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "Testar rascunho": executa o rascunho salvo de verdade no Flowable, isolado da versão publicada.
 * O rascunho é retratado numa versão oculta (status test), implantada como {key}__teste; a solicitação é is_test,
 * numerada {PREFIXO}-T0003 e fica fora das telas e relatórios reais. O testador conclui qualquer etapa.
 */
class DraftTestService
{
    public function __construct(
        private readonly FlowValidator $validator,
        private readonly BpmnGenerator $generator,
        private readonly VersionService $versions,
        private readonly EngineCommandDispatcher $dispatcher,
        private readonly InstanceService $instances,
        private readonly TaskService $tasks,
        private readonly FlowableRestClient $engine,
    ) {}

    /** Quem pode testar: quem pode editar o fluxo (designer ou admin), com ou sem a edição exclusiva. */
    public static function canTest(User $user): bool
    {
        return DraftEditLocks::canEdit($user);
    }

    /** Mesmo cálculo de conteúdo do PublishService: BPMN gerado + hashes dos formulários. */
    public function contentHash(ProcessDefinitionVersion $version): string
    {
        $graph = FlowGraph::load($version);
        $forms = [];
        foreach ($graph->ordered() as $stage) {
            if ($stage->form) {
                $forms[$stage->form->form_key] = $stage->form->hash ?? '';
            }
        }
        ksort($forms);

        return hash('sha256', $this->generator->generate($graph).json_encode($forms));
    }

    /** Valida, retrata (ou reaproveita o retrato com o mesmo conteúdo) e agenda a implantação de teste. */
    public function create(ProcessDefinitionVersion $draft, User $user): DraftTest
    {
        $draft->catalog->assertExecutable('ser testada');
        if (! self::canTest($user)) {
            throw new ApiProblem(403, 'Acesso negado', 'Só quem pode editar este fluxo pode testar o rascunho.', 'test_forbidden');
        }
        if (! $draft->isDraft()) {
            throw ApiProblem::conflict('Só um rascunho pode ser testado. Para testar, crie uma nova versão.', 'version_not_draft');
        }
        $problems = $this->validator->validate(FlowGraph::load($draft));
        if (FlowValidator::hasErrors($problems)) {
            throw new ApiProblem(422, 'Rascunho com problemas', 'Corrija os problemas apontados antes de testar.', 'draft_invalid', [], ['problems' => $problems]);
        }
        $this->refreshAll($draft->catalog_id, $user->id);
        $max = (int) config('bpm.drafts.test_max_running', 3);
        $running = DraftTest::where('catalog_id', $draft->catalog_id)->where('user_id', $user->id)->whereNotIn('status', DraftTest::FINAL)->count();
        if ($running >= $max) {
            throw ApiProblem::conflict("Você já tem $max testes em andamento deste fluxo. Encerre um deles para começar outro.", 'test_limit', ['max' => $max]);
        }

        $hash = $this->contentHash($draft);
        [$test, $command] = DB::transaction(function () use ($draft, $user, $hash) {
            $snapshot = ProcessDefinitionVersion::where('test_of_version_id', $draft->id)->where('status', ProcessDefinitionVersion::STATUS_TEST)
                ->where('hash', $hash)->latest('created_at')->first();
            $reused = $snapshot !== null;
            $command = null;
            if (! $snapshot) {
                $snapshot = ProcessDefinitionVersion::create([
                    'catalog_id' => $draft->catalog_id, 'version' => $draft->version, 'status' => ProcessDefinitionVersion::STATUS_TEST,
                    'test_of_version_id' => $draft->id, 'settings' => $draft->settings ?? [], 'hash' => $hash,
                    'created_by' => $user->id, 'updated_by' => $user->id,
                ]);
                $this->versions->copyContents($draft, $snapshot, 'published');
                $snapshot->forceFill(['bpmn_xml' => $this->generator->generate(FlowGraph::load($snapshot->fresh()), test: true)])->save();
                $catalog = $draft->catalog;
                $command = EngineCommand::create([
                    'command' => EngineCommand::DEPLOY,
                    'idempotency_key' => 'deploy:'.$snapshot->id,
                    'definition_version_id' => $snapshot->id,
                    'payload' => [
                        'deploymentName' => substr("{$catalog->key}:teste:v{$draft->version}:".substr($hash, 0, 12), 0, 120),
                        'fileName' => $catalog->key.BpmnGenerator::TEST_SUFFIX.'.bpmn20.xml',
                    ],
                    'state' => EngineCommand::PENDING,
                    'correlation_id' => Correlation::id(),
                    'available_at' => now(),
                ]);
            }
            $test = DraftTest::create([
                'catalog_id' => $draft->catalog_id, 'draft_version_id' => $draft->id, 'snapshot_version_id' => $snapshot->id,
                'user_id' => $user->id, 'status' => $snapshot->engine_definition_id ? DraftTest::READY : DraftTest::PREPARING,
                'draft_hash' => $hash, 'reused_deployment' => $reused,
                'expires_at' => now()->addDays((int) config('bpm.drafts.test_retention_days', 14)),
            ]);
            AuditLogger::record('draft.test.started', 'draft_test', $test->id, ['version' => $draft->version, 'reused' => $reused], null, $user,
                context: ['flow_key' => $draft->catalog->key ?? null, 'object_name' => $draft->catalog->name ?? null, 'definition_version' => $draft->version]);

            return [$test, $command];
        });
        if ($command) {
            $this->dispatcher->dispatch($command);
        }

        return $this->refresh($test->fresh());
    }

    /** @param array<string,mixed> $data */
    public function start(DraftTest $test, User $user, array $data): DraftTest
    {
        $test = $this->refresh($test);
        $this->assertNotStopped($test);
        if ($test->status !== DraftTest::READY) {
            throw ApiProblem::conflict('O teste ainda não está pronto para abrir. Aguarde a preparação.', 'test_not_ready');
        }
        $snapshot = ProcessDefinitionVersion::findOrFail($test->snapshot_version_id);
        $instance = $this->instances->open($user, $test->catalog, $snapshot, $data, test: true);
        $test->update(['process_instance_id' => $instance->id, 'status' => DraftTest::PROCESSING, 'started_at' => now()]);
        // o registro de tudo o que o testador fez, em ordem, é o que "Guardar como cenário" (M04) repete depois
        $this->addSimulation($test, ['kind' => 'started', 'data' => $data]);

        return $this->refresh($test->fresh());
    }

    /** @param array<string,mixed> $data */
    public function complete(DraftTest $test, User $user, string $taskId, array $data, ?int $rowVersion): DraftTest
    {
        $test = $this->refresh($test);
        $this->assertNotStopped($test);
        $task = TaskProjection::whereKey($taskId)->where('process_instance_id', $test->process_instance_id)->first()
            ?? throw ApiProblem::notFound('Etapa não encontrada neste teste.');
        $this->tasks->complete($user, $task, $data, $rowVersion, asTester: true);
        $this->addSimulation($test, ['kind' => 'task_completed', 'stageKey' => $task->stage_key, 'stageName' => $task->name, 'data' => $data]);

        return $this->refresh($test->fresh());
    }

    /** Encerra no motor (DELETE da instância pela REST, nunca DML) e marca o teste como encerrado. */
    public function stop(DraftTest $test, ?User $by, string $reason = 'stopped_by_tester'): DraftTest
    {
        $test = $this->refresh($test);
        if ($test->isFinal()) {
            return $test;
        }
        $instance = $test->process_instance_id ? ProcessInstance::find($test->process_instance_id) : null;
        if ($instance?->engine_process_instance_id) {
            $this->engine->deleteProcessInstance($instance->engine_process_instance_id, 'Teste de rascunho encerrado');
        }
        DB::transaction(function () use ($test, $instance, $by, $reason) {
            if ($instance && ! in_array($instance->status, [ProcessInstance::COMPLETED, ProcessInstance::CANCELLED], true)) {
                $instance->update(['status' => ProcessInstance::CANCELLED, 'ended_at' => now('UTC')]);
                TaskProjection::where('process_instance_id', $instance->id)->whereIn('status', TaskProjection::ACTIVE)->update(['status' => TaskProjection::CANCELLED]);
            }
            $test->update(['status' => DraftTest::STOPPED, 'ended_at' => now(), 'error' => ['code' => $reason]]);
            AuditLogger::record('draft.test.stopped', 'draft_test', $test->id, ['reason' => $reason], null, $by);
        });

        return $test->fresh();
    }

    public function delete(DraftTest $test, ?User $by): void
    {
        $this->stop($test, $by, 'deleted');
        DB::transaction(function () use ($test, $by) {
            $instanceId = $test->process_instance_id;
            $snapshotId = $test->snapshot_version_id;
            $test->delete();
            if ($instanceId) {
                $this->purgeInstance($instanceId);
            }
            AuditLogger::record('draft.test.deleted', 'draft_test', $test->id, [], null, $by);
            $this->purgeSnapshotIfUnused($snapshotId);
        });
    }

    /** Apaga a solicitação de teste e o que depende dela no BPM (o motor já foi encerrado). */
    public function purgeInstance(string $instanceId): void
    {
        // auditoria é append-only e fica; anexos perdem o vínculo e a limpeza de órfãos (bpm:cleanup-orphans) os remove
        TenantDB::table('attachment')->where('process_instance_id', $instanceId)->update(['process_instance_id' => null, 'task_projection_id' => null]);
        foreach (['engine_command_outbox', 'notification_outbox', 'supplier_action', 'form_submission'] as $table) {
            TenantDB::table($table)->where('process_instance_id', $instanceId)->delete();
        }
        TaskProjection::where('process_instance_id', $instanceId)->delete();
        ProcessInstance::whereKey($instanceId)->delete();
    }

    /** Retrato sem testes apontando para ele: some, com a implantação de teste no motor. */
    public function purgeSnapshotIfUnused(string $snapshotId): void
    {
        if (DraftTest::where('snapshot_version_id', $snapshotId)->exists() || ProcessInstance::where('definition_version_id', $snapshotId)->exists()) {
            return;
        }
        $deployment = ProcessDefinitionVersion::whereKey($snapshotId)->where('status', ProcessDefinitionVersion::STATUS_TEST)->value('engine_deployment_id');
        if ($deployment) {
            try {
                $this->engine->deleteDeployment((string) $deployment);
            } catch (Throwable $e) {
                report($e); // implantação de teste órfã no motor não afeta nada; a próxima limpeza não a encontra mais
            }
        }
        TenantDB::table('engine_command_outbox')->where('definition_version_id', $snapshotId)->delete();
        ProcessDefinitionVersion::whereKey($snapshotId)->where('status', ProcessDefinitionVersion::STATUS_TEST)->delete();
    }

    /** Recalcula o estado a partir da implantação, da solicitação e das etapas. */
    public function refresh(DraftTest $test): DraftTest
    {
        if ($test->isFinal()) {
            return $test;
        }
        $status = $test->status;
        $error = null;
        $instance = $test->process_instance_id ? ProcessInstance::find($test->process_instance_id) : null;
        if (! $instance) {
            $snapshot = ProcessDefinitionVersion::find($test->snapshot_version_id);
            $deploy = EngineCommand::where('definition_version_id', $test->snapshot_version_id)->where('command', EngineCommand::DEPLOY)->latest('created_at')->first();
            if ($snapshot?->engine_definition_id) {
                $status = DraftTest::READY;
            } elseif ($deploy && $deploy->state === EngineCommand::FAILED) {
                $status = DraftTest::FAILED;
                $error = ['code' => 'engine_unavailable', 'message' => 'O motor não respondeu; o rascunho continua salvo.', 'stageKey' => null];
            } else {
                $status = DraftTest::PREPARING;
            }
        } else {
            $open = TaskProjection::where('process_instance_id', $instance->id)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->exists();
            $status = match ($instance->status) {
                ProcessInstance::COMPLETED => DraftTest::COMPLETED,
                ProcessInstance::CANCELLED => DraftTest::STOPPED,
                ProcessInstance::ERROR => DraftTest::FAILED,
                ProcessInstance::RUNNING => $open ? DraftTest::RUNNING : $this->waitingState($instance),
                default => DraftTest::PROCESSING,
            };
            if ($status === DraftTest::FAILED) {
                $last = TaskProjection::with('stage')->where('process_instance_id', $instance->id)->where('status', TaskProjection::COMPLETED)->latest('completed_at')->first();
                $error = $last
                    ? ['code' => 'routing_error', 'message' => 'O teste parou depois da etapa "'.$last->name.'". Confira os caminhos e as condições dela.', 'stageKey' => $last->stage?->stage_key]
                    : ['code' => 'routing_error', 'message' => 'O motor interrompeu o teste. Confira os caminhos e as condições depois da última etapa concluída.', 'stageKey' => null];
            }
        }
        if ($status !== $test->status) {
            $final = in_array($status, DraftTest::FINAL, true);
            $test->update(['status' => $status, 'error' => $error ?? $test->error, 'ended_at' => $final ? ($instance === null ? now() : ($instance->ended_at ?? now())) : null]);
            if ($status === DraftTest::COMPLETED) {
                AuditLogger::record('draft.test.completed', 'draft_test', $test->id, ['result' => $instance->result]);
            }
        }

        return $test;
    }

    /** Atualiza os testes de uma pessoa num fluxo (para o limite contar só os que ainda estão em andamento). */
    public function refreshAll(string $catalogId, string $userId): void
    {
        foreach (DraftTest::where('catalog_id', $catalogId)->where('user_id', $userId)->whereNotIn('status', DraftTest::FINAL)->get() as $t) {
            try {
                $this->refresh($t);
            } catch (Throwable) {
                // um teste com problema não impede começar outro
            }
        }
    }

    /** Sem etapa humana aberta: parado numa integração, numa espera, ou o motor ainda está andando. */
    private function waitingState(ProcessInstance $instance): string
    {
        if (! $instance->engine_process_instance_id) {
            return DraftTest::PROCESSING;
        }
        try {
            if ($this->jobsOf($instance) !== []) {
                return DraftTest::PAUSED_AX;
            }
            if ($this->engine->timerJobs($instance->engine_process_instance_id) !== []) {
                return DraftTest::WAITING_TIMER;
            }
        } catch (Throwable) {
            // motor fora: segue em processing até responder
        }

        return DraftTest::PROCESSING;
    }

    /** @return list<array<string,mixed>> jobs de integração de teste desta solicitação */
    private function jobsOf(ProcessInstance $instance): array
    {
        return array_values(array_filter($this->engine->externalJobs(BpmnGenerator::TEST_TOPIC), fn ($j) => ($j['processInstanceId'] ?? null) === $instance->engine_process_instance_id));
    }

    /** Tipos de falha que o testador pode simular. */
    public const FAILURE_TYPES = [
        ['type' => 'timeout', 'label' => 'Tempo esgotado', 'defaultMessage' => 'O ERP não respondeu no tempo limite.'],
        ['type' => 'ax_error', 'label' => 'Erro do ERP', 'defaultMessage' => 'O ERP recusou a operação.'],
        ['type' => 'unavailable', 'label' => 'ERP fora do ar', 'defaultMessage' => 'Não foi possível falar com o ERP.'],
    ];

    /**
     * O que só o motor sabe agora: integrações esperando resposta simulada e a espera em andamento.
     *
     * @return array{pendingIntegrations: list<array<string,mixed>>, waitingTimer: array<string,mixed>|null}
     */
    public function live(DraftTest $test): array
    {
        $out = ['pendingIntegrations' => [], 'waitingTimer' => null];
        $instance = $test->process_instance_id ? ProcessInstance::find($test->process_instance_id) : null;
        if (! $instance?->engine_process_instance_id || $test->isFinal()) {
            return $out;
        }
        try {
            $graph = FlowGraph::load(ProcessDefinitionVersion::findOrFail($instance->definition_version_id));
            $labels = array_map(fn ($f) => $f['label'], $graph->fieldIndex());
            foreach ($this->jobsOf($instance) as $job) {
                $stage = collect($graph->stages)->firstWhere('element_id', $job['elementId'] ?? '');
                $opKey = (string) ($stage?->configValue('operation') ?? '');
                $op = StageCatalog::serviceOperations()[$opKey] ?? null;
                if (! $stage || ! $op) {
                    continue;
                }
                $input = array_intersect_key($instance->data ?? [], array_flip($op['inputs']));
                $defaults = $this->mockDefaults($op['axOperation'], $input, (string) $job['id']);
                $failure = collect((array) $test->simulations)->where('jobId', $job['id'])->where('kind', 'ax_failed')->last();
                $out['pendingIntegrations'][] = [
                    'jobId' => (string) $job['id'], 'stageKey' => $stage->stage_key, 'stageName' => $stage->name,
                    'operation' => ['key' => $opKey, 'label' => $op['label'], 'axOperation' => $op['axOperation']],
                    'input' => array_map(fn ($k) => ['key' => $k, 'label' => $labels[$k] ?? $k, 'value' => $input[$k] ?? null], $op['inputs']),
                    'outputs' => array_map(fn ($k) => ['key' => $k, 'label' => $labels[$k] ?? $k, 'type' => self::typeOf($defaults[$k] ?? ''), 'default' => $defaults[$k] ?? ''], $op['outputs']),
                    'lastFailure' => $failure ? ['type' => $failure['type'], 'message' => $failure['message'], 'at' => $failure['at']] : null,
                ];
            }
            if ($out['pendingIntegrations'] === [] && ($timer = $this->engine->timerJobs($instance->engine_process_instance_id)[0] ?? null)) {
                $stage = collect($graph->stages)->firstWhere('element_id', $timer['elementId'] ?? '');
                $out['waitingTimer'] = ['stageKey' => $stage?->stage_key, 'stageName' => $stage?->name, 'dueAt' => $timer['dueDate'] ?? null];
            }
        } catch (Throwable) {
            // motor fora: a tela segue mostrando o resto
        }

        return $out;
    }

    /** Continua a integração com a resposta simulada (o AX não é chamado). */
    public function resolveIntegration(DraftTest $test, User $user, string $jobId, array $outputs): DraftTest
    {
        $test = $this->refresh($test);
        $this->assertNotStopped($test);
        $pending = collect($this->live($test)['pendingIntegrations'])->firstWhere('jobId', $jobId) ?? throw ApiProblem::notFound('Integração não encontrada neste teste.');
        $values = [];
        foreach ($pending['outputs'] as $o) {
            $values[$o['key']] = array_key_exists($o['key'], $outputs) ? $outputs[$o['key']] : $o['default'];
        }
        $workerId = 'draft-test:'.$test->id;
        $acquired = $this->engine->acquireJobs(BpmnGenerator::TEST_TOPIC, 50, 'PT10S', $workerId);
        if (! collect($acquired)->contains(fn ($j) => (string) $j['id'] === $jobId)) {
            throw ApiProblem::conflict('Outro teste está respondendo uma integração agora. Tente de novo em instantes.', 'integration_busy');
        }
        $instance = ProcessInstance::findOrFail($test->process_instance_id);
        $decisions = [];
        DB::transaction(function () use ($instance, $values, $test, $pending, $user, &$decisions) {
            $locked = ProcessInstance::whereKey($instance->id)->lockForUpdate()->first();
            $locked->update(['data' => array_merge($locked->data ?? [], $values)]);
            $decisions = app(DecisionRuntime::class)->gatewayVariables($locked) + app(ApprovalRounds::class)->variablesFor($locked); // N13, N11
            $this->addSimulation($test, ['kind' => 'ax_resolved', 'jobId' => $pending['jobId'], 'stageKey' => $pending['stageKey'], 'stageName' => $pending['stageName'], 'outputs' => array_keys($values), 'values' => $values]);
            AuditLogger::record('integration.completed', 'process_instance', $instance->id, ['operation' => $pending['operation']['key'], 'outputs' => array_keys($values), 'simulated' => true], $instance->id, $user);
        });
        $this->engine->completeJob($jobId, $workerId, $values + $decisions);
        $this->resync($instance);

        return $this->refresh($test->fresh());
    }

    /** Simula falha: como na vida real, a solicitação fica parada na etapa (o BPMN não tem caminho de erro). */
    public function failIntegration(DraftTest $test, User $user, string $jobId, string $type, ?string $message): DraftTest
    {
        $test = $this->refresh($test);
        $this->assertNotStopped($test);
        $pending = collect($this->live($test)['pendingIntegrations'])->firstWhere('jobId', $jobId) ?? throw ApiProblem::notFound('Integração não encontrada neste teste.');
        $default = collect(self::FAILURE_TYPES)->firstWhere('type', $type)['defaultMessage'] ?? 'Falha simulada.';
        $this->addSimulation($test, ['kind' => 'ax_failed', 'jobId' => $jobId, 'stageKey' => $pending['stageKey'], 'stageName' => $pending['stageName'],
            'type' => $type, 'message' => mb_substr(trim((string) $message) ?: $default, 0, 500)]);
        AuditLogger::record('integration.failed', 'process_instance', $test->process_instance_id, ['operation' => $pending['operation']['key'], 'reason' => $type, 'simulated' => true], $test->process_instance_id, $user);

        return $this->refresh($test->fresh());
    }

    /** "Avançar o tempo": o motor dispara agora o timer da etapa de espera. */
    public function advanceTimer(DraftTest $test, User $user): DraftTest
    {
        $test = $this->refresh($test);
        $this->assertNotStopped($test);
        $instance = $test->process_instance_id ? ProcessInstance::find($test->process_instance_id) : null;
        $timer = $instance?->engine_process_instance_id ? ($this->engine->timerJobs($instance->engine_process_instance_id)[0] ?? null) : null;
        if (! $timer) {
            throw ApiProblem::conflict('Este teste não está numa etapa de espera.', 'no_timer');
        }
        $waiting = $this->live($test)['waitingTimer'];
        $this->engine->fireTimer((string) $timer['id'], (string) $instance->engine_process_instance_id);
        $this->addSimulation($test, ['kind' => 'timer_advanced', 'stageKey' => $waiting['stageKey'] ?? null, 'stageName' => $waiting['stageName'] ?? null]);
        $this->resync($instance);

        return $this->refresh($test->fresh());
    }

    /** @param array<string,mixed> $entry */
    private function addSimulation(DraftTest $test, array $entry): void
    {
        $test->update(['simulations' => [...(array) $test->simulations, $entry + ['at' => now()->toIso8601String()]]]);
    }

    /** O motor segue sozinho depois da resposta; projeta já e de novo em instantes (como o worker real). */
    private function resync(ProcessInstance $instance): void
    {
        $instance->forceFill(['synced_at' => null])->saveQuietly();
        try {
            app(ProjectionSync::class)->syncInstance($instance->fresh());
        } catch (Throwable) {
            // o reconciliador corrige
        }
        SyncInstanceProjection::dispatch($instance->id)->onQueue('engine')->delay(now()->addSeconds(3));
    }

    /** @param array<string,mixed> $input */
    private function mockDefaults(string $axOperation, array $input, string $jobId): array
    {
        try {
            $package = IntegrationPackages::owning($axOperation);

            return $package ? $package->transportFor($axOperation)->execute($axOperation, $input, 'draft-test-preview:'.$jobId) : [];
        } catch (Throwable) {
            return [];
        }
    }

    private static function typeOf(mixed $value): string
    {
        return match (true) {
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            default => 'string',
        };
    }

    /** Por que o teste terminou, como o usuário lê (null = terminou normalmente). */
    public const STOP_REASONS = [
        'draft_published' => 'Este teste foi encerrado porque o rascunho foi publicado.',
        'draft_discarded' => 'Este teste foi encerrado porque o rascunho foi descartado.',
        'expired' => 'Este teste foi removido por ter passado de %d dias.',
    ];

    public static function stopMessage(DraftTest $test): string
    {
        $reason = (string) ($test->error['code'] ?? '');
        $message = self::STOP_REASONS[$reason] ?? 'Este teste já terminou. Comece um novo teste.';

        return sprintf($message, (int) config('bpm.drafts.test_retention_days', 14));
    }

    private function assertNotStopped(DraftTest $test): void
    {
        if (in_array($test->status, [DraftTest::STOPPED, DraftTest::COMPLETED, DraftTest::FAILED], true)) {
            throw ApiProblem::conflict(self::stopMessage($test), 'test_stopped');
        }
    }

    /** Publicar o rascunho encerra os testes em andamento dele (ficam legíveis até expirar). */
    public function stopForDraft(ProcessDefinitionVersion $draft, ?User $by, string $reason): int
    {
        $n = 0;
        foreach (DraftTest::where('draft_version_id', $draft->id)->whereNotIn('status', DraftTest::FINAL)->get() as $test) {
            try {
                $this->stop($test, $by, $reason);
                $n++;
            } catch (Throwable $e) {
                // motor fora: a limpeza agendada encerra depois
                report($e);
            }
        }

        return $n;
    }

    /**
     * Retenção (BPM_DRAFT_TEST_RETENTION_DAYS): o teste vencido é encerrado e a solicitação de teste apagada; fica só
     * o registro do teste ("removido por ter passado de N dias") por mais 30 dias. Depois some, com a cópia e a
     * implantação de teste no motor.
     *
     * @return array{expired:int, removed:int}
     */
    public function cleanup(): array
    {
        $expired = 0;
        foreach (DraftTest::where('expires_at', '<', now())->where(fn ($q) => $q->whereNull('error')->orWhere('error', 'not like', '%"expired"%'))->get() as $test) {
            try {
                $this->stop($test, null, 'expired');
                $instanceId = $test->fresh()->process_instance_id;
                DB::transaction(function () use ($test, $instanceId) {
                    $test->update(['status' => DraftTest::STOPPED, 'error' => ['code' => 'expired'], 'simulations' => null, 'process_instance_id' => null]);
                    if ($instanceId) {
                        $this->purgeInstance($instanceId);
                    }
                });
                $expired++;
            } catch (Throwable $e) {
                report($e);
            }
        }
        $removed = 0;
        foreach (DraftTest::where('expires_at', '<', now()->subDays(30))->get() as $test) {
            $snapshotId = $test->snapshot_version_id;
            $test->delete();
            $this->purgeSnapshotIfUnused($snapshotId);
            $removed++;
        }

        return ['expired' => $expired, 'removed' => $removed];
    }
}
