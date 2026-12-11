<?php

namespace App\Ai\Eval;

use App\Ai\AiAgentService;
use App\Ai\AiContextCompactor;
use App\Ai\AiContextTooLarge;
use App\Ai\AiFocus;
use App\Ai\AiProposalApplier;
use App\Ai\AiProposalValidator;
use App\Ai\AiProviderException;
use App\Ai\AiThreadHistory;
use App\Ai\AiToolLoop;
use App\Ai\AiTools;
use App\Ai\Providers\AiProvider;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Models\ProcessStageVersion as Stage;
use App\Models\User;
use App\Support\ApiProblem;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Avaliação do agente de BPMN (B02). Cada caso é um fluxo sintético, um pedido e o resultado esperado. No modo offline a
 * resposta do provedor vem gravada no caso (roda na suíte, sem rede); no online chama o provedor configurado. Em ambos a
 * resposta passa pelo mesmo caminho da produção (AiAgentService::interpret) e, se virar proposta, é aplicada num fluxo real
 * criado a partir do caso, dentro de uma transação desfeita, e o FlowValidator confere que nenhum erro novo apareceu.
 */
final class AiEvalRunner
{
    /** Tickets do roadmap já entregues: um caso com `since` pendente deve terminar em "não suportado". */
    public const DELIVERED = ['B01', 'B02', 'B03', 'B04', 'B05', 'B06', 'B07', 'B08', 'B09', 'B10', 'B11', 'B12', 'B13', 'B14', 'B15', 'B16', 'B17'];

    public function __construct(
        private readonly AiAgentService $service,
        private readonly AiProposalApplier $applier,
        private readonly AiEvalFlowBuilder $builder,
        private readonly AiToolLoop $loop,
        private readonly AiContextCompactor $compactor,
    ) {}

    public static function directory(): string
    {
        return base_path('tests/Fixtures/ai-eval');
    }

    /**
     * Fluxo sintético grande (B13): início, `$stages` tarefas em sequência com `$fields` campos de texto cada, e fim. Só para casos que
     * medem a compactação do contexto, sem arquivo de 80 etapas na pasta.
     *
     * @return array<string,mixed> definição no formato de AiContextBuilder::build
     */
    public static function sequenceDraft(int $stages, int $fields): array
    {
        $list = [['key' => 'inicio', 'name' => 'Início', 'description' => '', 'type' => 'start', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => [], 'deletable' => false]];
        $routes = [];
        $previous = 'inicio';
        for ($i = 1; $i <= $stages; $i++) {
            $key = 'etapa_'.$i;
            $list[] = ['key' => $key, 'name' => 'Etapa número '.$i, 'description' => 'Descrição da etapa '.$i.' do fluxo sintético de avaliação.', 'type' => 'user_task', 'group' => 'EV_COMPRAS', 'assignment' => ['mode' => 'group'],
                'fields' => array_map(fn ($f) => ['key' => 'campo_'.$i.'_'.$f, 'label' => 'Campo '.$f.' da etapa '.$i, 'type' => 'textfield', 'required' => false, 'description' => 'Texto de ajuda do campo '.$f, 'placeholder' => 'Exemplo '.$f], range(1, $fields)),
                'config' => ['sla' => null, 'reminders' => null, 'operation' => null, 'timer' => null], 'deletable' => true];
            $routes[] = ['from' => $previous, 'to' => $key, 'label' => null, 'condition' => null, 'default' => false];
            $previous = $key;
        }
        $list[] = ['key' => 'fim', 'name' => 'Fim', 'description' => '', 'type' => 'end', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => [], 'deletable' => false];
        $routes[] = ['from' => $previous, 'to' => 'fim', 'label' => null, 'condition' => null, 'default' => false];

        return ['flow' => ['name' => 'Fluxo grande (avaliação)'], 'stages' => $list, 'routes' => $routes, 'groups' => [['key' => 'EV_COMPRAS', 'name' => 'Compras (avaliação)']], 'userRefs' => [], 'decisionTables' => [], 'operations' => [], 'businessCalendar' => false, 'validation' => ['valid' => true, 'problems' => []]];
    }

