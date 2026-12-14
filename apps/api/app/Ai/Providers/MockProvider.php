<?php

namespace App\Ai\Providers;

use App\Ai\AiProviderException;

/**
 * Driver determinístico para testes e stack local: nenhuma chamada de rede. O pedido que contém `#mock:<estado>` força
 * o resultado; sem marca, devolve uma proposta de uma etapa de revisão do gestor com um campo de parecer.
 * Marcas tratadas aqui: text_only, unsupported, invalid, provider_unavailable (provider_error) e limit_reached (throttled).
 * `preparing` e `stale` são tratadas pelo serviço (ficam em andamento / nascem desatualizadas).
 */
final class MockProvider implements AiProvider
{
    public const STATES = ['preparing', 'text_only', 'proposal', 'stale', 'unsupported', 'invalid', 'provider_unavailable', 'limit_reached'];

    /** Além dos estados: `#mock:edit`, `#mock:assignee_field`, `#mock:assignee_decision`, `#mock:field_select`, `#mock:field_cpf`, `#mock:field_calculated`, `#mock:field_visible`, `#mock:new_flow`, `#mock:explain`, `#mock:remove_stage`, `#mock:remove_field`, `#mock:remove_stage_warn`, `#mock:remove_field_logic`, `#mock:remove_stage_blocked`, `#mock:tools`, `#mock:self_correct`, `#mock:self_correct_fail`, `#mock:design_choice`, os de B14 (`#mock:call_flow`, `#mock:notify`, `#mock:return`, `#mock:multi_approval`), os de B16 (`#mock:layout`, `#mock:package`, `#mock:lookup`), os de B15 (`#mock:decision_table`, `#mock:visibility`) e os marcadores de B03/B04. */
    public const MARKERS = [...self::STATES, 'edit', 'primary_down', 'both_down', 'integration', 'timer', 'sla', 'assignee_field', 'assignee_decision', 'field_select', 'field_cpf', 'field_calculated', 'field_visible', 'new_flow', 'explain', 'remove_stage', 'remove_field', 'remove_stage_warn', 'remove_field_logic', 'remove_stage_blocked', 'tools', 'self_correct', 'self_correct_fail', 'design_choice', 'auto_low_risk', 'auto_not_low_risk', 'call_flow', 'notify', 'return', 'multi_approval', 'layout', 'package', 'lookup', 'decision_table', 'visibility'];

    public static function marker(string $prompt): ?string
    {
        return preg_match('/#mock:([a-z_]+)/i', $prompt, $m) && in_array(strtolower($m[1]), self::MARKERS, true) ? strtolower($m[1]) : null;
    }

    /** `true` quando este simulador faz o papel do provedor reserva. */
    public function __construct(private readonly bool $fallback = false) {}

    /** Latência fixa do simulador (ms): determinística para testes e telas. */
    public const LATENCY_MS = 120;

    public function complete(string $prompt, array $context, ?array $previous = null, int $maxTokens = 4000, array $threadHistory = []): array
    {
        $answer = $this->answer($prompt, $context, $previous);
        // tokens proporcionais ao tamanho (≈ 4 caracteres por token), sempre os mesmos para a mesma entrada
        $input = (int) ceil((strlen($prompt) + strlen((string) json_encode($context)) + ($threadHistory === [] ? 0 : strlen((string) json_encode($threadHistory)))) / 4);
        $output = (int) ceil((strlen($answer['text']) + strlen((string) json_encode($answer['operations']))) / 4);

        return $answer + ['usage' => ['inputTokens' => $input, 'outputTokens' => $output], 'model' => 'mock', 'latencyMs' => self::LATENCY_MS];
    }

    /** Só um pedido com `#mock:tools` usa o laço de ferramentas; os demais seguem em chamada única, como sempre. */
    public function supportsTools(string $prompt = ''): bool
    {
        return self::marker($prompt) === 'tools';
    }

    /**
     * Volta simulada (B10): na primeira, pede duas consultas (validação e grupos); depois de receber os resultados, propõe pela
     * ferramenta `propose` a mesma proposta de sempre do simulador. Sem rede.
     */
    public function converse(string $system, array $messages, array $tools, int $maxTokens, array $meta = []): array
    {
        $extra = ['usage' => ['inputTokens' => (int) ceil(strlen((string) json_encode($messages)) / 4), 'outputTokens' => 40], 'model' => 'mock', 'latencyMs' => self::LATENCY_MS];
        if (! collect($messages)->contains(fn ($m) => $m['role'] === 'tool')) {
            return ['text' => '', 'calls' => [['id' => 'mock_1', 'name' => 'get_validation', 'input' => []], ['id' => 'mock_2', 'name' => 'list_groups', 'input' => []]]] + $extra;
        }
        $answer = $this->answer((string) ($meta['prompt'] ?? ''), (array) ($meta['context'] ?? []), null);

        return ['text' => '', 'calls' => [['id' => 'mock_3', 'name' => 'propose', 'input' => [
            'text' => $answer['text'].' Consultei a validação e os grupos antes de propor.', 'unsupported' => (bool) ($answer['unsupported'] ?? false), 'operations' => $answer['operations'],
        ]]]] + $extra;
    }

