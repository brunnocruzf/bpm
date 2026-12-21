<?php

namespace App\Ai;

use App\Approval\MultiApproval;
use App\CallFlow\CallFlowConfig;
use App\Decision\DecisionTableService;
use App\Flow\AssignmentRule;
use App\Flow\FlowGraph;
use App\Flow\FlowIcons;
use App\Flow\FlowValidator;
use App\Flow\StageCatalog;
use App\Flow\StageVisibility;
use App\Forms\FieldCatalog;
use App\Forms\FormioSchema;
use App\Models\BpmGroup;
use App\Models\BusinessCalendar;
use App\Models\DecisionTable;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as Stage;
use App\Packages\FormPackages;
use App\Support\SensitiveData;

/**
 * O que vai ao provedor (ADR-0030, RN-17): só a definição do rascunho (etapas, rotas, nomes de grupos, campos dos
 * formulários, referências de usuário da definição e metadados de regras de decisão publicadas). Nunca solicitações,
 * respostas de formulário, anexos, dados de pessoas, e-mails ou segredos.
 */
final class AiContextBuilder
{
    /** Revisão do rascunho: a última alteração real (registros de edição assumida/liberada não contam). */
    public static function revision(ProcessDefinitionVersion $version): int
    {
        return (int) DefinitionVersionEvent::where('definition_version_id', $version->id)->where('area', '!=', DefinitionVersionEvent::AREA_EDIT)->max('seq');
    }

