<?php

namespace App\Tour;

use App\Engine\EngineCommandDispatcher;
use App\Engine\FlowableRestClient;
use App\Flow\BpmnGenerator;
use App\Flow\DraftTestService;
use App\Flow\FlowBlueprint;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Models\BpmGroup;
use App\Models\DraftTest;
use App\Models\EngineCommand;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\TourProgress;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Correlation;
use App\Tenancy\TenantDB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Exemplo isolado do tour (ADR-0031): um fluxo oculto por pessoa, v1 já publicada com o BPMN de teste ({chave}__teste: o tópico de
 * integração de teste não é consumido por nenhum worker, e o AX nunca é chamado). Fora de listas, contadores e relatórios.
 */
class TourExampleService
{
    public function __construct(
        private readonly FlowValidator $validator,
        private readonly BpmnGenerator $generator,
        private readonly EngineCommandDispatcher $dispatcher,
        private readonly FlowableRestClient $engine,
        private readonly DraftTestService $tests,
    ) {}

    public static function keyFor(User $user): string
    {
        return 'tour_'.substr(hash('sha256', $user->id), 0, 10); // o início de um UUIDv7 é a hora: pessoas criadas juntas repetiriam
    }

    public function catalogFor(User $user): ?ProcessCatalog
    {
        return ProcessCatalog::where('tour_owner_id', $user->id)->first();
    }

    /** Cria o exemplo da pessoa (idempotente). A v1 é publicada na hora; a implantação no motor termina em segundo plano. */
    public function create(User $user): ProcessCatalog
    {
        if ($existing = $this->catalogFor($user)) {
            return $existing;
        }
        [$request, $review] = $this->groups();
        $catalog = FlowBlueprint::create(HomologacaoExemplo::spec(self::keyFor($user), $request, $review), $user, false);
        $catalog->forceFill(['tour_owner_id' => $user->id])->save();
        $this->publish($catalog->latestVersion(), $user);
        TourProgress::updateOrCreate(['user_id' => $user->id], ['example_used_at' => now()]);
        AuditLogger::record('tour.example_created', 'process_catalog', $catalog->id, ['key' => $catalog->key], null, $user, context: ['object_name' => $catalog->name, 'flow_key' => $catalog->key]);

        return $catalog->fresh();
    }

    /** @return array{0:string,1:string} grupo da solicitação e grupo da avaliação (Qualidade quando existe) */
    private function groups(): array
    {
        $keys = BpmGroup::orderBy('key')->pluck('key')->all();
        if ($keys === []) {
            throw ApiProblem::conflict('O exemplo do tour precisa de ao menos um grupo cadastrado na organização.', 'tour_no_groups');
        }
        $request = in_array('SUP', $keys, true) ? 'SUP' : $keys[0];
        $review = in_array('QUALIDADE', $keys, true) ? 'QUALIDADE' : (collect($keys)->first(fn ($k) => $k !== $request) ?? $request);

        return [$request, $review];
    }

    /** Publica a v1 do exemplo (mesmo caminho do PublishService, com o BPMN de teste e sem a segregação de publicador). */
    private function publish(ProcessDefinitionVersion $version, User $user): void
    {
        $graph = FlowGraph::load($version);
        $problems = $this->validator->validate($graph);
        if (FlowValidator::hasErrors($problems)) {
            throw ApiProblem::conflict('O modelo do exemplo do tour não passou na validação.', 'tour_example_invalid');
        }
        $xml = $this->generator->generate($graph, test: true);
        $forms = [];
        foreach ($graph->ordered() as $stage) {
            if ($stage->form) {
                $forms[$stage->form->form_key] = $stage->form->hash ?? '';
            }
        }
        ksort($forms);
        $hash = hash('sha256', $xml.json_encode($forms));
        $catalog = $version->catalog;
        $command = DB::transaction(function () use ($version, $user, $xml, $hash, $problems, $catalog) {
            $version->forms()->update(['status' => 'published']);
            $version->forceFill([
                'status' => ProcessDefinitionVersion::STATUS_PUBLISHED, 'bpmn_xml' => $xml, 'hash' => $hash,
                'validation_result' => ['problems' => $problems, 'at' => now('UTC')->toIso8601String()],
                'published_by' => $user->id, 'published_at' => now('UTC'),
            ])->save();
            $catalog->update(['current_published_version_id' => $version->id]);

            return EngineCommand::create([
                'command' => EngineCommand::DEPLOY, 'idempotency_key' => 'deploy:'.$version->id, 'definition_version_id' => $version->id,
                'payload' => [
                    'deploymentName' => substr("{$catalog->key}:tour:v{$version->version}:".substr($hash, 0, 12), 0, 120),
                    'fileName' => $catalog->key.BpmnGenerator::TEST_SUFFIX.'.bpmn20.xml',
                ],
                'state' => EngineCommand::PENDING, 'correlation_id' => Correlation::id(), 'available_at' => now(),
            ]);
        });
        $this->dispatcher->dispatch($command);
    }

