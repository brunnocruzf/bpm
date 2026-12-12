<?php

namespace App\Ai;

use App\Approval\MultiApproval;
use App\CallFlow\CallFlowConfig;
use App\Flow\SimpleApproval;
use App\Notifications\NotificationTemplate;
use App\Support\ApiProblem;

/**
 * Regras das configurações de etapa que o agente propõe (B14): chamar outro fluxo, aprovação por várias pessoas e e-mail ao
 * responsável. Trabalha só sobre a definição que vai no contexto (AiContextBuilder): nunca lê solicitação, pessoa nem o texto de
 * e-mail gravado. O que não pode ser aplicado lança AiProposalRejected com a frase que a pessoa vê; o que fica por completar volta
 * como pendência do item.
 */
final class AiStageSpec
{
    public const NOTIFY_POLICIES = ['members', 'group_mailbox'];

    /** Valores do e-mail de exemplo: fictícios e marcados. Fluxo, etapa e grupo vêm da definição. */
    public const EXAMPLE = [
        'organizacao' => 'Organização (exemplo)',
        'protocolo' => 'ABC-000123/26 (exemplo)',
        'responsavel' => 'Pessoa responsável (exemplo)',
        'prazo' => '15/01/2027 18:00 (exemplo)',
        'link' => '[link da tarefa, com login (exemplo)]',
    ];