    /** @return array<string,mixed> */
    public function build(ProcessDefinitionVersion $version, string $origin = 'editor'): array
    {
        $graph = FlowGraph::load($version);
        $userRefFields = $graph->userRefFields();
        $fieldLabels = array_map(fn ($f) => $f['label'], $graph->fieldIndex());
        $keyById = [];
        $stages = [];
        $decisionFields = [];
        $humans = count(array_filter($graph->stages, fn ($st) => $st->isHuman()));
        $ends = count(array_filter($graph->stages, fn ($st) => $st->stage_type === Stage::END));
        foreach ($graph->ordered() as $s) {
            $keyById[$s->id] = $s->stage_key;
            $fields = [];
            if ($s->form) {
                $describe = function (array $c, ?string $parent) use ($userRefFields): array {
                    $field = [
                        'key' => $c['key'],
                        'label' => (string) ($c['label'] ?? $c['key']),
                        'type' => $c['type'],
                        'required' => (bool) ($c['validate']['required'] ?? false),
                        'description' => (string) ($c['description'] ?? ''),
                        'placeholder' => (string) ($c['placeholder'] ?? ''),
                    ];
                    if ($parent !== null) {
                        $field['parent'] = $parent; // coluna de um repetidor (B07)
                    }
                    if (SensitiveData::isSensitive($c)) {
                        $field['sensitive'] = true;
                    }
                    if (isset($userRefFields[$c['key']])) {
                        $field['userRef'] = true;
                    }

                    return $field + AiFieldSpec::read($c);
                };
                foreach (FormioSchema::dataComponents((array) ($s->form->schema['components'] ?? [])) as $c) {
                    $fields[] = $describe($c, null);
                    if (($c['type'] ?? '') === 'datagrid') {
                        foreach (FormioSchema::dataComponents((array) ($c['components'] ?? [])) as $child) {
                            $fields[] = $describe($child, (string) $c['key']);
                        }
                    }
                }
            }
            // B16: estrutura do formulário em árvore enxuta (só etapas com formulário); o layout_form precisa
            // saber onde cada campo está e quais seções já existem, e o validador precisa ver condição nos contêineres
            $layout = $s->form ? self::layoutTree((array) ($s->form->schema['components'] ?? [])) : [];
            $rule = AssignmentRule::of($s);
            $assignment = $rule === null
                ? ['mode' => AssignmentRule::GROUP]
                : ['mode' => $rule['mode']] + array_intersect_key($rule, array_flip(['fallbackGroup', 'excludeRequester', 'fields', 'decisionTableId', 'inputs', 'resultGroupMap']));
            $decision = (array) $s->configValue('decision');
            foreach ((array) ($decision['inputs'] ?? []) as $fieldKey) {
                if (is_string($fieldKey) && $fieldKey !== '') {
                    $decisionFields[$fieldKey] = true;
                }
            }
            $stages[] = [
                'key' => $s->stage_key, 'name' => $s->name, 'description' => (string) ($s->description ?? ''), 'type' => $s->stage_type, 'group' => $s->lane,
                'assignment' => $assignment, 'fields' => $fields, 'config' => self::stageConfig($s, $fieldLabels),
                // B07: etapa que o agente pode propor remover (nunca o início, a última tarefa humana nem o último fim)
                'deletable' => match (true) {
                    $s->stage_type === Stage::START => false,
                    $s->isHuman() => $humans > 1,
                    $s->stage_type === Stage::END => $ends > 1,
                    default => true,
                },
                ...($s->form ? ['layout' => $layout] : []),
            ];
        }
        $routes = [];
        foreach ($graph->transitions as $t) {
            $routes[] = [
                'from' => $keyById[$t->source_stage_id] ?? null, 'to' => $keyById[$t->target_stage_id] ?? null, 'label' => $t->label,
                'condition' => $t->condition, 'default' => (bool) $t->is_default,
            ];
        }
        $userRefs = [];
        foreach ($userRefFields as $key => $info) {
            $userRefs[] = [
                'key' => $key,
                'label' => $info['label'],
                'userRef' => true,
                'stages' => array_values(array_unique($info['stages'])),
            ];
        }

        $newFlow = $origin === 'new_flow';
        $catalog = $version->catalog;

        return [
            'flow' => $newFlow
                ? ['name' => $catalog->name ?? null, 'category' => $catalog->category ?? null, 'description' => $catalog->description ?? null, 'icon' => $catalog->icon ?? null]
                : ['name' => $catalog->name ?? null],
            'stages' => self::limitOptions(self::withUsage($stages, $routes, $decisionFields)),
            'routes' => $routes,
            // campos que alimentam a regra de decisão de um gateway (a lista de opções deles não pode perder valor)
            'decisionFields' => array_keys($decisionFields),
            // 08: só grupos escolhíveis vão ao provedor; os arquivados vêm separados (chave + nome do arquivamento) para leitura histórica e recusa específica
            'groups' => BpmGroup::query()->selectable()->orderBy('key')->get(['key', 'name'])->map(fn ($g) => ['key' => $g->key, 'name' => $g->name])->all(),
            'archivedGroups' => BpmGroup::query()->whereNotNull('archived_at')->orderByRaw('COALESCE(archived_name, name)')->get(['key', 'name', 'archived_name'])
                ->map(fn (BpmGroup $g) => ['key' => $g->key, 'name' => $g->archived_name ?? $g->name])->values()->all(),
            'userRefs' => $userRefs,
            'decisionTables' => self::decisionTables(),
            // resultado do validador de rascunho (B09): só severidade, código, mensagem e chave da etapa, no máximo 30 (erros primeiro)
            'validation' => self::validation($graph),
            // operações de integração ATIVAS que o agente pode escolher: só chave, rótulo e nomes de variáveis (nunca conexão, URL ou segredo)
            'operations' => self::operations(),
            // fluxos publicados que podem ser chamados como subprocesso (B14): só definição, até 30
            'callableFlows' => self::callableFlows($version),
            // pacotes de formulário ativos (B16): chave, nome, descrição e se têm bloco pronto para use_form_package
            'formPackages' => self::formPackages(),
            // fontes de consulta ativas e autorizadas (B16): só chave, rótulo, sistema e campos (serverOnly marcados); nunca conexão nem segredo
            'lookupSources' => self::lookupSources(),
            // prazo em dias ou horas úteis precisa de calendário (do fluxo ou o padrão da organização)
            ...($newFlow ? ['isNewFlow' => true, 'iconIds' => FlowIcons::ALL] : []),
            'businessCalendar' => ($version->catalog->calendar_id ?? null) !== null || BusinessCalendar::where('is_default', true)->exists(),
        ];
    }

    /** Máximo de problemas do validador enviados ao provedor. */
    public const MAX_PROBLEMS = 30;