    /** @return array{text:string, operations:list<array<string,mixed>>, unsupported?:bool} */
    private function answer(string $prompt, array $context, ?array $previous): array
    {
        switch (self::marker($prompt)) {
            case 'both_down':
                throw new AiProviderException('provider_error', 'O provedor simulado está fora do ar.');
            case 'primary_down':
                if (! $this->fallback) {
                    throw new AiProviderException('provider_error', 'O provedor principal simulado está fora do ar.');
                }
                break; // a reserva responde como no caso comum
            case 'provider_unavailable':
                throw new AiProviderException('provider_error', 'O provedor simulado está indisponível.');
            case 'limit_reached':
                throw new AiProviderException('throttled', 'O provedor simulado atingiu o limite.');
            case 'edit':
            case 'auto_low_risk':
                $operations = [];
                foreach ($context['stages'] ?? [] as $stage) {
                    if (($stage['type'] ?? null) !== 'user_task') {
                        continue;
                    }
                    if ($stage['fields'] !== [] && ! array_filter($operations, fn ($o) => $o['op'] === 'update_form_field')) {
                        $operations[] = ['op' => 'update_form_field', 'stage' => $stage['key'], 'key' => $stage['fields'][0]['key'], 'label' => $stage['fields'][0]['label'].' (revisado)'];
                    }
                    if (! array_filter($operations, fn ($o) => $o['op'] === 'rename_stage')) {
                        $operations[] = ['op' => 'rename_stage', 'stage' => $stage['key'], 'name' => $stage['name'].' (revisada)'];
                    }
                }

                return ['text' => 'Proponho ajustar o rótulo de um campo e o nome de uma etapa. A chave do campo não muda.', 'operations' => $operations];
            case 'auto_not_low_risk':
                // Usa a proposta comum, que cria etapa e campo.
                break;
            case 'integration':
            case 'timer':
            case 'sla':
                return $this->novelty((string) self::marker($prompt), $context);
            case 'call_flow':
            case 'notify':
            case 'return':
            case 'multi_approval':
                return $this->stageSettingsMock((string) self::marker($prompt), $context);
            case 'self_correct':
            case 'self_correct_fail':
                // B11: a primeira resposta cita uma etapa que não existe; na tentativa de correção (o pedido leva a recusa) o simulador acerta,
                // exceto em self_correct_fail, em que erra de novo
                if (str_contains($prompt, 'foi recusada') && self::marker($prompt) === 'self_correct') {
                    break;
                }

                return ['text' => 'Proponho um campo na etapa indicada.', 'operations' => [
                    ['op' => 'add_form_field', 'stage' => 'etapa_que_nao_existe', 'field' => ['key' => 'parecer', 'label' => 'Parecer', 'type' => 'textarea', 'required' => true]],
                ]];
            case 'design_choice':
                // a primeira resposta condiciona a saída de uma tarefa (o BPM só aceita condição saindo de uma decisão);
                // na tentativa, o simulador faz o que a regra manda: pergunta como desenhar o fluxo, sem propor nada
                if (str_contains($prompt, 'foi recusada')) {
                    return ['text' => 'No BPM, só uma decisão condiciona as saídas, e o que você pediu faria duas etapas diferentes decidirem o caminho. Por isso não dá para montar assim.', 'operations' => []];
                }
                $task = $end = null;
                foreach ($context['stages'] ?? [] as $s) {
                    $task ??= ($s['type'] ?? null) === 'user_task' ? $s['key'] : null;
                    $end ??= ($s['type'] ?? null) === 'end' ? $s['key'] : null;
                }
                if ($task === null || $end === null) {
                    break;
                }

                return ['text' => 'Condiciono a saída da tarefa conforme a decisão.', 'operations' => [
                    ['op' => 'set_route', 'from' => $task, 'to' => $end, 'condition' => ['match' => 'all', 'rules' => [['field' => 'decisao', 'operator' => 'eq', 'value' => 'Aprovado']]]],
                ]];
            case 'remove_stage':
            case 'remove_field':
            case 'remove_stage_warn':
            case 'remove_field_logic':
            case 'remove_stage_blocked':
                return $this->removalMock((string) self::marker($prompt), $context);
            case 'explain':
                // explicação determinística do primeiro problema do validador de rascunho (B09)
                $problem = $context['validation']['problems'][0] ?? null;
                $stages = array_column((array) ($context['stages'] ?? []), 'name', 'key');
                if (($context['mode'] ?? 'ask') === 'explain') {
                    $name = $context['focus']['stageLabel'] ?? $stages[$problem['stageKey'] ?? ''] ?? reset($stages);

                    return ['text' => $name ? 'Esta versão inclui a etapa "'.$name.'".' : 'Esta versão ainda não tem etapas.', 'operations' => []];
                }
                $where = $problem && ! empty($problem['stageKey']) ? ' (etapa "'.($stages[$problem['stageKey']] ?? $problem['stageKey']).'")' : '';

                return ['text' => $problem
                    ? 'A validação acusa: '.$problem['message'].$where.'. Corrija isso no editor ou peça uma mudança e eu proponho a correção.'
                    : 'A validação não acusa nenhum problema neste rascunho: está tudo certo para publicar.', 'operations' => []];
            case 'new_flow':
                return $this->newFlowMock($context);
            case 'field_select':
            case 'field_cpf':
            case 'field_calculated':
            case 'field_visible':
                return $this->fieldMock((string) self::marker($prompt), $context);
            case 'assignee_field':
            case 'assignee_decision':
                return $this->assigneeMock((string) self::marker($prompt), $context);
            case 'layout':
            case 'package':
            case 'lookup':
                return $this->formMock((string) self::marker($prompt), $context);
            case 'decision_table':
            case 'visibility':
                return $this->decisionMock((string) self::marker($prompt), $context);
            case 'text_only':
                return ['text' => 'Para isso é preciso saber qual é o critério. Me diga qual campo do formulário decide o caminho e eu proponho as rotas.', 'operations' => []];
            case 'unsupported':
                return ['text' => 'Criar grupos, publicar o fluxo e mexer em integrações está fora do que o agente faz. Posso ajudar com etapas, rotas, condições, quem executa e campos.', 'operations' => [], 'unsupported' => true];
            case 'invalid':
                return ['text' => 'Proposta simulada com referência inexistente.', 'operations' => [
                    ['op' => 'add_form_field', 'stage' => 'etapa_inexistente', 'field' => ['key' => 'parecer', 'label' => 'Parecer', 'type' => 'textarea', 'required' => true]],
                ]];
        }

        $after = null;
        foreach ($context['stages'] ?? [] as $stage) {
            if (($stage['type'] ?? null) !== 'end') {
                $after = $stage['key'];
            }
        }
        $name = $previous ? 'Revisão do gestor (ajustada)' : 'Revisão do gestor';
        $operations = [
            ['op' => 'add_stage', 'ref' => 'new:1', 'name' => $name, 'type' => 'user_task', 'after' => $after, 'assignment' => ['mode' => 'requester_manager']],
            ['op' => 'add_form_field', 'stage' => 'new:1', 'field' => ['key' => 'parecer_gestor', 'label' => 'Parecer do gestor', 'type' => 'textarea', 'required' => true]],
        ];
        if (! $previous) {
            $operations[] = ['op' => 'note', 'text' => 'Depois de aplicar, revise o prazo e o aviso por e-mail da nova etapa.'];
        }

        return ['text' => 'Proponho uma etapa de revisão do gestor com um campo de parecer obrigatório.', 'operations' => $operations];
    }

