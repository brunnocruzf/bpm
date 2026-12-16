<?php

namespace App\Runtime;

use App\Approval\ApprovalRounds;
use App\Decision\DecisionRuntime;
use App\Engine\EngineCommandDispatcher;
use App\Flow\FlowGraph;
use App\Forms\SubmissionContext;
use App\Forms\SubmissionProcessor;
use App\Models\EngineCommand;
use App\Models\FormSubmission;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\StartDraft;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Correlation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Abertura de solicitação: grava instância (número sequencial/ano), submissão de abertura
 * validada, auditoria e comando START no outbox — tudo na mesma transação local.
 * A interface mostra "Processando" até o engine confirmar.
 */
class InstanceService
{
    public function __construct(
        private readonly SequenceService $sequences,
        private readonly SubmissionProcessor $processor,
        private readonly AttachmentService $attachments,
        private readonly EngineCommandDispatcher $dispatcher,
        private readonly AssignmentResolver $assignments,
    ) {}

    /** @param array<string,mixed> $data */
    public function start(User $user, string $flowKey, array $data, ?string $serviceFlowId = null): ProcessInstance
    {
        return DB::transaction(fn () => $this->startLocked($user, $flowKey, $data, $serviceFlowId));
    }

    /** @param array<string,mixed> $data */
    private function startLocked(User $user, string $flowKey, array $data, ?string $serviceFlowId = null): ProcessInstance
    {
        $catalog = ProcessCatalog::where('key', $flowKey)->lockForUpdate()->first() ?? throw ApiProblem::notFound('Fluxo não encontrado.');
        $catalog->assertVisibleTo($user); // exemplo do tour: só o dono
        $catalog->assertAcceptsRequests();
        $version = $catalog->publishedVersion;
        if ($serviceFlowId === null ? ! Access::canStart($user, $catalog) : ($catalog->id !== $serviceFlowId || $catalog->status !== 'active')) {
            throw ApiProblem::forbidden('Você não pode iniciar este fluxo.');
        }
        if (! $version) {
            throw ApiProblem::conflict('Este fluxo ainda não possui versão publicada.', 'not_published');
        }
        if (! $version->isDeployed()) {
            throw ApiProblem::conflict('A versão publicada ainda está sendo implantada no engine. Tente novamente em instantes.', 'deploy_pending');
        }

        // a solicitação do exemplo do tour sai como de teste: HF-T0001, fora de relatórios, contadores e busca (ADR-0031)
        $instance = $this->open($user, $catalog, $version, $data, test: $catalog->isTourExample());
        // enviada: o rascunho da abertura sai; anexos usados já foram para a solicitação e os outros voltam a ser órfãos (M08)
        StartDraft::where('user_id', $user->id)->where('catalog_id', $catalog->id)->delete();

        return $instance;
    }

    /**
     * Abre a solicitação numa versão implantada. Com `$test`, é a solicitação do "Testar rascunho": numeração própria
     * ({PREFIXO}-T0003, contínua, sem ano) e marcada is_test, fora das telas e relatórios reais.
     *
     * @param  array<string,mixed>  $data
     */
    public function open(User $user, ProcessCatalog $catalog, ProcessDefinitionVersion $version, array $data, bool $test = false): ProcessInstance
    {
        $graph = FlowGraph::load($version);
        $opening = $graph->openingStage();

        [$instance, $command] = DB::transaction(function () use ($user, $catalog, $version, $opening, $data, $test) {
            if ($test) {
                // ano fixo: a sequência de teste não reinicia a cada ano, então o número nunca se repete
                $seq = $this->sequences->next('test:'.$catalog->key, CarbonImmutable::create(2000));
                $number = sprintf('%s-T%04d', $catalog->instance_prefix, $seq['value']);
            } else {
                $seq = $this->sequences->next('instance:'.$catalog->key);
                $number = $this->sequences->format($catalog->instance_prefix, $seq['value'], $seq['year']);
            }

            $instance = ProcessInstance::create([
                'is_test' => $test,
                'catalog_id' => $catalog->id,
                'definition_version_id' => $version->id,
                'number' => $number,
                'sequence_year' => $seq['year'],
                'sequence_value' => $seq['value'],
                'requester_id' => $user->id,
                'requester_name' => $user->name,
                'requester_area' => $user->area,
                'status' => ProcessInstance::STARTING,
                'data' => [],
                'started_at' => now('UTC'),
                'due_at' => ! $test && isset($version->settings['targetDurationDays'])
                    ? CarbonImmutable::now('UTC')->addDays((int) $version->settings['targetDurationDays'])
                    : null,
            ]);
            InstanceSearch::indexInstance($instance); // M11

            $variables = [];
            if ($opening && $opening->form) {
                $ctx = new SubmissionContext(
                    user: $user,
                    instance: $instance,
                    contextData: [],
                    instanceInfo: ['number' => $number, 'requesterName' => $user->name, 'requesterArea' => $user->area, 'startedAt' => $instance->started_at->toIso8601String()],
                    resolveAttachment: $this->attachments->resolver($user, $instance),
                );
                $processed = $this->processor->process($opening->form->schema, $data, $ctx);
                $this->assignments->assertSubmission($version, $processed, $ctx);
                FormSubmission::create([
                    'process_instance_id' => $instance->id,
                    'stage_version_id' => $opening->id,
                    'form_schema_version_id' => $opening->form->id,
                    'form_schema_hash' => $opening->form->hash,
                    'payload' => $processed->data,
                    'metadata' => $processed->metadata,
                    'author_id' => $user->id,
                    'author_name' => $user->name,
                    'revision' => 1,
                    'created_at' => now('UTC'),
                ]);
                $instance->update(['data' => $processed->contextPatch()]);
                InstanceSearch::indexSubmission($instance, $opening->form->schema, $processed->data);
                $this->attachments->linkToInstance($instance, $processed->data);
                $variables = $processed->engineVariables() + app(DecisionRuntime::class)->gatewayVariables($instance) // N13
                    + app(ApprovalRounds::class)->variablesFor($instance); // N11
            }

            $event = AuditLogger::record('instance.created', 'process_instance', $instance->id, ['number' => $number, 'flow' => $catalog->key, 'version' => $version->version], $instance->id, context: ['object_name' => $catalog->name]);

            $command = EngineCommand::create([
                'causation_id' => $event->id,
                'command' => EngineCommand::START,
                'idempotency_key' => 'start:'.$instance->id,
                'process_instance_id' => $instance->id,
                'payload' => ['variables' => $variables],
                'state' => EngineCommand::PENDING,
                'correlation_id' => Correlation::id(),
                'available_at' => now(),
            ]);

            return [$instance, $command];
        });

        $this->dispatcher->dispatch($command);

        return $instance->fresh();
    }
}