    /**
     * @return array{valid:bool,problems:list<array{severity:string,code:string,message:string,stageKey:?string}>,truncated?:true,total?:int}
     */
    private static function validation(FlowGraph $graph): array
    {
        $all = (new FlowValidator)->validate($graph);
        $rank = ['error' => 0, 'warning' => 1, 'info' => 2];
        // ordenação estável: erros, avisos e informações, cada grupo na ordem em que o validador os achou
        $indexed = [];
        foreach ($all as $i => $p) {
            $indexed[] = [$rank[$p['severity']] ?? 3, $i, $p];
        }
        usort($indexed, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $problems = array_map(fn (array $row) => [
            'severity' => (string) $row[2]['severity'], 'code' => (string) $row[2]['code'], 'message' => (string) $row[2]['message'], 'stageKey' => $row[2]['stageKey'] ?? null,
        ], array_slice($indexed, 0, self::MAX_PROBLEMS));
        $out = ['valid' => ! FlowValidator::hasErrors($all), 'problems' => $problems];
        if (count($all) > self::MAX_PROBLEMS) {
            $out['truncated'] = true;
            $out['total'] = count($all);
        }

        return $out;
    }

    /**
     * Resumo de onde cada campo é usado (B07), só contagem por categoria e só quando há uso, para o modelo não propor uma remoção
     * impossível: `route_condition` (condições de rota), `field_condition` (regra de exibição de outro campo), `calculation`
     * (fórmula de outro campo) e `decision` (regra de decisão ou de "Quem executa").
     *
     * @param  list<array<string,mixed>>  $stages
     * @param  list<array<string,mixed>>  $routes
     * @param  array<string,true>  $decisionFields
     * @return list<array<string,mixed>>
     */
    private static function withUsage(array $stages, array $routes, array $decisionFields): array
    {
        $usage = [];
        $bump = function (string $key, string $category) use (&$usage): void {
            $usage[$key][$category] = ($usage[$key][$category] ?? 0) + 1;
        };
        foreach ($routes as $r) {
            foreach ((array) ($r['condition']['rules'] ?? []) as $rule) {
                if (is_string($rule['field'] ?? null)) {
                    $bump($rule['field'], 'route_condition');
                }
            }
        }
        foreach ($stages as $stage) {
            $assignment = (array) ($stage['assignment'] ?? []);
            foreach (($assignment['mode'] ?? null) === 'decision_table' ? (array) ($assignment['inputs'] ?? []) : [] as $fieldKey) {
                if (is_string($fieldKey)) {
                    $bump($fieldKey, 'decision');
                }
            }
            foreach ($stage['fields'] as $f) {
                foreach ((array) ($f['visible']['conditions'] ?? []) as $c) {
                    if (is_string($c['field'] ?? null)) {
                        $bump($c['field'], 'field_condition');
                    }
                }
                foreach (AiFieldSpec::formulaFields((array) ($f['calculation'] ?? [])) as [$ref]) {
                    $bump($ref, 'calculation');
                }
            }
        }
        foreach (array_keys($decisionFields) as $fieldKey) {
            $bump($fieldKey, 'decision');
        }
        foreach ($stages as $n => $stage) {
            foreach ($stage['fields'] as $m => $f) {
                if (isset($usage[$f['key']])) {
                    $stages[$n]['fields'][$m]['usedBy'] = $usage[$f['key']];
                }
            }
        }

        return $stages;
    }

    /**
     * Contexto grande demais: acima do teto de opções (documentado em AiFieldSpec) as listas dos campos seguintes vão cortadas nas primeiras
     * opções, com `optionsTruncated` e `optionsCount`, em vez de estourar o contexto. O agente é instruído a avisar no texto.
     *
     * @param  list<array<string,mixed>>  $stages
     * @return list<array<string,mixed>>
     */
    private static function limitOptions(array $stages): array
    {
        $used = 0;
        foreach ($stages as $n => $stage) {
            foreach ($stage['fields'] as $m => $field) {
                $options = $field['options'] ?? null;
                if (! is_array($options)) {
                    continue;
                }
                if ($used + count($options) <= AiFieldSpec::CONTEXT_OPTIONS_BUDGET) {
                    $used += count($options);

                    continue;
                }
                $stages[$n]['fields'][$m]['options'] = array_slice($options, 0, AiFieldSpec::CONTEXT_OPTIONS_PER_FIELD_WHEN_CUT);
                $stages[$n]['fields'][$m]['optionsTruncated'] = true;
                $stages[$n]['fields'][$m]['optionsCount'] = count($options);
                $used += AiFieldSpec::CONTEXT_OPTIONS_PER_FIELD_WHEN_CUT;
            }
        }

        return $stages;
    }

    /** @return list<array{id:string,name:string,inputs:list<array{key:string,label:string,type:string}>,results:list<string>,sampleRows:list<array{conditions:array<string,string>,result:string}>,defaultResult:string}> */
    public static function decisionTables(): array
    {
        $service = app(DecisionTableService::class);
        $out = [];
        foreach (DecisionTable::whereNotNull('published_version')->orderBy('name')->get() as $table) {
            $published = $table->publishedVersion();
            if (! $published) {
                continue;
            }
            $def = $published->definition();
            $out[] = [
                'id' => $table->id,
                'name' => $published->name,
                'inputs' => array_map(fn ($in) => [
                    'key' => (string) ($in['key'] ?? ''),
                    'label' => (string) ($in['label'] ?? $in['key'] ?? ''),
                    'type' => (string) ($in['type'] ?? 'string'),
                ], $published->inputs),
                'results' => $service->results($def),
                // B15: amostra das primeiras 5 linhas (texto das células) para o modelo entender o formato; regra em rascunho nunca vai ao provedor
                'sampleRows' => array_map(fn ($row) => [
                    'conditions' => array_map(fn ($v) => (string) ($v ?? ''), (array) ($row['conditions'] ?? [])),
                    'result' => (string) ($row['result'] ?? ''),
                ], array_slice($def['rows'], 0, 5)),
                'defaultResult' => (string) ($def['defaultRow']['result'] ?? ''),
            ];
        }

        return $out;
    }

    /** @return list<array{key:string,label:string,inputs:list<string>,outputs:list<string>}> */
    public static function operations(): array
    {
        $out = [];
        foreach (StageCatalog::serviceOperations(true) as $key => $op) {
            if (($op['active'] ?? true) === false) {
                continue;
            }
            $out[] = ['key' => (string) $key, 'label' => (string) $op['label'], 'inputs' => $op['inputs'], 'outputs' => $op['outputs']];
        }

        return $out;
    }

    /**
     * Pacotes de formulário ativos (B16): chave, nome, descrição e se têm bloco de schema pronto
     * (`FormPackages::blocks()`) que o `use_form_package` pode inserir. O pacote `ax2012` aparece
     * sem bloco (ready=false): a presença dele na lista é o que autoriza o `add_lookup_field`.
     *
     * @return list<array{key:string,name:string,description:string,ready:bool}>
     */
    public static function formPackages(): array
    {
        $defs = FormPackages::definitions();
        $blocks = FormPackages::blocks();

        return array_map(fn ($k) => [
            'key' => $k, 'name' => $defs[$k]['title'], 'description' => $defs[$k]['description'], 'ready' => isset($blocks[$k]),
        ], FormPackages::active());
    }

    /**
     * Fontes de consulta ativas e autorizadas (B16), no mesmo formato do catálogo do editor:
     * chave, rótulo, sistema e campos, com `serverOnly` nos que ficam só no servidor. Nunca URL
     * de conexão nem credencial.
     *
     * @return list<array{key:string,label:string,system:string,fields:list<array{key:string,label:string,serverOnly:bool}>}>
     */
    public static function lookupSources(): array
    {
        return FieldCatalog::describe()['lookupSources'] ?? [];
    }

    /**
     * Árvore enxuta do formulário (B16): contêineres de layout com título e filhos; campo é folha
     * (o repetidor é folha: as colunas dele vivem em escopo próprio e já vão em `fields` com
     * `parent`). Contêiner com `conditional` vem marcado, para o layout_form poder ser recusado.
     *
     * @param  list<array<string,mixed>>  $components
     * @return list<array<string,mixed>>
     */
    private static function layoutTree(array $components): array
    {
        $out = [];
        foreach ($components as $c) {
            $type = (string) ($c['type'] ?? '');
            if ($type === 'columns') {
                $node = ['kind' => 'columns'];
                if (! empty($c['key'])) {
                    $node['key'] = $c['key'];
                }
                if (! empty($c['conditional'])) {
                    $node['conditional'] = true;
                }
                $node['children'] = self::layoutTree(FormioSchema::children($c));
                $out[] = $node;
            } elseif (in_array($type, ['panel', 'fieldset', 'well'], true)) {
                $node = ['kind' => $type];
                $title = trim((string) ($c['title'] ?? $c['legend'] ?? ''));
                if ($title !== '') {
                    $node['title'] = $title;
                }
                if (! empty($c['key'])) {
                    $node['key'] = $c['key'];
                }
                if (! empty($c['conditional'])) {
                    $node['conditional'] = true;
                }
                $node['children'] = self::layoutTree(FormioSchema::children($c));
                $out[] = $node;
            } elseif (in_array($type, FormioSchema::INPUTS, true)) {
                $out[] = ['kind' => 'field', 'key' => (string) ($c['key'] ?? ''), 'title' => (string) ($c['label'] ?? $c['key'] ?? '')];
            }
            // conteúdo estático (content/htmlelement) não entra: não é campo nem seção
        }

        return $out;
    }

    /**
     * Fluxos que esta versão pode chamar como subprocesso (B14): ativos, com versão publicada e implantada no motor, sem o próprio
     * fluxo e sem os que chamam este de volta (direta ou indiretamente). Só definição: chave, nome, versão publicada, campos do
     * formulário de abertura (as entradas, obrigatórias primeiro) e campos de todos os formulários (as saídas).
     *
     * @return list<array{key:string,name:string,version:int,inputs:list<array{key:string,label:string,required:bool}>,outputs:list<array{key:string,label:string}>}>
     */
    public static function callableFlows(ProcessDefinitionVersion $version): array
    {
        $own = $version->catalog;
        $out = [];
        $catalogs = ProcessCatalog::regular()->with('publishedVersion')->where('status', 'active')->whereNotNull('current_published_version_id')
            ->when($own !== null, fn ($q) => $q->where('id', '!=', $own->id))->orderBy('name')->get();
        foreach ($catalogs as $catalog) {
            $published = $catalog->publishedVersion;
            if (! $published || $published->engine_definition_id === null || ($own !== null && CallFlowConfig::cycle($own->key, $catalog->key, [$own->name]) !== null)) {
                continue;
            }
            $graph = FlowGraph::load($published);
            $inputs = [];
            foreach (FormioSchema::dataComponents((array) ($graph->openingStage()?->form?->schema['components'] ?? [])) as $c) {
                $inputs[] = ['key' => (string) $c['key'], 'label' => (string) ($c['label'] ?? $c['key']), 'required' => CallFlowConfig::requiredInput($c)];
            }
            usort($inputs, fn ($a, $b) => $b['required'] <=> $a['required']); // estável: as obrigatórias nunca ficam fora do corte
            $outputs = [];
            foreach ($graph->fieldIndex() as $key => $f) {
                $outputs[] = ['key' => (string) $key, 'label' => $f['label']];
            }
            $out[] = [
                'key' => $catalog->key, 'name' => $catalog->name, 'version' => (int) $published->version,
                'inputs' => array_slice($inputs, 0, self::MAX_CALLABLE_FIELDS), 'outputs' => array_slice($outputs, 0, self::MAX_CALLABLE_FIELDS),
            ];
            if (count($out) >= self::MAX_CALLABLE_FLOWS) {
                break;
            }
        }

        return $out;
    }

    /** Máximo de fluxos chamáveis no contexto e de campos de entrada e de saída por fluxo (B14). */
    public const MAX_CALLABLE_FLOWS = 30;

    public const MAX_CALLABLE_FIELDS = 30;

    /**
     * Configuração enxuta da etapa: só o que o agente pode enxergar e mudar. Não leva texto de e-mail (notifyAssignee), pessoas da
     * aprovação, visibilidade nem quem executa além do que já vai em `assignment`. B14: a tarefa traz o e-mail ligado ou não, a
     * devolução, a aprovação por várias pessoas e a aprovação simples; a integração traz o fluxo que ela chama.
     *
     * @param  array<string,string>  $fieldLabels  chave do campo → rótulo (para resumir a visibilidade)
     * @return array<string,mixed>
     */
    private static function stageConfig(Stage $s, array $fieldLabels = []): array
    {
        $sla = null;
        if ($s->stage_type === Stage::USER_TASK) {
            if ($s->configValue('slaValue') !== null && $s->configValue('slaUnit') !== null) {
                $sla = ['value' => (int) $s->configValue('slaValue'), 'unit' => (string) $s->configValue('slaUnit')];
            } elseif ($s->configValue('slaDays') !== null && $s->configValue('slaDays') !== '') {
                $sla = ['value' => (int) $s->configValue('slaDays'), 'unit' => 'days'];
            }
        }
        $reminders = null;
        $r = $s->stage_type === Stage::USER_TASK ? $s->configValue('reminders') : null;
        if (is_array($r)) {
            $mode = $r['before']['mode'] ?? 'percent';
            $reminders = ['enabled' => (bool) ($r['enabled'] ?? false), 'beforePercent' => $mode === 'percent' ? (int) ($r['before']['value'] ?? 80) : null, 'beforeHours' => $mode === 'hours' ? (int) ($r['before']['value'] ?? 1) : null];
        }
        $timer = null;
        if ($s->stage_type === Stage::TIMER) {
            $timer = $s->configValue('mode') === 'date' ? ['mode' => 'date', 'dateField' => $s->configValue('dateField')] : ['mode' => 'duration', 'duration' => (string) ($s->configValue('duration') ?? 'P1D')];
        }
        $operation = $s->stage_type === Stage::SERVICE_TASK && is_string($s->configValue('operation')) ? $s->configValue('operation') : null;
        $config = ['sla' => $sla, 'reminders' => $reminders, 'operation' => $operation, 'timer' => $timer];
        if ($s->stage_type === Stage::USER_TASK) {
            $notify = $s->configValue('notifyAssignee');
            $multi = MultiApproval::of($s);
            $config += [
                'notify' => is_array($notify) ? ['enabled' => (bool) ($notify['enabled'] ?? false), 'groupPolicy' => (string) ($notify['groupPolicy'] ?? 'members')] : null,
                'allowReturn' => $s->configValue('allowReturn') === true,
                // aprovação por várias pessoas: de onde vêm os aprovadores (nunca os ids de uma lista de pessoas), modo e regra
                'multiApproval' => $multi === null ? null : [
                    'approvers' => match ($multi['approvers']['source']) {
                        'group' => ['source' => 'group', 'group' => $multi['approvers']['group'] ?? null],
                        'field' => ['source' => 'field', 'field' => $multi['approvers']['field'] ?? null],
                        default => ['source' => 'list'],
                    },
                    'mode' => $multi['mode'], 'rule' => $multi['rule'], 'rejectEndsNow' => $multi['rejectEndsNow'], 'decisionField' => $multi['decisionField'],
                ],
                'simpleApproval' => $s->configValue('simpleApproval') === true,
            ];
            // B07: etapa para onde a tarefa segue ao vencer o prazo; tirá-la quebra a regra (só aparece quando existe)
            if ($s->configValue('onDue') === 'route' && is_string($s->configValue('dueTargetKey')) && $s->configValue('dueTargetKey') !== '') {
                $config['dueTargetKey'] = $s->configValue('dueTargetKey');
            }
        }
        if ($s->stage_type === Stage::SERVICE_TASK) {
            $call = CallFlowConfig::of($s);
            $config['callFlow'] = $call === null ? null : ['flowKey' => $call['flowKey'], 'wait' => $call['wait']];
        }
        // B15: visibilidade resumida (nunca ids de pessoas) e a regra de decisão do gateway, quando houver
        if (in_array($s->stage_type, [Stage::USER_TASK, Stage::SERVICE_TASK], true)) {
            $visibility = StageVisibility::of($s);
            $config['visibility'] = $visibility === null ? null : self::visibilitySummary($visibility, $fieldLabels);
        }
        if ($s->stage_type === Stage::EXCLUSIVE_GATEWAY) {
            $decision = (array) $s->configValue('decision');
            $config['decision'] = ($decision['mode'] ?? null) === 'decision_table'
                ? ['decisionTableId' => (string) ($decision['decisionTableId'] ?? ''), 'inputs' => (array) ($decision['inputs'] ?? [])]
                : null;
        }

        return $config;
    }

    /**
     * Resumo legível da visibilidade (B15) para o contexto: nunca ids de pessoas.
     *
     * @param  array<string,mixed>  $cfg  resultado de StageVisibility::normalize
     * @param  array<string,string>  $fieldLabels
     * @return array<string,mixed>
     */
    private static function visibilitySummary(array $cfg, array $fieldLabels): array
    {
        if (($cfg['by'] ?? null) === StageVisibility::BY_PEOPLE) {
            return ['show' => ($cfg['show'] ?? true) !== false, 'by' => 'people', 'groups' => array_values((array) ($cfg['groups'] ?? []))];
        }
        $parts = [];
        foreach ((array) ($cfg['conditions'] ?? []) as $c) {
            $label = $fieldLabels[$c['component'] ?? ''] ?? (string) ($c['component'] ?? '');
            $op = AiFieldSpec::OPERATORS[$c['operator'] ?? ''] ?? (string) ($c['operator'] ?? '');
            $value = $c['value'] ?? null;
            $shown = $value === null || $value === '' ? '' : ' '.(is_bool($value) ? ($value ? 'sim' : 'não') : (string) $value);
            $parts[] = trim($label.' '.$op.$shown);
        }
        $conjunction = ($cfg['conjunction'] ?? 'all') === 'any' ? 'any' : 'all';

        return [
            'show' => ($cfg['show'] ?? true) !== false,
            'by' => 'field',
            'conjunction' => $conjunction,
            'conditionsSummary' => implode($conjunction === 'any' ? ' ou ' : ' e ', $parts),
        ];
    }
}