    /**
     * Propostas simuladas das operações de integração, espera e prazo (B04), para a tela e a homologação.
     *
     * @param  array<string,mixed>  $context
     * @return array{text:string, operations:list<array<string,mixed>>}
     */
    private function novelty(string $marker, array $context): array
    {
        $after = null;
        $task = null;
        foreach ($context['stages'] ?? [] as $stage) {
            if (($stage['type'] ?? null) !== 'end') {
                $after = $stage['key'];
            }
            if ($task === null && ($stage['type'] ?? null) === 'user_task') {
                $task = $stage;
            }
        }
        if ($marker === 'integration') {
            $operation = $context['operations'][0]['key'] ?? null;

            return ['text' => $operation ? 'Proponho uma etapa que chama a integração disponível.' : 'Proponho uma etapa de integração; escolha a operação depois de aplicar.', 'operations' => [
                array_filter(['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Consulta externa', 'type' => 'service_task', 'after' => $after, 'description' => 'Consulta feita automaticamente pelo sistema.', 'operation' => $operation], fn ($v) => $v !== null),
            ]];
        }
        if ($marker === 'timer') {
            return ['text' => 'Proponho uma espera de 2 dias.', 'operations' => [
                ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Aguardar 2 dias', 'type' => 'timer', 'after' => $after, 'timer' => ['mode' => 'duration', 'duration' => 'P2D']],
            ]];
        }

        return ['text' => 'Proponho um prazo de 3 dias para a primeira tarefa, com lembrete a 80% do prazo.', 'operations' => $task === null ? [] : [
            ['op' => 'set_stage_sla', 'stage' => $task['key'], 'value' => 3, 'unit' => 'days', 'reminders' => ['enabled' => true, 'beforePercent' => 80]],
        ]];
    }

    /**
     * Configurações de etapa de exemplo (B14), sempre com chaves que existem no contexto:
     * `#mock:call_flow` chama o primeiro fluxo de "callableFlows" depois da última etapa, ligando as entradas que têm um campo de mesma
     * chave neste fluxo (as obrigatórias que sobram viram pendência); `#mock:notify` liga o e-mail da primeira tarefa com um texto curto;
     * `#mock:return` liga a devolução na primeira tarefa que não é a de abertura; `#mock:multi_approval` transforma a última tarefa em
     * aprovação pelo primeiro grupo, com mínimo de 2 aprovações, e cria o campo de decisão Aprovar/Reprovar se o formulário não tiver.
     *
     * @param  array<string,mixed>  $context
     * @return array{text:string, operations:list<array<string,mixed>>}
     */
    private function stageSettingsMock(string $marker, array $context): array
    {
        $stages = array_values((array) ($context['stages'] ?? []));
        $tasks = array_values(array_filter($stages, fn ($s) => ($s['type'] ?? null) === 'user_task'));
        $after = null;
        foreach ($stages as $s) {
            if (($s['type'] ?? null) !== 'end') {
                $after = $s['key'];
            }
        }
        if ($marker === 'call_flow') {
            $flow = $context['callableFlows'][0] ?? null;
            if ($flow === null) {
                return ['text' => 'Não há fluxo publicado que este fluxo possa chamar.', 'operations' => []];
            }
            $own = [];
            foreach ($tasks as $t) {
                foreach ((array) $t['fields'] as $f) {
                    if (empty($f['parent'])) {
                        $own[$f['key']] = true;
                    }
                }
            }
            $inputs = [];
            foreach ((array) $flow['inputs'] as $in) {
                if (isset($own[$in['key']])) {
                    $inputs[] = ['from' => $in['key'], 'to' => $in['key']];
                }
            }

            return ['text' => 'Proponho uma etapa que abre uma solicitação de "'.$flow['name'].'" e espera ela terminar.', 'operations' => [
                ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Chamar '.$flow['name'], 'type' => 'call_flow', 'after' => $after, 'callFlow' => ['flowKey' => $flow['key'], 'wait' => true, 'inputs' => $inputs]],
            ]];
        }
        if ($tasks === []) {
            return ['text' => 'O fluxo ainda não tem uma tarefa para essa configuração.', 'operations' => []];
        }
        if ($marker === 'notify') {
            return ['text' => 'Proponho avisar por e-mail quem recebe a tarefa. O e-mail traz só o resumo e o link: os dados do formulário não vão nele.', 'operations' => [
                ['op' => 'set_stage_notification', 'stage' => $tasks[0]['key'], 'enabled' => true, 'subject' => 'Nova tarefa: {{etapa}} ({{protocolo}})',
                    'body' => "Olá, {{responsavel}}.\n\nA solicitação {{protocolo}} chegou à etapa \"{{etapa}}\".\n\nAbra a tarefa: {{link}}"],
            ]];
        }
        if ($marker === 'return') {
            $target = $tasks[1] ?? null;

            return $target === null || ! empty($target['config']['multiApproval'])
                ? ['text' => 'Só a primeira tarefa existe, e ela é a de abertura: não há etapa anterior para onde devolver.', 'operations' => []]
                : ['text' => 'Proponho deixar quem executa "'.$target['name'].'" devolver a solicitação a uma etapa anterior.', 'operations' => [
                    ['op' => 'set_stage_return', 'stage' => $target['key'], 'allowReturn' => true],
                ]];
        }
        $task = count($tasks) > 1 ? $tasks[count($tasks) - 1] : null;
        $group = $context['groups'][0]['key'] ?? null;
        if ($task === null || $group === null) {
            return ['text' => 'A aprovação por várias pessoas precisa de uma tarefa depois da abertura e de um grupo cadastrado.', 'operations' => []];
        }
        $operations = [];
        if (! empty($task['config']['allowReturn'])) {
            $operations[] = ['op' => 'set_stage_return', 'stage' => $task['key'], 'allowReturn' => false];
        }
        $operations[] = ['op' => 'set_multi_approval', 'stage' => $task['key'], 'approvers' => ['source' => 'group', 'group' => $group], 'mode' => 'parallel', 'rule' => ['type' => 'min', 'min' => 2]];
        $hasDecision = false;
        foreach ((array) $task['fields'] as $f) {
            $values = array_map(fn ($o) => mb_strtolower((string) ($o['label'] ?? '')), (array) ($f['options'] ?? []));
            $hasDecision = $hasDecision || (! empty($f['required']) && in_array('aprovar', $values, true) && in_array('reprovar', $values, true));
        }
        if (! $hasDecision) {
            $keys = array_column((array) $task['fields'], 'key');
            $operations[] = ['op' => 'add_form_field', 'stage' => $task['key'], 'field' => ['key' => in_array('decisao', $keys, true) ? 'decisao_aprovacao' : 'decisao', 'label' => 'Decisão', 'type' => 'radio', 'required' => true, 'options' => [['label' => 'Aprovar'], ['label' => 'Reprovar']]]];
        }

        return ['text' => 'Proponho que a etapa "'.$task['name'].'" precise de pelo menos 2 aprovações do grupo, em paralelo.', 'operations' => $operations];
    }