    /**
     * `callFlow` de uma etapa nova de chamar fluxo. Recusa: fluxo fora de `callableFlows` (só publicado e implantado, nunca o próprio
     * nem um que chame este de volta), campo inexistente em qualquer lado do mapeamento, campo que recebe dois valores, saída sem
     * espera e mais de 50 pares. Pendência: fluxo ainda não escolhido e entrada obrigatória do fluxo chamado sem origem.
     *
     * @param  array<string,array<string,mixed>>  $callable  fluxos que podem ser chamados (contexto), por chave
     * @param  array<string,string>  $fields  campos deste fluxo (chave → rótulo), inclusive os criados na mesma proposta
     * @return array{config:array{flowKey:?string,version:?int,wait:bool,inputs:list<array{from:string,to:string}>,outputs:list<array{from:string,to:string}>},preview:array{flowKey:?string,flowName:?string,wait:bool,inputs:list<array<string,string>>,outputs:list<array<string,string>>},pending:list<string>}
     *
     * @throws AiProposalRejected
     */
    public static function callFlow(mixed $raw, array $callable, array $fields): array
    {
        $raw ??= [];
        if (! is_array($raw) || array_diff(array_keys($raw), ['flowKey', 'version', 'wait', 'inputs', 'outputs']) !== []) {
            throw new AiProposalRejected('invalid', 'Configuração inválida da chamada de fluxo: informe só o fluxo chamado, se a etapa espera ele terminar e os campos de entrada e de saída.');
        }
        $wait = $raw['wait'] ?? true;
        if (! is_bool($wait)) {
            throw new AiProposalRejected('invalid', 'Informe se a etapa espera o fluxo chamado terminar (verdadeiro ou falso).');
        }
        $inputs = self::pairs($raw['inputs'] ?? [], 'entrada');
        $outputs = self::pairs($raw['outputs'] ?? [], 'saída');
        $key = $raw['flowKey'] ?? null;
        if ($key === null) {
            if ($inputs !== [] || $outputs !== [] || isset($raw['version'])) {
                throw new AiProposalRejected('invalid', 'Escolha o fluxo chamado antes de ligar os campos de entrada e de saída.');
            }

            return [
                'config' => ['flowKey' => null, 'version' => null, 'wait' => $wait, 'inputs' => [], 'outputs' => []],
                'preview' => ['flowKey' => null, 'flowName' => null, 'wait' => $wait, 'inputs' => [], 'outputs' => []],
                'pending' => ['Escolha o fluxo que a etapa vai chamar.'],
            ];
        }
        $flow = is_string($key) ? ($callable[$key] ?? null) : null;
        if ($flow === null) {
            throw new AiProposalRejected('invalid', 'O fluxo chamado precisa estar publicado e não pode ser este fluxo nem um que chame este de volta: o agente só chama fluxos da lista de fluxos que podem ser chamados.');
        }
        $name = (string) ($flow['name'] ?? $key);
        $version = $raw['version'] ?? null;
        if ($version !== null && $version !== ($flow['version'] ?? null)) {
            throw new AiProposalRejected('invalid', 'O agente chama a versão publicada mais recente do fluxo "'.$name.'". Para fixar outra versão, ajuste a etapa no editor.');
        }
        /** @var array<string,array{label:string,required:bool}> $opening */
        $opening = [];
        foreach ((array) ($flow['inputs'] ?? []) as $in) {
            $opening[(string) $in['key']] = ['label' => (string) ($in['label'] ?? $in['key']), 'required' => (bool) ($in['required'] ?? false)];
        }
        $childFields = [];
        foreach ((array) ($flow['outputs'] ?? []) as $out) {
            $childFields[(string) $out['key']] = (string) ($out['label'] ?? $out['key']);
        }

        $fed = [];
        $inPreview = [];
        foreach ($inputs as $pair) {
            if (! isset($fields[$pair['from']])) {
                throw new AiProposalRejected('invalid', 'O campo "'.$pair['from'].'" não existe neste fluxo: o agente só envia ao fluxo chamado campos que existem.');
            }
            if (! isset($opening[$pair['to']])) {
                throw new AiProposalRejected('invalid', 'O campo "'.$pair['to'].'" não existe no formulário de abertura do fluxo "'.$name.'".');
            }
            if (isset($fed[$pair['to']])) {
                throw new AiProposalRejected('invalid', 'O campo "'.$opening[$pair['to']]['label'].'" do fluxo "'.$name.'" recebe mais de um valor.');
            }
            $fed[$pair['to']] = true;
            $inPreview[] = ['from' => $pair['from'], 'fromLabel' => $fields[$pair['from']], 'to' => $pair['to'], 'toLabel' => $opening[$pair['to']]['label']];
        }
        if ($outputs !== [] && ! $wait) {
            throw new AiProposalRejected('invalid', 'Campos de saída só valem quando a etapa espera o fluxo chamado terminar.');
        }
        $stored = [];
        $outPreview = [];
        foreach ($outputs as $pair) {
            if (! isset($childFields[$pair['from']])) {
                throw new AiProposalRejected('invalid', 'O campo "'.$pair['from'].'" não existe nos formulários do fluxo "'.$name.'".');
            }
            if (! isset($fields[$pair['to']])) {
                throw new AiProposalRejected('invalid', 'O campo "'.$pair['to'].'" não existe neste fluxo, então não há onde guardar o valor que volta.');
            }
            if (isset($stored[$pair['to']])) {
                throw new AiProposalRejected('invalid', 'O campo "'.$fields[$pair['to']].'" deste fluxo recebe mais de um valor do fluxo chamado.');
            }
            $stored[$pair['to']] = true;
            $outPreview[] = ['from' => $pair['from'], 'fromLabel' => $childFields[$pair['from']], 'to' => $pair['to'], 'toLabel' => $fields[$pair['to']]];
        }
        $missing = [];
        foreach ($opening as $inKey => $in) {
            if ($in['required'] && ! isset($fed[$inKey])) {
                $missing[] = '«'.$in['label'].'»';
            }
        }

        return [
            'config' => ['flowKey' => $key, 'version' => $version, 'wait' => $wait, 'inputs' => $inputs, 'outputs' => $outputs],
            'preview' => ['flowKey' => $key, 'flowName' => $name, 'wait' => $wait, 'inputs' => $inPreview, 'outputs' => $outPreview],
            'pending' => $missing === [] ? [] : ['Faltam entradas obrigatórias do fluxo chamado: '.implode(', ', $missing).'.'],
        ];
    }

