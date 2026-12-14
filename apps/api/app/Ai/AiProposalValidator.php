<?php

namespace App\Ai;

use App\Decision\DecisionCell;
use App\Decision\DecisionRuntime;
use App\Flow\ConditionCompiler;
use App\Flow\StageVisibility;
use App\Forms\FormioSchema;
use App\Notifications\NotificationTemplate;
use App\Packages\FormPackages;
use App\Support\SensitiveData;
use InvalidArgumentException;

/**
 * Valida o documento de operações do provedor (ADR-0030) contra a definição do rascunho e o transforma nos itens da
 * proposta. Tudo ou nada: qualquer referência a etapa, campo, operador, grupo, regra de decisão ou tipo inexistente
 * recusa a proposta inteira. Nunca executa texto livre: só as operações da lista fechada abaixo.
 */
final class AiProposalValidator
{
    public const OPS = ['add_stage', 'set_route', 'remove_route', 'set_assignee', 'add_form_field', 'update_form_field', 'rename_stage', 'set_stage_sla', 'set_flow_info', 'remove_stage', 'remove_form_field', 'set_stage_notification', 'set_stage_return', 'set_multi_approval', 'layout_form', 'use_form_package', 'add_lookup_field', 'create_decision_table', 'set_gateway_decision', 'set_stage_visibility', 'note'];

    /** Tipos que `add_stage` aceita; `call_flow` e `multi_approval` (B14) nascem pelo StageService como integração e tarefa. */
    private const STAGE_TYPES = ['user_task', 'exclusive_gateway', 'parallel_gateway', 'service_task', 'timer', 'end', 'call_flow', 'multi_approval'];

    private const SLA_UNITS = ['hours', 'days', 'business_hours', 'business_days'];

    private const MODES = ['group', 'field', 'requester', 'requester_manager', 'decision_table'];

    private const MODE_NAMES = [
        'requester' => 'Quem abriu a solicitação',
        'requester_manager' => 'Gestor de quem abriu',
        'field' => 'Por campo',
        'decision_table' => 'Por regra de decisão',
    ];

    /**
     * Recusas que não são erro de referência e sim uma escolha de desenho do fluxo: só a pessoa decide como resolver.
     * `AiAgentService::settle` usa isto para o agente PERGUNTAR em vez de insistir numa proposta corrigida.
     *
     * @var list<string>
     */
    public const DESIGN_CHOICE_HINTS = [
        'Condições em rotas só saem de uma decisão',
        '"Caso contrário" (default) só existe em uma decisão',
    ];

    public static function isDesignChoice(string $message): bool
    {
        foreach (self::DESIGN_CHOICE_HINTS as $hint) {
            if (str_contains($message, $hint)) {
                return true;
            }
        }

        return false;
    }

    public const MAX_OPERATIONS = 25;

    /** Fluxo novo a partir de uma descrição (B08): a proposta inteira pode ter mais mudanças. */
    public const MAX_OPERATIONS_NEW_FLOW = 40;

    /** @var array<string,array{name:string,description?:string,new?:true,type:string,kind?:string,group:?string,assignment:array<string,mixed>,fields:list<array<string,mixed>>,config:array<string,mixed>,extras?:array{description:?string,operation:?string,timer:?array<string,mixed>,callFlow:mixed,multiApproval:mixed}}> chave (ou ref) → etapa */
    private array $stages = [];

    /** @var list<string> ordem posicional das etapas existentes */
    private array $stageOrder = [];

    /** @var array<string,string> */
    private array $groups = [];

    /** @var array<string,string> grupos arquivados do contexto (08): chave → nome do arquivamento; recusados em novas escolhas */
    private array $archivedGroups = [];

    /** @var array<string,string> ref → id do item que a cria */
    private array $refItem = [];

    /** @var array<string,string> campo → rótulo (para descrever condições) */
    private array $fieldLabels = [];

    /** @var list<array{from:?string,to:?string,label:?string,condition:?array,default:bool}> */
    private array $routes = [];

    /** @var array<string,array<string,true>> grafo efetivo de alcançabilidade (com etapas e rotas da proposta) */
    private array $effectiveEdges = [];

    /** @var array<string,array<string,true>> rotas depois das etapas novas e antes das operações de rota: as ligações que o serviço cria sozinho ao inserir uma etapa */
    private array $addedEdges = [];

    /** @var array<string,string> chave → rótulo das operações de integração ativas (contexto) */
    private array $operations = [];

    /** @var array<string,string> campo → tipo */
    private array $fieldTypes = [];

    /** @var array<string,true> campos sensíveis que não podem alimentar regra de decisão */
    private array $sensitiveFields = [];

    /** @var array<string,true> campos que alimentam uma regra de decisão (gateway ou "Quem executa") */
    private array $decisionFields = [];

    /** `true` enquanto o item de remoção de uma etapa a consulta (a remoção não conflita consigo mesma). */
    private bool $resolvingRemoval = false;

    /** @var array<string,true> etapas que a própria proposta remove (B07) */
    private array $removingStages = [];

    /** @var array<string,true> campos que a própria proposta remove, por "etapa:chave" (B07) */
    private array $removingFields = [];

    /** @var array{new:bool,description:?string,icon:?string,iconIds:list<string>} dados do fluxo no contexto (só fluxo novo) */
    private array $flowInfo = ['new' => false, 'description' => null, 'icon' => null, 'iconIds' => []];

    /** @var array<string,array{label:string,stages:list<string>}> referências de usuário derivadas de FlowGraph::userRefFields() */
    private array $userRefs = [];

    /** @var array<string,array{id:string,name:string,inputs:array<string,array{key:string,label:string,type:string}>,results:list<string>}> regras publicadas por id em minúsculas */
    private array $decisionTables = [];

    private bool $calendar = false;

    /** @var array<string,array<string,mixed>> fluxos que podem ser chamados como subprocesso (B14), por chave */
    private array $callableFlows = [];

    /** @var array<string,string> campos criados na proposta (chave → rótulo), lidos antes dos itens: a chamada de fluxo pode citar um campo criado depois dela */
    private array $proposedFields = [];

    /** @var array<string,array<string,string>> campos criados na proposta por etapa (etapa → chave → rótulo), sem as colunas de repetidor */
    private array $proposedStageFields = [];

    /** @var array<string,array<string,string>> chaves de topo de blocos de pacote da proposta por etapa (B16): o layout pode citá-las, mas elas não contam como colisão para o próprio pacote */
    private array $proposedPackageFields = [];

    /** @var array<string,bool> devolução pedida na proposta, por etapa (B14) */
    private array $returnChanges = [];

    /** @var array<string,true> etapas que viram aprovação por várias pessoas nesta proposta (B14) */
    private array $approvalStages = [];

    /** @var array<string,array{name:string,description:string,ready:bool}> pacotes de formulário ativos (contexto, B16), por chave */
    private array $formPackages = [];

    /** @var array<string,array{label:string,system:string,fields:array<string,array{label:string,serverOnly:bool}>}> fontes de consulta ativas (contexto, B16), por chave */
    private array $lookupSources = [];

    /** @var array<string,array{name:string,inputs:array<string,array{label:string,type:string}>,results:list<string>}> regras criadas nesta proposta por ref "table:N" (B15) */
    private array $proposedTables = [];

    /** @var array<string,true> refs de regra já validadas nesta proposta (B15) */
    private array $createdTableRefs = [];

    /** @var array<string,string> chave da etapa → id (ou ref) da regra do gateway, lido antes dos itens (B15) */
    private array $gatewayDecisions = [];

    /** Etapa de abertura (a tarefa logo depois do início): preenchida por quem abre a solicitação. */
    private ?string $openingKey = null;

    /** Nome do fluxo (só para o e-mail de exemplo). */
    private ?string $flowName = null;

    /**
     * @param  list<mixed>  $operations
     * @param  array<string,mixed>  $context  AiContextBuilder::build
     * @return list<array<string,mixed>> itens da proposta (com `op` normalizada e `dependsOn`)
     *
     * @throws AiProposalRejected
     */
    public function validate(array $operations, array $context, int $maxOperations = self::MAX_OPERATIONS): array
    {
        if ($operations === []) {
            throw new AiProposalRejected('invalid', 'A resposta não trouxe nenhuma mudança.');
        }
        if (count($operations) > $maxOperations) {
            throw new AiProposalRejected('invalid', 'A proposta tem mudanças demais para revisar de uma vez.');
        }
        // a instância pode ser reaproveitada (avaliação, worker de longa vida): cada validação começa do zero
        $this->stages = $this->stageOrder = $this->groups = $this->archivedGroups = $this->refItem = $this->fieldLabels = $this->routes = $this->effectiveEdges = $this->addedEdges = $this->operations = $this->fieldTypes = $this->sensitiveFields = $this->userRefs = $this->decisionTables = $this->decisionFields = $this->removingStages = $this->removingFields = $this->formPackages = $this->lookupSources = [];
        $this->callableFlows = $this->proposedFields = $this->proposedStageFields = $this->proposedPackageFields = $this->proposedTables = $this->createdTableRefs = $this->gatewayDecisions = $this->returnChanges = $this->approvalStages = [];
        $this->calendar = false;
        $this->openingKey = null;
        $this->flowName = is_string($context['flow']['name'] ?? null) ? $context['flow']['name'] : null;
        $this->flowInfo = [
            'new' => ($context['isNewFlow'] ?? false) === true,
            'description' => is_string($context['flow']['description'] ?? null) && trim($context['flow']['description']) !== '' ? $context['flow']['description'] : null,
            'icon' => is_string($context['flow']['icon'] ?? null) && $context['flow']['icon'] !== '' ? $context['flow']['icon'] : null,
            'iconIds' => array_values(array_filter((array) ($context['iconIds'] ?? []), 'is_string')),
        ];
        $this->load($context);
        foreach ($operations as $op) {
            if (! is_array($op) || ! in_array($op['op'] ?? null, self::OPS, true)) {
                throw new AiProposalRejected('unsupported', 'A resposta pede algo que o agente não faz.');
            }
        }
        // referências provisórias primeiro: uma rota, atribuição ou campo pode citar uma etapa criada mais adiante na lista
        foreach ($operations as $i => $op) {
            if ($op['op'] === 'add_stage') {
                $this->declareStage($op, 'i'.($i + 1));
            }
        }
        foreach ($operations as $op) {
            if ($op['op'] === 'remove_stage' && is_string($op['stage'] ?? null)) {
                $this->removingStages[$op['stage']] = true;
            }
            if ($op['op'] === 'remove_form_field' && is_string($op['stage'] ?? null) && is_string($op['key'] ?? null)) {
                $this->removingFields[$op['stage'].':'.$op['key']] = true;
            }
            // B14: o que a chamada de fluxo, a devolução e a aprovação precisam saber da proposta inteira, em qualquer ordem
            // B16: o campo de consulta também nasce na proposta; o layout pode citar campo criado depois dele
            if (in_array($op['op'], ['add_form_field', 'add_lookup_field'], true) && is_array($op['field'] ?? null) && is_string($op['field']['key'] ?? null) && is_string($op['stage'] ?? null)) {
                $label = is_string($op['field']['label'] ?? null) ? trim($op['field']['label']) : $op['field']['key'];
                $this->proposedFields[$op['field']['key']] = $label;
                if (empty($op['parent'])) {
                    $this->proposedStageFields[$op['stage']][$op['field']['key']] = $label;
                }
            }
            if ($op['op'] === 'use_form_package' && is_string($op['stage'] ?? null) && is_string($op['package'] ?? null)) {
                // B16: as chaves de topo do bloco contam como campos criados na proposta (o layout pode citá-las),
                // mas ficam fora de proposedStageFields para não parecerem colisão para o próprio pacote
                foreach (self::blockTopFields($op['package']) as $key => $label) {
                    $this->proposedPackageFields[$op['stage']][$key] = $label;
                    $this->proposedFields[$key] ??= $label;
                }
            }
            if ($op['op'] === 'set_stage_return' && is_string($op['stage'] ?? null) && is_bool($op['allowReturn'] ?? null)) {
                $this->returnChanges[$op['stage']] = $op['allowReturn'];
            }
            if ($op['op'] === 'add_stage' && ($op['type'] ?? null) === 'multi_approval' && is_string($op['ref'] ?? null)) {
                $this->approvalStages[$op['ref']] = true;
            }
            if ($op['op'] === 'set_multi_approval' && is_string($op['stage'] ?? null)) {
                $this->approvalStages[$op['stage']] = true;
            }
            // B15: regras criadas na proposta e decisões de gateway, legíveis em qualquer ordem
            if ($op['op'] === 'create_decision_table' && is_string($op['ref'] ?? null) && is_array($op['inputs'] ?? null)) {
                $inputs = [];
                foreach ($op['inputs'] as $in) {
                    if (is_array($in) && is_string($in['key'] ?? null) && $in['key'] !== '') {
                        $inputs[$in['key']] = ['label' => (string) ($in['label'] ?? $in['key']), 'type' => (string) ($in['type'] ?? 'string')];
                    }
                }
                $results = [];
                foreach ((array) ($op['rows'] ?? []) as $row) {
                    $r = is_array($row) ? trim((string) ($row['result'] ?? '')) : '';
                    if ($r !== '' && ! in_array($r, $results, true)) {
                        $results[] = $r;
                    }
                }
                $default = trim((string) ($op['defaultResult'] ?? ''));
                if ($default !== '' && ! in_array($default, $results, true)) {
                    $results[] = $default;
                }
                $this->proposedTables[$op['ref']] = [
                    'name' => is_string($op['name'] ?? null) ? trim($op['name']) : $op['ref'],
                    'inputs' => $inputs,
                    'results' => $results,
                ];
            }
            if ($op['op'] === 'set_gateway_decision' && is_string($op['stage'] ?? null)) {
                $refOrId = $op['ref'] ?? $op['decisionTableId'] ?? null;
                if (is_string($refOrId) && $refOrId !== '') {
                    $this->gatewayDecisions[$op['stage']] = $refOrId;
                }
            }
        }
        $this->buildEffectiveEdges($operations);
        $items = [];
        foreach ($operations as $i => $op) {
            $item = match ($op['op']) {
                'add_stage' => $this->stageItem($op),
                'set_route' => $this->routeItem($op),
                'remove_route' => $this->removeRouteItem($op),
                'set_assignee' => $this->assigneeItem($op),
                'update_form_field' => $this->updateFieldItem($op),
                'rename_stage' => $this->renameStageItem($op),
                'set_stage_sla' => $this->slaItem($op),
                'set_flow_info' => $this->flowInfoItem($op),
                'remove_stage' => $this->removeStageItem($op),
                'remove_form_field' => $this->removeFieldItem($op),
                'add_form_field' => $this->fieldItem($op),
                'set_stage_notification' => $this->notificationItem($op),
                'set_stage_return' => $this->returnItem($op),
                'set_multi_approval' => $this->multiApprovalItem($op),
                'layout_form' => $this->layoutItem($op),
                'use_form_package' => $this->packageItem($op),
                'add_lookup_field' => $this->lookupItem($op),
                'create_decision_table' => $this->createTableItem($op),
                'set_gateway_decision' => $this->gatewayItem($op),
                'set_stage_visibility' => $this->visibilityItem($op),
                default => $this->textItem($op),
            };
            $items[] = ['id' => 'i'.($i + 1), 'selected' => true, 'pending' => [], ...$item];
        }
        // decisão nova só fica completa com condição nas saídas: sem item `condition` partindo dela, avisa antes de aplicar
        foreach ($items as $n => $item) {
            if ($item['type'] === 'stage' && $item['preview']['kind'] === 'exclusive_gateway'
                && ! collect($items)->contains(fn ($o) => $o['type'] === 'condition' && $o['preview']['stageKey'] === $item['preview']['stageKey'])) {
                $items[$n]['pending'][] = 'Defina a condição de cada saída da decisão.';
            }
        }

        return $this->approvalPending($this->decisionWiring($this->formWiring($items)));
    }

    /**
     * Aprovação por várias pessoas (B14), conferida com a proposta inteira: o campo de decisão fixado precisa ser uma escolha
     * Aprovar/Reprovar (senão recusa); sem campo fixado, o formulário precisa de uma escolha obrigatória assim, e "Quem executa"
     * fica no modo grupo (senão pendência no último item que mexe na aprovação da etapa).
     *
     * @param  list<array<string,mixed>>  $items
     * @return list<array<string,mixed>>
     */
    private function approvalPending(array $items): array
    {
        $last = [];
        foreach ($items as $n => $item) {
            $op = $item['op'];
            if ($op['op'] === 'set_multi_approval') {
                $last[(string) $op['stage']] = $n;
            } elseif ($op['op'] === 'add_stage' && $op['type'] === 'multi_approval') {
                $last[(string) $op['ref']] = $n;
            }
        }
        foreach ($last as $stageKey => $n) {
            $stage = $this->stages[$stageKey];
            $decision = $stage['config']['multiApproval']['decisionField'] ?? null;
            if (is_string($decision)) {
                $field = collect($stage['fields'])->first(fn ($f) => ($f['key'] ?? null) === $decision && empty($f['parent']));
                if ($field === null || ! AiStageSpec::isDecisionChoice($field)) {
                    throw new AiProposalRejected('invalid', 'O campo "'.($field['label'] ?? $decision).'" não serve como decisão da aprovação: use um campo de escolha com as opções Aprovar e Reprovar.');
                }
            } elseif (! AiStageSpec::hasDecision($stage['fields'])) {
                $items[$n]['pending'][] = 'Inclua no formulário da etapa um campo de escolha obrigatório com as opções Aprovar e Reprovar.';
            }
            if (($stage['assignment']['mode'] ?? 'group') !== 'group') {
                $items[$n]['pending'][] = 'Deixe "Quem executa?" no modo grupo: na aprovação por várias pessoas, quem aprova é definido na própria etapa.';
            }
        }

        return $items;
    }