    /**
     * Remoção de exemplo (B07): `#mock:remove_stage` tira a primeira etapa que pode ser removida e que não é uma decisão;
     * `#mock:remove_field` tira um campo que o rascunho usa em algum lugar (para o item trazer 'references') ou, sem nenhum, o último campo
     * de uma tarefa. O impacto de cada item é calculado pelo servidor contra o rascunho real, então os avisos dependem do que ele usa.
     *
     * @param  array<string,mixed>  $context
     * @return array{text:string, operations:list<array<string,mixed>>}
     */
    private function removalMock(string $marker, array $context): array
    {
        $stages = (array) ($context['stages'] ?? []);
        $removable = fn (array $s) => ($s['deletable'] ?? false) === true && in_array($s['type'] ?? null, ['user_task', 'service_task', 'timer'], true);
        if ($marker === 'remove_stage_blocked') {
            // etapa para onde outra segue ao vencer o prazo: o servidor acha o erro `due_target` e recusa a proposta inteira
            $targets = array_filter(array_map(fn ($s) => $s['config']['dueTargetKey'] ?? null, $stages));
            foreach ($stages as $stage) {
                if (in_array($stage['key'], $targets, true) && ($stage['deletable'] ?? false) === true) {
                    return ['text' => 'Proponho tirar a etapa "'.$stage['name'].'".', 'operations' => [['op' => 'remove_stage', 'stage' => $stage['key']]]];
                }
            }

            return ['text' => 'Nenhuma etapa deste rascunho é o destino de uma ação ao vencer o prazo; configure uma para ver a recusa.', 'operations' => []];
        }
        if ($marker === 'remove_stage_warn') {
            // etapa com campo que a regra de exibição de um campo de OUTRA etapa usa: vira aviso, não recusa
            foreach ($stages as $stage) {
                $own = array_column((array) ($stage['fields'] ?? []), 'key');
                $usedElsewhere = false;
                foreach ($stages as $other) {
                    foreach ($other['key'] === $stage['key'] ? [] : (array) ($other['fields'] ?? []) as $f) {
                        foreach ((array) ($f['visible']['conditions'] ?? []) as $c) {
                            $usedElsewhere = $usedElsewhere || in_array($c['field'] ?? null, $own, true);
                        }
                    }
                }
                $feeds = array_filter((array) ($stage['fields'] ?? []), fn ($f) => array_intersect_key((array) ($f['usedBy'] ?? []), array_flip(['route_condition', 'calculation', 'decision'])) !== []);
                if ($usedElsewhere && $feeds === [] && $removable($stage)) {
                    return ['text' => 'Proponho tirar a etapa "'.$stage['name'].'". Um campo de outra etapa só aparece em função de um campo dela; confira abaixo o que fica pendente.', 'operations' => [
                        ['op' => 'remove_stage', 'stage' => $stage['key']],
                    ]];
                }
            }

            return ['text' => 'Nenhuma etapa tem campo usado pela regra de exibição de outra etapa; crie uma para ver o aviso.', 'operations' => []];
        }
        if ($marker === 'remove_field_logic') {
            // campo usado por condição de rota, fórmula ou regra de decisão: em geral o servidor recusa
            foreach ($stages as $stage) {
                foreach ((array) ($stage['fields'] ?? []) as $field) {
                    if (array_intersect_key((array) ($field['usedBy'] ?? []), array_flip(['route_condition', 'calculation', 'decision'])) !== []) {
                        return ['text' => 'Proponho tirar o campo "'.$field['label'].'".', 'operations' => [
                            ['op' => 'remove_form_field', 'stage' => $stage['key'], 'key' => $field['key']],
                        ]];
                    }
                }
            }

            return ['text' => 'Nenhum campo deste rascunho é usado por condição de rota, fórmula ou regra de decisão.', 'operations' => []];
        }
        if ($marker === 'remove_stage') {
            foreach ($stages as $stage) {
                // pula a etapa cujos campos alimentam condição de rota, fórmula ou regra: tirá-la quebraria o fluxo
                $feeds = array_filter((array) ($stage['fields'] ?? []), fn ($f) => array_intersect_key((array) ($f['usedBy'] ?? []), array_flip(['route_condition', 'calculation', 'decision'])) !== []);
                if (($stage['deletable'] ?? false) === true && $feeds === [] && in_array($stage['type'] ?? null, ['user_task', 'service_task', 'timer'], true)) {
                    return ['text' => 'Proponho tirar a etapa "'.$stage['name'].'". As etapas que chegavam a ela passam a ir direto para a seguinte; confira abaixo o que mais dependia dela.', 'operations' => [
                        ['op' => 'remove_stage', 'stage' => $stage['key']],
                    ]];
                }
            }

            return ['text' => 'Não há uma etapa que eu possa tirar sem quebrar o fluxo (o início, a última tarefa e o último fim ficam).', 'operations' => []];
        }
        $fallback = null;
        foreach ($stages as $stage) {
            foreach ((array) ($stage['fields'] ?? []) as $field) {
                $usage = (array) ($field['usedBy'] ?? []);
                if (($usage['field_condition'] ?? 0) > 0 && ($usage['route_condition'] ?? 0) === 0 && ($usage['calculation'] ?? 0) === 0 && ($usage['decision'] ?? 0) === 0) {
                    return ['text' => 'Proponho tirar o campo "'.$field['label'].'". Outro campo só aparece em função dele, e isso vai ficar pendente; confira abaixo.', 'operations' => [
                        ['op' => 'remove_form_field', 'stage' => $stage['key'], 'key' => $field['key']],
                    ]];
                }
                if ($fallback === null && $usage === [] && ($stage['type'] ?? null) === 'user_task' && ! isset($field['parent'])) {
                    $fallback = [$stage['key'], $field];
                }
            }
        }
        if ($fallback === null) {
            return ['text' => 'Todo campo deste rascunho é usado por uma condição, fórmula ou regra: tirar qualquer um quebraria o fluxo.', 'operations' => []];
        }

        return ['text' => 'Proponho tirar o campo "'.$fallback[1]['label'].'", que nenhuma condição, fórmula ou regra usa.', 'operations' => [
            ['op' => 'remove_form_field', 'stage' => $fallback[0], 'key' => $fallback[1]['key']],
        ]];
    }