    /**
     * Frase da etapa nova: "abre uma solicitação de "Cadastro de fornecedor" e espera ela terminar; envia 1 campo".
     *
     * @param  array{flowName:?string,wait:bool,inputs:list<mixed>,outputs:list<mixed>}  $preview
     */
    public static function describeCallFlow(array $preview): string
    {
        if ($preview['flowName'] === null) {
            return 'abre uma solicitação de outro fluxo, ainda a escolher';
        }
        $parts = [];
        if (($n = count($preview['inputs'])) > 0) {
            $parts[] = 'envia '.$n.($n === 1 ? ' campo' : ' campos');
        }
        if (($n = count($preview['outputs'])) > 0) {
            $parts[] = 'traz '.$n.($n === 1 ? ' campo' : ' campos').' de volta';
        }

        return 'abre uma solicitação de "'.$preview['flowName'].'" '.($preview['wait'] ? 'e espera ela terminar' : 'e segue sem esperar').($parts !== [] ? '; '.implode(' e ', $parts) : '');
    }

    /**
     * Aprovação por várias pessoas pedida pelo agente (o bloco `multiApproval` de `add_stage` ou as propriedades de `set_multi_approval`).
     * Recusa: lista de pessoas, grupo ou campo inexistente, modo ou regra fora da lista, mínimo fora de 1 a 20 e propriedade desconhecida.
     * Pendência: grupo ou campo dos aprovadores ainda não escolhido. O campo de decisão só é conferido aqui pela existência; se ele é
     * mesmo uma escolha Aprovar/Reprovar, o validador confere depois de ler a proposta inteira (o campo pode vir mais adiante).
     *
     * @param  array<string,mixed>  $raw
     * @param  array<string,mixed>|null  $current  configuração atual da etapa (contexto) ou null
     * @param  array<string,string>  $groups  chave → nome
     * @param  array<string,string>  $personFields  campos de pessoa ou de consulta de colaborador do fluxo (chave → rótulo)
     * @param  array<string,string>  $stageFields  campos do formulário da etapa (chave → rótulo), inclusive os criados na proposta
     * @return array{patch:array<string,mixed>,config:array<string,mixed>,pending:list<string>}
     *
     * @throws AiProposalRejected
     */
    public static function multiApproval(array $raw, ?array $current, array $groups, array $personFields, array $stageFields): array
    {
        if (array_diff(array_keys($raw), ['approvers', 'mode', 'rule', 'rejectEndsNow', 'showWho', 'decisionField']) !== []) {
            throw new AiProposalRejected('invalid', 'A aprovação por várias pessoas traz uma propriedade que o agente não aplica: use aprovadores, modo, regra, se uma reprovação encerra a etapa, se o aprovador vê quem já votou e o campo de decisão.');
        }
        $patch = [];
        if (array_key_exists('approvers', $raw)) {
            $patch['approvers'] = self::approvers($raw['approvers'], $groups, $personFields);
        }
        if (array_key_exists('mode', $raw)) {
            if (! in_array($raw['mode'], MultiApproval::MODES, true)) {
                throw new AiProposalRejected('invalid', 'Modo de aprovação inválido: os aprovadores votam todos ao mesmo tempo (parallel) ou um de cada vez (sequential).');
            }
            $patch['mode'] = $raw['mode'];
        }
        if (array_key_exists('rule', $raw)) {
            $patch['rule'] = self::rule($raw['rule']);
        }
        foreach (['rejectEndsNow' => 'se uma reprovação já encerra a etapa', 'showWho' => 'se o aprovador vê quem já votou'] as $prop => $what) {
            if (array_key_exists($prop, $raw)) {
                if (! is_bool($raw[$prop])) {
                    throw new AiProposalRejected('invalid', 'Informe '.$what.' (verdadeiro ou falso).');
                }
                $patch[$prop] = $raw[$prop];
            }
        }
        if (array_key_exists('decisionField', $raw)) {
            $decision = $raw['decisionField'];
            if ($decision !== null && (! is_string($decision) || ! isset($stageFields[$decision]))) {
                throw new AiProposalRejected('invalid', 'O campo de decisão "'.(is_scalar($decision) ? $decision : '').'" não existe no formulário da etapa.');
            }
            $patch['decisionField'] = $decision;
        }
        $config = array_replace(self::defaults(), $current ?? [], $patch);
        $approvers = (array) $config['approvers'];
        $pending = match (true) {
            ($approvers['source'] ?? null) === 'group' && ($approvers['group'] ?? null) === null => ['Escolha o grupo dos aprovadores.'],
            ($approvers['source'] ?? null) === 'field' && ($approvers['field'] ?? null) === null => ['Escolha o campo de pessoa que indica os aprovadores.'],
            default => [],
        };

        return ['patch' => $patch, 'config' => $config, 'pending' => $pending];
    }