    /** @param array<string,mixed> $context */
    private function load(array $context): void
    {
        foreach ($context['groups'] ?? [] as $g) {
            $this->groups[$g['key']] = $g['name'];
        }
        foreach ((array) ($context['archivedGroups'] ?? []) as $g) {
            if (is_array($g) && is_string($g['key'] ?? null) && $g['key'] !== '') {
                $this->archivedGroups[$g['key']] = (string) ($g['name'] ?? $g['key']);
            }
        }
        foreach ($context['stages'] ?? [] as $s) {
            $rawAssignment = $s['assignment'] ?? ['mode' => 'group'];
            $assignment = is_array($rawAssignment) ? $rawAssignment : ['mode' => (string) $rawAssignment];
            $this->stageOrder[] = $s['key'];
            $this->stages[$s['key']] = [
                'description' => $s['description'] ?? '',
                'name' => $s['name'],
                'type' => $s['type'],
                'group' => $s['group'],
                'assignment' => $assignment,
                'fields' => $s['fields'],
                'config' => (array) ($s['config'] ?? []),
                'layout' => (array) ($s['layout'] ?? []),
            ];
            foreach ($s['fields'] as $f) {
                $fKey = (string) $f['key'];
                $fType = (string) ($f['type'] ?? '');
                $this->fieldLabels[$fKey] = $f['label'];
                $this->fieldTypes[$fKey] = $fType;
                if (SensitiveData::isSensitive(['key' => $fKey, 'type' => $fType, 'properties' => ! empty($f['sensitive']) ? ['tmsaSensitive' => 'true'] : []])) {
                    $this->sensitiveFields[$fKey] = true;
                }
                if (! empty($f['userRef']) && $fType !== 'person') {
                    $this->userRefs[$fKey] ??= ['label' => (string) $f['label'], 'stages' => []];
                    $this->userRefs[$fKey]['stages'][] = $s['key'];
                }
            }
        }
        foreach ((array) ($context['decisionFields'] ?? []) as $fieldKey) {
            if (is_string($fieldKey) && $fieldKey !== '') {
                $this->decisionFields[$fieldKey] = true;
            }
        }
        foreach ($context['stages'] ?? [] as $s) {
            $assignment = $s['assignment'] ?? null;
            if (is_array($assignment) && ($assignment['mode'] ?? null) === 'decision_table') {
                foreach ((array) ($assignment['inputs'] ?? []) as $fieldKey) {
                    if (is_string($fieldKey) && $fieldKey !== '') {
                        $this->decisionFields[$fieldKey] = true;
                    }
                }
            }
        }
        foreach ($context['userRefs'] ?? [] as $r) {
            $key = $r['key'] ?? null;
            if (! is_string($key) || $key === '' || ($r['userRef'] ?? true) !== true || ($this->fieldTypes[$key] ?? null) === 'person') {
                continue;
            }
            $stages = array_values(array_unique(array_filter(array_map('strval', (array) ($r['stages'] ?? [])))));
            $this->userRefs[$key] = ['label' => (string) ($r['label'] ?? $key), 'stages' => $stages];
        }
        foreach ($context['decisionTables'] ?? [] as $dt) {
            $id = strtolower((string) ($dt['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $inputs = [];
            foreach ((array) ($dt['inputs'] ?? []) as $in) {
                $colKey = (string) ($in['key'] ?? '');
                if ($colKey !== '') {
                    $inputs[$colKey] = [
                        'key' => $colKey,
                        'label' => (string) ($in['label'] ?? $colKey),
                        'type' => (string) ($in['type'] ?? 'string'),
                    ];
                }
            }
            $this->decisionTables[$id] = [
                'id' => (string) $dt['id'],
                'name' => (string) ($dt['name'] ?? $dt['id']),
                'inputs' => $inputs,
                'results' => array_values(array_map('strval', (array) ($dt['results'] ?? []))),
            ];
        }
        $this->routes = $context['routes'] ?? [];
        foreach ($context['operations'] ?? [] as $o) {
            $this->operations[$o['key']] = (string) $o['label'];
        }
        $this->calendar = (bool) ($context['businessCalendar'] ?? false);
        foreach ((array) ($context['callableFlows'] ?? []) as $flow) {
            if (is_array($flow) && is_string($flow['key'] ?? null)) {
                $this->callableFlows[$flow['key']] = $flow;
            }
        }
        // B16: pacotes de formulário ativos e fontes de consulta ativas (só definição, vindas do contexto)
        foreach ((array) ($context['formPackages'] ?? []) as $p) {
            if (is_array($p) && is_string($p['key'] ?? null) && $p['key'] !== '') {
                $this->formPackages[$p['key']] = [
                    'name' => (string) ($p['name'] ?? $p['key']),
                    'description' => (string) ($p['description'] ?? ''),
                    'ready' => ($p['ready'] ?? false) === true,
                ];
            }
        }
        foreach ((array) ($context['lookupSources'] ?? []) as $src) {
            if (! is_array($src) || ! is_string($src['key'] ?? null) || $src['key'] === '') {
                continue;
            }
            $fields = [];
            foreach ((array) ($src['fields'] ?? []) as $f) {
                if (is_array($f) && is_string($f['key'] ?? null) && $f['key'] !== '') {
                    $fields[$f['key']] = ['label' => (string) ($f['label'] ?? $f['key']), 'serverOnly' => ($f['serverOnly'] ?? false) === true];
                }
            }
            $this->lookupSources[$src['key']] = [
                'label' => (string) ($src['label'] ?? $src['key']),
                'system' => (string) ($src['system'] ?? ''),
                'fields' => $fields,
            ];
        }
        // etapa de abertura: a tarefa logo depois do início, quando ele tem uma saída só (a mesma regra de FlowGraph::openingStage)
        $starts = array_keys(array_filter($this->stages, fn ($s) => $s['type'] === 'start'));
        if (count($starts) === 1) {
            $outs = array_values(array_filter($this->routes, fn ($r) => ($r['from'] ?? null) === $starts[0]));
            $target = count($outs) === 1 ? (string) ($outs[0]['to'] ?? '') : '';
            if (($this->stages[$target]['type'] ?? null) === 'user_task') {
                $this->openingKey = $target;
            }
        }
    }

    /**
     * Simula as conexões após `add_stage`, `remove_route` e `set_route` da proposta (espelhando StageService::wireNewStage e
     * AiProposalApplier::routes) para validar alcançabilidade de referências de usuário no modo `field`.
     *
     * @param  list<array<string,mixed>>  $operations
     */
    private function buildEffectiveEdges(array $operations): void
    {
        $order = $this->stageOrder;
        $edges = [];
        foreach ($this->routes as $r) {
            if (! empty($r['from']) && ! empty($r['to'])) {
                $edges[(string) $r['from']][(string) $r['to']] = true;
            }
        }
        foreach ($operations as $op) {
            if (($op['op'] ?? null) !== 'add_stage') {
                continue;
            }
            $ref = $op['ref'];
            $type = $op['type'];
            $firstEnd = null;
            foreach ($order as $k) {
                if (($this->stages[$k]['type'] ?? null) === 'end') {
                    $firstEnd = $k;
                    break;
                }
            }
            $after = is_string($op['after'] ?? null) ? $op['after'] : null;
            if ($after === null) {
                foreach (array_reverse($order) as $k) {
                    if (($this->stages[$k]['type'] ?? null) !== 'end') {
                        $after = $k;
                        break;
                    }
                }
            }
            if ($after !== null && ($pos = array_search($after, $order, true)) !== false) {
                array_splice($order, $pos + 1, 0, [$ref]);
            } else {
                $order[] = $ref;
            }
            if ($after !== null && ! isset($this->stages[$after])) {
                continue;
            }
            if ($after !== null && in_array($this->stages[$after]['type'], ['exclusive_gateway', 'parallel_gateway'], true)) {
                $edges[$after][$ref] = true;
                if ($type !== 'end' && $firstEnd !== null) {
                    $edges[$ref][$firstEnd] = true;
                }

                continue;
            }
            if ($type === 'end') {
                continue;
            }
            if ($after !== null && $this->stages[$after]['type'] !== 'end' && count($edges[$after] ?? []) === 1) {
                $oldTarget = (string) array_key_first($edges[$after]);
                unset($edges[$after][$oldTarget]);
                $edges[$after][$ref] = true;
                $edges[$ref][$oldTarget] = true;
            } elseif ($firstEnd !== null) {
                $edges[$ref][$firstEnd] = true;
            }
        }
        $this->addedEdges = $edges;
        foreach ($operations as $op) {
            $kind = $op['op'] ?? null;
            if ($kind !== 'remove_route' && $kind !== 'set_route') {
                continue;
            }
            $from = $op['from'] ?? null;
            $to = $op['to'] ?? null;
            if (! is_string($from) || ! is_string($to) || ! isset($this->stages[$from], $this->stages[$to])) {
                continue;
            }
            if ($kind === 'remove_route') {
                unset($edges[$from][$to]);

                continue;
            }
            if (! in_array($this->stages[$from]['type'], ['exclusive_gateway', 'parallel_gateway'], true)) {
                $edges[$from] = [];
            }
            $edges[$from][$to] = true;
        }
        $this->effectiveEdges = $edges;
    }

    private function reaches(string $fromKey, string $toKey): bool
    {
        if ($fromKey === $toKey) {
            return false;
        }
        $seen = [];
        $queue = [$fromKey];
        while ($queue !== []) {
            $curr = array_shift($queue);
            foreach (array_keys($this->effectiveEdges[$curr] ?? []) as $next) {
                if ($next === $toKey) {
                    return true;
                }
                if (! isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        return false;
    }

    /** @param array<string,mixed> $op */
    private function declareStage(array $op, string $itemId): void
    {
        $ref = $op['ref'] ?? null;
        if (! is_string($ref) || ! preg_match('/^new:\d{1,3}$/', $ref) || isset($this->stages[$ref])) {
            throw new AiProposalRejected('invalid', 'Etapa nova com referência inválida ou repetida.');
        }
        $name = is_string($op['name'] ?? null) ? trim($op['name']) : '';
        if ($name === '' || mb_strlen($name) > 120) {
            throw new AiProposalRejected('invalid', 'Etapa nova sem nome válido.');
        }
        if (! in_array($op['type'] ?? null, self::STAGE_TYPES, true)) {
            throw new AiProposalRejected('invalid', 'Tipo de etapa que o editor não oferece.');
        }
        $kind = (string) $op['type'];
        // chamar fluxo é uma integração e aprovação por várias pessoas é uma tarefa (StageService::add): o resto da proposta as trata assim
        $type = match ($kind) {
            'call_flow' => 'service_task',
            'multi_approval' => 'user_task',
            default => $kind,
        };
        $extras = $this->stageExtras($op, $kind);
        $this->stages[$ref] = ['new' => true, 'name' => $name, 'type' => $type, 'kind' => $kind, 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'description' => (string) $extras['description'], 'config' => [], 'extras' => $extras];
        $this->refItem[$ref] = $itemId;
    }

    private function stage(mixed $key, string $what = 'Etapa'): array
    {
        if (! is_string($key) || ! isset($this->stages[$key])) {
            throw new AiProposalRejected('invalid', $what.' inexistente no rascunho.');
        }
        if ($this->removingStages !== [] && isset($this->removingStages[$key]) && ! $this->resolvingRemoval) {
            throw new AiProposalRejected('invalid', 'A etapa "'.$this->stages[$key]['name'].'" é removida nesta mesma proposta: ela não pode receber outras mudanças nem rotas.');
        }

        return $this->stages[$key];
    }

    /** @return list<string> */
    private function deps(string ...$keys): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($k) => $this->refItem[$k] ?? null, $keys))));
    }

    /** Grupo arquivado não pode ser escolhido em proposta nova (08); a leitura histórica continua valendo. */
    private function assertGroupNotArchived(mixed $key): void
    {
        if (is_string($key) && isset($this->archivedGroups[$key])) {
            throw new AiProposalRejected('invalid', 'O grupo "'.$this->archivedGroups[$key].'" está arquivado e não pode ser escolhido em propostas novas. Escolha um grupo ativo.');
        }
    }

    /** Aprovadores por grupo arquivado não podem ser escolhidos para uma aprovação nova (08). */
    private function assertApproversGroupNotArchived(mixed $approvers): void
    {
        if (is_array($approvers) && ($approvers['source'] ?? null) === 'group') {
            $this->assertGroupNotArchived($approvers['group'] ?? null);
        }
    }

    /**
     * Valida os 5 modos de "Quem executa" e devolve a regra normalizada, o bloco de preview e eventuais resultados sem grupo.
     *
     * @param  array<string,mixed>  $input
     * @return array{rule:array<string,mixed>,preview:array<string,mixed>,missingResults:list<string>}
     */
    private function assignee(array $input, string $stageType, string $targetStageKey, bool $isSetAssignee = false): array
    {
        $allowedEnvelope = $isSetAssignee
            ? ['op', 'stage', 'mode', 'group', 'fallbackGroup', 'excludeRequester', 'fields', 'decisionTableId', 'inputs', 'resultGroupMap']
            : ['mode', 'group', 'fallbackGroup', 'excludeRequester', 'fields', 'decisionTableId', 'inputs', 'resultGroupMap'];
        if (array_diff(array_keys($input), $allowedEnvelope) !== []) {
            throw new AiProposalRejected('invalid', 'Propriedade desconhecida em "Quem executa".');
        }
        $mode = $input['mode'] ?? 'group';
        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            throw new AiProposalRejected('invalid', 'Modo de "Quem executa" inexistente.');
        }
        if ($stageType !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só tarefas têm "Quem executa".');
        }
        $allowedForMode = match ($mode) {
            'group' => ['mode', 'group', 'fallbackGroup'],
            'requester' => ['mode', 'fallbackGroup'],
            'requester_manager' => ['mode', 'fallbackGroup', 'excludeRequester'],
            'field' => ['mode', 'fields', 'fallbackGroup', 'excludeRequester'],
            'decision_table' => ['mode', 'decisionTableId', 'inputs', 'fallbackGroup', 'resultGroupMap'],
        };
        if (array_diff(array_diff(array_keys($input), ['op', 'stage']), $allowedForMode) !== []) {
            throw new AiProposalRejected('invalid', 'Propriedade incompatível com o modo escolhido em "Quem executa".');
        }
        $fallbackGroup = null;
        if (array_key_exists('fallbackGroup', $input) && $input['fallbackGroup'] !== null) {
            $fg = $input['fallbackGroup'];
            $this->assertGroupNotArchived($fg);
            if (! is_string($fg) || ! isset($this->groups[$fg])) {
                throw new AiProposalRejected('invalid', 'O grupo de contingência "'.(is_scalar($fg) ? $fg : '').'" não existe. O agente não cria grupos; peça a quem administra.');
            }
            if ($mode !== 'group') {
                $fallbackGroup = $fg;
            }
        }
        if ($mode === 'group') {
            $group = $input['group'] ?? null;
            $this->assertGroupNotArchived($group);
            if (! is_string($group) || ! isset($this->groups[$group])) {
                throw new AiProposalRejected('invalid', 'O grupo "'.(is_scalar($group) ? $group : '').'" não existe. O agente não cria grupos; peça a quem administra.');
            }
            $rule = ['mode' => 'group', 'group' => $group];

            return ['rule' => $rule, 'preview' => $this->presentAssignee($rule, $group), 'missingResults' => []];
        }

        $rule = ['mode' => $mode];
        if ($fallbackGroup !== null) {
            $rule['fallbackGroup'] = $fallbackGroup;
        }
        $missingResults = [];
        if ($mode === 'requester_manager' || $mode === 'field') {
            if (array_key_exists('excludeRequester', $input)) {
                if (! is_bool($input['excludeRequester'])) {
                    throw new AiProposalRejected('invalid', 'Valor inválido para excluir quem abriu a solicitação.');
                }
                $rule['excludeRequester'] = $input['excludeRequester'];
            }
        }
        if ($mode === 'field') {
            $fields = $input['fields'] ?? null;
            if (! is_array($fields) || ! array_is_list($fields) || $fields === [] || count($fields) > 3) {
                throw new AiProposalRejected('invalid', 'Escolha de 1 a 3 campos de referência de usuário em "Quem executa".');
            }
            $seen = [];
            $normalizedFields = [];
            foreach ($fields as $fKey) {
                if (! is_string($fKey) || $fKey === '') {
                    throw new AiProposalRejected('invalid', 'Campo de referência de usuário inválido em "Quem executa".');
                }
                if (isset($seen[$fKey])) {
                    throw new AiProposalRejected('invalid', 'Não repita o mesmo campo de referência em "Quem executa".');
                }
                $seen[$fKey] = true;
                if (! isset($this->userRefs[$fKey])) {
                    throw new AiProposalRejected('invalid', isset($this->fieldLabels[$fKey])
                        ? 'O campo "'.$this->fieldLabels[$fKey].'" não é uma referência de usuário: só campos preenchidos por consulta de colaborador definem quem executa.'
                        : 'Campo de referência de usuário inexistente: '.$fKey.'.');
                }
                $feeders = array_filter($this->userRefs[$fKey]['stages'], fn (string $origin) => $this->reaches($origin, $targetStageKey));
                if ($feeders === []) {
                    throw new AiProposalRejected('invalid', 'O campo "'.$this->userRefs[$fKey]['label'].'" precisa ser preenchido em uma etapa anterior, no caminho até esta.');
                }
                $normalizedFields[] = $fKey;
            }
            $rule['fields'] = $normalizedFields;
        } elseif ($mode === 'decision_table') {
            $id = $input['decisionTableId'] ?? null;
            $table = is_string($id) ? $this->resolveTable($id) : null;
            if ($table === null) {
                throw new AiProposalRejected('invalid', 'A regra de decisão informada não existe ou ainda não tem versão publicada.');
            }
            $rawInputs = $input['inputs'] ?? null;
            if (! is_array($rawInputs)) {
                throw new AiProposalRejected('invalid', 'Informe o mapeamento completo das colunas de entrada da regra "'.$table['name'].'".');
            }
            if (array_diff(array_map('strval', array_keys($rawInputs)), array_keys($table['inputs'])) !== []) {
                throw new AiProposalRejected('invalid', 'Há uma coluna em "inputs" que não existe na regra "'.$table['name'].'".');
            }
            $normalizedInputs = [];
            foreach ($table['inputs'] as $colKey => $colInfo) {
                $fieldKey = $rawInputs[$colKey] ?? null;
                if (is_string($fieldKey)) {
                    $this->assertFieldNotRemoved($fieldKey);
                }
                if (! is_string($fieldKey) || ! isset($this->fieldLabels[$fieldKey])) {
                    throw new AiProposalRejected('invalid', 'Escolha um campo existente para a coluna "'.$colInfo['label'].'" da regra "'.$table['name'].'".');
                }
                if (isset($this->sensitiveFields[$fieldKey])) {
                    throw new AiProposalRejected('invalid', 'O campo "'.$this->fieldLabels[$fieldKey].'" é sensível e não pode alimentar a regra "'.$table['name'].'".');
                }
                $normalizedInputs[$colKey] = $fieldKey;
            }
            $rawMap = $input['resultGroupMap'] ?? [];
            if (! is_array($rawMap)) {
                throw new AiProposalRejected('invalid', 'Mapa de resultados para grupos inválido.');
            }
            $normalizedMap = [];
            foreach ($rawMap as $res => $grp) {
                $resKey = (string) $res;
                if (! in_array($resKey, $table['results'], true)) {
                    throw new AiProposalRejected('invalid', 'O resultado "'.$resKey.'" não existe na regra "'.$table['name'].'".');
                }
                $this->assertGroupNotArchived($grp);
                if (! is_string($grp) || ! isset($this->groups[$grp])) {
                    throw new AiProposalRejected('invalid', 'O grupo "'.(is_scalar($grp) ? $grp : '').'" do resultado "'.$resKey.'" não existe. O agente não cria grupos; peça a quem administra.');
                }
                $normalizedMap[$resKey] = $grp;
            }
            $missingResults = array_values(array_filter($table['results'], fn (string $r) => ! isset($normalizedMap[$r])));
            $rule['decisionTableId'] = $table['id'];
            $rule['inputs'] = $normalizedInputs;
            if ($normalizedMap !== []) {
                $rule['resultGroupMap'] = $normalizedMap;
            }
        }

        return ['rule' => $rule, 'preview' => $this->presentAssignee($rule, null), 'missingResults' => $missingResults];
    }

