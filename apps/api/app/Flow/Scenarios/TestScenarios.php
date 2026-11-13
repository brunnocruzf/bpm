<?php

namespace App\Flow\Scenarios;

use App\Flow\DraftEditLocks;
use App\Flow\DraftTestService;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Flow\StageCatalog;
use App\Forms\FormioSchema;
use App\Jobs\AdvanceScenarioRuns;
use App\Models\DraftTest;
use App\Models\DraftTestScenario;
use App\Models\DraftTestScenarioRun as Run;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as Stage;
use App\Models\TaskProjection;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cenários de teste (M04): grava uma execução de "Testar rascunho" (respostas de cada etapa, respostas e falhas simuladas das
 * integrações, tempos avançados) e a repete sem interação contra o rascunho, comparando o caminho e o resultado.
 *
 * A reexecução é um teste de rascunho comum (isolado, e-mails só para quem roda) que o serviço conduz passo a passo e apaga
 * ao terminar: não cria solicitação real nem aparece em relatórios. O avanço acontece a cada consulta da tela e por um job
 * enfileirado, porque o motor responde de forma assíncrona.
 */
class TestScenarios
{
    private const STEP_KINDS = ['task_completed', 'ax_resolved', 'ax_failed', 'timer_advanced'];

    public function __construct(private readonly DraftTestService $tests) {}

    public static function max(): int
    {
        return max(1, (int) config('bpm.drafts.scenario_max', 30));
    }

    /** Quem guarda, apaga e reexecuta: quem pode editar o fluxo (a mesma regra de "Testar rascunho"). */
    public static function canManage(User $user): bool
    {
        return DraftEditLocks::canEdit($user);
    }

    // ---------- guardar ----------

    public function record(ProcessCatalog $catalog, DraftTest $test, string $name, ?string $replaceId, User $by): DraftTestScenario
    {
        $name = trim($name);
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            throw ApiProblem::validation(['name' => ['Dê ao cenário um nome de 3 a 120 caracteres.']]);
        }
        $replace = $replaceId ? DraftTestScenario::where('catalog_id', $catalog->id)->whereKey($replaceId)->first() ?? throw ApiProblem::notFound('Cenário não encontrado.') : null;
        if (DraftTestScenario::where('catalog_id', $catalog->id)->where('name', $name)->when($replace, fn ($q) => $q->where('id', '!=', $replace->id))->exists()) {
            throw ApiProblem::validation(['name' => ['Já existe um cenário com este nome neste fluxo.']]);
        }
        if (! $replace && DraftTestScenario::where('catalog_id', $catalog->id)->count() >= self::max()) {
            throw ApiProblem::conflict('Este fluxo já tem '.self::max().' cenários, que é o limite. Exclua um para guardar outro.', 'scenario_limit', ['max' => self::max()]);
        }
        $test = $this->tests->refresh($test);
        if (! in_array($test->status, [DraftTest::COMPLETED, DraftTest::PAUSED_AX, DraftTest::WAITING_TIMER, DraftTest::RUNNING], true)) {
            throw ApiProblem::conflict('Só dá para guardar como cenário um teste que já foi aberto e que ainda não foi encerrado. Abra o teste e tente de novo.', 'scenario_not_ready');
        }
        $log = (array) $test->simulations;
        $started = collect($log)->firstWhere('kind', 'started');
        if (! $started) {
            throw ApiProblem::conflict('Este teste foi feito antes de existirem os cenários. Rode o teste de novo e guarde o novo.', 'scenario_unsupported');
        }
        $graph = FlowGraph::load(ProcessDefinitionVersion::findOrFail($test->snapshot_version_id));
        $opening = $graph->openingStage() ?? throw ApiProblem::conflict('O fluxo não tem etapa de abertura.', 'scenario_unsupported');
        $steps = [];
        foreach ($log as $entry) {
            if (in_array($entry['kind'] ?? '', self::STEP_KINDS, true)) {
                $steps[] = $this->step($entry, $graph);
            }
        }
        $start = ['stageKey' => $opening->stage_key, 'data' => $this->withoutFiles((array) $started['data'], $opening)];
        $path = $this->pathOf($start, $steps, $graph);
        if ($current = $this->currentEntry($test, $graph, $path)) {
            $path[] = $current;
        }
        $instance = $test->process_instance_id ? ProcessInstance::find($test->process_instance_id) : null;
        $attrs = [
            'catalog_id' => $catalog->id, 'name' => $name, 'start' => $start, 'steps' => $steps,
            'expected' => ['path' => $path, 'result' => $test->status === DraftTest::COMPLETED ? $instance?->result : null, 'finalStatus' => $test->status],
            'source_version' => $test->draftVersion?->version, 'created_by' => $by->id, 'created_by_name' => $by->name,
        ];
        $scenario = DB::transaction(function () use ($replace, $attrs, $catalog, $by) {
            if ($replace) {
                $replace->update($attrs);
                $replace->runs()->delete(); // o resultado antigo era de outro conteúdo
                $scenario = $replace;
            } else {
                $scenario = DraftTestScenario::create($attrs);
            }
            AuditLogger::record('scenario.saved', 'draft_test_scenario', $scenario->id, ['steps' => count($attrs['steps']), 'replaced' => $replace !== null], null, $by,
                context: ['object_name' => $scenario->name, 'flow_key' => $catalog->key]);

            return $scenario;
        });