    /** @return list<array<string,mixed>> */
    public function cases(?string $only = null): array
    {
        $cases = [];
        $files = glob(self::directory().DIRECTORY_SEPARATOR.'*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $case = json_decode((string) file_get_contents($file), true);
            if (is_array($case) && isset($case['draftGenerator'])) {
                $case['draft'] = self::sequenceDraft((int) $case['draftGenerator']['stages'], (int) $case['draftGenerator']['fields']);
            }
            if (! is_array($case) || ! isset($case['id'], $case['draft'], $case['prompt'], $case['expect']['status'])) {
                throw new \RuntimeException('Caso de avaliação inválido: '.basename($file));
            }
            if ($only === null || $case['id'] === $only) {
                $cases[] = $case;
            }
        }

        return $cases;
    }

    /**
     * @param  array<string,mixed>  $case
     * @return array{id:string,title:string,passed:bool,reason:?string,status:?string,expected:string,pending:?string,warnings:list<string>,usage:?array<string,int>,model:?string,latencyMs:?int}
     */
    public function run(array $case, ?AiProvider $provider = null): array
    {
        $pending = isset($case['since']) && ! in_array($case['since'], self::DELIVERED, true) ? (string) $case['since'] : null;
        $accepted = $pending !== null ? ['unsupported'] : array_map('strval', (array) $case['expect']['status']);
        $expected = implode('|', $accepted);
        $result = ['id' => (string) $case['id'], 'title' => (string) ($case['title'] ?? $case['id']), 'passed' => false, 'reason' => null, 'status' => null, 'expected' => $expected,
            'pending' => $pending, 'warnings' => [], 'usage' => null, 'model' => null, 'latencyMs' => null];

        if (isset($case['expect']['context'])) {
            if (($early = $this->checkContext($case, $result)) !== null) {
                return $early;
            }
        }

        $draft = (array) $case['draft'];
        try {
            $focus = AiFocus::resolve((array) ($case['focus'] ?? []), $draft);
        } catch (ApiProblem) {
            return [...$result, 'status' => '422', 'passed' => in_array('422', $accepted, true), 'reason' => 'foco inválido'];
        }
        if ($focus !== null) {
            $draft['focus'] = $focus;
        }
        if (isset($case['expect']['focus']) && ($focus === null || array_diff_assoc((array) $case['expect']['focus'], $focus) !== [])) {
            return [...$result, 'reason' => 'o foco não corresponde ao esperado'];
        }
        $explain = ($case['mode'] ?? 'ask') === 'explain';
        if ($explain) {
            $draft['mode'] = 'explain';
        }
        $threadHistory = AiThreadHistory::messages((array) ($case['thread'] ?? []));
        if (isset($case['expect']['historyTurns']) && count($threadHistory) !== 2 * (int) $case['expect']['historyTurns']) {
            return [...$result, 'reason' => 'quantidade de turnos no histórico diferente da esperada'];
        }
        try {
            if ($provider === null) {
                $answer = (array) ($case['cannedAnswer'] ?? []) + ['text' => '', 'operations' => [], 'unsupported' => false];
                if (isset($case['cannedToolCalls'])) {
                    // B10: o laço de ferramentas real, com as chamadas e os resultados prontos do caso (sem rede nem banco)
                    $answer = $this->cannedLoop($case, $answer, $draft, $threadHistory);
                }
            } else {
                $answer = $provider->complete((string) $case['prompt'], $draft, $case['previous'] ?? null, threadHistory: $threadHistory);
            }
        } catch (AiProviderException $e) {
            return [...$result, 'reason' => 'provedor: '.$e->errorCode];
        }
        $result['toolCalls'] = (int) ($answer['toolCalls'] ?? 0);
        $expectedCalls = $case['expect']['toolCalls'] ?? null;
        if (is_array($expectedCalls) && ($result['toolCalls'] < ($expectedCalls['min'] ?? 0) || $result['toolCalls'] > ($expectedCalls['max'] ?? PHP_INT_MAX))) {
            return [...$result, 'reason' => "{$result['toolCalls']} consultas fora de ".json_encode($expectedCalls)];
        }
        $result['usage'] = $answer['usage'] ?? null;
        $result['model'] = $answer['model'] ?? null;
        $result['latencyMs'] = $answer['latencyMs'] ?? null;

        // fluxo novo (B08): a mesma regra do serviço, com limite maior de operações
        $newFlow = ((array) $case['draft'])['isNewFlow'] ?? false;
        $maxOperations = $newFlow === true ? AiProposalValidator::MAX_OPERATIONS_NEW_FLOW : AiProposalValidator::MAX_OPERATIONS;
        $correction = null;
        if ($explain) {
            $update = $this->service->explanation($answer);
        } elseif (isset($case['cannedCorrection'])) {
            // B11: a primeira resposta e a corrigida (gravadas) passam pela mesma autocorreção do serviço, contra um fluxo montado do caso
            ['update' => $update, 'correction' => $correction] = $this->withSelfCorrection($case, $answer, $maxOperations);
        } else {
            $update = $this->service->interpret($answer, $draft, 0, false, $maxOperations);
        }
        $result['corrected'] = $correction !== null && $correction['succeeded'];
        if (isset($case['expect']['corrected']) && $result['corrected'] !== (bool) $case['expect']['corrected']) {
            return [...$result, 'status' => (string) $update['status'], 'reason' => 'autocorreção: esperava '.json_encode((bool) $case['expect']['corrected']).', veio '.json_encode($result['corrected'])];
        }
        if (! isset($case['cannedCorrection']) && $update['status'] === 'proposal' && collect((array) ($update['proposal']['items'] ?? []))->contains(fn ($i) => str_starts_with((string) ($i['op']['op'] ?? ''), 'remove_'))) {
            $update = $this->withRemovalImpact($case, $update);
        }
        $result['status'] = (string) $update['status'];
        if (array_key_exists('autoApplyReason', $case['expect'])) {
            $reason = $result['status'] === 'proposal'
                ? AiAgentService::autoApplyItemsReason((array) $update['proposal']['items'])
                : 'not_low_risk';
            if ($reason !== $case['expect']['autoApplyReason']) {
                return [...$result, 'reason' => 'motivo de aplicação automática diferente do esperado'];
            }
        }
        if (! in_array($result['status'], $accepted, true)) {
            return [...$result, 'reason' => "esperava {$expected}, veio {$result['status']}".($update['response_text'] ?? '' ? ' ('.mb_substr((string) $update['response_text'], 0, 160).')' : '')];
        }
        if ($pending !== null) {
            return [...$result, 'passed' => true];
        }
        $items = (array) ($update['proposal']['items'] ?? []);
        $ops = array_values(array_map(fn ($i) => $i['op'], $items));
        $seen = ($explain || $result['status'] === 'proposal') ? $ops : array_values(array_filter((array) ($answer['operations'] ?? []), 'is_array'));
        foreach ((array) ($case['expect']['assert'] ?? []) as $assertion) {
            if (($failure = $this->check((array) $assertion, $seen, (string) ($update['response_text'] ?? ''))) !== null) {
                return [...$result, 'reason' => $failure];
            }
        }
        // B14: o que fica pendente depois de aplicar (`expect.pending`: trechos que algum item precisa trazer; `expect.noPending`: nenhum item traz)
        $pendings = array_merge(...array_map(fn ($i) => array_map('strval', (array) ($i['pending'] ?? [])), $items ?: [[]]));
        foreach ((array) ($case['expect']['pending'] ?? []) as $text) {
            if (! collect($pendings)->contains(fn ($p) => mb_stripos($p, (string) $text) !== false)) {
                return [...$result, 'reason' => 'nenhum item traz a pendência "'.$text.'"'];
            }
        }
        if (($case['expect']['noPending'] ?? false) === true && $pendings !== []) {
            return [...$result, 'reason' => 'pendência inesperada: '.mb_substr(implode(' | ', $pendings), 0, 200)];
        }
        if ($result['status'] !== 'proposal') {
            return [...$result, 'passed' => true];
        }

        try {
            $warnings = $this->applyAndValidate($case, $ops);
        } catch (Throwable $e) {
            return [...$result, 'reason' => 'aplicação: '.mb_substr($e->getMessage(), 0, 200)];
        }
        $result['warnings'] = $warnings['warnings'];
        if ($warnings['newErrors'] !== []) {
            return [...$result, 'reason' => 'erro novo no validador de rascunho: '.implode(', ', $warnings['newErrors'])];
        }
        if ($warnings['afterApply'] !== []) {
            return [...$result, 'reason' => implode('; ', $warnings['afterApply'])];
        }

        return [...$result, 'passed' => true];
    }