    /**
     * Fluxo completo de exemplo (B08, `#mock:new_flow`): reaproveita a `etapa_1`, três etapas novas com uma decisão, campos de vários tipos,
     * responsáveis por grupos que existem e a descrição e o ícone do fluxo. Só vale para um fluxo novo e em branco.
     *
     * @param  array<string,mixed>  $context
     * @return array{text:string, operations:list<array<string,mixed>>}
     */
    private function newFlowMock(array $context): array
    {
        if (($context['isNewFlow'] ?? false) !== true) {
            return ['text' => 'Este exemplo só vale para um fluxo recém-criado e ainda em branco.', 'operations' => []];
        }
        $groups = array_values(array_map(fn ($g) => (string) $g['key'], (array) ($context['groups'] ?? [])));
        if ($groups === []) {
            return ['text' => 'Não há grupos cadastrados para indicar quem executa cada etapa. Peça a quem administra para cadastrar os grupos e tente de novo.', 'operations' => []];
        }
        $group = fn (int $n): string => $groups[$n % count($groups)];
        $info = array_filter([
            'op' => 'set_flow_info',
            'description' => empty($context['flow']['description']) ? 'Pedido de compra de material com aprovação do gestor e, acima de 5 mil reais, do financeiro.' : null,
            'icon' => empty($context['flow']['icon']) && in_array('clipboard-check', (array) ($context['iconIds'] ?? []), true) ? 'clipboard-check' : null,
        ], fn ($v) => $v !== null);
        $operations = [
            ['op' => 'rename_stage', 'stage' => 'etapa_1', 'name' => 'Solicitação de compra', 'description' => 'Quem precisa do material descreve o que quer comprar e o valor.'],
            ['op' => 'set_assignee', 'stage' => 'etapa_1', 'mode' => 'group', 'group' => $group(0)],
            ['op' => 'add_form_field', 'stage' => 'etapa_1', 'field' => ['key' => 'descricao_material', 'label' => 'Descrição do material', 'type' => 'textarea', 'required' => true]],
            ['op' => 'add_form_field', 'stage' => 'etapa_1', 'field' => ['key' => 'valor_total', 'label' => 'Valor total', 'type' => 'currency', 'required' => true, 'min' => 0]],
            ['op' => 'add_form_field', 'stage' => 'etapa_1', 'field' => ['key' => 'anexo_cotacao', 'label' => 'Cotação', 'type' => 'file']],
            ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Aprovação do gestor', 'type' => 'user_task', 'after' => 'etapa_1', 'assignment' => ['mode' => 'requester_manager', 'fallbackGroup' => $group(0)]],
            ['op' => 'add_stage', 'ref' => 'new:2', 'name' => 'Valor acima de 5 mil?', 'type' => 'exclusive_gateway', 'after' => 'new:1'],
            ['op' => 'add_stage', 'ref' => 'new:3', 'name' => 'Aprovação do financeiro', 'type' => 'user_task', 'after' => 'new:2', 'assignment' => ['mode' => 'group', 'group' => $group(1)]],
            ['op' => 'add_stage', 'ref' => 'new:4', 'name' => 'Compras executa', 'type' => 'user_task', 'after' => 'new:3', 'assignment' => ['mode' => 'group', 'group' => $group(2)]],
            ['op' => 'remove_route', 'from' => 'new:2', 'to' => 'fim'],
            ['op' => 'set_route', 'from' => 'new:2', 'to' => 'new:3', 'label' => 'Acima de 5 mil', 'condition' => ['match' => 'all', 'rules' => [['field' => 'valor_total', 'operator' => 'gt', 'value' => 5000]]]],
            ['op' => 'set_route', 'from' => 'new:2', 'to' => 'new:4', 'label' => 'Caso contrário', 'default' => true],
            ['op' => 'add_form_field', 'stage' => 'new:1', 'field' => ['key' => 'parecer_gestor', 'label' => 'Parecer do gestor', 'type' => 'textarea']],
            ['op' => 'add_form_field', 'stage' => 'new:3', 'field' => ['key' => 'parecer_financeiro', 'label' => 'Parecer do financeiro', 'type' => 'textarea']],
            ['op' => 'add_form_field', 'stage' => 'new:4', 'field' => ['key' => 'numero_pedido', 'label' => 'Número do pedido de compra', 'type' => 'textfield', 'required' => true]],
        ];
        if (count($info) > 1) {
            $operations[] = $info;
        }

        return ['text' => 'Montei o fluxo de compra de material: a solicitação (etapa 1) segue para o gestor, uma decisão por valor, o financeiro acima de 5 mil e, por fim, Compras. Assumi o limite de 5 mil reais, que o gestor aprova antes do financeiro e que Compras fecha o pedido; confirme os grupos responsáveis antes de publicar.', 'operations' => $operations];
    }