    /** @return array{approvers:array<string,mixed>,mode:string,rule:array<string,mixed>,rejectEndsNow:bool,showWho:bool,decisionField:null} */
    public static function defaults(): array
    {
        return MultiApproval::defaults() + ['decisionField' => null];
    }

    /**
     * Bloco da prévia: frase em português ("Precisam aprovar todos os membros do grupo Compras, em paralelo."), aprovadores (tipo e
     * nome), modo e regra.
     *
     * @param  array<string,mixed>  $config
     * @param  array<string,string>  $groups
     * @param  array<string,string>  $fieldLabels
     * @return array{text:string,approvers:array{kind:string,name:?string},mode:string,rule:array<string,mixed>,rejectEndsNow:bool}
     */
    public static function presentMultiApproval(array $config, array $groups, array $fieldLabels): array
    {
        $a = (array) ($config['approvers'] ?? []);
        $kind = (string) ($a['source'] ?? 'group');
        $name = match ($kind) {
            'group' => isset($a['group']) ? ($groups[$a['group']] ?? (string) $a['group']) : null,
            'field' => isset($a['field']) ? ($fieldLabels[$a['field']] ?? (string) $a['field']) : null,
            default => null,
        };
        // [todos/todas, artigo, plural, singular]
        [$every, $article, $plural, $singular] = match ($kind) {
            'group' => ['todos', 'os', 'membros do grupo '.($name ?? 'a escolher'), 'membro do grupo '.($name ?? 'a escolher')],
            'field' => ['todas', 'as', 'pessoas indicadas no campo '.($name === null ? 'a escolher' : '"'.$name.'"'), 'pessoa indicada no campo '.($name === null ? 'a escolher' : '"'.$name.'"')],
            default => ['todas', 'as', 'pessoas escolhidas na etapa', 'pessoa escolhida na etapa'],
        };
        $rule = (array) ($config['rule'] ?? ['type' => 'all']);
        $min = (int) ($rule['min'] ?? 1);
        $text = match ($rule['type'] ?? 'all') {
            'majority' => 'Decide a maioria d'.$article.' '.$plural,
            'first' => 'Decide a primeira resposta entre '.$article.' '.$plural,
            'min' => 'Precisam aprovar pelo menos '.$min.' '.($min === 1 ? $singular : $plural),
            default => 'Precisam aprovar '.$every.' '.$article.' '.$plural,
        };
        $mode = (string) ($config['mode'] ?? 'parallel');
        $text .= $mode === 'sequential' ? ', em sequência' : ', em paralelo';
        $rejectEndsNow = ! empty($config['rejectEndsNow']);
        if ($rejectEndsNow) {
            $text .= '; uma reprovação já reprova a etapa';
        }

        return ['text' => $text.'.', 'approvers' => ['kind' => $kind, 'name' => $name], 'mode' => $mode, 'rule' => $rule, 'rejectEndsNow' => $rejectEndsNow];
    }

    /** @param array<string,mixed> $field campo no formato do contexto (type, options [{label, value}], multiple?) */
    public static function isDecisionChoice(array $field): bool
    {
        $options = array_values(array_filter((array) ($field['options'] ?? []), 'is_array'));

        return SimpleApproval::choice(['type' => $field['type'] ?? '', 'values' => $options, 'data' => ['values' => $options], 'multiple' => ! empty($field['multiple'])]) !== null;
    }