    /**
     * Formato uniforme do preview de "Quem executa" (`stage.preview.assignee`, `assignee.preview.before` e `assignee.preview.after`).
     *
     * @param  array<string,mixed>  $rule
     * @return array<string,mixed>
     */
    private function presentAssignee(array $rule, ?string $group): array
    {
        $mode = (string) ($rule['mode'] ?? 'group');
        if ($mode === 'group') {
            return [
                'kind' => 'group',
                'name' => $group !== null && $group !== '' ? ($this->groups[$group] ?? $group) : null,
            ];
        }
        $fg = isset($rule['fallbackGroup']) && is_string($rule['fallbackGroup']) && $rule['fallbackGroup'] !== ''
            ? ['key' => $rule['fallbackGroup'], 'name' => $this->groups[$rule['fallbackGroup']] ?? $rule['fallbackGroup']]
            : null;
        $out = [
            'kind' => $mode,
            'name' => self::MODE_NAMES[$mode] ?? $mode,
            'fallbackGroup' => $fg,
        ];
        if ($mode === 'requester_manager' || $mode === 'field') {
            $out['excludeRequester'] = (bool) ($rule['excludeRequester'] ?? false);
        }
        if ($mode === 'field') {
            $out['fields'] = array_values(array_map(
                fn (string $k) => ['key' => $k, 'label' => $this->userRefs[$k]['label'] ?? $this->fieldLabels[$k] ?? $k],
                array_map('strval', (array) ($rule['fields'] ?? [])),
            ));
        } elseif ($mode === 'decision_table') {
            $id = (string) ($rule['decisionTableId'] ?? '');
            $table = $id !== '' ? $this->resolveTable($id) : null;
            $out['decisionTable'] = [
                'id' => $table['id'] ?? $id,
                'name' => $table['name'] ?? $id,
            ];
            $rawInputs = (array) ($rule['inputs'] ?? []);
            $inputs = [];
            foreach ($table['inputs'] ?? [] as $colKey => $colInfo) {
                $fKey = isset($rawInputs[$colKey]) ? (string) $rawInputs[$colKey] : null;
                $inputs[] = [
                    'columnKey' => $colKey,
                    'columnLabel' => $colInfo['label'],
                    'fieldKey' => $fKey,
                    'fieldLabel' => $fKey !== null ? ($this->fieldLabels[$fKey] ?? $fKey) : null,
                ];
            }
            $out['inputs'] = $inputs;
            $rawMap = (array) ($rule['resultGroupMap'] ?? []);
            $resultGroupMap = [];
            $results = $table !== null ? $table['results'] : array_map('strval', array_keys($rawMap));
            foreach ($results as $res) {
                $gKey = isset($rawMap[$res]) && is_string($rawMap[$res]) ? $rawMap[$res] : null;
                $resultGroupMap[] = [
                    'result' => $res,
                    'group' => $gKey !== null ? ['key' => $gKey, 'name' => $this->groups[$gKey] ?? $gKey] : null,
                ];
            }
            $out['resultGroupMap'] = $resultGroupMap;
        }

        return $out;
    }

    /**
     * Pendências acumulativas depois de aplicar: contingência ausente em todo modo diferente de `group` (inclusive `decision_table`)
     * mais um aviso por resultado sem grupo no mapa da regra.
     *
     * @param  array{rule:array<string,mixed>,preview:array<string,mixed>,missingResults:list<string>}  $assignee
     * @return list<string>
     */
    private function assigneePending(array $assignee): array
    {
        $kind = (string) $assignee['preview']['kind'];
        if ($kind === 'group') {
            return $assignee['preview']['name'] === null ? ['Defina o grupo responsável pela etapa.'] : [];
        }
        $pending = [];
        if (($assignee['preview']['fallbackGroup'] ?? null) === null) {
            $pending[] = 'Escolha um grupo de contingência em "Quem executa".';
        }
        if ($kind === 'decision_table') {
            $tableName = (string) ($assignee['preview']['decisionTable']['name'] ?? '');
            $tableId = (string) ($assignee['preview']['decisionTable']['id'] ?? '');
            if (str_starts_with($tableId, 'table:')) {
                // B15: regra criada nesta proposta ainda não tem versão publicada
                $pending[] = 'Publique a regra «'.$tableName.'» em Regras de decisão antes de publicar este fluxo.';
            }
            foreach ($assignee['missingResults'] as $result) {
                $pending[] = 'Escolha o grupo do resultado "'.$result.'" da regra "'.$tableName.'".';
            }
        }

        return $pending;
    }