        return $scenario->fresh();
    }

    /** Passa a adotar o caminho e o resultado da última reexecução que falhou como o esperado ("Atualizar cenário com este caminho"). */
    public function accept(DraftTestScenario $scenario, User $by): DraftTestScenario
    {
        $run = $scenario->runs()->orderByDesc('created_at')->first();
        if (! $run || $run->status !== Run::FAILED || ! is_array($run->actual)) {
            throw ApiProblem::conflict('Não há uma execução que falhou para adotar. Reexecute o cenário.', 'nothing_to_accept');
        }
        $expected = $scenario->expected;
        $expected['path'] = $run->actual;
        $expected['result'] = $run->diff['actualResult'] ?? $expected['result'];
        $expected['finalStatus'] = $run->diff['actualStatus'] ?? $expected['finalStatus'];
        $scenario->update(['expected' => $expected]);
        $run->update(['status' => Run::PASSED, 'message' => null, 'diff' => ['state' => 'same'] + (array) $run->diff]);
        AuditLogger::record('scenario.saved', 'draft_test_scenario', $scenario->id, ['accepted_run' => $run->id], null, $by, context: ['object_name' => $scenario->name]);

        return $scenario->fresh();
    }

    public function delete(DraftTestScenario $scenario, User $by): void
    {
        $name = $scenario->name;
        $id = $scenario->id;
        $scenario->delete();
        AuditLogger::record('scenario.deleted', 'draft_test_scenario', $id, [], null, $by, context: ['object_name' => $name]);
    }

    /** @param array<string,mixed> $entry */
    private function step(array $entry, FlowGraph $graph): array
    {
        $key = (string) ($entry['stageKey'] ?? '');
        $base = ['stageKey' => $key, 'stageName' => $graph->byKey($key)->name ?? (string) ($entry['stageName'] ?? $key)];

        return $base + match ($entry['kind']) {
            'task_completed' => ['kind' => 'task', 'data' => $this->withoutFiles((array) ($entry['data'] ?? []), $graph->byKey($key))],
            'ax_resolved' => ['kind' => 'ax_resolved', 'outputs' => (array) ($entry['values'] ?? [])],
            'ax_failed' => ['kind' => 'ax_failed', 'type' => (string) ($entry['type'] ?? 'unavailable'), 'message' => (string) ($entry['message'] ?? '')],
            default => ['kind' => 'timer_advanced'],
        };
    }

    /** Anexos não viajam no cenário (o arquivo é do teste que o gerou): o campo sai da resposta guardada. */
    private function withoutFiles(array $data, ?Stage $stage): array
    {
        $components = (array) ($stage?->form?->schema['components'] ?? []);
        foreach (FormioSchema::dataComponents($components) as $c) {
            if (($c['type'] ?? '') === 'file') {
                unset($data[$c['key']]);
            }
        }

        return $data;
    }

    // ---------- caminho ----------

    /**
     * Caminho percorrido: a abertura e cada passo registrado, na ordem; passos seguidos da mesma integração ou espera contam uma vez.
     *
     * @param  array<string,mixed>  $start
     * @param  list<array<string,mixed>>  $steps
     * @return list<array{stageKey:string,name:string,kind:string}>
     */
    private function pathOf(array $start, array $steps, FlowGraph $graph): array
    {
        $path = [['stageKey' => $start['stageKey'], 'name' => $graph->byKey($start['stageKey'])->name ?? $start['stageKey'], 'kind' => 'task']];
        foreach ($steps as $s) {
            $kind = match ($s['kind']) {
                'task' => 'task', 'timer_advanced' => 'timer', default => 'integration',
            };
            $last = end($path);
            if ($kind !== 'task' && $last['stageKey'] === $s['stageKey'] && $last['kind'] === $kind) {
                continue;
            }
            $path[] = ['stageKey' => $s['stageKey'], 'name' => $s['stageName'], 'kind' => $kind];
        }

        return $path;
    }

    /**
     * Onde o teste está agora (o fim, a integração parada, a espera ou a próxima etapa humana), para fechar o caminho.
     *
     * @param  list<array<string,mixed>>  $path
     * @return array{stageKey:string,name:string,kind:string}|null
     */
    public function currentEntry(DraftTest $test, FlowGraph $graph, array $path): ?array
    {
        $entry = null;
        $instance = $test->process_instance_id ? ProcessInstance::find($test->process_instance_id) : null;
        switch ($test->status) {
            case DraftTest::COMPLETED:
                $key = $instance?->end_stage_key;
                $entry = $key ? ['stageKey' => $key, 'name' => $graph->byKey($key)->name ?? $key, 'kind' => 'end'] : null;
                break;
            case DraftTest::PAUSED_AX:
                $p = $this->tests->live($test)['pendingIntegrations'][0] ?? null;
                $entry = $p ? ['stageKey' => $p['stageKey'], 'name' => $p['stageName'], 'kind' => 'integration'] : null;
                break;
            case DraftTest::WAITING_TIMER:
                $w = $this->tests->live($test)['waitingTimer'];
                $entry = $w && $w['stageKey'] ? ['stageKey' => $w['stageKey'], 'name' => (string) $w['stageName'], 'kind' => 'timer'] : null;
                break;
            case DraftTest::RUNNING:
                $task = $instance ? TaskProjection::with('stage')->where('process_instance_id', $instance->id)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->orderBy('created_at')->first() : null;
                $key = $task?->stage?->stage_key;
                $entry = $key ? ['stageKey' => $key, 'name' => $task->name, 'kind' => 'task'] : null;
                break;
        }
        $last = $path ? end($path) : null;
        if ($entry && $last && $entry['kind'] !== 'task' && $entry['kind'] !== 'end' && $last['stageKey'] === $entry['stageKey'] && $last['kind'] === $entry['kind']) {
            return null;
        }

        return $entry;
    }

    // ---------- listar ----------

    /** O que cada cenário diz sobre o rascunho: a última reexecução contra ele. */
    public function lastRuns(string $catalogId, ?ProcessDefinitionVersion $draft): array
    {
        if (! $draft) {
            return [];
        }
        $runs = Run::whereHas('scenario', fn ($q) => $q->where('catalog_id', $catalogId))->where('draft_version_id', $draft->id)->orderBy('created_at')->get();

        return $runs->keyBy('scenario_id')->all();
    }

    // ---------- reexecutar ----------

    /**
     * Começa a reexecução dos cenários (todos ou os indicados) contra o rascunho. Cenário com etapa que deixou de existir
     * ou mudou de tipo vira "desatualizado" na hora; os demais entram na fila e rodam um de cada vez.
     *
     * @param  list<string>|null  $ids
     * @return Collection<int, Run>
     */
    public function start(ProcessCatalog $catalog, ProcessDefinitionVersion $draft, User $user, ?array $ids): Collection
    {
        if (! $draft->isDraft()) {
            throw ApiProblem::conflict('Só um rascunho pode ser testado. Para testar, crie uma nova versão.', 'version_not_draft');
        }
        $scenarios = DraftTestScenario::where('catalog_id', $catalog->id)->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('name')->get();
        if ($scenarios->isEmpty()) {
            throw ApiProblem::conflict('Não há cenários guardados para reexecutar.', 'no_scenarios');
        }
        $graph = FlowGraph::load($draft);
        $problems = app(FlowValidator::class)->validate($graph);
        if (FlowValidator::hasErrors($problems)) {
            throw new ApiProblem(422, 'Rascunho com problemas', 'Corrija os problemas apontados antes de testar.', 'draft_invalid', [], ['problems' => $problems]);
        }
        if (Run::whereIn('status', Run::ACTIVE)->where('user_id', $user->id)->whereHas('scenario', fn ($q) => $q->where('catalog_id', $catalog->id))->exists()) {
            throw ApiProblem::conflict('Já há cenários sendo reexecutados. Aguarde terminar.', 'scenarios_running');
        }
        $runs = new Collection;
        DB::transaction(function () use ($scenarios, $draft, $user, $graph, $runs, $catalog) {
            foreach ($scenarios as $scenario) {
                $scenario->runs()->where('draft_version_id', $draft->id)->delete(); // só a última reexecução importa
                $outdated = $this->outdatedReason($scenario, $graph);
                $runs->push(Run::create([
                    'scenario_id' => $scenario->id, 'draft_version_id' => $draft->id, 'user_id' => $user->id,
                    'status' => $outdated ? Run::OUTDATED : Run::QUEUED, 'message' => $outdated,
                    'ended_at' => $outdated ? now() : null,
                ]));
            }
            AuditLogger::record('scenario.run', 'process_definition_version', $draft->id, ['scenarios' => $scenarios->count(), 'version' => $draft->version], null, $user,
                context: ['object_name' => $catalog->name, 'flow_key' => $catalog->key]);
        });
        $this->advanceFor($catalog, $user);
        AdvanceScenarioRuns::dispatch($catalog->id, $user->id)->delay(now()->addSeconds(2));

        return Run::whereIn('id', $runs->pluck('id'))->get();
    }

    /** Texto do "desatualizado" (ou null): toda etapa do cenário precisa existir no rascunho, do mesmo tipo de antes. */
    private function outdatedReason(DraftTestScenario $scenario, FlowGraph $graph): ?string
    {
        $needs = [[$scenario->start['stageKey'], Stage::USER_TASK]];
        foreach ($scenario->steps as $s) {
            $needs[] = [$s['stageKey'], match ($s['kind']) {
                'task' => Stage::USER_TASK, 'timer_advanced' => Stage::TIMER, default => Stage::SERVICE_TASK,
            }];
        }
        $opening = $graph->openingStage();
        foreach ($needs as [$key, $type]) {
            $stage = $graph->byKey($key);
            if (! $stage || $stage->stage_type !== $type) {
                $name = collect($scenario->expected['path'] ?? [])->firstWhere('stageKey', $key)['name'] ?? $key;

                return 'A etapa “'.$name.'” deixou de existir ou mudou de tipo nesta versão do fluxo. Guarde o cenário de novo a partir de um teste atual.';
            }
        }
        if (! $opening || $opening->stage_key !== $scenario->start['stageKey']) {
            return 'A abertura do fluxo mudou desde que o cenário foi guardado. Guarde o cenário de novo a partir de um teste atual.';
        }

        return null;
    }

    /** Avança as reexecuções ativas de uma pessoa neste fluxo (uma de cada vez). */
    public function advanceFor(ProcessCatalog $catalog, User $user): void
    {
        $limit = 50;
        while ($limit-- > 0) {
            $run = Run::whereIn('status', Run::ACTIVE)->where('user_id', $user->id)->whereHas('scenario', fn ($q) => $q->where('catalog_id', $catalog->id))
                ->orderByRaw("case when status = 'running' then 0 else 1 end")->orderBy('created_at')->orderBy('id')->first();
            if (! $run) {
                return;
            }
            $run = $this->advance($run, $user);
            if ($run->isActive()) {
                return; // esperando o motor; a próxima consulta continua
            }
        }
    }

    public function hasActive(ProcessCatalog $catalog, User $user): bool
    {
        return Run::whereIn('status', Run::ACTIVE)->where('user_id', $user->id)->whereHas('scenario', fn ($q) => $q->where('catalog_id', $catalog->id))->exists();
    }

    private function advance(Run $run, User $user): Run
    {
        $scenario = $run->scenario;
        $draft = $run->draftVersion;
        if (! $draft || ! $draft->isDraft()) {
            return $this->finish($run, Run::ERROR, 'O rascunho foi publicado ou descartado durante a reexecução.', null);
        }
        $run->increment('ticks');
        if ($run->ticks > (int) config('bpm.drafts.scenario_max_ticks', 900) || ($run->started_at && $run->started_at->diffInMinutes(now()) > (int) config('bpm.drafts.scenario_timeout_minutes', 10))) {
            return $this->finish($run, Run::ERROR, 'O teste não terminou no tempo esperado. Confira o cenário e tente de novo.', $run->draft_test_id ? DraftTest::find($run->draft_test_id) : null);
        }
        try {
            if ($run->status === Run::QUEUED) {
                $test = $this->tests->create($draft, $user);
                $run->update(['status' => Run::RUNNING, 'draft_test_id' => $test->id, 'started_at' => now()]);
            }
            $test = DraftTest::find($run->draft_test_id);
            if (! $test) {
                return $this->finish($run, Run::ERROR, 'O teste da reexecução foi removido.', null);
            }
            $graph = FlowGraph::load($draft);

            return $this->drive($run->fresh(), $scenario, $test, $user, $graph);
        } catch (ApiProblem $e) {
            return $this->finish($run->fresh(), Run::ERROR, $e->detail ?? $e->getMessage(), DraftTest::find($run->draft_test_id));
        } catch (Throwable $e) {
            report($e);

            return $this->finish($run->fresh(), Run::ERROR, 'A reexecução parou por um erro inesperado. Tente de novo.', DraftTest::find($run->draft_test_id));
        }
    }

    private function drive(Run $run, DraftTestScenario $scenario, DraftTest $test, User $user, FlowGraph $graph): Run
    {
        $steps = (array) $scenario->steps;
        for ($guard = 0; $guard < 40; $guard++) {
            $test = $this->tests->refresh($test->fresh());
            $next = $steps[$run->cursor] ?? null;
            switch ($test->status) {
                case DraftTest::PREPARING:
                case DraftTest::PROCESSING:
                    return $run; // o motor ainda está andando
                case DraftTest::READY:
                    if ($run->started) {
                        return $run;
                    }
                    try {
                        $this->tests->start($test, $user, (array) $scenario->start['data']);
                    } catch (ApiProblem $e) {
                        return $this->finish($run, Run::FAILED, 'A abertura guardada no cenário não foi aceita: '.$this->why($e), $test, $graph);
                    }
                    $run->update(['started' => true]);
                    break;
                case DraftTest::RUNNING:
                    if (! $next) {
                        return $this->finish($run, null, null, $test, $graph);
                    }
                    if ($next['kind'] !== 'task') {
                        return $this->finish($run, null, null, $test, $graph);
                    }
                    $task = TaskProjection::with('stage')->where('process_instance_id', $test->process_instance_id)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])
                        ->get()->first(fn ($t) => $t->stage?->stage_key === $next['stageKey']);
                    if (! $task) {
                        return $this->finish($run, null, null, $test, $graph);
                    }
                    try {
                        $this->tests->complete($test, $user, $task->id, (array) $next['data'], $task->row_version);
                    } catch (ApiProblem $e) {
                        return $this->finish($run, Run::FAILED, 'A resposta guardada para a etapa “'.$next['stageName'].'” não foi aceita: '.$this->why($e), $test, $graph);
                    }
                    $run->update(['cursor' => $run->cursor + 1]);
                    break;
                case DraftTest::PAUSED_AX:
                    $pending = $this->tests->live($test)['pendingIntegrations'][0] ?? null;
                    if (! $next || ! $pending || ! in_array($next['kind'], ['ax_resolved', 'ax_failed'], true) || $pending['stageKey'] !== $next['stageKey']) {
                        return $this->finish($run, null, null, $test, $graph);
                    }
                    if ($next['kind'] === 'ax_resolved') {
                        $this->tests->resolveIntegration($test, $user, (string) $pending['jobId'], (array) $next['outputs']);
                    } else {
                        $this->tests->failIntegration($test, $user, (string) $pending['jobId'], (string) $next['type'], (string) $next['message']);
                    }
                    $run->update(['cursor' => $run->cursor + 1]);
                    if ($next['kind'] === 'ax_failed') {
                        // a falha deixa a solicitação parada na etapa; só o passo seguinte (ou o fim do cenário) a tira dali
                        if ($run->cursor >= count($steps)) {
                            return $this->finish($run, null, null, $test->fresh(), $graph);
                        }
                    }
                    break;
                case DraftTest::WAITING_TIMER:
                    $waiting = $this->tests->live($test)['waitingTimer'];
                    if (! $next || $next['kind'] !== 'timer_advanced' || ($waiting['stageKey'] ?? null) !== $next['stageKey']) {
                        return $this->finish($run, null, null, $test, $graph);
                    }
                    $this->tests->advanceTimer($test, $user);
                    $run->update(['cursor' => $run->cursor + 1]);
                    break;
                case DraftTest::COMPLETED:
                    return $this->finish($run, null, null, $test, $graph);
                case DraftTest::FAILED:
                    return $this->finish($run, null, null, $test, $graph);
                default: // stopped
                    return $this->finish($run, Run::ERROR, 'O teste da reexecução foi encerrado antes de terminar.', $test, $graph);
            }
        }

        return $run;
    }

    private function why(ApiProblem $e): string
    {
        $errors = array_map(fn ($m) => implode(' ', (array) $m), $e->errors);

        return $errors ? implode(' ', $errors) : ($e->detail ?? $e->getMessage());
    }

    /**
     * Fecha a reexecução. Sem status explícito, compara o caminho e o resultado com o esperado: passou ou falhou.
     * O teste de rascunho da reexecução é apagado (nada fica em solicitações, relatórios ou catálogo).
     */
    private function finish(Run $run, ?string $status, ?string $message, ?DraftTest $test, ?FlowGraph $graph = null): Run
    {
        $scenario = $run->scenario;
        $graph ??= $run->draftVersion ? FlowGraph::load($run->draftVersion) : null;
        $actual = null;
        $diff = null;
        if ($test && $graph) {
            $test = $this->tests->refresh($test->fresh() ?? $test);
            $steps = array_slice((array) $scenario->steps, 0, $run->cursor);
            $actual = $this->pathOf((array) $scenario->start, $steps, $graph);
            if ($current = $this->currentEntry($test, $graph, $actual)) {
                $actual[] = $current;
            }
            $instance = $test->process_instance_id ? ProcessInstance::find($test->process_instance_id) : null;
            $actualResult = $test->status === DraftTest::COMPLETED ? $instance?->result : null;
            $diff = $this->compare((array) $scenario->expected, $actual, $actualResult, $test->status, $graph);
            if ($status === null) {
                $status = $diff['state'] === 'same' ? Run::PASSED : Run::FAILED;
                $message = $diff['state'] === 'same' ? null : $diff['message'];
            }
        }
        $status ??= Run::ERROR;
        if ($test) {
            try {
                $this->tests->delete($test, null);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $run->update(['status' => $status, 'message' => $message ? mb_substr($message, 0, 600) : null, 'actual' => $actual, 'diff' => $diff, 'draft_test_id' => null, 'ended_at' => now()]);

        return $run->fresh();
    }

    /**
     * @param  array<string,mixed>  $expected
     * @param  list<array<string,mixed>>  $actual
     * @return array<string,mixed>
     */
    private function compare(array $expected, array $actual, ?string $actualResult, string $actualStatus, FlowGraph $graph): array
    {
        $exp = (array) ($expected['path'] ?? []);
        $name = fn (array $e) => $graph->byKey($e['stageKey'])->name ?? $e['name'];
        $same = fn ($a, $b) => $a['stageKey'] === $b['stageKey'] && $a['kind'] === $b['kind'];
        $at = null;
        foreach (range(0, max(count($exp), count($actual)) - 1) as $i) {
            if (! isset($exp[$i], $actual[$i]) || ! $same($exp[$i], $actual[$i])) {
                $at = $i;
                break;
            }
        }
        $base = ['divergesAt' => $at, 'expectedResult' => $expected['result'] ?? null, 'actualResult' => $actualResult, 'actualStatus' => $actualStatus];
        if ($at !== null) {
            $prev = $at > 0 ? '“'.$name($exp[$at - 1]).'”' : 'a abertura';
            $message = match (true) {
                isset($exp[$at], $actual[$at]) => 'O caminho muda depois de '.$prev.': era esperado “'.$name($exp[$at]).'” e o teste foi para “'.$name($actual[$at]).'”.',
                isset($exp[$at]) => 'O teste parou depois de '.$prev.', mas o esperado seguia para “'.$name($exp[$at]).'”.',
                default => 'O teste foi além do esperado depois de '.$prev.': seguiu para “'.$name($actual[$at]).'”.',
            };

            return ['state' => 'different', 'message' => $message] + $base;
        }
        if (($expected['finalStatus'] ?? null) !== $actualStatus) {
            return ['state' => 'different', 'message' => 'O teste terminou de outro jeito: '.$this->statusText($actualStatus).' (esperado: '.$this->statusText((string) ($expected['finalStatus'] ?? '')).').'] + $base;
        }
        if (($expected['result'] ?? null) !== $actualResult) {
            return ['state' => 'different', 'message' => 'O resultado esperado era “'.$this->resultText($expected['result'] ?? null).'” e o obtido foi “'.$this->resultText($actualResult).'”.'] + $base;
        }

        return ['state' => 'same', 'message' => null] + $base;
    }

    private function statusText(string $status): string
    {
        return [
            DraftTest::COMPLETED => 'concluído', DraftTest::PAUSED_AX => 'parado numa integração', DraftTest::WAITING_TIMER => 'esperando um prazo',
            DraftTest::RUNNING => 'aguardando uma etapa humana', DraftTest::FAILED => 'interrompido pelo motor',
        ][$status] ?? $status;
    }

    private function resultText(?string $result): string
    {
        return $result ? (StageCatalog::END_RESULTS[$result] ?? $result) : 'sem resultado';
    }

    // ---------- bloqueio da publicação ----------

    /**
     * Com a opção ligada no fluxo, cenário cuja última reexecução contra este rascunho falhou impede a publicação.
     * Desatualizado só avisa; cenário nunca reexecutado não bloqueia.
     *
     * @return list<string> nomes dos cenários que falharam
     */
    public function failingFor(ProcessDefinitionVersion $draft): array
    {
        $catalog = $draft->catalog;
        if (! $catalog->block_publish_on_failing_scenarios) {
            return [];
        }
        $names = [];
        foreach ($this->lastRuns($catalog->id, $draft) as $run) {
            if ($run->status === Run::FAILED) {
                $names[] = $run->scenario->name;
            }
        }
        sort($names);

        return $names;
    }
}