    /**
     * O formulário tem um campo de escolha obrigatório com as opções Aprovar e Reprovar (a mesma regra de MultiApproval::decisionChoice
     * quando a etapa não fixa o campo de decisão).
     *
     * @param  list<array<string,mixed>>  $fields  campos da etapa (contexto e os criados na proposta)
     */
    public static function hasDecision(array $fields): bool
    {
        foreach ($fields as $f) {
            if (empty($f['parent']) && ! empty($f['required']) && self::isDecisionChoice($f)) {
                return true;
            }
        }

        return false;
    }

    /**
     * E-mail ao responsável (`set_stage_notification`): liga ou desliga e, se pedido, troca assunto, corpo e a regra para tarefa de grupo.
     * Os textos passam pelo NotificationTemplate (só os placeholders permitidos, {{link}} obrigatório no corpo, nada de código); a recusa
     * dele vira recusa da proposta com a mesma mensagem.
     *
     * @param  array<string,mixed>  $op
     * @return array{enabled:bool,subject:?string,body:?string,groupPolicy:?string}
     *
     * @throws AiProposalRejected
     */
    public static function notification(array $op): array
    {
        if (array_diff(array_keys($op), ['op', 'stage', 'enabled', 'subject', 'body', 'groupPolicy']) !== []) {
            throw new AiProposalRejected('invalid', 'O agente só liga ou desliga o e-mail ao responsável e define o assunto, o corpo e, em tarefa de grupo, quem recebe.');
        }
        if (! is_bool($op['enabled'] ?? null)) {
            throw new AiProposalRejected('invalid', 'Informe se o e-mail ao responsável fica ligado ou desligado.');
        }
        $texts = [];
        foreach (['subject' => 'o assunto', 'body' => 'o corpo'] as $prop => $what) {
            if (! array_key_exists($prop, $op)) {
                continue;
            }
            if (! is_string($op[$prop]) || trim(strip_tags($op[$prop])) === '') {
                throw new AiProposalRejected('invalid', 'Texto inválido para '.$what.' do e-mail.');
            }
            $texts[$prop] = $op[$prop];
        }
        $policy = $op['groupPolicy'] ?? null;
        if ($policy !== null && ! in_array($policy, self::NOTIFY_POLICIES, true)) {
            throw new AiProposalRejected('invalid', 'Em tarefa de grupo, o e-mail vai a cada membro (members) ou à caixa do grupo (group_mailbox).');
        }
        if ($texts !== []) {
            try {
                $valid = NotificationTemplate::validate($texts['subject'] ?? null, $texts['body'] ?? null);
            } catch (ApiProblem $e) {
                $messages = [];
                foreach ($e->errors as $list) {
                    array_push($messages, ...array_map('strval', (array) $list));
                }
                throw new AiProposalRejected('invalid', 'O texto do e-mail não pode ser usado. '.implode(' ', array_values(array_unique($messages))));
            }
            $texts = array_intersect_key($valid, $texts);
        }

        return ['enabled' => $op['enabled'], 'subject' => $texts['subject'] ?? null, 'body' => $texts['body'] ?? null, 'groupPolicy' => $policy];
    }

    /**
     * Assunto e corpo renderizados com valores de exemplo: protocolo, pessoa, prazo, link e organização são fictícios e marcados;
     * fluxo, etapa e grupo vêm da definição. Nunca dado de solicitação.
     *
     * @return array{subjectExample:string,bodyExample:string}
     */
    public static function notificationExample(string $subject, string $body, string $flowName, string $stageName, ?string $groupName): array
    {
        $vars = self::EXAMPLE + ['fluxo' => $flowName, 'etapa' => $stageName, 'grupo' => $groupName ?? 'Grupo responsável (exemplo)'];

        return ['subjectExample' => NotificationTemplate::render($subject, $vars, true), 'bodyExample' => NotificationTemplate::render($body, $vars)];
    }