    /** @param array<string,mixed> $preview */
    private function assigneeDescription(array $preview): string
    {
        $kind = (string) $preview['kind'];
        $fg = $preview['fallbackGroup'] ?? null;
        $suffix = is_array($fg) ? ' (contingência: '.$fg['name'].')' : '';

        return match ($kind) {
            'field' => 'Quem executa passa a ser definido pelo campo '.implode(', ', array_map(fn ($f) => '"'.$f['label'].'"', (array) ($preview['fields'] ?? []))).$suffix.'.',
            'decision_table' => 'Quem executa passa a ser definido pela regra "'.($preview['decisionTable']['name'] ?? '').'"'.$suffix.'.',
            'group' => 'Quem executa passa a ser '.$preview['name'].'.',
            default => 'Quem executa passa a ser '.($kind === 'requester_manager' ? 'o gestor de quem abriu' : 'quem abriu a solicitação').$suffix.'.',
        };
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function stageItem(array $op): array
    {
        $ref = $op['ref'];
        $stage = $this->stages[$ref];
        $after = $op['after'] ?? null;
        if ($after !== null) {
            $afterStage = $this->stage($after, 'Etapa de referência');
            if ($afterStage['type'] === 'end') {
                throw new AiProposalRejected('invalid', 'Não dá para inserir uma etapa depois de um fim.');
            }
        }
        $kind = (string) ($stage['kind'] ?? $stage['type']);
        $approval = $kind === 'multi_approval';
        $assignee = null;
        $hasAssignment = isset($op['assignment']);
        if ($hasAssignment) {
            if (! is_array($op['assignment'])) {
                throw new AiProposalRejected('invalid', 'Configuração inválida de "Quem executa".');
            }
            if ($approval && ($op['assignment']['mode'] ?? null) !== 'group') {
                throw new AiProposalRejected('invalid', 'Na aprovação por várias pessoas, quem aprova é definido na própria etapa: "Quem executa?" fica no modo grupo.');
            }
            $assignee = $this->assignee($op['assignment'], $stage['type'], $ref, false);
            $this->stages[$ref]['assignment'] = $assignee['rule'];
            $this->stages[$ref]['group'] = $assignee['rule']['group'] ?? null;
        } elseif ($stage['type'] === 'user_task') {
            $assignee = ['rule' => ['mode' => 'group'], 'preview' => ['kind' => 'group', 'name' => null], 'missingResults' => []];
        }
        $types = ['user_task' => 'Tarefa', 'exclusive_gateway' => 'Decisão', 'parallel_gateway' => 'Caminhos paralelos', 'service_task' => 'Integração', 'timer' => 'Espera', 'end' => 'Fim',
            'call_flow' => 'Chamar fluxo', 'multi_approval' => 'Aprovação por várias pessoas'];
        $extras = $stage['extras'];
        // na aprovação por várias pessoas os aprovadores vêm do bloco dela: a raia não é obrigatória (FlowValidator::validateHuman)
        $pending = $assignee === null || $approval ? [] : $this->assigneePending($assignee);
        $config = [];
        $detail = '';
        if ($kind === 'call_flow') {
            $call = AiStageSpec::callFlow($extras['callFlow'], $this->callableFlows, $this->fieldLabels + $this->proposedFields);
            $config['callFlow'] = $call['preview'];
            $pending = [...$pending, ...$call['pending']];
            $this->stages[$ref]['config']['callFlow'] = ['flowKey' => $call['config']['flowKey'], 'wait' => $call['config']['wait']];
            $detail = ': '.AiStageSpec::describeCallFlow($call['preview']);
        } elseif ($stage['type'] === 'service_task') {
            $config['operation'] = $extras['operation'] === null ? null : ['key' => $extras['operation'], 'label' => $this->operations[$extras['operation']]];
            if ($extras['operation'] === null) {
                $pending[] = 'Selecione a integração executada pela etapa.';
            }
        }
        if ($approval) {
            $raw = $extras['multiApproval'] ?? [];
            if (! is_array($raw)) {
                throw new AiProposalRejected('invalid', 'Configuração inválida da aprovação por várias pessoas.');
            }
            $this->assertApproversGroupNotArchived($raw['approvers'] ?? null);
            $multi = AiStageSpec::multiApproval($raw, null, $this->groups, $this->personFields(), $this->stageFieldLabels($ref));
            $this->stages[$ref]['config']['multiApproval'] = $multi['config'];
            $config['multiApproval'] = AiStageSpec::presentMultiApproval($multi['config'], $this->groups, $this->fieldLabels + $this->proposedFields);
            $pending = [...$pending, ...$multi['pending']];
            $detail = ': '.mb_strtolower(mb_substr($config['multiApproval']['text'], 0, 1)).rtrim(mb_substr($config['multiApproval']['text'], 1), '.');
        }
        if ($stage['type'] === 'timer') {
            $config['timer'] = $extras['timer'];
        }
        $assigneeLabel = $assignee && ! empty($assignee['preview']['name'])
            ? match ($assignee['preview']['kind']) {
                'decision_table' => ', atribuída pela regra "'.($assignee['preview']['decisionTable']['name'] ?? '').'"',
                'field' => ', atribuída pelo campo '.implode(', ', array_map(fn ($f) => '"'.$f['label'].'"', (array) ($assignee['preview']['fields'] ?? []))),
                default => ', executada por '.$assignee['preview']['name'],
            }
        : '';

        return [
            'type' => 'stage', 'change' => 'new', 'label' => 'Nova etapa: "'.$stage['name'].'"', 'pending' => $pending,
            'description' => $types[$kind].($after !== null ? ' depois de "'.$this->stages[$after]['name'].'"' : '').$assigneeLabel.($extras['timer'] ? ': '.mb_strtolower(mb_substr($extras['timer']['text'], 0, 1)).mb_substr($extras['timer']['text'], 1) : '').($config['operation'] ?? null ? ': '.$config['operation']['label'] : '').$detail.'.',
            'preview' => ['stageKey' => $ref, 'name' => $stage['name'], 'kind' => $stage['type'], 'afterStageKey' => $after, 'assignee' => $assignee['preview'] ?? null]
                + ($extras['description'] !== null ? ['description' => $extras['description']] : []) + ($config !== [] ? ['config' => $config] : []),
            // o tipo pedido (call_flow, multi_approval) vai para o StageService::add, que cria a etapa com a configuração inicial dela
            'dependsOn' => $this->deps(...array_filter([$after])), 'op' => ['op' => 'add_stage', 'ref' => $ref, 'name' => $stage['name'], 'type' => $kind, 'after' => $after, 'assignment' => $hasAssignment ? $assignee['rule'] : null]
                + ($extras['description'] !== null ? ['description' => $extras['description']] : []) + ($extras['operation'] !== null ? ['operation' => $extras['operation']] : [])
                + ($extras['timer'] !== null ? ['timer' => array_diff_key($extras['timer'], ['text' => 1])] : [])
                + (isset($call) ? ['callFlow' => $call['config']] : []) + (isset($multi) ? ['multiApproval' => $multi['config']] : []),
        ];
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function routeItem(array $op): array
    {
        $from = $this->stage($op['from'] ?? null, 'Etapa de origem');
        $to = $this->stage($op['to'] ?? null, 'Etapa de destino');
        if ($op['from'] === $op['to'] || $from['type'] === 'end' || $to['type'] === 'start') {
            throw new AiProposalRejected('invalid', 'Rota inválida entre "'.$from['name'].'" e "'.$to['name'].'".');
        }
        $label = isset($op['label']) && is_string($op['label']) ? mb_substr(trim(strip_tags($op['label'])), 0, 120) : null;
        $default = (bool) ($op['default'] ?? false);
        $condition = null;
        if (! empty($op['condition'])) {
            if ($from['type'] !== 'exclusive_gateway') {
                throw new AiProposalRejected('invalid', 'Condições em rotas só saem de uma decisão. "'.$from['name'].'" é do tipo "'.$from['type'].'", não uma decisão.');
            }
            try {
                $condition = ConditionCompiler::normalize($op['condition']);
            } catch (InvalidArgumentException $e) {
                throw new AiProposalRejected('invalid', $e->getMessage());
            }
            foreach ($condition['rules'] ?? [] as $rule) {
                if ($rule['field'] === DecisionRuntime::variableFor((string) $op['from'])) {
                    // B15: saída decidida pelo resultado da regra do gateway (campo virtual do motor)
                    $this->assertDecisionResultRule((string) $op['from'], $rule);

                    continue;
                }
                if (! isset($this->fieldLabels[$rule['field']])) {
                    throw new AiProposalRejected('invalid', 'Campo inexistente na condição: '.$rule['field'].'.');
                }
                $this->assertFieldNotRemoved((string) $rule['field']);
            }
        }
        if ($default && $from['type'] !== 'exclusive_gateway') {
            throw new AiProposalRejected('invalid', '"Caso contrário" (default) só existe em uma decisão. "'.$from['name'].'" é do tipo "'.$from['type'].'", não uma decisão.');
        }
        $existing = collect($this->routes)->first(fn ($r) => $r['from'] === $op['from'] && $r['to'] === $op['to']);
        $norm = ['op' => 'set_route', 'from' => $op['from'], 'to' => $op['to'], 'label' => $label, 'condition' => $condition, 'default' => $default];
        $deps = $this->deps($op['from'], $op['to']);
        if ($condition === null && ! $default) {
            return [
                'type' => 'route', 'change' => $existing ? 'changed' : 'new', 'label' => 'Rota: "'.$from['name'].'" → "'.$to['name'].'"',
                'description' => 'Liga "'.$from['name'].'" a "'.$to['name'].'"'.($label ? ' (rótulo "'.$label.'")' : '').'.',
                'preview' => ['fromKey' => $op['from'], 'toKey' => $op['to'], 'fromName' => $from['name'], 'toName' => $to['name']], 'dependsOn' => $deps, 'op' => $norm,
            ];
        }
        $outgoing = fn (array $routes) => array_values(array_map(fn ($r) => ['label' => $r['label'] ?: ($r['default'] ? 'Caso contrário' : ConditionCompiler::describe($r['condition'], $this->fieldLabels)), 'toName' => $this->stages[$r['to']]['name'] ?? $r['to']],
            array_filter($routes, fn ($r) => $r['from'] === $op['from'])));
        $before = $outgoing($this->routes);
        $afterRoutes = array_values(array_filter($this->routes, fn ($r) => ! ($r['from'] === $op['from'] && $r['to'] === $op['to'])));
        $afterRoutes[] = ['from' => $op['from'], 'to' => $op['to'], 'label' => $label, 'condition' => $condition, 'default' => $default];

        return [
            'type' => 'condition', 'change' => $existing ? 'changed' : 'new', 'label' => 'Condição em "'.$from['name'].'"',
            'description' => ($default ? 'Caso contrário' : ConditionCompiler::describe($condition, $this->fieldLabels)).' → "'.$to['name'].'".',
            'preview' => ['stageKey' => $op['from'], 'before' => $before, 'after' => $outgoing($afterRoutes)], 'dependsOn' => $deps, 'op' => $norm,
        ];
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function removeRouteItem(array $op): array
    {
        $from = $this->stage($op['from'] ?? null, 'Etapa de origem');
        $to = $this->stage($op['to'] ?? null, 'Etapa de destino');
        // existe no rascunho ou é uma ligação que o serviço cria ao inserir uma etapa nova da própria proposta (ex.: saída de uma decisão para o fim)
        if (! collect($this->routes)->contains(fn ($r) => $r['from'] === $op['from'] && $r['to'] === $op['to']) && ! isset($this->addedEdges[$op['from']][$op['to']])) {
            throw new AiProposalRejected('invalid', 'A rota de "'.$from['name'].'" para "'.$to['name'].'" não existe.');
        }

        return [
            'type' => 'route', 'change' => 'removed', 'label' => 'Rota "'.$from['name'].' → '.$to['name'].'" removida',
            'description' => 'Tira a ligação entre "'.$from['name'].'" e "'.$to['name'].'".',
            'preview' => ['fromKey' => $op['from'], 'toKey' => $op['to'], 'fromName' => $from['name'], 'toName' => $to['name']], 'dependsOn' => [],
            'op' => ['op' => 'remove_route', 'from' => $op['from'], 'to' => $op['to']],
        ];
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function assigneeItem(array $op): array
    {
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        $after = $this->assignee($op, $stage['type'], (string) $stageKey, true);
        $before = $this->presentAssignee($stage['assignment'], $stage['group']);
        $this->stages[$stageKey]['assignment'] = $after['rule'];
        if ($after['rule']['mode'] === 'group') {
            $this->stages[$stageKey]['group'] = $after['rule']['group'];
        }

        return [
            'type' => 'assignee',
            'change' => 'changed',
            'label' => 'Quem executa "'.$stage['name'].'"',
            'pending' => $this->assigneePending($after),
            'description' => $this->assigneeDescription($after['preview']),
            'preview' => ['stageKey' => $stageKey, 'before' => $before, 'after' => $after['preview']],
            'dependsOn' => $this->deps((string) $stageKey),
            'op' => ['op' => 'set_assignee', 'stage' => $stageKey] + $after['rule'],
        ];
    }

    /**
     * Campos de uma etapa por chave (os que já existem no rascunho e os criados antes na mesma proposta).
     *
     * @param  array<string,mixed>  $stage
     * @return array<string,array<string,mixed>>
     */
    private function fieldMap(array $stage, bool $topLevelOnly = false, ?string $stageKey = null): array
    {
        $map = [];
        foreach ($stage['fields'] as $f) {
            if ($topLevelOnly && isset($f['parent'])) {
                continue;
            }
            if ($topLevelOnly && $stageKey !== null && isset($this->removingFields[$stageKey.':'.$f['key']])) {
                continue;
            }
            $map[(string) $f['key']] = $f;
        }

        return $map;
    }

    /**
     * Texto simples opcional (descrição e exemplo): até 500 caracteres, sem HTML.
     *
     * @param  array<string,mixed>  $input
     */
    private function optionalText(array $input, string $prop, string $what): ?string
    {
        if (! array_key_exists($prop, $input)) {
            return null;
        }
        $value = is_string($input[$prop]) ? trim(strip_tags($input[$prop])) : null;
        if ($value === null || mb_strlen($value) > 500) {
            throw new AiProposalRejected('invalid', 'Texto inválido para '.$what.' (até 500 caracteres, sem HTML).');
        }

        return $value;
    }

    /**
     * Limites numéricos do campo (`minLength`/`maxLength` em texto; `min`/`max` em número e moeda). `null` limpa o limite (só na edição).
     *
     * @param  array<string,mixed>  $input
     * @return array<string,int|float|null>
     */
    private function limits(array $input, string $type, bool $allowNull): array
    {
        $names = in_array($type, AiFieldSpec::TEXT_TYPES, true) ? ['minLength', 'maxLength'] : (in_array($type, AiFieldSpec::NUMERIC_TYPES, true) ? ['min', 'max'] : []);
        $out = [];
        foreach ($names as $name) {
            if (! array_key_exists($name, $input)) {
                continue;
            }
            $value = $input[$name];
            if ($value === null && $allowNull) {
                $out[$name] = null;

                continue;
            }
            $isLength = str_ends_with($name, 'Length');
            if ($isLength ? (! is_int($value) || $value < 0 || $value > 5000) : (! is_int($value) && ! is_float($value))) {
                throw new AiProposalRejected('invalid', $isLength ? 'O tamanho '.($name === 'minLength' ? 'mínimo' : 'máximo').' é um número inteiro de 0 a 5000.' : 'O limite '.($name === 'min' ? 'mínimo' : 'máximo').' precisa ser um número.');
            }
            $out[$name] = $value;
        }
        $pairs = [['minLength', 'maxLength'], ['min', 'max']];
        foreach ($pairs as [$lo, $hi]) {
            if (isset($out[$lo], $out[$hi]) && $out[$lo] > $out[$hi]) {
                throw new AiProposalRejected('invalid', 'O limite mínimo não pode ser maior que o máximo.');
            }
        }

        return $out;
    }

    /** @return array<string,array<string,string>> chave do campo => [valor => rótulo] */
    private function optionLabels(): array
    {
        $out = [];
        foreach ($this->stages as $s) {
            foreach ($s['fields'] as $f) {
                foreach ((array) ($f['options'] ?? []) as $o) {
                    $out[$f['key']][(string) $o['value']] = (string) $o['label'];
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $f  campo (do contexto ou criado na proposta)
     * @return array<string,mixed>
     */
    private function presentField(array $f): array
    {
        $out = ['key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'], 'required' => (bool) ($f['required'] ?? false)];
        if (! empty($f['parent'])) {
            $out['parent'] = (string) $f['parent'];
            $out['parentLabel'] = $this->fieldLabels[$f['parent']] ?? (string) $f['parent'];
        }
        foreach (['description', 'placeholder'] as $p) {
            if (! empty($f[$p])) {
                $out[$p] = $f[$p];
            }
        }
        if (! empty($f['options'])) {
            $out['options'] = array_values(array_map(fn ($o) => ['label' => $o['label'], 'value' => $o['value']], (array) $f['options']));
        }
        $validate = array_filter((array) ($f['validate'] ?? []), fn ($v) => $v !== null);
        if ($validate !== []) {
            $out['validate'] = $validate;
            $out['validateText'] = AiFieldSpec::describeValidate($validate, (string) $f['type']);
        }
        if (! empty($f['visible'])) {
            $out['visible'] = AiFieldSpec::describeVisible((array) $f['visible'], $this->fieldLabels, $this->optionLabels());
        }
        if (! empty($f['calculation'])) {
            $out['calculation'] = AiFieldSpec::describeCalculation((array) $f['calculation'], $this->fieldLabels);
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function fieldItem(array $op): array
    {
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        $field = $op['field'] ?? null;
        if (! is_array($field)) {
            throw new AiProposalRejected('invalid', 'Campo de formulário inválido.');
        }
        if ($stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só tarefas têm formulário.');
        }
        $type = $field['type'] ?? null;
        if (is_string($type) && in_array($type, AiFieldSpec::UNSUPPORTED_TYPES, true)) {
            throw new AiProposalRejected('unsupported', 'O agente ainda não cria campo do tipo '.AiFieldSpec::typeName($type).': '.($type === 'axlookup' ? 'para consulta, use add_lookup_field com uma fonte ativa.' : 'pessoa e tabela nova são feitas no editor do formulário; layout_form só reorganiza campos que já existem.'));
        }
        if (! is_string($type) || ! in_array($type, AiFieldSpec::TYPES, true)) {
            throw new AiProposalRejected('invalid', 'Tipo de campo que o formulário não oferece.');
        }
        $unknown = array_values(array_diff(array_keys($field), AiFieldSpec::allowedProps($type)));
        if ($unknown !== []) {
            throw new AiProposalRejected('invalid', 'O campo do tipo '.AiFieldSpec::typeName($type).' não aceita '.AiFieldSpec::propName((string) $unknown[0]).'. O agente não escreve código, expressão regular nem máscara livre.');
        }
        $key = (string) ($field['key'] ?? '');
        $label = is_string($field['label'] ?? null) ? trim(strip_tags($field['label'])) : '';
        if (! preg_match(FormioSchema::KEY_PATTERN, $key) || in_array(strtolower($key), FormioSchema::RESERVED_KEYS, true) || str_starts_with(strtolower($key), 'tmsa') || $label === '' || mb_strlen($label) > 120) {
            throw new AiProposalRejected('invalid', 'Campo de formulário inválido.');
        }
        $parent = $op['parent'] ?? null;
        $all = $this->fieldMap($stage);
        if ($parent !== null) {
            $this->assertGridParent($stage, (string) $stageKey, $parent, $type);
        }
        $map = $this->fieldMap($stage, true, (string) $stageKey);
        if (isset($all[$key])) {
            throw new AiProposalRejected('invalid', 'O campo "'.$key.'" já existe na etapa "'.$stage['name'].'".');
        }
        if (array_key_exists('required', $field) && ! is_bool($field['required'])) {
            throw new AiProposalRejected('invalid', 'Obrigatoriedade inválida.');
        }
        $required = (bool) ($field['required'] ?? false);

        $spec = ['key' => $key, 'label' => $label, 'type' => $type, 'required' => $required];
        foreach (['description' => 'a ajuda', 'placeholder' => 'o exemplo'] as $p => $what) {
            $value = $this->optionalText($field, $p, $what);
            if ($value !== null && $value !== '') {
                $spec[$p] = $value;
            }
        }
        if (in_array($type, AiFieldSpec::OPTION_TYPES, true)) {
            $spec['options'] = AiFieldSpec::normalizeOptions($field['options'] ?? null);
        }
        $limits = array_filter($this->limits($field, $type, false), fn ($v) => $v !== null);
        $spec += $limits;
        if ($type === 'file') {
            if (array_key_exists('multiple', $field)) {
                if (! is_bool($field['multiple'])) {
                    throw new AiProposalRejected('invalid', 'Aceitar vários arquivos é verdadeiro ou falso.');
                }
                $spec['multiple'] = $field['multiple'];
            }
            if (array_key_exists('maxSizeMb', $field)) {
                if (! is_int($field['maxSizeMb']) || $field['maxSizeMb'] < 1 || $field['maxSizeMb'] > 20) {
                    throw new AiProposalRejected('invalid', 'O tamanho máximo do arquivo vai de 1 a 20 MB.');
                }
                $spec['maxSizeMb'] = $field['maxSizeMb'];
            }
        }
        if ($parent !== null && (($field['visible'] ?? null) !== null || ($field['calculation'] ?? null) !== null)) {
            throw new AiProposalRejected('invalid', 'Dentro de uma tabela o agente não monta regra de exibição nem fórmula; faça isso no editor.');
        }
        if (array_key_exists('visible', $field) && $field['visible'] !== null) {
            $spec['visible'] = AiFieldSpec::normalizeVisible($field['visible'], $key, $map);
        }
        if (array_key_exists('calculation', $field) && $field['calculation'] !== null) {
            $spec['calculation'] = AiFieldSpec::normalizeCalculation($field['calculation'], $key, $type, $map + [$key => ['label' => $label, 'type' => $type]]);
            $spec['required'] = $required = false; // o campo calculado nunca é preenchido à mão
        }

        $stored = ['key' => $key, 'label' => $label, 'type' => $type, 'required' => $required, 'new' => true]
            + array_intersect_key($spec, array_flip(['description', 'placeholder', 'options', 'visible', 'calculation']))
            + ($limits !== [] ? ['validate' => $limits] : [])
            + ($parent !== null ? ['parent' => (string) $parent] : []);
        $this->stages[$stageKey]['fields'][] = $stored;
        $this->fieldLabels[$key] = $label;
        $this->fieldTypes[$key] = $type;
        if (SensitiveData::isSensitive(['key' => $key, 'type' => $type])) {
            $this->sensitiveFields[$key] = true;
        }

        return [
            'type' => 'form_field', 'change' => 'new', 'label' => 'Campo "'.$label.'"',
            'description' => 'Na etapa "'.$stage['name'].'"'.($required ? ', obrigatório' : '').'.',
            'preview' => ['stageKey' => $stageKey, 'stageName' => $stage['name'], 'field' => $this->presentField($stored)],
            'dependsOn' => $this->deps($stageKey), 'op' => ['op' => 'add_form_field', 'stage' => $stageKey] + ($parent !== null ? ['parent' => (string) $parent] : []) + ['field' => $spec],
        ];
    }

    /**
     * Reorganiza o formulário em seções (painéis) (B16): só move componentes existentes — nenhuma chave,
     * tipo, validação ou regra de campo muda. Se algum contêiner de layout tiver condição de exibição, os
     * campos herdariam visibilidade diferente: recusa sem tocar no schema.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function layoutItem(array $op): array
    {
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if ($stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só tarefas têm formulário.');
        }
        if (array_diff(array_keys($op), ['op', 'stage', 'sections']) !== []) {
            throw new AiProposalRejected('invalid', 'layout_form aceita só stage e sections.');
        }
        $sections = $op['sections'] ?? null;
        if (! is_array($sections) || $sections === [] || ! array_is_list($sections)) {
            throw new AiProposalRejected('invalid', 'layout_form precisa de ao menos uma seção.');
        }
        if (self::layoutHasConditional((array) ($stage['layout'] ?? []))) {
            throw new AiProposalRejected('invalid', 'O formulário da etapa "'.$stage['name'].'" tem condição de exibição em um painel, grupo de campos ou colunas: reorganizar mudaria a visibilidade dos campos. Tire a condição no editor ou peça outra mudança.');
        }
        $top = $this->topFields($stage, (string) $stageKey);
        $cited = [];
        $previewLayout = [];
        $normalized = [];
        foreach ($sections as $section) {
            if (! is_array($section) || array_diff(array_keys($section), ['title', 'fieldKeys', 'columns']) !== []) {
                throw new AiProposalRejected('invalid', 'Cada seção do formulário aceita só title, fieldKeys e columns.');
            }
            $title = is_string($section['title'] ?? null) ? trim(strip_tags($section['title'])) : '';
            if ($title === '' || mb_strlen($title) > 120) {
                throw new AiProposalRejected('invalid', 'O título de cada seção não pode ficar vazio nem passar de 120 caracteres.');
            }
            $columns = $section['columns'] ?? 1;
            if (! is_int($columns) || ! in_array($columns, [1, 2, 3], true)) {
                throw new AiProposalRejected('invalid', 'A seção "'.$title.'" aceita 1, 2 ou 3 colunas.');
            }
            $fieldKeys = $section['fieldKeys'] ?? null;
            if (! is_array($fieldKeys) || $fieldKeys === [] || ! array_is_list($fieldKeys)) {
                throw new AiProposalRejected('invalid', 'A seção "'.$title.'" precisa de ao menos um campo.');
            }
            $fields = [];
            foreach ($fieldKeys as $key) {
                if (! is_string($key) || $key === '') {
                    throw new AiProposalRejected('invalid', 'Chave de campo inválida na seção "'.$title.'".');
                }
                if (isset($cited[$key])) {
                    throw new AiProposalRejected('invalid', 'O campo "'.$key.'" aparece mais de uma vez no layout.');
                }
                if (isset($this->removingFields[(string) $stageKey.':'.$key])) {
                    throw new AiProposalRejected('invalid', 'O campo "'.$key.'" é removido nesta mesma proposta: ele não pode entrar no layout.');
                }
                if (! isset($top[$key])) {
                    throw new AiProposalRejected('invalid', 'O campo "'.$key.'" não existe no formulário da etapa "'.$stage['name'].'" (ou está dentro de uma tabela: cite a tabela inteira).');
                }
                $cited[$key] = true;
                $fields[] = ['key' => $key, 'label' => $top[$key]['label']];
            }
            $previewLayout[] = ['title' => $title, 'fields' => $fields, 'columns' => $columns];
            $entry = ['title' => $title, 'fieldKeys' => array_column($fields, 'key')];
            if ($columns > 1) {
                $entry['columns'] = $columns;
            }
            $normalized[] = $entry;
        }
        $unplaced = [];
        foreach ($top as $key => $f) {
            if (! isset($cited[$key]) && ! isset($this->removingFields[(string) $stageKey.':'.$key])) {
                $unplaced[] = ['key' => $key, 'label' => $f['label']];
            }
        }

        return [
            'type' => 'form_field', 'change' => 'changed',
            'label' => 'Organizar o formulário de "'.$stage['name'].'"',
            'description' => 'Reúno os campos em '.count($normalized).' seções'.($unplaced !== [] ? '; '.count($unplaced).' campo(s) ficam no fim, fora das seções' : '').'. Nenhum campo muda: só a posição.',
            'preview' => ['stageKey' => $stageKey, 'stageName' => $stage['name'], 'layout' => $previewLayout, 'unplaced' => $unplaced],
            'dependsOn' => $this->deps($stageKey),
            'op' => ['op' => 'layout_form', 'stage' => $stageKey, 'sections' => $normalized],
        ];
    }

    /**
     * Insere o bloco pronto de um pacote ativo (B16), o mesmo que a paleta do editor insere. A colisão é
     * avaliada só no escopo da chave do bloco (`acoes`): as colunas internas do bloco vivem em escopo
     * próprio e não colidem com campos do formulário fora dele.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function packageItem(array $op): array
    {
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if ($stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só tarefas têm formulário.');
        }
        if (array_diff(array_keys($op), ['op', 'stage', 'package']) !== []) {
            throw new AiProposalRejected('invalid', 'use_form_package aceita só stage e package.');
        }
        $package = $op['package'] ?? null;
        if (! is_string($package) || $package === '') {
            throw new AiProposalRejected('invalid', 'Pacote de formulário inválido.');
        }
        if ($package === FormPackages::AX2012) {
            throw new AiProposalRejected('invalid', 'O pacote Integração não tem bloco pronto para inserir: crie o campo de consulta com add_lookup_field usando uma fonte ativa e autorizada.');
        }
        $defs = FormPackages::definitions();
        if (! isset($this->formPackages[$package])) {
            throw new AiProposalRejected('invalid', isset($defs[$package])
                ? 'O pacote "'.$defs[$package]['title'].'" não está ativo nesta organização: ative-o em Configurações para inseri-lo.'
                : 'Pacote de formulário "'.$package.'" não existe.');
        }
        $pkg = $this->formPackages[$package];
        if (! $pkg['ready']) {
            throw new AiProposalRejected('invalid', 'O pacote "'.$pkg['name'].'" não tem bloco pronto para inserir.');
        }
        $block = FormPackages::blocks()[$package];
        $top = $this->topFields($stage, (string) $stageKey, false);
        $collisions = [];
        $already = false;
        foreach (self::blockTopFields($package) as $key => $label) {
            if (isset($top[$key])) {
                $collisions[] = $key;
                $already = $already || $top[$key]['type'] === 'datagrid';
            }
        }
        if ($collisions !== []) {
            throw new AiProposalRejected('invalid', $already
                ? 'O pacote "'.$pkg['name'].'" já está neste formulário.'
                : 'O pacote "'.$pkg['name'].'" criaria campo(s) que já existem na etapa "'.$stage['name'].'": '.implode(', ', $collisions).'.');
        }

        // os campos criados pelo bloco passam a existir para as operações seguintes da proposta
        foreach (self::blockTopFields($package) as $key => $label) {
            $this->stages[$stageKey]['fields'][] = ['key' => $key, 'label' => $label, 'type' => (string) ($block['type'] ?? ''), 'required' => false, 'new' => true];
            $this->proposedPackageFields[(string) $stageKey][$key] = $label;
            $this->fieldLabels[$key] = $label;
            $this->fieldTypes[$key] = (string) ($block['type'] ?? '');
        }

        return [
            'type' => 'form_field', 'change' => 'new',
            'label' => 'Pacote "'.$pkg['name'].'"',
            'description' => 'Incluo o pacote na etapa "'.$stage['name'].'".',
            'preview' => ['stageKey' => $stageKey, 'stageName' => $stage['name'], 'package' => ['key' => $package, 'name' => $pkg['name'], 'fields' => self::blockPreviewFields($package)]],
            'dependsOn' => $this->deps($stageKey),
            'op' => ['op' => 'use_form_package', 'stage' => $stageKey, 'package' => $package],
        ];
    }

    /**
     * Campo de consulta externa (B16): fonte ativa e autorizada, com o pacote Integração ativo — inclusive
     * para a consulta interna de colaborador. O preenchimento liga campos da fonte (nunca os `serverOnly`)
     * a campos de destino que já existem ou foram criados antes na proposta.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function lookupItem(array $op): array
    {
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if ($stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só tarefas têm formulário.');
        }
        if (array_diff(array_keys($op), ['op', 'stage', 'field', 'source', 'fill']) !== []) {
            throw new AiProposalRejected('invalid', 'add_lookup_field aceita só stage, field, source e fill.');
        }
        $field = $op['field'] ?? null;
        if (! is_array($field) || array_diff(array_keys($field), ['key', 'label', 'required']) !== []) {
            throw new AiProposalRejected('invalid', 'Campo de consulta inválido: ele aceita só key, label e required.');
        }
        $key = (string) ($field['key'] ?? '');
        $label = is_string($field['label'] ?? null) ? trim(strip_tags($field['label'])) : '';
        if (! preg_match(FormioSchema::KEY_PATTERN, $key) || in_array(strtolower($key), FormioSchema::RESERVED_KEYS, true) || str_starts_with(strtolower($key), 'tmsa') || $label === '' || mb_strlen($label) > 120) {
            throw new AiProposalRejected('invalid', 'Campo de formulário inválido.');
        }
        if (isset($this->fieldMap($stage)[$key])) {
            throw new AiProposalRejected('invalid', 'O campo "'.$key.'" já existe na etapa "'.$stage['name'].'".');
        }
        if (array_key_exists('required', $field) && ! is_bool($field['required'])) {
            throw new AiProposalRejected('invalid', 'Obrigatoriedade inválida.');
        }
        $required = (bool) ($field['required'] ?? false);
        if (! isset($this->formPackages[FormPackages::AX2012])) {
            throw new AiProposalRejected('invalid', 'A consulta externa precisa do pacote Integração ativo: ative-o em Configurações e tente de novo.');
        }
        $source = $op['source'] ?? null;
        if (! is_string($source) || $source === '' || ! isset($this->lookupSources[$source])) {
            throw new AiProposalRejected('invalid', 'Fonte de consulta "'.(is_string($source) ? $source : '').'" inexistente ou não autorizada nesta organização.');
        }
        $def = $this->lookupSources[$source];
        $fill = $op['fill'] ?? null;
        if (! is_array($fill) || $fill === []) {
            throw new AiProposalRejected('invalid', 'A consulta precisa preencher ao menos um campo de destino.');
        }
        if (count($fill) > 10) {
            throw new AiProposalRejected('invalid', 'A consulta pode preencher no máximo 10 campos de destino.');
        }
        // destinos válidos até aqui: os do formulário e os criados antes nesta proposta (nunca os de dentro de tabela)
        $targets = [];
        foreach ((array) $this->stages[(string) $stageKey]['fields'] as $f) {
            if (empty($f['parent'])) {
                $targets[(string) $f['key']] = (string) ($f['label'] ?? $f['key']);
            }
        }
        $normalizedFill = [];
        $previewFill = [];
        foreach ($fill as $from => $to) {
            $from = (string) $from;
            if (! isset($def['fields'][$from])) {
                throw new AiProposalRejected('invalid', 'A fonte "'.$def['label'].'" não tem o campo "'.$from.'".');
            }
            if ($def['fields'][$from]['serverOnly']) {
                throw new AiProposalRejected('invalid', 'O campo "'.$def['fields'][$from]['label'].'" da fonte fica só no servidor e não pode preencher um campo do formulário.');
            }
            if (! is_string($to) || $to === '') {
                throw new AiProposalRejected('invalid', 'Campo de destino da consulta inválido.');
            }
            if (isset($this->removingFields[(string) $stageKey.':'.$to])) {
                throw new AiProposalRejected('invalid', 'O campo de destino "'.$to.'" é removido nesta mesma proposta: ele não pode receber a consulta.');
            }
            if (! isset($targets[$to])) {
                throw new AiProposalRejected('invalid', 'O campo de destino "'.$to.'" não existe (ainda) na etapa "'.$stage['name'].'". Crie-o antes da consulta.');
            }
            $normalizedFill[$from] = $to;
            $previewFill[] = ['sourceFieldLabel' => $def['fields'][$from]['label'], 'targetKey' => $to, 'targetLabel' => $targets[$to]];
        }

        $stored = ['key' => $key, 'label' => $label, 'type' => 'axlookup', 'required' => $required, 'new' => true];
        $this->stages[$stageKey]['fields'][] = $stored;
        $this->fieldLabels[$key] = $label;
        $this->fieldTypes[$key] = 'axlookup';
        if (SensitiveData::isSensitive(['key' => $key, 'type' => 'axlookup'])) {
            $this->sensitiveFields[$key] = true;
        }

        return [
            'type' => 'form_field', 'change' => 'new', 'label' => 'Campo "'.$label.'"',
            'description' => 'Consulta na etapa "'.$stage['name'].'"'.($required ? ', obrigatório' : '').'.',
            'preview' => ['stageKey' => $stageKey, 'stageName' => $stage['name'], 'field' => $this->presentField($stored), 'lookup' => ['sourceLabel' => $def['label'], 'system' => $def['system'], 'fill' => $previewFill]],
            'dependsOn' => $this->deps($stageKey),
            'op' => ['op' => 'add_lookup_field', 'stage' => $stageKey, 'field' => ['key' => $key, 'label' => $label, 'required' => $required], 'source' => $source, 'fill' => $normalizedFill],
        ];
    }

    /**
     * Cria uma regra de decisão como rascunho (B15) — nunca publicada pelo agente. O item vem desmarcado
     * e diz que o Desfazer não desfaz a regra (objeto próprio, fora do histórico do fluxo); ligar a regra
     * a uma etapa criada na mesma proposta fica pendente até a publicação.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function createTableItem(array $op): array
    {
        if (array_diff(array_keys($op), ['op', 'ref', 'name', 'description', 'inputs', 'output', 'rows', 'defaultResult']) !== []) {
            throw new AiProposalRejected('invalid', 'create_decision_table aceita só ref, name, description, inputs, output, rows e defaultResult.');
        }
        $ref = $op['ref'] ?? null;
        if (! is_string($ref) || preg_match('/^table:\d+$/', $ref) !== 1) {
            throw new AiProposalRejected('invalid', 'A regra nova precisa de uma referência "table:N".');
        }
        if (isset($this->createdTableRefs[$ref])) {
            throw new AiProposalRejected('invalid', 'A referência "'.$ref.'" já foi usada para outra regra nesta proposta.');
        }
        $name = is_string($op['name'] ?? null) ? trim(strip_tags($op['name'])) : '';
        if ($name === '' || mb_strlen($name) > 120) {
            throw new AiProposalRejected('invalid', 'Dê um nome à regra (até 120 caracteres).');
        }
        $lower = mb_strtolower($name);
        $names = array_map(fn ($t) => mb_strtolower((string) $t['name']), $this->decisionTables);
        foreach ($this->proposedTables as $otherRef => $other) {
            if ($otherRef !== $ref) {
                $names[] = mb_strtolower((string) $other['name']);
            }
        }
        if (in_array($lower, $names, true)) {
            throw new AiProposalRejected('invalid', 'Já existe uma regra com este nome.');
        }
        $description = null;
        if (array_key_exists('description', $op) && $op['description'] !== null) {
            if (! is_string($op['description'])) {
                throw new AiProposalRejected('invalid', 'Descrição inválida (até 500 caracteres).');
            }
            $description = trim(strip_tags($op['description']));
            if (mb_strlen($description) > 500) {
                throw new AiProposalRejected('invalid', 'A descrição passa de 500 caracteres.');
            }
            $description = $description === '' ? null : $description;
        }

        $rawInputs = $op['inputs'] ?? null;
        if (! is_array($rawInputs) || ! array_is_list($rawInputs) || $rawInputs === [] || count($rawInputs) > 8) {
            throw new AiProposalRejected('invalid', 'A regra precisa de 1 a 8 colunas de entrada.');
        }
        $inputs = [];
        $normalizedInputs = [];
        foreach ($rawInputs as $in) {
            if (! is_array($in) || array_diff(array_keys($in), ['key', 'label', 'type', 'hint']) !== []) {
                throw new AiProposalRejected('invalid', 'Cada coluna de entrada aceita só key, label, type e hint.');
            }
            $key = (string) ($in['key'] ?? '');
            $label = is_string($in['label'] ?? null) ? trim(strip_tags($in['label'])) : '';
            $type = (string) ($in['type'] ?? '');
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $key) !== 1) {
                throw new AiProposalRejected('invalid', 'Use letras, números e _ na chave da coluna, começando por letra.');
            }
            if (isset($inputs[$key])) {
                throw new AiProposalRejected('invalid', 'A coluna "'.$key.'" está repetida.');
            }
            if ($label === '' || mb_strlen($label) > 80) {
                throw new AiProposalRejected('invalid', 'Dê um nome à coluna (até 80 caracteres).');
            }
            if (! in_array($type, DecisionCell::TYPES, true)) {
                throw new AiProposalRejected('invalid', 'Tipo de coluna inválido na coluna "'.$label.'".');
            }
            $hint = is_string($in['hint'] ?? null) ? mb_substr(trim(strip_tags($in['hint'])), 0, 120) : '';
            $inputs[$key] = ['label' => $label, 'type' => $type];
            $entry = ['key' => $key, 'label' => $label, 'type' => $type];
            if ($hint !== '') {
                $entry['hint'] = $hint;
            }
            $normalizedInputs[] = $entry;
        }

        $rawOutput = $op['output'] ?? [];
        if (! is_array($rawOutput) || array_diff(array_keys($rawOutput), ['key', 'label', 'hint']) !== []) {
            throw new AiProposalRejected('invalid', 'A coluna de resultado aceita só key, label e hint.');
        }
        $outKey = (string) ($rawOutput['key'] ?? 'resultado');
        $outLabel = is_string($rawOutput['label'] ?? null) ? trim(strip_tags($rawOutput['label'])) : '';
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $outKey) !== 1) {
            throw new AiProposalRejected('invalid', 'Use letras, números e _ na chave do resultado, começando por letra.');
        }
        if ($outLabel === '') {
            $outLabel = 'Resultado';
        }
        if (mb_strlen($outLabel) > 80) {
            throw new AiProposalRejected('invalid', 'Dê um nome à coluna de resultado (até 80 caracteres).');
        }

        $rawRows = $op['rows'] ?? null;
        if (! is_array($rawRows) || ! array_is_list($rawRows) || count($rawRows) > 40) {
            throw new AiProposalRejected('invalid', 'A regra aceita até 40 linhas por proposta.');
        }
        $normalizedRows = [];
        $previewRows = [];
        $results = [];
        foreach ($rawRows as $n => $row) {
            $number = $n + 1;
            if (! is_array($row) || array_diff(array_keys($row), ['conditions', 'result']) !== []) {
                throw new AiProposalRejected('invalid', 'Cada linha aceita só conditions e result.');
            }
            $result = is_string($row['result'] ?? null) ? trim(strip_tags($row['result'])) : '';
            if ($result === '' || mb_strlen($result) > 120) {
                throw new AiProposalRejected('invalid', 'Linha '.$number.': preencha o resultado (até 120 caracteres).');
            }
            $conditions = $row['conditions'] ?? [];
            if (! is_array($conditions)) {
                throw new AiProposalRejected('invalid', 'Linha '.$number.': as condições são inválidas.');
            }
            foreach (array_keys($conditions) as $colKey) {
                if (! isset($inputs[(string) $colKey])) {
                    throw new AiProposalRejected('invalid', 'Linha '.$number.': a coluna "'.(string) $colKey.'" não existe.');
                }
            }
            $normConditions = [];
            $textConditions = [];
            foreach ($inputs as $colKey => $colInfo) {
                $text = $conditions[$colKey] ?? null;
                if ($text !== null && ! is_string($text)) {
                    throw new AiProposalRejected('invalid', 'Linha '.$number.', '.$colInfo['label'].': a condição precisa ser texto.');
                }
                $text = $text === null ? '' : trim($text);
                try {
                    DecisionCell::parse($text, $colInfo['type'], true);
                } catch (InvalidArgumentException $e) {
                    throw new AiProposalRejected('invalid', 'Linha '.$number.', '.$colInfo['label'].': '.$e->getMessage());
                }
                $normConditions[$colKey] = $text === '' ? null : $text;
                $textConditions[$colKey] = $text;
            }
            if (! in_array($result, $results, true)) {
                $results[] = $result;
            }
            $normalizedRows[] = ['conditions' => $normConditions, 'result' => $result];
            $previewRows[] = ['conditionsText' => $textConditions, 'result' => $result];
        }

        $defaultResult = is_string($op['defaultResult'] ?? null) ? trim(strip_tags($op['defaultResult'])) : '';
        if ($defaultResult === '' || mb_strlen($defaultResult) > 120) {
            throw new AiProposalRejected('invalid', 'Preencha o resultado da linha padrão (até 120 caracteres): ela vale quando nenhuma outra casa.');
        }
        if (! in_array($defaultResult, $results, true)) {
            $results[] = $defaultResult;
        }

        $this->proposedTables[$ref] = ['name' => $name, 'inputs' => $inputs, 'results' => $results];
        $this->createdTableRefs[$ref] = true;

        $normOp = ['op' => 'create_decision_table', 'ref' => $ref, 'name' => $name];
        if ($description !== null) {
            $normOp['description'] = $description;
        }
        $normOp += ['inputs' => $normalizedInputs, 'output' => ['key' => $outKey, 'label' => $outLabel], 'rows' => $normalizedRows, 'defaultResult' => $defaultResult];

        return [
            'type' => 'decision_table', 'change' => 'new', 'selected' => false,
            'label' => 'Regra de decisão "'.$name.'"',
            'description' => 'Crio a regra como rascunho em Regras de decisão. Publique-a lá para ela valer nos fluxos.',
            'preview' => [
                'name' => $name,
                'inputs' => array_map(fn ($in) => ['label' => $in['label'], 'type' => $in['type']], $normalizedInputs),
                'rows' => $previewRows,
                'defaultResult' => $defaultResult,
                'note' => 'A regra é criada como rascunho e não é desfeita pelo Desfazer. Publique em Regras de decisão.',
            ],
            'dependsOn' => [],
            'op' => $normOp,
        ];
    }

    /**
     * Liga uma regra de decisão a um gateway exclusivo (B15): a decisão passa a usar o resultado da regra
     * (`config.decision`); as saídas continuam sendo rotas com condição sobre esse resultado.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function gatewayItem(array $op): array
    {
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if ($stage['type'] !== 'exclusive_gateway') {
            throw new AiProposalRejected('invalid', 'Só uma decisão (gateway exclusivo) usa regra de decisão.');
        }
        if (array_diff(array_keys($op), ['op', 'stage', 'decisionTableId', 'ref', 'inputs']) !== []) {
            throw new AiProposalRejected('invalid', 'set_gateway_decision aceita só stage, decisionTableId ou ref, e inputs.');
        }
        $hasId = isset($op['decisionTableId']) && is_string($op['decisionTableId']) && $op['decisionTableId'] !== '';
        $hasRef = isset($op['ref']) && is_string($op['ref']) && $op['ref'] !== '';
        if ($hasId === $hasRef) {
            throw new AiProposalRejected('invalid', 'Informe a regra publicada (decisionTableId) ou a criada nesta proposta (ref), um dos dois.');
        }
        $table = $this->resolveTable($hasRef ? $op['ref'] : $op['decisionTableId']);
        if ($table === null) {
            throw new AiProposalRejected('invalid', 'A regra de decisão informada não existe.');
        }
        $inputs = $this->decisionInputs($table, $op['inputs'] ?? null);

        $beforeTable = null;
        $beforeInputs = [];
        $current = (array) ($stage['config']['decision'] ?? []);
        if (($current['mode'] ?? null) === 'decision_table' && is_string($current['decisionTableId'] ?? null) && $current['decisionTableId'] !== '') {
            $currentTable = $this->resolveTable($current['decisionTableId']);
            $beforeTable = ['id' => $currentTable['id'] ?? $current['decisionTableId'], 'name' => $currentTable['name'] ?? $current['decisionTableId']];
            $beforeInputs = (array) ($current['inputs'] ?? []);
        }
        $this->stages[$stageKey]['config']['decision'] = ['mode' => 'decision_table', 'decisionTableId' => $table['id'], 'inputs' => $inputs];
        $this->gatewayDecisions[(string) $stageKey] = $table['id'];

        return [
            'type' => 'stage', 'change' => 'changed',
            'label' => 'Regra de decisão em "'.$stage['name'].'"',
            'description' => 'A decisão passa a usar a regra "'.$table['name'].'". As saídas continuam decidindo pelo resultado dela ('.DecisionRuntime::variableFor((string) $stageKey).').',
            'pending' => $table['proposed'] ? ['Publique a regra «'.$table['name'].'» em Regras de decisão antes de publicar este fluxo.'] : [],
            'preview' => [
                'stageKey' => $stageKey, 'stageName' => $stage['name'], 'kind' => 'exclusive_gateway', 'changes' => ['decision'],
                'before' => ['decisionTable' => $beforeTable, 'inputs' => $beforeInputs],
                'after' => ['decisionTable' => ['id' => $table['id'], 'name' => $table['name']], 'inputs' => $inputs],
            ],
            'dependsOn' => $this->deps((string) $stageKey),
            'op' => ['op' => 'set_gateway_decision', 'stage' => $stageKey, 'decisionTableId' => $table['id'], 'inputs' => $inputs],
        ];
    }

    /**
     * Mapeamento coluna → campo de uma regra (B15): todas as colunas, com campos existentes e não sensíveis.
     *
     * @param  array{id:string,name:string,inputs:array<string,array{label:string,type:string}>,results:list<string>,proposed:bool}  $table
     * @return array<string,string>
     */
    private function decisionInputs(array $table, mixed $rawInputs): array
    {
        if (! is_array($rawInputs)) {
            throw new AiProposalRejected('invalid', 'Informe o mapeamento completo das colunas de entrada da regra "'.$table['name'].'".');
        }
        if (array_diff(array_map('strval', array_keys($rawInputs)), array_keys($table['inputs'])) !== []) {
            throw new AiProposalRejected('invalid', 'Há uma coluna em "inputs" que não existe na regra "'.$table['name'].'".');
        }
        $out = [];
        foreach ($table['inputs'] as $colKey => $colInfo) {
            $fieldKey = $rawInputs[$colKey] ?? null;
            if (is_string($fieldKey)) {
                $this->assertFieldNotRemoved($fieldKey);
            }
            if (! is_string($fieldKey) || ! isset($this->fieldLabels[$fieldKey])) {
                throw new AiProposalRejected('invalid', 'Escolha um campo existente para a coluna "'.$colInfo['label'].'" da regra "'.$table['name'].'".');
            }
            if (isset($this->sensitiveFields[$fieldKey])) {
                throw new AiProposalRejected('invalid', 'O campo "'.$this->fieldLabels[$fieldKey].'" é sensível e não pode alimentar a regra "'.$table['name'].'".');
            }
            $out[$colKey] = $fieldKey;
        }

        return $out;
    }

    /**
     * Regra de decisão por UUID publicado ou por ref "table:N" criada nesta proposta (B15).
     *
     * @return array{id:string,name:string,inputs:array<string,array{label:string,type:string}>,results:list<string>,proposed:bool}|null
     */
    private function resolveTable(string $idOrRef): ?array
    {
        if (str_starts_with($idOrRef, 'table:')) {
            $table = $this->proposedTables[$idOrRef] ?? null;

            return $table === null ? null : ['id' => $idOrRef, ...$table, 'proposed' => true];
        }
        $table = $this->decisionTables[strtolower($idOrRef)] ?? null;

        return $table === null ? null : [...$table, 'proposed' => false];
    }

    /**
     * Condição sobre o resultado da regra do gateway (B15): o campo é a variável do motor
     * `decisao_<etapa>`, o operador é "igual a" e o valor é um resultado da regra.
     *
     * @param  array<string,mixed>  $rule
     */
    private function assertDecisionResultRule(string $gatewayKey, array $rule): void
    {
        $stage = $this->stages[$gatewayKey];
        $idOrRef = $this->gatewayDecisions[$gatewayKey] ?? ($stage['config']['decision']['decisionTableId'] ?? null);
        $table = is_string($idOrRef) ? $this->resolveTable($idOrRef) : null;
        if ($table === null) {
            throw new AiProposalRejected('invalid', 'A decisão "'.$stage['name'].'" não usa regra de decisão: condicione as saídas por um campo do formulário.');
        }
        if (($rule['operator'] ?? null) !== 'eq') {
            throw new AiProposalRejected('invalid', 'A saída pela regra "'.$table['name'].'" compara o resultado com "igual a".');
        }
        $value = $rule['value'] ?? null;
        if (! is_string($value) || ! in_array($value, $table['results'], true)) {
            throw new AiProposalRejected('invalid', 'O resultado "'.(is_scalar($value) ? (string) $value : '').'" não existe na regra "'.$table['name'].'".');
        }
        $this->fieldLabels[DecisionRuntime::variableFor($gatewayKey)] ??= 'Resultado da regra «'.$table['name'].'»';
    }

    /**
     * Visibilidade da etapa (B15): por grupos que existem ou por regra sobre campos de etapas anteriores
     * (incluída a de abertura). Nunca por lista de pessoas, nunca na etapa de abertura.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function visibilityItem(array $op): array
    {
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if (! StageVisibility::appliesTo($stage['type'])) {
            throw new AiProposalRejected('invalid', 'A visibilidade vale só para tarefas e etapas de integração.');
        }
        if ((string) $stageKey === $this->openingKey) {
            throw new AiProposalRejected('invalid', 'A etapa de abertura é preenchida por quem abre a solicitação e não pode ter visibilidade restrita.');
        }
        if (array_diff(array_keys($op), ['op', 'stage', 'visibility']) !== []) {
            throw new AiProposalRejected('invalid', 'set_stage_visibility aceita só stage e visibility.');
        }
        $raw = $op['visibility'] ?? null;
        if (! is_array($raw) || array_diff(array_keys($raw), ['show', 'by', 'groups', 'conjunction', 'conditions']) !== []) {
            throw new AiProposalRejected('invalid', 'A visibilidade aceita show, by, groups, conjunction e conditions (nunca lista de pessoas).');
        }
        $problems = StageVisibility::problems($raw);
        if ($problems !== []) {
            throw new AiProposalRejected('invalid', $problems[0]);
        }
        $show = $raw['show'] ?? true;
        if (! is_bool($show)) {
            throw new AiProposalRejected('invalid', 'Escolha "Mostrar quando" ou "Ocultar quando".');
        }
        $by = $raw['by'] ?? null;
        if ($by === StageVisibility::BY_PEOPLE) {
            $groups = $raw['groups'] ?? null;
            if (! is_array($groups) || ! array_is_list($groups) || $groups === [] || count($groups) > StageVisibility::MAX_TARGETS) {
                throw new AiProposalRejected('invalid', 'Escolha de 1 a 20 grupos para a visibilidade.');
            }
            $names = [];
            foreach ($groups as $g) {
                $this->assertGroupNotArchived($g);
                if (! is_string($g) || ! isset($this->groups[$g])) {
                    throw new AiProposalRejected('invalid', 'O grupo "'.(is_scalar($g) ? (string) $g : '').'" não existe. O agente não cria grupos.');
                }
                $names[] = $this->groups[$g];
            }
            $normalized = ['show' => $show, 'by' => 'people', 'groups' => $groups];
            $text = ($show ? 'Visível para ' : 'Oculta para ').implode(', ', $names).'.';
        } elseif ($by === StageVisibility::BY_FIELD) {
            $conjunction = $raw['conjunction'] ?? 'all';
            if (! in_array($conjunction, ['all', 'any'], true)) {
                throw new AiProposalRejected('invalid', 'A conjunção da visibilidade é "all" (todas) ou "any" (qualquer uma).');
            }
            $conditions = $raw['conditions'] ?? null;
            if (! is_array($conditions) || ! array_is_list($conditions) || $conditions === [] || count($conditions) > StageVisibility::MAX_CONDITIONS) {
                throw new AiProposalRejected('invalid', 'A visibilidade por campo precisa de 1 a '.StageVisibility::MAX_CONDITIONS.' condições.');
            }
            $mapped = [];
            foreach ($conditions as $c) {
                if (! is_array($c) || array_diff(array_keys($c), ['component', 'operator', 'value']) !== [] || ! is_string($c['component'] ?? null)) {
                    throw new AiProposalRejected('invalid', 'Cada condição de visibilidade tem component, operator e value.');
                }
                $mapped[] = ['field' => $c['component'], 'operator' => $c['operator'] ?? null, 'value' => $c['value'] ?? null];
            }
            try {
                $visible = AiFieldSpec::normalizeVisible(['show' => $show, 'conjunction' => $conjunction, 'conditions' => $mapped], '', $this->visibilityFields((string) $stageKey));
            } catch (AiProposalRejected $e) {
                throw new AiProposalRejected('invalid', 'Visibilidade inválida: '.$e->getMessage());
            }
            $normalized = ['show' => $show, 'by' => 'field', 'conjunction' => $conjunction,
                'conditions' => array_map(fn ($c) => ['component' => $c['field'], 'operator' => $c['operator'], 'value' => $c['value']], $visible['conditions'])];
            $text = ($show ? 'Visível quando ' : 'Oculta quando ').AiFieldSpec::describeVisible($visible, $this->fieldLabels, $this->optionLabels()).'.';
        } else {
            throw new AiProposalRejected('invalid', 'Escolha se a visibilidade é por grupos ou por campo do formulário.');
        }

        $before = $stage['config']['visibility'] ?? null;
        $this->stages[$stageKey]['config']['visibility'] = $normalized;

        return [
            'type' => 'stage', 'change' => 'changed',
            'label' => 'Visibilidade de "'.$stage['name'].'"',
            'description' => $text,
            'preview' => [
                'stageKey' => $stageKey, 'stageName' => $stage['name'], 'kind' => $stage['kind'] ?? $stage['type'], 'changes' => ['visibility'],
                'before' => $before, 'after' => $normalized, 'text' => $text,
            ],
            'dependsOn' => $this->deps((string) $stageKey),
            'op' => ['op' => 'set_stage_visibility', 'stage' => $stageKey, 'visibility' => $normalized],
        ];
    }

    /**
     * Campos que podem aparecer nas condições de visibilidade da etapa (B15): os dos formulários das
     * etapas anteriores no caminho até ela (incluída a de abertura), inclusive os criados na proposta.
     * Campos de dentro de repetidor ficam de fora (escopo próprio).
     *
     * @return array<string,array<string,mixed>>
     */
    private function visibilityFields(string $targetKey): array
    {
        $out = [];
        foreach ($this->stages as $key => $stage) {
            if ($key === $targetKey || ! $this->reaches((string) $key, $targetKey)) {
                continue;
            }
            foreach ($stage['fields'] as $f) {
                if (! empty($f['parent'])) {
                    continue;
                }
                $out[(string) $f['key']] ??= $f;
            }
        }

        return $out;
    }

    /**
     * Dependências das regras criadas na proposta (B15): atribuição e decisão dependem do item que cria a regra.
     *
     * @param  list<array<string,mixed>>  $items
     * @return list<array<string,mixed>>
     */
    private function decisionWiring(array $items): array
    {
        $creators = [];
        foreach ($items as $n => $item) {
            if ($item['op']['op'] === 'create_decision_table' && is_string($item['op']['ref'] ?? null)) {
                $creators[$item['op']['ref']] = $n;
            }
        }
        foreach ($items as $n => $item) {
            $idOrRef = $item['op']['decisionTableId'] ?? null;
            if (is_string($idOrRef) && str_starts_with($idOrRef, 'table:') && isset($creators[$idOrRef]) && ! in_array('i'.($creators[$idOrRef] + 1), $item['dependsOn'], true)) {
                $item['dependsOn'][] = 'i'.($creators[$idOrRef] + 1);
                $items[$n] = $item;
            }
        }

        return $items;
    }

    /**
     * Campos de topo de um formulário (sem os de dentro de repetidor): os do contexto e os criados na
     * proposta. As colunas de um repetidor vivem em escopo próprio e nunca entram aqui. Com
     * `$includePackageFields=false` (checagem de colisão do pacote), as chaves vindas de blocos da
     * própria proposta ficam de fora.
     *
     * @param  array<string,mixed>  $stage
     * @return array<string,array{label:string,type:string}>
     */
    private function topFields(array $stage, string $stageKey, bool $includePackageFields = true): array
    {
        $out = [];
        foreach ($stage['fields'] as $f) {
            if (! empty($f['parent'])) {
                continue;
            }
            $out[(string) $f['key']] = ['label' => (string) ($f['label'] ?? $f['key']), 'type' => (string) ($f['type'] ?? '')];
        }
        foreach ((array) ($this->proposedStageFields[$stageKey] ?? []) as $key => $label) {
            $out[$key] ??= ['label' => $label, 'type' => (string) ($this->fieldTypes[$key] ?? '')];
        }
        if ($includePackageFields) {
            foreach ((array) ($this->proposedPackageFields[$stageKey] ?? []) as $key => $label) {
                $out[$key] ??= ['label' => $label, 'type' => (string) ($this->fieldTypes[$key] ?? '')];
            }
        }

        return $out;
    }

    /** Algum contêiner de layout da árvore tem condição de exibição (B16)? */
    private static function layoutHasConditional(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['kind'] ?? 'field') !== 'field' && ! empty($node['conditional'])) {
                return true;
            }
            if (self::layoutHasConditional((array) ($node['children'] ?? []))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dependências entre itens de formulário (B16): layout e consulta dependem dos itens que criam os
     * campos que citam (só os criados antes na lista).
     *
     * @param  list<array<string,mixed>>  $items
     * @return list<array<string,mixed>>
     */
    private function formWiring(array $items): array
    {
        $creators = [];
        foreach ($items as $n => $item) {
            $op = $item['op'];
            $keys = match ($op['op']) {
                'add_form_field', 'add_lookup_field' => ! empty($op['parent']) ? [] : [($op['field']['key'] ?? '')],
                'use_form_package' => array_keys(self::blockTopFields((string) ($op['package'] ?? ''))),
                default => [],
            };
            foreach ($keys as $key) {
                if (is_string($key) && $key !== '') {
                    $creators[($op['stage'] ?? '').':'.$key] = $n;
                }
            }
        }
        foreach ($items as $n => $item) {
            $op = $item['op'];
            $cited = match ($op['op']) {
                'layout_form' => collect($op['sections'] ?? [])->flatMap(fn ($s) => $s['fieldKeys'] ?? [])->all(),
                'add_lookup_field' => array_values((array) ($op['fill'] ?? [])),
                default => [],
            };
            foreach ($cited as $key) {
                $creator = $creators[($op['stage'] ?? '').':'.$key] ?? null;
                if ($creator !== null && $creator < $n && ! in_array('i'.($creator + 1), $items[$n]['dependsOn'], true)) {
                    $items[$n]['dependsOn'][] = 'i'.($creator + 1);
                }
            }
        }

        return $items;
    }

    /** @return array<string,string> chave => rótulo dos componentes de dado no topo do bloco do pacote (B16) */
    private static function blockTopFields(string $package): array
    {
        $block = FormPackages::blocks()[$package] ?? null;
        if ($block === null) {
            return [];
        }
        $out = [];
        foreach (FormioSchema::dataComponents([$block]) as $c) {
            $out[(string) $c['key']] = (string) ($c['label'] ?? $c['key']);
        }

        return $out;
    }

    /** @return list<array{key:string,label:string,type:string}> campos que o bloco cria, para a prévia (B16) */
    private static function blockPreviewFields(string $package): array
    {
        $block = FormPackages::blocks()[$package] ?? null;
        if ($block === null) {
            return [];
        }
        $fields = [];
        $walk = function (array $components) use (&$walk, &$fields): void {
            foreach ($components as $c) {
                $type = (string) ($c['type'] ?? '');
                if (in_array($type, FormioSchema::INPUTS, true)) {
                    $fields[] = ['key' => (string) ($c['key'] ?? ''), 'label' => (string) ($c['label'] ?? $c['key'] ?? ''), 'type' => $type];
                    if ($type === 'datagrid') {
                        $walk(FormioSchema::dataComponents((array) ($c['components'] ?? [])));
                    }
                } elseif (in_array($type, FormioSchema::LAYOUT, true)) {
                    $walk(FormioSchema::children($c));
                }
            }
        };
        $walk([$block]);

        return $fields;
    }

    /**
     * Edita um campo que já existe: rótulo, ajuda, exemplo, obrigatoriedade, opções da lista, limites, regra de exibição e fórmula.
     * A chave e o tipo nunca mudam: condições de rota, regras de decisão, mapeamentos e respostas referenciam a chave.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function updateFieldItem(array $op): array
    {
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if (isset($this->stages[$stageKey]['new']) || $stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só dá para editar campos de uma tarefa que já existe no rascunho.');
        }
        $index = collect($stage['fields'])->search(fn ($f) => $f['key'] === ($op['key'] ?? null));
        if ($index === false || ! empty($stage['fields'][$index]['new'])) {
            throw new AiProposalRejected('invalid', 'Campo inexistente na etapa "'.$stage['name'].'".');
        }
        $current = $stage['fields'][$index];
        if (isset($this->removingFields[$stageKey.':'.$current['key']])) {
            throw new AiProposalRejected('invalid', 'O campo "'.$current['label'].'" é removido nesta mesma proposta: ele não pode receber outras mudanças.');
        }
        if (isset($current['parent']) && (($op['visible'] ?? null) !== null || ($op['calculation'] ?? null) !== null)) {
            throw new AiProposalRejected('invalid', 'Dentro de uma tabela o agente não monta regra de exibição nem fórmula; faça isso no editor.');
        }
        $type = (string) $current['type'];
        if (array_diff(array_keys($op), ['op', 'stage', 'key', ...AiFieldSpec::allowedUpdateProps($type)]) !== []) {
            throw new AiProposalRejected('invalid', 'O agente só altera rótulo, texto de ajuda, texto de exemplo, obrigatoriedade, opções da lista, limites, regra de exibição e fórmula de um campo; a chave e o tipo não mudam (e cada tipo aceita só o que lhe cabe).');
        }
        $map = $this->fieldMap($stage, true, (string) $stageKey);
        $changes = [];
        foreach (['label' => 120, 'description' => 500, 'placeholder' => 500] as $prop => $max) {
            if (! array_key_exists($prop, $op)) {
                continue;
            }
            $value = is_string($op[$prop]) ? trim(strip_tags($op[$prop])) : null;
            if ($value === null || mb_strlen($value) > $max || ($prop === 'label' && $value === '')) {
                throw new AiProposalRejected('invalid', 'Texto inválido para '.['label' => 'o rótulo', 'description' => 'o texto de ajuda', 'placeholder' => 'o texto de exemplo'][$prop].' (até '.$max.' caracteres'.($prop === 'label' ? ', não vazio' : '').').');
            }
            $changes[$prop] = $value;
        }
        if (array_key_exists('required', $op)) {
            if (! is_bool($op['required'])) {
                throw new AiProposalRejected('invalid', 'Obrigatoriedade inválida.');
            }
            $changes['required'] = $op['required'];
        }
        $normalizedOp = [];
        if (array_key_exists('options', $op)) {
            $normalizedOp['options'] = $changes['options'] = $this->updatedOptions($current, $op['options'], $map);
        }
        $newLimits = $this->limits($op, $type, true);
        if ($newLimits !== []) {
            $merged = array_filter(array_replace((array) ($current['validate'] ?? []), $newLimits), fn ($v) => $v !== null);
            if (isset($merged['minLength'], $merged['maxLength']) && $merged['minLength'] > $merged['maxLength'] || isset($merged['min'], $merged['max']) && $merged['min'] > $merged['max']) {
                throw new AiProposalRejected('invalid', 'O limite mínimo não pode ser maior que o máximo.');
            }
            $changes['validate'] = $merged;
            $normalizedOp += $newLimits;
        }
        if (array_key_exists('visible', $op)) {
            $visible = $op['visible'] === null ? null : AiFieldSpec::normalizeVisible($op['visible'], (string) $current['key'], $map);
            $changes['visible'] = $visible;
            $normalizedOp['visible'] = $visible;
        }
        if (array_key_exists('calculation', $op)) {
            $calculation = $op['calculation'] === null ? null : AiFieldSpec::normalizeCalculation($op['calculation'], (string) $current['key'], $type, $map);
            $changes['calculation'] = $calculation;
            $normalizedOp['calculation'] = $calculation;
            if ($calculation !== null) {
                $changes['required'] = false;
            }
        }
        $changes = array_filter($changes, fn ($v, $k) => ($current[$k] ?? ($k === 'required' ? false : ($k === 'validate' ? [] : ($k === 'options' || $k === 'visible' || $k === 'calculation' ? null : '')))) !== $v, ARRAY_FILTER_USE_BOTH);
        // não há mudança se o resultado é igual ao que já existe (`null` contra ausente, listas e regras iguais)
        foreach (['visible', 'calculation', 'options'] as $prop) {
            if (array_key_exists($prop, $changes) && ($changes[$prop] ?? null) == ($current[$prop] ?? null)) {
                unset($changes[$prop]);
            }
        }
        if (array_key_exists('validate', $changes) && $changes['validate'] == (array) ($current['validate'] ?? [])) {
            unset($changes['validate']);
        }
        if ($changes === []) {
            throw new AiProposalRejected('invalid', 'O campo "'.$current['label'].'" já está assim: a mudança não altera nada.');
        }
        $before = [];
        foreach (array_keys($changes) as $prop) {
            $before[$prop] = $current[$prop] ?? ($prop === 'required' ? false : ($prop === 'validate' ? [] : (in_array($prop, ['options', 'visible', 'calculation'], true) ? null : '')));
        }
        $updated = $changes + $current;
        $this->stages[$stageKey]['fields'][$index] = $updated;
        $this->fieldLabels[$current['key']] = $changes['label'] ?? $current['label'];
        $names = ['label' => 'rótulo', 'description' => 'texto de ajuda', 'placeholder' => 'texto de exemplo', 'required' => 'obrigatoriedade', 'options' => 'opções', 'validate' => 'limites', 'visible' => 'regra de exibição', 'calculation' => 'fórmula'];
        $parts = [];
        foreach ($changes as $prop => $value) {
            $parts[] = match ($prop) {
                'required' => $value ? 'passa a ser obrigatório' : 'deixa de ser obrigatório',
                'options' => 'lista com '.count($value).' opções',
                'validate' => 'limites: '.(AiFieldSpec::describeValidate((array) $value, $type) ?? 'sem limites'),
                'visible' => $value === null ? 'passa a aparecer sempre' : lcfirst((string) AiFieldSpec::describeVisible($value, $this->fieldLabels, $this->optionLabels())),
                'calculation' => $value === null ? 'deixa de ser calculado' : 'calculado '.AiFieldSpec::describeCalculation($value, $this->fieldLabels),
                default => $names[$prop].' de "'.$before[$prop].'" para "'.$value.'"',
            };
        }
        $present = fn (array $values) => array_combine(array_keys($values), array_map(fn ($prop) => match ($prop) {
            'visible' => $values[$prop] === null ? null : AiFieldSpec::describeVisible($values[$prop], $this->fieldLabels, $this->optionLabels()),
            'calculation' => $values[$prop] === null ? null : AiFieldSpec::describeCalculation($values[$prop], $this->fieldLabels),
            default => $values[$prop],
        }, array_keys($values)));
        $field = $this->presentField($updated);

        return [
            'type' => 'form_field', 'change' => 'changed', 'pending' => [], 'label' => 'Campo "'.$current['label'].'"',
            'description' => 'Na etapa "'.$stage['name'].'": '.implode('; ', $parts).'.',
            'preview' => [
                'stageKey' => $stageKey, 'stageName' => $stage['name'],
                'field' => $field,
                'changes' => array_keys($changes), 'before' => $present($before), 'after' => $present($changes),
            ],
            'dependsOn' => [], 'op' => ['op' => 'update_form_field', 'stage' => $stageKey, 'key' => $current['key']]
                + array_diff_key($changes, ['validate' => 1, 'options' => 1, 'visible' => 1, 'calculation' => 1]) + $normalizedOp,
        ];
    }

    /**
     * Substitui a lista de opções de um campo existente mantendo o `value` dos itens que continuam (mesmo rótulo). Recusa tirar um valor
     * que uma condição de rota, uma regra de exibição ou uma regra de decisão usa.
     *
     * @param  array<string,mixed>  $current
     * @param  array<string,array<string,mixed>>  $map
     * @return list<array{label:string,value:string}>
     */
    private function updatedOptions(array $current, mixed $raw, array $map): array
    {
        if (! in_array($current['type'], AiFieldSpec::OPTION_TYPES, true)) {
            throw new AiProposalRejected('invalid', 'O campo "'.$current['label'].'" não é uma lista de opções.');
        }
        if (! empty($current['optionsTruncated'])) {
            throw new AiProposalRejected('invalid', 'A lista de "'.$current['label'].'" é longa demais para o agente (veio cortada); ajuste as opções no editor.');
        }
        $old = (array) ($current['options'] ?? []);
        if (is_array($raw) && array_is_list($raw)) {
            $byLabel = [];
            foreach ($old as $o) {
                $byLabel[mb_strtolower((string) $o['label'])] = (string) $o['value'];
            }
            $raw = array_map(function ($o) use ($byLabel) {
                $o = is_string($o) ? ['label' => $o] : $o;
                if (is_array($o) && ! isset($o['value']) && is_string($o['label'] ?? null) && isset($byLabel[mb_strtolower(trim($o['label']))])) {
                    $o['value'] = $byLabel[mb_strtolower(trim($o['label']))];
                }

                return $o;
            }, $raw);
        }
        $new = AiFieldSpec::normalizeOptions($raw);
        $kept = array_column($new, 'value');
        $removed = array_values(array_filter(array_column($old, 'value'), fn ($v) => ! in_array($v, $kept, true)));
        $key = (string) $current['key'];
        foreach ($removed as $value) {
            foreach ($this->routes as $r) {
                foreach ((array) ($r['condition']['rules'] ?? []) as $rule) {
                    if (($rule['field'] ?? null) === $key && (string) ($rule['value'] ?? '') === $value) {
                        throw new AiProposalRejected('invalid', 'A opção "'.$this->optionLabel($old, $value).'" é usada na condição da rota de "'.($this->stages[$r['from']]['name'] ?? $r['from']).'" para "'.($this->stages[$r['to']]['name'] ?? $r['to']).'"; ajuste a rota antes de tirá-la da lista.');
                    }
                }
            }
            foreach ($this->stages as $s) {
                foreach ($s['fields'] as $f) {
                    foreach ((array) ($f['visible']['conditions'] ?? []) as $c) {
                        if (($c['field'] ?? null) === $key && (string) ($c['value'] ?? '') === $value) {
                            throw new AiProposalRejected('invalid', 'A opção "'.$this->optionLabel($old, $value).'" é usada na regra de exibição do campo "'.$f['label'].'"; ajuste a regra antes de tirá-la da lista.');
                        }
                    }
                }
            }
        }
        if ($removed !== [] && isset($this->decisionFields[$key])) {
            throw new AiProposalRejected('invalid', 'O campo "'.$current['label'].'" alimenta uma regra de decisão e perder opções pode deixar a regra sem resposta; ajuste a lista e a regra no editor.');
        }

        return $new;
    }

    /** @param list<array<string,mixed>> $options */
    private function optionLabel(array $options, string $value): string
    {
        foreach ($options as $o) {
            if (($o['value'] ?? null) === $value) {
                return (string) $o['label'];
            }
        }

        return $value;
    }

    /** Campo que a própria proposta remove não pode ser usado por outra operação dela (rota, regra de exibição, fórmula, "Quem executa"). */
    private function assertFieldNotRemoved(string $fieldKey): void
    {
        foreach (array_keys($this->removingFields) as $id) {
            if (str_ends_with($id, ':'.$fieldKey)) {
                throw new AiProposalRejected('invalid', 'O campo "'.($this->fieldLabels[$fieldKey] ?? $fieldKey).'" é removido nesta mesma proposta: nada nela pode usá-lo.');
            }
        }
    }

    /**
     * O repetidor onde um campo novo entra precisa existir na etapa e aceitar o tipo (sem ciência e sem repetidor dentro de repetidor).
     *
     * @param  array<string,mixed>  $stage
     */
    private function assertGridParent(array $stage, string $stageKey, mixed $parent, string $type): void
    {
        $grid = is_string($parent) ? ($this->fieldMap($stage)[$parent] ?? null) : null;
        if ($grid === null || ($grid['type'] ?? null) !== 'datagrid' || isset($grid['parent'])) {
            throw new AiProposalRejected('invalid', 'A tabela informada não existe na etapa "'.$stage['name'].'".');
        }
        if (isset($this->removingFields[$stageKey.':'.$parent])) {
            throw new AiProposalRejected('invalid', 'A tabela "'.$grid['label'].'" é removida nesta mesma proposta.');
        }
        if ($type === 'consent') {
            throw new AiProposalRejected('invalid', 'A ciência (li e concordo) não pode ficar dentro de uma tabela.');
        }
    }

    /**
     * Remoção de uma etapa que já existe no rascunho (B07). O serviço reconecta as rotas (predecessores → sucessor, mantendo as
     * condições); o preview mostra o que vai ser ligado, e o impacto ('references') é calculado depois, contra o rascunho real.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function removeStageItem(array $op): array
    {
        if (array_diff(array_keys($op), ['op', 'stage']) !== []) {
            throw new AiProposalRejected('invalid', 'Para remover uma etapa informe só a chave dela.');
        }
        $this->resolvingRemoval = true;
        try {
            $key = $op['stage'] ?? null;
            $stage = $this->stage($key, 'Etapa a remover');
        } finally {
            $this->resolvingRemoval = false;
        }
        $key = (string) $key;
        if (isset($this->stages[$key]['new'])) {
            throw new AiProposalRejected('invalid', 'Só dá para remover uma etapa que já existe no rascunho; para uma etapa desta proposta, basta não propô-la.');
        }
        $type = $stage['type'];
        if ($type === 'start') {
            throw new AiProposalRejected('invalid', 'O início do fluxo não pode ser removido.');
        }
        $remaining = fn (array $types) => count(array_filter($this->stages, fn ($s, $k) => in_array($s['type'], $types, true) && ! isset($this->removingStages[$k]), ARRAY_FILTER_USE_BOTH));
        if ($type === 'user_task' && $remaining(['user_task']) < 1) {
            throw new AiProposalRejected('invalid', 'Um fluxo precisa manter pelo menos uma tarefa de pessoa: "'.$stage['name'].'" é a última.');
        }
        if ($type === 'end' && $remaining(['end']) < 1) {
            throw new AiProposalRejected('invalid', 'Um fluxo precisa manter pelo menos um fim: "'.$stage['name'].'" é o último.');
        }

        // rotas novas que o serviço cria: cada predecessor passa a ir ao sucessor (só para etapa que não é decisão e tem uma única saída)
        $outs = array_values(array_filter($this->routes, fn ($r) => $r['from'] === $key));
        $ins = array_values(array_filter($this->routes, fn ($r) => $r['to'] === $key));
        $reconnect = [];
        if (! in_array($type, ['exclusive_gateway', 'parallel_gateway'], true) && count($outs) === 1) {
            $target = (string) $outs[0]['to'];
            foreach ($ins as $in) {
                if ($in['from'] !== $target && isset($this->stages[$in['from']], $this->stages[$target])) {
                    $reconnect[] = ['fromName' => $this->stages[$in['from']]['name'], 'toName' => $this->stages[$target]['name']];
                }
            }
        }

        return [
            'type' => 'stage', 'change' => 'removed', 'selected' => false, 'pending' => [], 'label' => 'Remover a etapa "'.$stage['name'].'"',
            'description' => 'Tira a etapa "'.$stage['name'].'" do fluxo'.($reconnect !== [] ? ' e liga as etapas que chegavam a ela ao que vinha depois.' : '.'),
            'preview' => ['stageKey' => $key, 'name' => $stage['name'], 'kind' => $type, 'reconnect' => $reconnect, 'references' => []],
            'dependsOn' => [], 'op' => ['op' => 'remove_stage', 'stage' => $key],
        ];
    }

    /**
     * Remoção de um campo de um formulário que já existe (B07), inclusive de dentro de um repetidor. O impacto ('references') é
     * calculado depois, contra o rascunho real.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function removeFieldItem(array $op): array
    {
        if (array_diff(array_keys($op), ['op', 'stage', 'key']) !== []) {
            throw new AiProposalRejected('invalid', 'Para remover um campo informe só a etapa e a chave dele.');
        }
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if (isset($this->stages[$stageKey]['new']) || $stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só dá para remover campos de uma tarefa que já existe no rascunho.');
        }
        $index = collect($stage['fields'])->search(fn ($f) => $f['key'] === ($op['key'] ?? null));
        if ($index === false || ! empty($stage['fields'][$index]['new'])) {
            throw new AiProposalRejected('invalid', 'Campo inexistente na etapa "'.$stage['name'].'".');
        }
        $field = $stage['fields'][$index];
        // tirar um repetidor leva as colunas dele junto: cada uma precisa ser conferida pelo impacto, então só o repetidor inteiro entra
        $children = array_filter($stage['fields'], fn ($f) => ($f['parent'] ?? null) === $field['key']);

        return [
            'type' => 'form_field', 'change' => 'removed', 'selected' => false, 'pending' => [], 'label' => 'Remover o campo "'.$field['label'].'"',
            'description' => 'Tira o campo "'.$field['label'].'" do formulário da etapa "'.$stage['name'].'"'.($children !== [] ? ' (e as '.count($children).' colunas dela).' : '.'),
            'preview' => ['stageKey' => $stageKey, 'stageName' => $stage['name'], 'field' => $this->presentField($field), 'references' => []],
            'dependsOn' => [], 'op' => ['op' => 'remove_form_field', 'stage' => $stageKey, 'key' => $field['key']],
        ];
    }

    /**
     * Descrição e ícone do fluxo novo (B08): só preenche o que está vazio, nunca sobrescreve. Ficam no catálogo, fora do histórico do
     * rascunho: o Desfazer não os reverte, e o preview avisa.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function flowInfoItem(array $op): array
    {
        if (! $this->flowInfo['new']) {
            throw new AiProposalRejected('invalid', 'O agente só preenche a descrição e o ícone ao montar um fluxo novo.');
        }
        if (array_diff(array_keys($op), ['op', 'description', 'icon']) !== []) {
            throw new AiProposalRejected('invalid', 'O agente só preenche a descrição e o ícone do fluxo (o nome e a área são da pessoa).');
        }
        if (! array_key_exists('description', $op) && ! array_key_exists('icon', $op)) {
            throw new AiProposalRejected('invalid', 'Informe a descrição, o ícone ou os dois.');
        }
        $after = [];
        if (array_key_exists('description', $op)) {
            $description = is_string($op['description']) ? trim(strip_tags($op['description'])) : '';
            if ($description === '' || mb_strlen($description) > 240) {
                throw new AiProposalRejected('invalid', 'A descrição do fluxo é um texto simples de até 240 caracteres.');
            }
            if ($this->flowInfo['description'] !== null) {
                throw new AiProposalRejected('invalid', 'O fluxo já tem descrição: o agente só preenche o que está vazio.');
            }
            $after['description'] = $description;
        }
        if (array_key_exists('icon', $op)) {
            if (! is_string($op['icon']) || ! in_array($op['icon'], $this->flowInfo['iconIds'], true)) {
                throw new AiProposalRejected('invalid', 'Esse ícone não existe. O agente só escolhe entre os ícones do catálogo.');
            }
            if ($this->flowInfo['icon'] !== null) {
                throw new AiProposalRejected('invalid', 'O fluxo já tem ícone: o agente só preenche o que está vazio.');
            }
            $after['icon'] = $op['icon'];
        }
        $parts = [];
        foreach (['description' => 'a descrição', 'icon' => 'o ícone'] as $prop => $name) {
            if (isset($after[$prop])) {
                $parts[] = $name;
            }
        }

        return [
            'type' => 'flow_info', 'change' => 'changed', 'pending' => [], 'label' => 'Dados do fluxo',
            'description' => 'Preenche '.implode(' e ', $parts).' do fluxo.',
            'preview' => [
                'before' => ['description' => null, 'icon' => null],
                'after' => $after,
                'note' => 'A descrição e o ícone ficam no cadastro do fluxo: o Desfazer do editor não os reverte. Para mudá-los depois, use as configurações do fluxo.',
            ],
            'dependsOn' => [], 'op' => ['op' => 'set_flow_info'] + $after,
        ];
    }

    /**
     * Renomeia a etapa e/ou muda a descrição; a chave da etapa não muda.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function renameStageItem(array $op): array
    {
        if (array_diff(array_keys($op), ['op', 'stage', 'name', 'description']) !== []) {
            throw new AiProposalRejected('invalid', 'O agente só altera o nome e a descrição de uma etapa; a chave não muda.');
        }
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if (isset($this->stages[$stageKey]['new'])) {
            throw new AiProposalRejected('invalid', 'Só dá para renomear uma etapa que já existe no rascunho.');
        }
        $changes = [];
        foreach (['name' => 120, 'description' => 2000] as $prop => $max) {
            if (! array_key_exists($prop, $op)) {
                continue;
            }
            $value = is_string($op[$prop]) ? trim(strip_tags($op[$prop])) : null;
            if ($value === null || mb_strlen($value) > $max || ($prop === 'name' && $value === '')) {
                throw new AiProposalRejected('invalid', 'Texto inválido para '.($prop === 'name' ? 'o nome' : 'a descrição').' da etapa (até '.$max.' caracteres'.($prop === 'name' ? ', não vazio' : '').').');
            }
            $changes[$prop] = $value;
        }
        $changes = array_filter($changes, fn ($v, $k) => ($stage[$k] ?? '') !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            throw new AiProposalRejected('invalid', 'A etapa "'.$stage['name'].'" já está assim: a mudança não altera nada.');
        }
        $before = array_intersect_key($stage, $changes);
        $this->stages[$stageKey] = $changes + $stage;
        $parts = [];
        if (isset($changes['name'])) {
            $parts[] = 'passa a se chamar "'.$changes['name'].'"';
        }
        if (isset($changes['description'])) {
            $parts[] = 'nova descrição';
        }

        return [
            'type' => 'stage', 'change' => 'changed', 'pending' => [], 'label' => 'Etapa "'.$stage['name'].'"',
            'description' => ucfirst(implode('; ', $parts)).'.',
            'preview' => [
                'stageKey' => $stageKey, 'name' => $changes['name'] ?? $stage['name'], 'kind' => $stage['type'], 'afterStageKey' => null, 'assignee' => null,
                'changes' => array_keys($changes), 'before' => $before, 'after' => $changes,
            ],
            'dependsOn' => [], 'op' => ['op' => 'rename_stage', 'stage' => $stageKey] + $changes,
        ];
    }

    /**
     * Propriedades extras de uma etapa nova (B04): descrição, integração (operação) e espera (timer). Qualquer propriedade fora da
     * lista recusa a proposta inteira.
     *
     * @param  array<string,mixed>  $op
     * @return array{description:?string,operation:?string,timer:?array<string,mixed>,callFlow:mixed,multiApproval:mixed}
     */
    private function stageExtras(array $op, string $type): array
    {
        if (array_diff(array_keys($op), ['op', 'ref', 'name', 'type', 'after', 'assignment', 'description', 'operation', 'timer', 'callFlow', 'multiApproval']) !== []) {
            throw new AiProposalRejected('invalid', 'A etapa nova traz uma propriedade que o agente não aplica.');
        }
        // B14: o fluxo chamado e a aprovação são conferidos no item, quando a proposta inteira já foi lida
        if (array_key_exists('callFlow', $op) && $type !== 'call_flow') {
            throw new AiProposalRejected('invalid', 'Só uma etapa de chamar fluxo tem fluxo chamado.');
        }
        if (array_key_exists('multiApproval', $op) && $type !== 'multi_approval') {
            throw new AiProposalRejected('invalid', 'Só uma etapa de aprovação por várias pessoas tem aprovadores e regra de aprovação.');
        }
        $description = null;
        if (array_key_exists('description', $op)) {
            $text = is_string($op['description']) ? trim(strip_tags($op['description'])) : null;
            if ($text === null || mb_strlen($text) > 2000) {
                throw new AiProposalRejected('invalid', 'Descrição inválida para a etapa nova (texto de até 2.000 caracteres).');
            }
            $description = $text === '' ? null : $text;
        }
        $operation = null;
        if (array_key_exists('operation', $op)) {
            if ($type !== 'service_task') {
                throw new AiProposalRejected('invalid', 'Só uma etapa de integração tem operação.');
            }
            if (! is_string($op['operation']) || ! isset($this->operations[$op['operation']])) {
                throw new AiProposalRejected('invalid', 'Integração inexistente ou inativa: o agente só escolhe operações da lista, nunca cria.');
            }
            $operation = $op['operation'];
        }
        $timer = null;
        if ($type === 'timer') {
            $timer = $this->timer($op['timer'] ?? null);
        } elseif (array_key_exists('timer', $op)) {
            throw new AiProposalRejected('invalid', 'Só uma etapa de espera tem tempo de espera.');
        }

        return ['description' => $description, 'operation' => $operation, 'timer' => $timer, 'callFlow' => $op['callFlow'] ?? null, 'multiApproval' => $op['multiApproval'] ?? null];
    }

    /**
     * Espera por duração (ISO 8601 só com dias, horas e minutos, de 1 minuto a 365 dias) ou até a data de um campo existente do tipo data.
     *
     * @return array{mode:string,duration?:string,dateField?:string,text:string}
     */
    private function timer(mixed $timer): array
    {
        if (! is_array($timer) || array_diff(array_keys($timer), ['mode', 'duration', 'dateField']) !== []) {
            throw new AiProposalRejected('invalid', 'Informe como a espera funciona: uma duração (por exemplo PT4H) ou um campo de data.');
        }
        if (($timer['mode'] ?? null) === 'duration' && ! array_key_exists('dateField', $timer)) {
            $duration = is_string($timer['duration'] ?? null) ? strtoupper(trim($timer['duration'])) : '';
            if (! preg_match('/^P(?:(\d{1,3})D)?(?:T(?:(\d{1,4})H)?(?:(\d{1,5})M)?)?$/', $duration, $m) || str_ends_with($duration, 'T')) {
                throw new AiProposalRejected('invalid', 'Duração da espera inválida: use dias, horas e minutos, como P2D, PT4H ou P1DT12H.');
            }
            [$days, $hours, $minutes] = [(int) ($m[1] ?? 0), (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
            $total = $days * 1440 + $hours * 60 + $minutes;
            if ($total < 1 || $total > 365 * 1440) {
                throw new AiProposalRejected('invalid', 'A espera deve durar de 1 minuto a 365 dias.');
            }
            $parts = array_filter([$days ? $days.($days === 1 ? ' dia' : ' dias') : null, $hours ? $hours.($hours === 1 ? ' hora' : ' horas') : null, $minutes ? $minutes.($minutes === 1 ? ' minuto' : ' minutos') : null]);
            $last = array_pop($parts);

            return ['mode' => 'duration', 'duration' => $duration, 'text' => 'Aguarda '.($parts ? implode(', ', $parts).' e '.$last : $last)];
        }
        if (($timer['mode'] ?? null) === 'date' && ! array_key_exists('duration', $timer)) {
            $field = $timer['dateField'] ?? null;
            if (! is_string($field) || ($this->fieldTypes[$field] ?? null) !== 'datetime') {
                throw new AiProposalRejected('invalid', 'O campo de data da espera não existe no formulário ou não é do tipo data.');
            }

            return ['mode' => 'date', 'dateField' => $field, 'text' => 'Aguarda até a data do campo "'.($this->fieldLabels[$field] ?? $field).'"'];
        }
        throw new AiProposalRejected('invalid', 'Informe como a espera funciona: uma duração (por exemplo PT4H) ou um campo de data.');
    }

    /** @param array{value:int,unit:string}|null $sla */
    private function slaText(?array $sla): ?string
    {
        if ($sla === null) {
            return null;
        }
        $n = $sla['value'];

        return match ($sla['unit']) {
            'hours' => $n.($n === 1 ? ' hora' : ' horas'),
            'days' => $n.($n === 1 ? ' dia' : ' dias'),
            'business_hours' => $n.($n === 1 ? ' hora útil' : ' horas úteis'),
            default => $n.($n === 1 ? ' dia útil' : ' dias úteis'),
        };
    }

    /**
     * Prazo (SLA) de uma tarefa: valor, unidade e lembrete. Só isso; escalonamento, ação no vencimento e plano de ação ficam fora.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function slaItem(array $op): array
    {
        if (array_diff(array_keys($op), ['op', 'stage', 'value', 'unit', 'reminders']) !== []) {
            throw new AiProposalRejected('invalid', 'O agente só define valor, unidade e lembrete do prazo.');
        }
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if ($stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só tarefas têm prazo.');
        }
        $unit = $op['unit'] ?? null;
        if (! is_string($unit) || ! in_array($unit, self::SLA_UNITS, true)) {
            throw new AiProposalRejected('invalid', 'Unidade de prazo inválida: use horas, dias, horas úteis ou dias úteis.');
        }
        $value = $op['value'] ?? null;
        $max = in_array($unit, ['hours', 'business_hours'], true) ? 8760 : 365;
        if (! is_int($value) || $value < 1 || $value > $max) {
            throw new AiProposalRejected('invalid', 'O prazo deve ser de 1 a 8.760 horas ou de 1 a 365 dias.');
        }
        $reminders = null;
        if (array_key_exists('reminders', $op)) {
            $r = $op['reminders'];
            if (! is_array($r) || array_diff(array_keys($r), ['enabled', 'beforePercent']) !== [] || ! is_bool($r['enabled'] ?? null)) {
                throw new AiProposalRejected('invalid', 'Lembrete inválido: informe se está ligado e, se quiser, a antecedência em percentual do prazo.');
            }
            $percent = $r['beforePercent'] ?? null;
            if ($percent !== null && (! is_int($percent) || $percent < 10 || $percent > 95)) {
                throw new AiProposalRejected('invalid', 'A antecedência do lembrete deve ser de 10% a 95% do prazo.');
            }
            $reminders = ['enabled' => $r['enabled'], 'beforePercent' => $r['enabled'] ? ($percent ?? 80) : ($percent ?? ($stage['config']['reminders']['beforePercent'] ?? 80))];
        }
        $current = $stage['config']['sla'] ?? null;
        $currentReminders = $stage['config']['reminders'] ?? null;
        $sameSla = $current !== null && $current['value'] === $value && $current['unit'] === $unit;
        $sameReminders = $reminders === null || ($currentReminders !== null && $currentReminders['enabled'] === $reminders['enabled'] && ($currentReminders['beforePercent'] ?? null) === $reminders['beforePercent'])
            || ($currentReminders === null && ! $reminders['enabled']);
        if ($sameSla && $sameReminders) {
            throw new AiProposalRejected('invalid', 'O prazo da etapa "'.$stage['name'].'" já está assim: a mudança não altera nada.');
        }
        $after = ['value' => $value, 'unit' => $unit, 'text' => $this->slaText(['value' => $value, 'unit' => $unit])];
        $effective = $reminders ?? ($currentReminders !== null ? ['enabled' => (bool) $currentReminders['enabled'], 'beforePercent' => $currentReminders['beforePercent'] ?? null] : null);
        $after['reminders'] = $effective === null ? null : ['enabled' => $effective['enabled'], 'beforePercent' => $effective['beforePercent'], 'text' => $effective['enabled'] ? 'Lembrete aos '.($effective['beforePercent'] ?? 80).'% do prazo' : 'Sem lembrete'];
        $before = $current === null ? null : ['value' => $current['value'], 'unit' => $current['unit'], 'text' => $this->slaText($current)];
        $pending = [];
        if (in_array($unit, ['business_hours', 'business_days'], true) && ! $this->calendar) {
            $pending[] = 'Associe um calendário ao fluxo (ou defina o calendário padrão) para usar prazo em dias ou horas úteis.';
        }
        $this->stages[$stageKey]['config']['sla'] = ['value' => $value, 'unit' => $unit];
        if ($reminders !== null) {
            $this->stages[$stageKey]['config']['reminders'] = $reminders;
        }
        $norm = ['op' => 'set_stage_sla', 'stage' => $stageKey, 'value' => $value, 'unit' => $unit] + ($reminders !== null ? ['reminders' => $reminders] : []);

        return [
            'type' => 'stage', 'change' => 'changed', 'pending' => $pending, 'label' => 'Prazo de "'.$stage['name'].'"',
            'description' => 'O prazo passa a ser de '.$after['text'].($after['reminders'] ? '; '.mb_strtolower(mb_substr($after['reminders']['text'], 0, 1)).mb_substr($after['reminders']['text'], 1) : '').'.',
            'preview' => [
                'stageKey' => $stageKey, 'name' => $stage['name'], 'kind' => $stage['type'], 'afterStageKey' => null, 'assignee' => null,
                'changes' => ['sla'], 'before' => ['sla' => $before], 'after' => ['sla' => $after],
            ],
            'dependsOn' => $this->deps($stageKey), 'op' => $norm,
        ];
    }

    /**
     * E-mail ao responsável (B14): liga ou desliga e, se pedido, troca o texto e a regra para tarefa de grupo. O contexto não traz o texto
     * gravado; sem texto novo, a prévia mostra o padrão (etapa ainda sem e-mail configurado) ou avisa que o texto atual fica.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function notificationItem(array $op): array
    {
        $n = AiStageSpec::notification($op);
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if ($stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só uma tarefa avisa por e-mail quem a recebe: escolha uma etapa de tarefa.');
        }
        $current = is_array($stage['config']['notify'] ?? null) ? $stage['config']['notify'] : null;
        $currentOn = (bool) ($current['enabled'] ?? false);
        $currentPolicy = (string) ($current['groupPolicy'] ?? 'members');
        $textChanged = $n['subject'] !== null || $n['body'] !== null;
        $policyChanged = $n['groupPolicy'] !== null && $n['groupPolicy'] !== $currentPolicy;
        if ($n['enabled'] === $currentOn && ! $textChanged && ! $policyChanged) {
            throw new AiProposalRejected('invalid', 'O e-mail da etapa "'.$stage['name'].'" já está assim: a mudança não altera nada.');
        }
        // o texto que vale depois de aplicar: o proposto; sem proposta, o padrão se a etapa ainda não tem e-mail configurado (o atual o contexto não traz)
        $subject = $n['subject'] ?? ($current === null ? NotificationTemplate::DEFAULT_SUBJECT : null);
        $body = $n['body'] ?? ($current === null ? NotificationTemplate::DEFAULT_BODY : null);
        $example = AiStageSpec::notificationExample($subject ?? '', $body ?? '', (string) ($this->flowName ?? 'Fluxo'), $stage['name'], $stage['group'] !== null ? ($this->groups[$stage['group']] ?? null) : null);
        $policy = $n['groupPolicy'] ?? $currentPolicy;
        $this->stages[$stageKey]['config']['notify'] = ['enabled' => $n['enabled'], 'groupPolicy' => $policy];

        $parts = [];
        if ($n['enabled'] !== $currentOn) {
            $parts[] = $n['enabled'] ? 'Quem recebe a tarefa passa a ser avisado por e-mail'.($textChanged ? ', com o texto proposto' : '') : 'A etapa deixa de avisar por e-mail quem recebe a tarefa';
        } elseif ($textChanged) {
            $parts[] = 'O e-mail a quem recebe a tarefa muda de texto';
        }
        if ($policyChanged) {
            $parts[] = $policy === 'group_mailbox' ? 'em tarefa de grupo, o e-mail vai para a caixa do grupo' : 'em tarefa de grupo, o e-mail vai a cada membro';
        }
        $description = implode('; ', $parts);

        return [
            'type' => 'stage', 'change' => 'changed', 'pending' => [], 'label' => 'E-mail de "'.$stage['name'].'"',
            'description' => mb_strtoupper(mb_substr($description, 0, 1)).mb_substr($description, 1).'.',
            'preview' => [
                'stageKey' => $stageKey, 'name' => $stage['name'], 'kind' => $stage['type'], 'afterStageKey' => null, 'assignee' => null,
                'changes' => ['notification'],
                'before' => ['notification' => ['enabled' => $currentOn, 'groupPolicy' => $currentPolicy]],
                'after' => ['notification' => [
                    'enabled' => $n['enabled'], 'groupPolicy' => $policy, 'textChanged' => $textChanged, 'subject' => $subject,
                    'subjectExample' => $subject === null ? null : $example['subjectExample'], 'bodyExample' => $body === null ? null : $example['bodyExample'],
                ]],
            ],
            'dependsOn' => $this->deps((string) $stageKey),
            'op' => ['op' => 'set_stage_notification', 'stage' => $stageKey, 'enabled' => $n['enabled']] + array_filter(['subject' => $n['subject'], 'body' => $n['body'], 'groupPolicy' => $n['groupPolicy']], fn ($v) => $v !== null),
        ];
    }

    /**
     * Devolução à etapa anterior (B14, M09): só tarefa, nunca a de abertura (não há etapa anterior) nem aprovação por várias pessoas
     * (o aprovador só vota; TaskReturn::canReturn recusa a tarefa de uma rodada e o validador avisa approval_pass_return).
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function returnItem(array $op): array
    {
        if (array_diff(array_keys($op), ['op', 'stage', 'allowReturn']) !== [] || ! is_bool($op['allowReturn'] ?? null)) {
            throw new AiProposalRejected('invalid', 'Informe só a etapa e se quem executa pode devolver a solicitação (verdadeiro ou falso).');
        }
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if ($stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só quem executa uma tarefa pode devolver a solicitação: escolha uma etapa de tarefa.');
        }
        $allow = $op['allowReturn'];
        $current = (bool) ($stage['config']['allowReturn'] ?? false);
        if ($allow && $stageKey === $this->openingKey) {
            throw new AiProposalRejected('invalid', 'A etapa "'.$stage['name'].'" é a de abertura: quem a preenche é quem abre a solicitação, e não há etapa anterior para onde devolver.');
        }
        if ($allow && (isset($this->approvalStages[$stageKey]) || ! empty($stage['config']['multiApproval']))) {
            throw new AiProposalRejected('invalid', 'A etapa "'.$stage['name'].'" é uma aprovação por várias pessoas: cada aprovador só vota, e a solicitação não pode ser devolvida a partir dela.');
        }
        if ($allow === $current) {
            throw new AiProposalRejected('invalid', 'A devolução da etapa "'.$stage['name'].'" já está assim: a mudança não altera nada.');
        }
        $this->stages[$stageKey]['config']['allowReturn'] = $allow;

        return [
            'type' => 'stage', 'change' => 'changed', 'pending' => [], 'label' => 'Devolução em "'.$stage['name'].'"',
            'description' => $allow ? 'Quem executa a etapa passa a poder devolver a solicitação a uma etapa anterior, informando o motivo.' : 'Quem executa a etapa deixa de poder devolver a solicitação.',
            'preview' => [
                'stageKey' => $stageKey, 'name' => $stage['name'], 'kind' => $stage['type'], 'afterStageKey' => null, 'assignee' => null,
                'changes' => ['return'], 'before' => ['return' => ['allowReturn' => $current]], 'after' => ['return' => ['allowReturn' => $allow]],
            ],
            'dependsOn' => $this->deps((string) $stageKey), 'op' => ['op' => 'set_stage_return', 'stage' => $stageKey, 'allowReturn' => $allow],
        ];
    }

    /**
     * Transforma uma tarefa em aprovação por várias pessoas, ou ajusta a que já é (B14, N11). A aprovação simples, se houver, continua
     * como está (as duas convivem na configuração). Devolução ligada recusa, a menos que a mesma proposta a desligue.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function multiApprovalItem(array $op): array
    {
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if ($stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só uma tarefa pode virar aprovação por várias pessoas.');
        }
        if (($stage['kind'] ?? null) === 'multi_approval') {
            throw new AiProposalRejected('invalid', 'A etapa "'.$stage['name'].'" já nasce como aprovação por várias pessoas nesta proposta: configure a aprovação na criação dela.');
        }
        if ($stageKey === $this->openingKey) {
            throw new AiProposalRejected('invalid', 'A etapa "'.$stage['name'].'" é a de abertura: quem a preenche é quem abre a solicitação, e ela não pode ser uma aprovação por várias pessoas.');
        }
        if ($this->returnChanges[$stageKey] ?? (bool) ($stage['config']['allowReturn'] ?? false)) {
            throw new AiProposalRejected('invalid', 'A etapa "'.$stage['name'].'" permite devolver a solicitação, e isso não vale em aprovação por várias pessoas. Proponha também desligar a devolução nesta etapa, ou mantenha a etapa como está.');
        }
        $current = is_array($stage['config']['multiApproval'] ?? null) ? $stage['config']['multiApproval'] : null;
        $raw = array_diff_key($op, ['op' => 1, 'stage' => 1]);
        if ($raw === [] && $current !== null) {
            throw new AiProposalRejected('invalid', 'Informe o que muda na aprovação por várias pessoas da etapa "'.$stage['name'].'".');
        }
        $this->assertApproversGroupNotArchived($raw['approvers'] ?? null);
        $multi = AiStageSpec::multiApproval($raw, $current, $this->groups, $this->personFields(), $this->stageFieldLabels((string) $stageKey));
        $before = $current === null ? null : array_replace(AiStageSpec::defaults(), $current);
        if ($before !== null && $before == $multi['config']) {
            throw new AiProposalRejected('invalid', 'A aprovação por várias pessoas da etapa "'.$stage['name'].'" já está assim: a mudança não altera nada.');
        }
        $this->stages[$stageKey]['config']['multiApproval'] = $multi['config'];
        $labels = $this->fieldLabels + $this->proposedFields;
        $after = AiStageSpec::presentMultiApproval($multi['config'], $this->groups, $labels);
        $text = mb_strtolower(mb_substr($after['text'], 0, 1)).mb_substr($after['text'], 1);

        return [
            'type' => 'stage', 'change' => 'changed', 'pending' => $multi['pending'], 'label' => 'Aprovação de "'.$stage['name'].'"',
            'description' => $current === null ? 'A etapa passa a ser uma aprovação por várias pessoas: '.$text : 'A aprovação da etapa muda: '.$text,
            'preview' => [
                'stageKey' => $stageKey, 'name' => $stage['name'], 'kind' => $stage['type'], 'afterStageKey' => null, 'assignee' => null,
                'changes' => ['multiApproval'],
                'before' => ['multiApproval' => $before === null ? null : AiStageSpec::presentMultiApproval($before, $this->groups, $labels)],
                'after' => ['multiApproval' => $after],
            ],
            'dependsOn' => $this->deps((string) $stageKey), 'op' => ['op' => 'set_multi_approval', 'stage' => $stageKey] + $multi['patch'],
        ];
    }

    /** @return array<string,string> campos que podem indicar aprovadores: de pessoa ou de consulta de colaborador (chave → rótulo) */
    private function personFields(): array
    {
        $out = [];
        foreach ($this->fieldTypes as $key => $type) {
            if ($type === 'person' || isset($this->userRefs[$key])) {
                $out[$key] = $this->fieldLabels[$key] ?? $key;
            }
        }

        return $out;
    }

    /** @return array<string,string> campos de primeiro nível do formulário da etapa (chave → rótulo), com os que a proposta cria nela */
    private function stageFieldLabels(string $stageKey): array
    {
        $out = [];
        foreach ($this->stages[$stageKey]['fields'] ?? [] as $f) {
            if (empty($f['parent'])) {
                $out[(string) $f['key']] = (string) ($f['label'] ?? $f['key']);
            }
        }

        return $out + ($this->proposedStageFields[$stageKey] ?? []);
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function textItem(array $op): array
    {
        $text = is_string($op['text'] ?? null) ? trim(strip_tags($op['text'])) : '';
        if ($text === '' || mb_strlen($text) > 500) {
            throw new AiProposalRejected('invalid', 'Observação inválida.');
        }

        return ['type' => 'text', 'change' => 'new', 'label' => 'Observação', 'description' => $text, 'preview' => (object) [], 'dependsOn' => [], 'op' => ['op' => 'note', 'text' => $text]];
    }
}