    /**
     * Propostas simuladas de campos novos (B06): lista de opções, CPF, campo calculado e regra de exibição.
     *
     * @param  array<string,mixed>  $context
     * @return array{text:string, operations:list<array<string,mixed>>}
     */
    private function fieldMock(string $marker, array $context): array
    {
        $task = null;
        $taken = [];
        foreach ($context['stages'] ?? [] as $stage) {
            foreach ($stage['fields'] ?? [] as $f) {
                $taken[(string) $f['key']] = true;
            }
            if ($task === null && ($stage['type'] ?? null) === 'user_task') {
                $task = $stage;
            }
        }
        if ($task === null) {
            return ['text' => 'O fluxo ainda não tem uma tarefa com formulário para receber o campo.', 'operations' => []];
        }
        $key = function (string $base) use (&$taken): string {
            $candidate = $base;
            for ($n = 2; isset($taken[$candidate]); $n++) {
                $candidate = $base.'_'.$n;
            }
            $taken[$candidate] = true;

            return $candidate;
        };
        $add = fn (array $field) => ['op' => 'add_form_field', 'stage' => $task['key'], 'field' => $field];
        $expenseOptions = [['label' => 'Passagem'], ['label' => 'Hospedagem'], ['label' => 'Alimentação'], ['label' => 'Outro']];

        if ($marker === 'field_cpf') {
            return ['text' => 'Proponho um campo de CPF obrigatório. O CPF é tratado como dado sensível.', 'operations' => [
                $add(['key' => $key('cpf_solicitante'), 'label' => 'CPF do solicitante', 'type' => 'cpf', 'required' => true]),
            ]];
        }
        if ($marker === 'field_calculated') {
            $quantity = $key('quantidade');
            $price = $key('preco_unitario');
            $total = $key('valor_total');

            return ['text' => 'Proponho quantidade, preço unitário e um valor total calculado (quantidade × preço).', 'operations' => [
                $add(['key' => $quantity, 'label' => 'Quantidade', 'type' => 'number', 'required' => true, 'min' => 1]),
                $add(['key' => $price, 'label' => 'Preço unitário', 'type' => 'currency', 'required' => true]),
                $add(['key' => $total, 'label' => 'Valor total', 'type' => 'currency', 'calculation' => ['op' => 'multiply', 'args' => [['field' => $quantity], ['field' => $price]]]]),
            ]];
        }
        $type = $key('tipo_despesa');
        if ($marker === 'field_select') {
            return ['text' => 'Proponho uma lista com quatro tipos de despesa.', 'operations' => [
                $add(['key' => $type, 'label' => 'Tipo de despesa', 'type' => 'select', 'required' => true, 'options' => $expenseOptions]),
            ]];
        }

        return ['text' => 'Proponho o tipo de despesa e uma justificativa que só aparece quando o tipo é "Outro".', 'operations' => [
            $add(['key' => $type, 'label' => 'Tipo de despesa', 'type' => 'select', 'required' => true, 'options' => $expenseOptions]),
            $add(['key' => $key('justificativa'), 'label' => 'Justificativa', 'type' => 'textarea', 'visible' => ['show' => true, 'conjunction' => 'all', 'conditions' => [['field' => $type, 'operator' => 'isEqual', 'value' => 'Outro']]]]),
        ]];
    }