    /**
     * @return array<string,mixed>
     *
     * @throws AiProposalRejected
     */
    private static function approvers(mixed $raw, array $groups, array $personFields): array
    {
        if (! is_array($raw)) {
            throw new AiProposalRejected('invalid', 'Informe de onde vêm os aprovadores: de um grupo (group) ou de um campo de pessoa do formulário (field).');
        }
        if (($raw['source'] ?? null) === 'list' || array_key_exists('users', $raw)) {
            throw new AiProposalRejected('invalid', 'O agente não escolhe pessoas: os aprovadores vêm de um grupo ou de um campo de pessoa do formulário. Uma lista de pessoas se monta no editor.');
        }
        $source = $raw['source'] ?? null;
        if (! in_array($source, ['group', 'field'], true) || array_diff(array_keys($raw), ['source', $source]) !== []) {
            throw new AiProposalRejected('invalid', 'Informe de onde vêm os aprovadores: de um grupo (group) ou de um campo de pessoa do formulário (field).');
        }
        $value = $raw[$source] ?? null;
        if ($source === 'group') {
            if ($value !== null && (! is_string($value) || ! isset($groups[$value]))) {
                throw new AiProposalRejected('invalid', 'O grupo "'.(is_scalar($value) ? $value : '').'" não existe. O agente não cria grupos: use um grupo cadastrado.');
            }

            return ['source' => 'group', 'group' => $value];
        }
        if ($value !== null && (! is_string($value) || ! isset($personFields[$value]))) {
            throw new AiProposalRejected('invalid', 'O campo dos aprovadores precisa ser um campo de pessoa (ou de consulta de colaborador) que já existe neste fluxo.');
        }

        return ['source' => 'field', 'field' => $value];
    }

    /**
     * @return array{type:string,min?:int}
     *
     * @throws AiProposalRejected
     */
    private static function rule(mixed $raw): array
    {
        if (! is_array($raw) || ! in_array($raw['type'] ?? null, MultiApproval::RULES, true) || array_diff(array_keys($raw), ['type', 'min']) !== []) {
            throw new AiProposalRejected('invalid', 'Regra de aprovação inválida: todos aprovam (all), maioria (majority), primeira resposta (first) ou um mínimo de aprovações (min).');
        }
        if ($raw['type'] !== 'min') {
            if (array_key_exists('min', $raw)) {
                throw new AiProposalRejected('invalid', 'O mínimo de aprovações só vale na regra de mínimo (min).');
            }

            return ['type' => (string) $raw['type']];
        }
        $min = $raw['min'] ?? null;
        if (! is_int($min) || $min < 1 || $min > MultiApproval::MAX_APPROVERS) {
            throw new AiProposalRejected('invalid', 'O mínimo de aprovações deve ser de 1 a '.MultiApproval::MAX_APPROVERS.'.');
        }

        return ['type' => 'min', 'min' => $min];
    }

    /**
     * @return list<array{from:string,to:string}>
     *
     * @throws AiProposalRejected
     */
    private static function pairs(mixed $list, string $what): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            throw new AiProposalRejected('invalid', 'Campos de '.$what.' inválidos: use uma lista de pares com o campo de origem (from) e o de destino (to).');
        }
        if (count($list) > CallFlowConfig::MAX_PAIRS) {
            throw new AiProposalRejected('invalid', 'No máximo '.CallFlowConfig::MAX_PAIRS.' campos de '.$what.' por chamada.');
        }
        $out = [];
        foreach ($list as $pair) {
            if (! is_array($pair) || array_diff(array_keys($pair), ['from', 'to']) !== [] || ! is_string($pair['from'] ?? null) || ! is_string($pair['to'] ?? null) || $pair['from'] === '' || $pair['to'] === '') {
                throw new AiProposalRejected('invalid', 'Campos de '.$what.' inválidos: cada par liga um campo de origem (from) a um de destino (to).');
            }
            $out[] = ['from' => $pair['from'], 'to' => $pair['to']];
        }

        return $out;
    }
}