    /** O exemplo está implantado no motor e aceita solicitações. */
    public function isReady(ProcessCatalog $catalog): bool
    {
        return (bool) $catalog->publishedVersion?->isDeployed();
    }

    /**
     * Apaga o fluxo do exemplo e as solicitações dele (a auditoria, append-only, fica). O motor é tocado só pela REST.
     *
     * @param  bool  $clearUsage  true zera a marca de uso (a pessoa volta a "sem exemplo"); false deixa o estado "apagado"
     */
    public function remove(User $owner, string $reason, bool $clearUsage = false): bool
    {
        $catalog = $this->catalogFor($owner);
        if (! $catalog) {
            return false;
        }
        foreach (DraftTest::where('catalog_id', $catalog->id)->get() as $test) {
            $this->tests->delete($test, $owner);
        }
        $versionIds = ProcessDefinitionVersion::where('catalog_id', $catalog->id)->pluck('id')->all();
        $instances = ProcessInstance::whereIn('definition_version_id', $versionIds)->orWhere('catalog_id', $catalog->id)->get();
        foreach ($instances as $instance) {
            if ($instance->engine_process_instance_id) {
                try {
                    $this->engine->deleteProcessInstance($instance->engine_process_instance_id, 'Exemplo do tour removido');
                } catch (Throwable $e) {
                    report($e); // o motor pode já não ter a instância; a limpeza do banco segue
                }
            }
        }
        $deployments = ProcessDefinitionVersion::where('catalog_id', $catalog->id)->whereNotNull('engine_deployment_id')->pluck('engine_deployment_id')->unique();
        foreach ($deployments as $deployment) {
            try {
                $this->engine->deleteDeployment((string) $deployment);
            } catch (Throwable $e) {
                report($e);
            }
        }
        DB::transaction(function () use ($catalog, $owner, $instances, $versionIds, $reason, $clearUsage) {
            foreach ($instances as $instance) {
                $this->tests->purgeInstance($instance->id);
            }
            TenantDB::table('engine_command_outbox')->whereIn('definition_version_id', $versionIds)->delete();
            TenantDB::table('sequence_counter')->where('sequence_key', 'test:'.$catalog->key)->delete(); // o exemplo recriado volta a HF-T0001
            AuditLogger::record('tour.example_removed', 'process_catalog', $catalog->id, ['key' => $catalog->key, 'reason' => $reason, 'requests' => $instances->count()], null, $owner,
                context: ['object_name' => $catalog->name, 'flow_key' => $catalog->key]);
            ProcessCatalog::whereKey($catalog->id)->update(['current_published_version_id' => null]);
            ProcessCatalog::whereKey($catalog->id)->delete(); // versões, etapas, rotas e formulários em cascata
            if ($clearUsage) {
                TourProgress::where('user_id', $owner->id)->update(['example_used_at' => null]);
            }
        });

        return true;
    }

    /** Limpeza diária: exemplos sem uso há mais de bpm.tour.example_retention_days (e donos que não existem mais). */
    public function cleanup(): int
    {
        $cutoff = now()->subDays((int) config('bpm.tour.example_retention_days', 14));
        $n = 0;
        foreach (ProcessCatalog::whereNotNull('tour_owner_id')->get() as $catalog) {
            $owner = User::find($catalog->tour_owner_id);
            $used = TourProgress::where('user_id', $catalog->tour_owner_id)->value('example_used_at');
            if ($owner && $used && ! Carbon::parse($used)->lt($cutoff)) {
                continue;
            }
            if ($owner) {
                $n += (int) $this->remove($owner, 'expired');
            } else {
                $catalog->delete();
                $n++;
            }
        }

        return $n;
    }
}