    /**
     * Propostas simuladas de formulário (B16): organizar em seções (`#mock:layout`), incluir um pacote
     * pronto (`#mock:package`) e criar um campo de consulta externa (`#mock:lookup`). Sempre com chaves
     * que existem no contexto; sem o que a operação exige, responde só em texto.
     *
     * @param  array<string,mixed>  $context
     * @return array{text:string, operations:list<array<string,mixed>>}
     */
    private function formMock(string $marker, array $context): array
    {
        $task = null;
        $tops = [];
        foreach ((array) ($context['stages'] ?? []) as $stage) {
            $own = array_values(array_filter((array) ($stage['fields'] ?? []), fn ($f) => empty($f['parent'])));
            if (($stage['type'] ?? null) === 'user_task' && $own !== []) {
                $task = $stage;
                $tops = $own;
                break;
            }
        }
        if ($task === null) {
            return ['text' => 'O fluxo ainda não tem uma tarefa com campos no formulário para essa mudança.', 'operations' => []];
        }
        if ($marker === 'layout') {
            if (self::mockLayoutHasConditional((array) ($task['layout'] ?? []))) {
                return ['text' => 'O formulário tem condição de exibição em um painel, grupo de campos ou colunas: reorganizar mudaria a visibilidade dos campos. Tire a condição no editor para reorganizar.', 'operations' => []];
            }
            $half = (int) ceil(count($tops) / 2);
            $first = array_slice($tops, 0, $half);
            $rest = array_slice($tops, $half);
            $sections = [['title' => 'Dados principais', 'fieldKeys' => array_column($first, 'key')]];
            if (count($first) > 1) {
                $sections[0]['columns'] = 2;
            }
            if ($rest !== []) {
                $sections[] = ['title' => 'Dados complementares', 'fieldKeys' => array_column($rest, 'key')];
            }

            return ['text' => 'Proponho organizar o formulário da etapa "'.$task['name'].'" em seções, sem mudar nenhum campo.', 'operations' => [
                ['op' => 'layout_form', 'stage' => $task['key'], 'sections' => $sections],
            ]];
        }
        if ($marker === 'package') {
            $ready = array_values(array_filter((array) ($context['formPackages'] ?? []), fn ($p) => ! empty($p['ready'])));
            $pkg = $ready[0] ?? null;
            if ($pkg === null) {
                return ['text' => 'Não há pacote de formulário ativo com bloco pronto para incluir (o plano de ação aparece aqui quando o pacote está ativo).', 'operations' => []];
            }
            if (($pkg['key'] ?? null) === 'action-plan' && collect($tops)->contains(fn ($f) => ($f['key'] ?? null) === 'acoes')) {
                return ['text' => 'O plano de ação já está no formulário desta etapa.', 'operations' => []];
            }

            return ['text' => 'Proponho incluir o pacote "'.$pkg['name'].'" no formulário da etapa "'.$task['name'].'".', 'operations' => [
                ['op' => 'use_form_package', 'stage' => $task['key'], 'package' => $pkg['key']],
            ]];
        }
        if (! in_array('ax2012', array_column((array) ($context['formPackages'] ?? []), 'key'), true)) {
            return ['text' => 'A consulta externa precisa do pacote Integração ativo: ative-o em Configurações para incluir um campo de consulta.', 'operations' => []];
        }
        $source = null;
        foreach ((array) ($context['lookupSources'] ?? []) as $candidate) {
            $fillable = array_values(array_filter((array) ($candidate['fields'] ?? []), fn ($f) => empty($f['serverOnly'])));
            if ($fillable !== []) {
                $source = [$candidate, $fillable[0]];
                break;
            }
        }
        if ($source === null) {
            return ['text' => 'Não há fonte de consulta ativa e autorizada nesta organização.', 'operations' => []];
        }
        [$def, $sourceField] = $source;
        $taken = array_column($tops, 'key');
        $key = 'consulta';
        for ($n = 2; in_array($key, $taken, true); $n++) {
            $key = 'consulta_'.$n;
        }

        return ['text' => 'Proponho um campo de consulta na etapa "'.$task['name'].'" que preenche "'.$tops[0]['label'].'" com "'.$sourceField['label'].'".', 'operations' => [
            ['op' => 'add_lookup_field', 'stage' => $task['key'], 'field' => ['key' => $key, 'label' => 'Consulta'], 'source' => $def['key'], 'fill' => [$sourceField['key'] => $tops[0]['key']]],
        ]];
    }