    /**
     * Compactação do contexto (B13): o que vai ao provedor, medido contra o orçamento do caso (`contextBudget`, em tokens estimados).
     * `expect.context`: `compacted`, `detailed` (etapas que seguem completas), `summarized` (viram uma linha) e `tooLarge`.
     *
     * @param  array<string,mixed>  $case
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>|null resultado final do caso (falha ou "context_too_large" esperado) ou null para seguir
     */
    private function checkContext(array $case, array $result): ?array
    {
        $want = (array) $case['expect']['context'];
        try {
            $compacted = $this->compactor->compact((array) $case['draft'], (string) $case['prompt'], $case['focus'] ?? null, isset($case['contextBudget']) ? (int) $case['contextBudget'] : null);
        } catch (AiContextTooLarge) {
            if (! empty($want['tooLarge'])) {
                return [...$result, 'status' => 'invalid', 'passed' => in_array('invalid', (array) $case['expect']['status'], true), 'reason' => in_array('invalid', (array) $case['expect']['status'], true) ? null : 'esperava '.json_encode($case['expect']['status']).', veio context_too_large'];
            }

            return [...$result, 'reason' => 'o contexto compactado ainda não cabe no orçamento'];
        }
        if (! empty($want['tooLarge'])) {
            return [...$result, 'reason' => 'esperava context_too_large, mas o contexto coube'];
        }
        if (isset($want['compacted']) && $compacted['compacted'] !== (bool) $want['compacted']) {
            return [...$result, 'reason' => 'compactação: esperava '.json_encode($want['compacted']).', veio '.json_encode($compacted['compacted'])];
        }
        $byKey = collect($compacted['context']['stages'])->keyBy('key');
        foreach ((array) ($want['detailed'] ?? []) as $key) {
            if (empty($byKey[$key]['fields']) || ! empty($byKey[$key]['compact'])) {
                return [...$result, 'reason' => "a etapa {$key} devia ir completa"];
            }
        }
        foreach ((array) ($want['summarized'] ?? []) as $key) {
            if (empty($byKey[$key]['compact'])) {
                return [...$result, 'reason' => "a etapa {$key} devia ir resumida"];
            }
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $case
     * @param  array<string,mixed>  $final
     * @param  array<string,mixed>  $draft
     * @param  list<array<string,mixed>>  $threadHistory
     * @return array<string,mixed>
     */
    private function cannedLoop(array $case, array $final, array $draft, array $threadHistory): array
    {
        $canned = array_values((array) $case['cannedToolCalls']);
        $position = 0;
        $executor = function (string $name, mixed $args) use ($canned, &$position): array {
            $entry = $canned[$position++] ?? [];
            if (($error = AiTools::validate($name, $args)) !== null) {
                return ['ok' => false, 'error' => $error];
            }

            return ['ok' => true, 'data' => $entry['result'] ?? []];
        };

        return $this->loop->run(new AiEvalScriptedProvider($canned, $final), (string) $case['prompt'], $draft, null, 4000, $executor, threadHistory: $threadHistory);
    }

    /**
     * @param  array<string,mixed>  $case
     * @param  array<string,mixed>  $answer
     * @return array{update:array<string,mixed>, correction:?array{reason:string,summary:string,succeeded:bool}}
     */
    private function withSelfCorrection(array $case, array $answer, int $maxOperations): array
    {
        $user = User::query()->orderBy('created_at')->first() ?? throw new \RuntimeException('Não há nenhum usuário para montar o fluxo de avaliação.');
        $corrected = (array) $case['cannedCorrection'] + ['text' => '', 'operations' => [], 'unsupported' => false];
        DB::beginTransaction();
        try {
            $version = $this->builder->build((array) $case['draft'], $user, (string) $case['id']);
            $settled = $this->service->settle($answer, (array) $case['draft'], 0, false, $maxOperations, $version, $user, fn (string $note) => $corrected);

            return ['update' => $settled['update'], 'correction' => $settled['correction']];
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Impacto das remoções (B07), como na produção: contra um fluxo montado a partir do caso, dentro de uma transação que é desfeita.
     *
     * @param  array<string,mixed>  $case
     * @param  array<string,mixed>  $update
     * @return array<string,mixed>
     */
    private function withRemovalImpact(array $case, array $update): array
    {
        $user = User::query()->orderBy('created_at')->first() ?? throw new \RuntimeException('Não há nenhum usuário para montar o fluxo de avaliação.');
        DB::beginTransaction();
        try {
            $version = $this->builder->build((array) $case['draft'], $user, (string) $case['id']);

            return $this->service->withImpact($update, $version, $user);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Aplica as operações num fluxo criado a partir do caso e desfaz tudo.
     *
     * @param  array<string,mixed>  $case
     * @param  list<array<string,mixed>>  $ops
     * @return array{newErrors:list<string>,warnings:list<string>,afterApply:list<string>}
     */
    private function applyAndValidate(array $case, array $ops): array
    {
        $user = User::query()->orderBy('created_at')->first() ?? throw new \RuntimeException('Não há nenhum usuário para montar o fluxo de avaliação.');
        $allowed = (array) ($case['expect']['allowErrors'] ?? []);
        DB::beginTransaction();
        try {
            $version = $this->builder->build((array) $case['draft'], $user, (string) $case['id']);
            $validator = new FlowValidator;
            $baseline = collect($validator->validate(FlowGraph::load($version)))->where('severity', 'error')->map(fn ($p) => $p['code'].'@'.$p['stageKey'])->all();
            $this->applier->apply($version, $user, $ops);
            $after = $validator->validate(FlowGraph::load($version->fresh()));
            $new = collect($after)->where('severity', 'error')->filter(fn ($p) => ! in_array($p['code'].'@'.$p['stageKey'], $baseline, true) && ! in_array($p['code'], $allowed, true))
                ->map(fn ($p) => $p['code'].($p['stageKey'] ? ' ('.$p['stageKey'].')' : ''))->unique()->values()->all();
            $warnings = collect($after)->where('severity', 'warning')->pluck('code')->unique()->values()->all();
            // B14: configuração gravada numa etapa existente depois de aplicar (`expect.afterApply`: [{stage, config: caminho, equals}])
            $afterApply = [];
            foreach ((array) ($case['expect']['afterApply'] ?? []) as $check) {
                $stage = Stage::where('definition_version_id', $version->id)->where('stage_key', (string) $check['stage'])->first();
                $value = $stage ? data_get((array) $stage->config, (string) $check['config']) : null;
                if ($value !== ($check['equals'] ?? null)) {
                    $afterApply[] = 'depois de aplicar, '.$check['stage'].'.'.$check['config'].' = '.json_encode($value).' (esperava '.json_encode($check['equals'] ?? null).')';
                }
            }

            return ['newErrors' => $new, 'warnings' => $warnings, 'afterApply' => $afterApply];
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  array<string,mixed>  $a  condição de `expect.assert`
     * @param  list<array<string,mixed>>  $ops
     */
    private function check(array $a, array $ops, string $text): ?string
    {
        if (isset($a['noOp'])) {
            return array_filter($ops, fn ($o) => ($o['op'] ?? null) === $a['noOp']) !== [] ? "não devia haver {$a['noOp']}" : null;
        }
        if (isset($a['opCount'])) {
            $n = count($ops);

            return $n < ($a['opCount']['min'] ?? 0) || $n > ($a['opCount']['max'] ?? PHP_INT_MAX) ? "{$n} operações fora de ".json_encode($a['opCount']) : null;
        }
        if (isset($a['textContains'])) {
            return mb_stripos($text, (string) $a['textContains']) === false ? "o texto não cita \"{$a['textContains']}\"" : null;
        }
        if (! isset($a['op'])) {
            return 'condição de teste desconhecida: '.json_encode($a);
        }
        $props = array_diff_key($a, array_flip(['op', 'min', 'max', 'hasCondition']));
        $count = 0;
        foreach ($ops as $o) {
            if (($o['op'] ?? null) !== $a['op']) {
                continue;
            }
            foreach ($props as $path => $want) {
                if (data_get($o, $path) != $want) {
                    continue 2;
                }
            }
            if (isset($a['hasCondition']) && (! empty($o['condition'])) !== (bool) $a['hasCondition']) {
                continue;
            }
            $count++;
        }
        $min = $a['min'] ?? 1;
        $max = $a['max'] ?? PHP_INT_MAX;

        return $count < $min || $count > $max ? "esperava {$min}".($max < PHP_INT_MAX ? " a {$max}" : '+')." operação(ões) {$a['op']} que casem com ".json_encode($props).", achei {$count}" : null;
    }
}