    /** Algum contêiner da árvore de layout do contexto tem condição (B16, mesma regra do validador)? */
    private static function mockLayoutHasConditional(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['kind'] ?? 'field') !== 'field' && ! empty($node['conditional'])) {
                return true;
            }
            if (self::mockLayoutHasConditional((array) ($node['children'] ?? []))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Propostas simuladas de regra de decisão e visibilidade (B15): tabela de alçada com três linhas e
     * ligação à atribuição de uma etapa (`#mock:decision_table`); visibilidade por grupo (`#mock:visibility`).
     *
     * @param  array<string,mixed>  $context
     * @return array{text:string, operations:list<array<string,mixed>>}
     */
    private function decisionMock(string $marker, array $context): array
    {
        $tasks = array_values(array_filter((array) ($context['stages'] ?? []), fn ($s) => ($s['type'] ?? null) === 'user_task'));
        if ($marker === 'visibility') {
            $target = $tasks[1] ?? null;
            $group = $context['groups'][0] ?? null;
            if ($target === null || $group === null) {
                return ['text' => $tasks === [] ? 'O fluxo ainda não tem uma tarefa para restringir a visibilidade.' : 'A etapa de abertura não pode ter visibilidade restrita, e este fluxo não tem outra tarefa; crie uma depois da abertura.', 'operations' => []];
            }

            return ['text' => 'Proponho deixar a etapa "'.$target['name'].'" visível só para o grupo '.$group['name'].'.', 'operations' => [
                ['op' => 'set_stage_visibility', 'stage' => $target['key'], 'visibility' => ['show' => true, 'by' => 'people', 'groups' => [$group['key']]]],
            ]];
        }
        $task = $tasks[0] ?? null;
        if ($task === null) {
            return ['text' => 'O fluxo ainda não tem uma tarefa para ligar à regra.', 'operations' => []];
        }
        $valueField = null;
        foreach ((array) $task['fields'] as $f) {
            if (empty($f['parent']) && in_array($f['type'] ?? null, ['currency', 'number'], true)) {
                $valueField = $f['key'];
                break;
            }
        }
        $operations = [];
        if ($valueField === null) {
            $taken = array_column((array) $task['fields'], 'key');
            $valueField = 'valor_pedido';
            for ($n = 2; in_array($valueField, $taken, true); $n++) {
                $valueField = 'valor_pedido_'.$n;
            }
            $operations[] = ['op' => 'add_form_field', 'stage' => $task['key'], 'field' => ['key' => $valueField, 'label' => 'Valor do pedido', 'type' => 'currency', 'required' => true]];
        }
        $operations[] = ['op' => 'create_decision_table', 'ref' => 'table:1', 'name' => 'Alçada de aprovação',
            'inputs' => [['key' => 'valor', 'label' => 'Valor do pedido', 'type' => 'currency']],
            'rows' => [
                ['conditions' => ['valor' => '<= 5.000,00'], 'result' => 'Gestor'],
                ['conditions' => ['valor' => '> 5.000,00 e <= 20.000,00'], 'result' => 'Diretor'],
                ['conditions' => ['valor' => '> 20.000,00'], 'result' => 'Comitê'],
            ],
            'defaultResult' => 'Comitê'];
        $groups = array_column((array) ($context['groups'] ?? []), 'key');
        $assignee = ['op' => 'set_assignee', 'stage' => $task['key'], 'mode' => 'decision_table', 'decisionTableId' => 'table:1', 'inputs' => ['valor' => $valueField]];
        if ($groups !== []) {
            $assignee['fallbackGroup'] = $groups[0];
            $assignee['resultGroupMap'] = [
                'Gestor' => $groups[0],
                'Diretor' => $groups[1] ?? $groups[0],
                'Comitê' => $groups[2] ?? $groups[count($groups) - 1],
            ];
        }
        $operations[] = $assignee;

        return ['text' => 'Proponho a regra de alçada (até 5 mil o gestor, de 5 a 20 mil o diretor, acima o comitê), criada como rascunho, e ligo a etapa "'.$task['name'].'" a ela. Publique a regra em Regras de decisão para ela valer.', 'operations' => $operations];
    }

    /**
     * Propostas simuladas de "Quem executa" por campo (`#mock:assignee_field`) e por regra de decisão (`#mock:assignee_decision`).
     *
     * @param  array<string,mixed>  $context
     * @return array{text:string, operations:list<array<string,mixed>>}
     */
    private function assigneeMock(string $marker, array $context): array
    {
        $tasks = array_values(array_filter($context['stages'] ?? [], fn ($s) => ($s['type'] ?? null) === 'user_task'));
        $fallback = $context['groups'][0]['key'] ?? null;

        if ($marker === 'assignee_field') {
            $ref = $context['userRefs'][0] ?? null;
            if ($ref === null) {
                return ['text' => 'Para atribuir por campo, inclua antes uma consulta de colaborador que preencha uma referência de usuário.', 'operations' => []];
            }
            $target = $this->reachableTask($tasks, (array) ($ref['stages'] ?? []), (array) ($context['routes'] ?? []));
            if ($target === null) {
                return ['text' => 'Para atribuir por campo, é preciso uma tarefa depois da etapa que preenche a referência de usuário.', 'operations' => []];
            }
            $op = ['op' => 'set_assignee', 'stage' => $target['key'], 'mode' => 'field', 'fields' => [$ref['key']]];
            if ($fallback !== null) {
                $op['fallbackGroup'] = $fallback;
            }

            return ['text' => 'Proponho atribuir a etapa "'.$target['name'].'" à pessoa indicada em "'.$ref['label'].'".', 'operations' => [$op]];
        }

        $table = $context['decisionTables'][0] ?? null;
        if ($table === null) {
            return ['text' => 'Não há regra de decisão publicada disponível neste ambiente.', 'operations' => []];
        }
        $nonSensitive = [];
        foreach ($context['stages'] ?? [] as $s) {
            foreach ($s['fields'] ?? [] as $f) {
                if (empty($f['sensitive'])) {
                    $nonSensitive[] = (string) $f['key'];
                }
            }
        }
        $target = $tasks[1] ?? $tasks[0] ?? null;
        if ($target === null || $nonSensitive === []) {
            return ['text' => 'Para atribuir por regra de decisão, o fluxo precisa de uma tarefa e campos não sensíveis para mapear as colunas.', 'operations' => []];
        }
        $inputs = [];
        foreach ((array) ($table['inputs'] ?? []) as $in) {
            $colKey = (string) ($in['key'] ?? '');
            $inputs[$colKey] = in_array($colKey, $nonSensitive, true) ? $colKey : $nonSensitive[0];
        }
        $op = ['op' => 'set_assignee', 'stage' => $target['key'], 'mode' => 'decision_table', 'decisionTableId' => $table['id'], 'inputs' => $inputs];
        if ($fallback !== null) {
            $op['fallbackGroup'] = $fallback;
        }
        $firstResult = $table['results'][0] ?? null;
        if ($fallback !== null && $firstResult !== null) {
            $op['resultGroupMap'] = [$firstResult => $fallback];
        }

        return ['text' => 'Proponho atribuir a etapa "'.$target['name'].'" pela regra de decisão "'.$table['name'].'".', 'operations' => [$op]];
    }

    /**
     * @param  list<array<string,mixed>>  $tasks
     * @param  list<string>  $origins
     * @param  list<array<string,mixed>>  $routes
     * @return array<string,mixed>|null
     */
    private function reachableTask(array $tasks, array $origins, array $routes): ?array
    {
        $edges = [];
        foreach ($routes as $r) {
            if (! empty($r['from']) && ! empty($r['to'])) {
                $edges[(string) $r['from']][] = (string) $r['to'];
            }
        }
        foreach ($tasks as $task) {
            foreach ($origins as $origin) {
                if ($origin === $task['key']) {
                    continue;
                }
                $seen = [];
                $queue = [$origin];
                while ($queue !== []) {
                    $curr = array_shift($queue);
                    foreach ($edges[$curr] ?? [] as $next) {
                        if ($next === $task['key']) {
                            return $task;
                        }
                        if (! isset($seen[$next])) {
                            $seen[$next] = true;
                            $queue[] = $next;
                        }
                    }
                }
            }
        }

        return null;
    }

    public function ping(): void {}
}
