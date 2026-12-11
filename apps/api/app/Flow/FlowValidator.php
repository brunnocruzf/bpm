<?php

namespace App\Flow;

use App\Approval\MultiApproval;
use App\CallFlow\CallFlowConfig;
use App\Decision\DecisionRuntime;
use App\Decision\DecisionTableService;
use App\Forms\FieldCatalog;
use App\Forms\FormioSchema;
use App\Models\BpmGroup;
use App\Models\BusinessCalendar;
use App\Models\DecisionTable;
use App\Models\DecisionTableVersion;
use App\Models\ProcessCatalog;
use App\Models\ProcessStageVersion as Stage;
use App\Models\ProcessTransitionVersion;
use App\Models\User;
use App\Support\SensitiveData;
use InvalidArgumentException;

/**
 * Validação de rascunho antes da publicação. Produz problemas acionáveis:
 *  - cada tarefa humana tem formulário válido e responsável (grupo ou regra de atribuição);
 *  - nenhum formulário órfão; chaves de campo consistentes no fluxo;
 *  - gateways com condições válidas referenciando campos existentes;
 *  - condições de exibição dos formulários usando campos do próprio formulário (aviso);
 *  - todo elemento tem entrada/saída e caminho até um fim;
 *  - timers, integrações e resultados de fim configurados.
 */
class FlowValidator
{
    /** @var list<array{severity:string,code:string,message:string,stageKey:?string}> */
    private array $problems = [];

    /** @return list<array{severity:string,code:string,message:string,stageKey:?string}> */
    public function validate(FlowGraph $g): array
    {
        $this->problems = [];
        $groups = BpmGroup::pluck('key')->all();
        $fields = $g->fieldIndex();

        $starts = array_filter($g->stages, fn ($s) => $s->stage_type === Stage::START);
        $ends = array_filter($g->stages, fn ($s) => $s->stage_type === Stage::END);
        $humans = array_filter($g->stages, fn ($s) => $s->isHuman());

        if (count($starts) !== 1) {
            $this->error('start_count', 'O fluxo precisa ter exatamente um evento de início.');
        }
        if (count($ends) === 0) {
            $this->error('end_missing', 'Adicione pelo menos um evento de fim.');
        }
        if (count($humans) === 0) {
            $this->error('no_human_task', 'Adicione pelo menos uma etapa humana.');
        }

        $serviceOps = null;
        foreach ($g->ordered() as $s) {
            $outs = $g->out[$s->id];
            $ins = $g->in[$s->id];
            $name = $s->name;

            if ($s->stage_type !== Stage::START && $ins === []) {
                $this->error('no_incoming', "\"$name\" não recebe nenhum caminho (etapa inalcançável).", $s);
            }
            if ($s->stage_type !== Stage::END && $outs === []) {
                $this->error('no_outgoing', "\"$name\" não tem saída. Defina \"O que ocorre depois?\".", $s);
            }
            if (in_array($s->stage_type, [Stage::START, Stage::USER_TASK, Stage::SERVICE_TASK, Stage::TIMER], true) && count($outs) > 1) {
                $this->error('multiple_outgoing', "\"$name\" tem mais de uma saída. Use uma decisão para ramificar.", $s);
            }
            if ($s->stage_type === Stage::END && $outs !== []) {
                $this->error('end_with_outgoing', "O fim \"$name\" não pode ter saída.", $s);
            }

            switch ($s->stage_type) {
                case Stage::USER_TASK:
                    $this->validateHuman($s, $groups);
                    $this->validateDeadlineActions($s, $g, $groups);
                    $this->validateAssignment($s, $g, $groups, $fields);
                    $this->validateSeparation($s, $g, $groups);
                    $this->validateMultiApproval($s, $g, $groups, $fields);
                    $this->validateFormConditions($s, $g, $fields);
                    $this->validateLookupSources($s);
                    break;
                case Stage::EXCLUSIVE_GATEWAY:
                    $this->validateExclusive($s, $outs, $fields, $g);
                    break;
                case Stage::PARALLEL_GATEWAY:
                    foreach ($outs as $t) {
                        if ($t->condition || $t->is_default) {
                            $this->error('parallel_condition', "Gateway paralelo \"$name\" não usa condições nas saídas.", $s);
                            break;
                        }
                    }
                    if (count($outs) < 2 && count($ins) < 2) {
                        $this->warning('parallel_useless', "Gateway paralelo \"$name\" não divide nem sincroniza caminhos.", $s);
                    }
                    break;
                case Stage::SERVICE_TASK:
                    if (CallFlowConfig::of($s) !== null) {
                        $this->validateCallFlow($s, $g, $fields);
                        break;
                    }
                    $serviceOps ??= StageCatalog::serviceOperations();
                    $op = $serviceOps[(string) $s->configValue('operation')] ?? null;
                    if (! $op) {
                        $this->error('service_operation', "Selecione a integração executada por \"$name\".", $s);
                    } elseif (($op['active'] ?? true) === false) {
                        // mapeamento personalizado inativo: a etapa falharia (não há dados simulados)
                        $this->warning('service_operation_inactive', "A integração \"{$op['label']}\" de \"$name\" está com o mapeamento inativo: a etapa vai falhar até ativá-lo em Integrações → Mapeamentos.", $s);
                    }
                    break;
                case Stage::TIMER:
                    $this->validateTimer($s, $fields);
                    break;
                case Stage::END:
                    if (! array_key_exists((string) $s->configValue('result', 'concluido'), StageCatalog::END_RESULTS)) {
                        $this->error('end_result', "Resultado de encerramento inválido em \"$name\".", $s);
                    }
                    break;
            }

            if (StageVisibility::appliesTo($s->stage_type)) {
                $this->validateVisibility($s, $g, $groups, $fields);
            }

            if (! $s->isHuman() && $s->form_schema_version_id) {
                $this->error('orphan_form', "\"$name\" não é tarefa humana mas possui formulário associado.", $s);
            }
            if ($s->lane && ! in_array($s->lane, $groups, true)) {
                $this->error('lane_unknown', "O grupo/raia \"{$s->lane}\" de \"$name\" não existe.", $s);
            }
        }

        $this->validateFieldConsistency($g);
        $this->validateReachability($g);

        if ($opening = $g->openingStage()) {
            $this->info('opening_form', "O formulário de \"{$opening->name}\" será usado na abertura da solicitação (botão Iniciar).", $opening);
        }

        return $this->problems;
    }

    /** @param list<array{severity:string}> $problems */
    public static function hasErrors(array $problems): bool
    {
        foreach ($problems as $p) {
            if ($p['severity'] === 'error') {
                return true;
            }
        }

        return false;
    }

    private function validateHuman(Stage $s, array $groups): void
    {
        if (! $s->lane && ! AssignmentRule::of($s) && ! MultiApproval::of($s)) {
            $this->error('assignee_missing', "\"{$s->name}\": defina quem executa (grupo/raia).", $s);
        }
        if (! $s->form) {
            $this->error('form_missing', "\"{$s->name}\": associe um formulário.", $s);

            return;
        }
        $inputs = FormioSchema::dataComponents((array) ($s->form->schema['components'] ?? []));
        if ($inputs === []) {
            $this->error('form_empty', "\"{$s->name}\": adicione pelo menos um campo ao formulário.", $s);
        }
        $mode = $s->configValue('actionPlan.mode');
        if ($mode === 'capture') {
            $field = (string) $s->configValue('actionPlan.field', 'acoes');
            $grid = array_filter($inputs, fn ($c) => $c['key'] === $field && $c['type'] === 'datagrid');
            if (! $grid) {
                $this->error('action_plan_field', "\"{$s->name}\": o plano de ação exige um repetidor com a chave \"$field\".", $s);
            }
        }
        foreach ((array) $s->configValue('notifyOnComplete', []) as $group) {
            if (! in_array($group, $groups, true)) {
                $this->warning('notify_group', "\"{$s->name}\": grupo de notificação \"$group\" não existe.", $s);
            }
        }
        $sla = $s->configValue('slaDays');
        if ($sla !== null && $sla !== '' && (! is_numeric($sla) || (int) $sla < 1 || (int) $sla > 365)) {
            $this->error('sla_invalid', "\"{$s->name}\": prazo (SLA) deve ser entre 1 e 365 dias.", $s);
        }
        $slaValue = $s->configValue('slaValue');
        $slaUnit = $s->configValue('slaUnit');
        if ($slaValue !== null && $slaValue !== '' && (
            ! is_numeric($slaValue)
            || (int) $slaValue < 1
            || (in_array($slaUnit, ['hours', 'business_hours'], true) && (int) $slaValue > 8760)
            || (in_array($slaUnit, ['days', 'business_days'], true) && (int) $slaValue > 365)
            || ! in_array($slaUnit, ['hours', 'days', 'business_hours', 'business_days'], true)
            || ($sla !== null && $sla !== '')
        )) {
            $this->error('sla_invalid', "O prazo da etapa “{$s->name}” deve ser de 1 a 8.760 horas ou de 1 a 365 dias.", $s);
        }
        if (in_array($slaUnit, ['business_hours', 'business_days'], true)
            && ! $s->definitionVersion->catalog->calendar_id
            && ! BusinessCalendar::where('is_default', true)->exists()) {
            $this->error('calendar_required', "Associe um calendário ao fluxo para usar prazos em dias ou horas úteis na etapa “{$s->name}”.", $s);
        }
    }

    private function validateDeadlineActions(Stage $stage, FlowGraph $graph, array $groups): void
    {
        $onDue = (string) $stage->configValue('onDue', 'none');
        if ($onDue !== 'none' && ! $stage->configValue('slaValue') && ! $stage->configValue('slaDays')) {
            $this->error('sla_required', "A etapa “{$stage->name}” precisa de um prazo para definir uma ação ao vencer.", $stage);
        }
        if ($onDue === 'route') {
            $target = $graph->byKey((string) $stage->configValue('dueTargetKey'));
            if (! $target || ! in_array($target->stage_type, [Stage::USER_TASK, Stage::END], true)) {
                $this->error('due_target', 'A ação ao vencer o prazo deve seguir para uma etapa humana ou um fim deste fluxo.', $stage);
            }
        }
        if ($onDue === 'auto_complete') {
            $components = FormioSchema::dataComponents((array) ($stage->form?->schema['components'] ?? []));
            $allowed = array_column($components, 'key');
            $answers = (array) $stage->configValue('dueAnswers', []);
            foreach (array_keys($answers) as $key) {
                if (! in_array($key, $allowed, true)) {
                    $this->error('due_answers', "A resposta automática de “{$stage->name}” contém um campo que não existe no formulário.", $stage);
                    break;
                }
            }
            foreach ($components as $component) {
                if (! empty($component['validate']['required']) && ! array_key_exists($component['key'], $answers)) {
                    $this->error('due_answers_required', "Defina uma resposta automática para o campo obrigatório “{$component['label']}” da etapa “{$stage->name}”.", $stage);
                    break;
                }
            }
        }
        foreach ((array) $stage->configValue('escalation', []) as $index => $level) {
            $action = (array) ($level['action'] ?? []);
            if (($action['type'] ?? null) === 'reassign' && ! in_array($action['groupKey'] ?? null, $groups, true)) {
                $this->error('escalation_group', "O grupo de contingência do escalonamento {$index} não existe.", $stage);
            }
            if (($action['type'] ?? null) === 'notify' && ($action['recipient'] ?? null) === 'group' && ! in_array($action['groupKey'] ?? null, $groups, true)) {
                $this->error('escalation_group', "O grupo de notificação do escalonamento {$index} não existe.", $stage);
            }
            if (($action['type'] ?? null) === 'route') {
                $target = $graph->byKey((string) ($action['targetKey'] ?? ''));
                if (! $target || ! in_array($target->stage_type, [Stage::USER_TASK, Stage::END], true)) {
                    $this->error('due_target', 'A rota do escalonamento deve levar a uma etapa humana ou a um fim deste fluxo.', $stage);
                }
            }
        }
    }

    /** "Quem abriu não executa esta etapa": precisa de grupo de contingência e não vale na abertura. @param list<string> $groups */
    private function validateSeparation(Stage $s, FlowGraph $g, array $groups): void
    {
        if (RequesterSeparation::of($s) === null) {
            return;
        }
        if ($g->openingStage()?->id === $s->id) {
            $this->error('separation_opening', "\"{$s->name}\": a etapa de abertura é do solicitante; a regra \"quem abriu não executa a etapa\" não vale nela.", $s);

            return;
        }
        $fallback = RequesterSeparation::of($s)['fallbackGroup'] ?? null;
        if (! $fallback || ! in_array($fallback, $groups, true)) {
            $this->error('separation_fallback', "\"{$s->name}\": escolha um grupo de contingência existente para quando quem abriu a solicitação for o único que poderia executar a etapa.", $s);
        }
    }

    /**
     * ADR-0029: visibilidade da etapa. Um campo inexistente é erro (e não aviso) porque em "Ocultar quando" a condição nunca
     * seria verdadeira e a etapa ficaria visível para todos.
     *
     * @param  list<string>  $groups
     * @param  array<string,array<string,mixed>>  $fields
     */
    private function validateVisibility(Stage $s, FlowGraph $g, array $groups, array $fields): void
    {
        $raw = $s->configValue('visibility');
        if ($raw === null || $raw === []) {
            return;
        }
        $cfg = StageVisibility::normalize($raw);
        if ($cfg === null) {
            $this->error('visibility_invalid', "\"{$s->name}\": a visibilidade da etapa está inválida. Escolha usuário/grupo ou campo do formulário.", $s);

            return;
        }
        if ($g->openingStage()?->id === $s->id) {
            $this->error('visibility_opening', "\"{$s->name}\": a etapa de abertura é preenchida por quem abre a solicitação e não pode ter visibilidade restrita.", $s);

            return;
        }
        if (StageVisibility::isIncomplete($cfg)) {
            $this->error('visibility_empty', $cfg['by'] === StageVisibility::BY_FIELD
                ? "\"{$s->name}\": informe ao menos uma condição de visibilidade."
                : "\"{$s->name}\": escolha ao menos um usuário ou grupo na visibilidade da etapa.", $s);

            return;
        }
        if ($cfg['by'] === StageVisibility::BY_PEOPLE) {
            foreach ($cfg['groups'] as $group) {
                if (! in_array($group, $groups, true)) {
                    $this->error('visibility_group', "\"{$s->name}\": o grupo \"$group\" da visibilidade não existe.", $s);
                }
            }
            if ($cfg['users'] !== []) {
                $found = User::whereIn('id', $cfg['users'])->get(['id', 'name', 'is_active'])->keyBy('id');
                foreach ($cfg['users'] as $id) {
                    $user = $found->get($id);
                    if ($user === null) {
                        $this->error('visibility_user', "\"{$s->name}\": um usuário da visibilidade não existe mais. Remova-o da lista.", $s);
                    } elseif (! $user->is_active) {
                        $this->warning('visibility_user_inactive', "\"{$s->name}\": {$user->name} está inativo e não verá a etapa até ser reativado.", $s);
                    }
                }
            }

            return;
        }
        foreach ($cfg['conditions'] as $rule) {
            $key = $rule['component'];
            if (! isset($fields[$key])) {
                $this->error('visibility_field', "\"{$s->name}\": o campo \"$key\" da visibilidade não existe em nenhum formulário.", $s);

                continue;
            }
            $feeders = array_filter(array_map(fn ($stageKey) => $g->byKey($stageKey), (array) ($fields[$key]['stages'] ?? [])),
                fn ($feeder) => $feeder && $feeder->id !== $s->id && $g->reaches($feeder, $s));
            if ($feeders === []) {
                $this->warning('visibility_field_order', "\"{$s->name}\": \"{$fields[$key]['label']}\" só é preenchido nesta etapa ou depois dela; até lá a condição conta o campo como vazio.", $s);
            }
        }
    }

    private function validateAssignment(Stage $s, FlowGraph $g, array $groups, array $fields): void
    {
        $raw = $s->configValue('assignment');
        if (! AssignmentRule::isValidMode($raw)) {
            $this->error('assignment_mode', "\"{$s->name}\": modo de atribuição inválido.", $s);

            return;
        }
        $rule = AssignmentRule::normalize($raw);
        if ($rule === null) {
            return;
        }
        if ($g->openingStage()?->id === $s->id) {
            $this->error('assignment_opening', "\"{$s->name}\": a etapa de abertura é preenchida pelo solicitante e só aceita o modo grupo.", $s);
        }
        $fallback = $rule['fallbackGroup'] ?? null;
        if (! $fallback || ! in_array($fallback, $groups, true)) {
            $this->error('assignment_fallback', "\"{$s->name}\": escolha um grupo de contingência existente.", $s);
        }

        if ($rule['mode'] === AssignmentRule::DECISION_TABLE) {
            $this->validateDecisionAssignment($s, $rule, $groups, $g);

            return;
        }
        $refs = $g->userRefFields();
        if ($rule['mode'] === AssignmentRule::FIELD && empty($rule['fields'])) {
            $this->error('assignment_fields', "\"{$s->name}\": escolha ao menos um campo que define o responsável.", $s);
        }
        foreach ((array) ($rule['fields'] ?? []) as $field) {
            if (! isset($refs[$field])) {
                $this->error('assignment_field_type', "\"{$s->name}\": \"$field\" não é uma referência de usuário. Use um campo preenchido por consulta de colaborador, nunca um valor digitado.", $s);

                continue;
            }
            $feeders = array_filter(array_map(fn ($key) => $g->byKey($key), $refs[$field]['stages']), fn ($feeder) => $feeder && $feeder->id !== $s->id && $g->reaches($feeder, $s));
            if ($feeders === []) {
                $this->error('assignment_field_order', "\"{$s->name}\": \"{$refs[$field]['label']}\" precisa ser preenchido em uma etapa anterior.", $s);
            }
        }
        foreach ((array) ($rule['excludeFields'] ?? []) as $field) {
            if (! isset($refs[$field])) {
                $this->error('assignment_exclude_field', "\"{$s->name}\": \"$field\" não é uma referência de usuário.", $s);
            }
        }
        foreach (array_keys((array) ($rule['requiredUnless'] ?? [])) as $field) {
            if (! isset($fields[$field])) {
                $this->error('assignment_unless_field', "\"{$s->name}\": o campo \"$field\" não existe em nenhum formulário.", $s);
            }
        }
    }

    /**
     * N12: "Chamar fluxo": fluxo publicado, sem ciclo, entradas que cobrem os campos obrigatórios da abertura da filha.
     *
     * @param  array<string,array<string,mixed>>  $fields
     */
    private function validateCallFlow(Stage $s, FlowGraph $g, array $fields): void
    {
        $cfg = CallFlowConfig::of($s);
        $name = $s->name;
        if ($cfg === null || $cfg['flowKey'] === null) {
            $this->error('call_flow_target', "\"$name\": escolha o fluxo que será chamado.", $s);

            return;
        }
        $catalog = ProcessCatalog::where('key', $cfg['flowKey'])->first();
        if (! $catalog || ! $catalog->publishedVersion) {
            $this->error('call_flow_target', "\"$name\": o fluxo \"{$cfg['flowKey']}\" não existe ou ainda não tem versão publicada.", $s);

            return;
        }
        if ($catalog->status === 'archived') {
            $this->warning('call_flow_archived', 'O fluxo chamado está arquivado. As chamadas por este fluxo continuam funcionando.', $s);
        }
        $target = CallFlowConfig::targetVersion($cfg);
        if (! $target) {
            $this->error('call_flow_target', "\"$name\": a versão ".($cfg['version'] ?? 'mais recente')." do fluxo \"{$catalog->name}\" não está disponível. Escolha outra versão ou use a mais recente.", $s);

            return;
        }
        $own = $g->version->catalog;
        if ($chain = $this->callCycle($own->key, $cfg['flowKey'], [$own->name])) {
            $this->error('call_flow_cycle', "\"$name\": ciclo entre fluxos. Um fluxo não pode chamar a si mesmo, direta ou indiretamente. Cadeia: ".implode(' → ', $chain).'.', $s);

            return;
        }

        $child = FlowGraph::load($target);
        $childFields = $child->fieldIndex();
        $openingFields = [];
        foreach (FormioSchema::dataComponents((array) ($child->openingStage()?->form?->schema['components'] ?? [])) as $c) {
            $openingFields[$c['key']] = $c;
        }
        $fed = [];
        foreach ($cfg['inputs'] as $pair) {
            if (! isset($fields[$pair['from']])) {
                $this->error('call_flow_input', "\"$name\": o campo \"{$pair['from']}\" desta solicitação não existe em nenhum formulário.", $s);
            }
            if (! isset($openingFields[$pair['to']])) {
                $this->error('call_flow_input', "\"$name\": o campo \"{$pair['to']}\" não existe no formulário de abertura do fluxo \"{$catalog->name}\".", $s);
            }
            $fed[$pair['to']] = true;
        }
        foreach ($openingFields as $key => $c) {
            $required = ! empty($c['validate']['required']) && empty($c['disabled']) && ! isset($c['properties']['tmsaAuto']) && ! array_key_exists('calculation', $c) && ! isset($c['conditional']);
            if ($required && ! isset($fed[$key])) {
                $label = FormioSchema::messageLabel((string) ($c['label'] ?? ''), (string) $key);
                $this->error('call_flow_required', "\"$name\": «{$label}» é obrigatório no fluxo chamado e ainda não tem origem.", $s);
            }
        }
        foreach ($cfg['outputs'] as $pair) {
            if (! isset($childFields[$pair['from']])) {
                $this->error('call_flow_output', "\"$name\": o campo \"{$pair['from']}\" não existe nos formulários do fluxo \"{$catalog->name}\".", $s);
            }
            if (! isset($fields[$pair['to']])) {
                $this->error('call_flow_output', "\"$name\": o campo \"{$pair['to']}\" desta solicitação não existe em nenhum formulário, então não há onde guardar o valor.", $s);
            }
        }
        if (! $cfg['wait'] && $cfg['outputs'] !== []) {
            $this->warning('call_flow_output_ignored', "\"$name\": os campos de saída só valem quando a etapa espera a filha terminar.", $s);
        }
    }

    /**
     * Cadeia de chamadas que volta ao fluxo de origem, ou null. Segue a versão que cada chamada abriria.
     *
     * @param  list<string>  $names
     * @param  list<string>  $seen
     * @return list<string>|null
     */
    private function callCycle(string $ownKey, string $flowKey, array $names, array $seen = []): ?array
    {
        $catalog = ProcessCatalog::where('key', $flowKey)->first();
        if (! $catalog) {
            return null;
        }
        $names[] = $catalog->name;
        if ($flowKey === $ownKey) {
            return $names;
        }
        if (in_array($flowKey, $seen, true) || count($seen) > 20) {
            return null;
        }
        $version = $catalog->publishedVersion;
        if (! $version) {
            return null;
        }
        foreach (Stage::where('definition_version_id', $version->id)->where('stage_type', Stage::SERVICE_TASK)->get() as $stage) {
            $next = CallFlowConfig::of($stage)['flowKey'] ?? null;
            if ($next && ($chain = $this->callCycle($ownKey, $next, $names, [...$seen, $flowKey]))) {
                return $chain;
            }
        }

        return null;
    }

    /**
     * N11: aprovação múltipla: quem aprova, o formulário com a decisão e a regra de conclusão.
     *
     * @param  list<string>  $groups
     * @param  array<string,mixed>  $fields
     */
    private function validateMultiApproval(Stage $s, FlowGraph $g, array $groups, array $fields): void
    {
        $cfg = MultiApproval::of($s);
        if ($cfg === null) {
            return;
        }
        $name = $s->name;
        if ($g->openingStage()?->id === $s->id) {
            $this->error('approval_opening', "\"$name\": a etapa de abertura é preenchida pelo solicitante e não pode ser uma aprovação múltipla.", $s);
        }
        if (AssignmentRule::of($s) !== null) {
            $this->error('approval_assignment', "\"$name\": em uma aprovação múltipla, quem aprova é escolhido na própria etapa. Deixe \"Quem executa?\" no modo grupo.", $s);
        }
        $src = $cfg['approvers'];
        $total = null;
        switch ($src['source']) {
            case 'list':
                $users = (array) ($src['users'] ?? []);
                $total = count($users);
                if ($users === []) {
                    $this->error('approval_approvers', "\"$name\": escolha ao menos um aprovador.", $s);
                } elseif (User::whereIn('id', $users)->count() !== $total) {
                    $this->error('approval_approvers', "\"$name\": há aprovador que não existe mais no sistema.", $s);
                }
                break;
            case 'group':
                if (empty($src['group']) || ! in_array($src['group'], $groups, true)) {
                    $this->error('approval_approvers', "\"$name\": escolha um grupo existente para os aprovadores.", $s);
                } else {
                    $total = User::whereJsonContains('groups', $src['group'])->count();
                }
                break;
            default:
                if (empty($src['field']) || ! isset($fields[$src['field']])) {
                    $this->error('approval_approvers', "\"$name\": escolha o campo do formulário que traz os aprovadores.", $s);
                } elseif (! isset($g->userRefFields()[$src['field']]) && ($fields[$src['field']]['type'] ?? '') !== 'person') {
                    $this->error('approval_approvers', "\"$name\": \"{$fields[$src['field']]['label']}\" não é um campo de pessoa. Use um campo de pessoa ou de consulta de colaborador.", $s);
                }
        }
        if (MultiApproval::decisionChoice($s, $cfg['decisionField']) === null) {
            $this->error('approval_decision', "\"$name\": o formulário precisa de um campo de escolha obrigatório com as opções Aprovar e Reprovar (ou Sim e Não).", $s);
        }
        if ($cfg['rule']['type'] === 'min' && $total !== null && $cfg['rule']['min'] > $total && $total > 0) {
            $min = $cfg['rule']['min'];
            $this->error('approval_min', "\"$name\": a regra pede $min ".($min === 1 ? 'aprovação' : 'aprovações').", mas há só $total ".($total === 1 ? 'aprovador' : 'aprovadores').'.', $s);
        }
        if ($s->configValue('allowPass') === true || $s->configValue('allowReturn') === true) {
            $this->warning('approval_pass_return', "\"$name\": passar a tarefa a um colega e devolver a solicitação não valem em aprovação múltipla.", $s);
        }
    }

    /**
     * N13: regra de decisão no "Quem executa?": regra publicada, entradas ligadas a campos e um grupo por resultado.
     *
     * @param  array<string,mixed>  $rule
     * @param  list<string>  $groups
     */
    private function validateDecisionAssignment(Stage $s, array $rule, array $groups, FlowGraph $g): void
    {
        $version = $this->publishedDecision($s, (string) ($rule['decisionTableId'] ?? ''));
        if (! $version) {
            return;
        }
        $this->validateDecisionInputs($s, $version, (array) ($rule['inputs'] ?? []), $g);
        $map = (array) ($rule['resultGroupMap'] ?? []);
        foreach (app(DecisionTableService::class)->results($version->definition()) as $result) {
            $group = $map[$result] ?? null;
            if ($group === null) {
                $this->error('decision_group', "\"{$s->name}\": escolha o grupo do resultado \"$result\" da regra \"{$version->name}\".", $s);
            } elseif (! in_array($group, $groups, true)) {
                $this->error('decision_group', "\"{$s->name}\": o grupo \"$group\" do resultado \"$result\" não existe.", $s);
            }
        }
    }

    /** Regra de decisão da etapa, com versão publicada; registra o erro e devolve null quando não serve. */
    private function publishedDecision(Stage $s, string $tableId): ?DecisionTableVersion
    {
        if ($tableId === '') {
            $this->error('decision_table', "\"{$s->name}\": escolha a regra de decisão.", $s);

            return null;
        }
        $table = DecisionTable::find($tableId);
        if (! $table) {
            $this->error('decision_table', "\"{$s->name}\": a regra de decisão escolhida não existe mais.", $s);

            return null;
        }
        $version = $table->publishedVersion();
        if (! $version) {
            $this->error('decision_table', "\"{$s->name}\": a regra \"{$table->name}\" ainda não tem versão publicada. Publique a regra antes de usá-la.", $s);
        }

        return $version;
    }

    /** @param array<string,string> $map coluna da regra => campo do formulário */
    private function validateDecisionInputs(Stage $s, DecisionTableVersion $version, array $map, FlowGraph $g): void
    {
        $fields = $g->fieldIndex();
        $sensitive = [];
        foreach ($g->stages as $stage) {
            foreach (FormioSchema::dataComponents((array) ($stage->form?->schema['components'] ?? [])) as $c) {
                if (SensitiveData::isSensitive($c)) {
                    $sensitive[$c['key']] = true;
                }
            }
        }
        foreach ($version->inputs as $in) {
            $field = (string) ($map[$in['key']] ?? '');
            if ($field === '') {
                $this->error('decision_input', "\"{$s->name}\": escolha de qual campo vem \"{$in['label']}\" na regra \"{$version->name}\".", $s);
            } elseif (! isset($fields[$field])) {
                $this->error('decision_input', "\"{$s->name}\": o campo escolhido para \"{$in['label']}\" não existe em nenhum formulário.", $s);
            } elseif (isset($sensitive[$field])) {
                $this->error('decision_input_sensitive', "\"{$s->name}\": \"{$fields[$field]['label']}\" é um campo sensível e não pode alimentar uma regra de decisão (o valor aparece na linha do tempo).", $s);
            }
        }
    }

    /**
     * Condição de exibição com chave fora deste formulário: no navegador e no servidor o valor é lido como vazio,
     * então a condição dá sempre o mesmo resultado. É aviso, não erro: o processo segue funcionando.
     *
     * @param  array<string, array<string,mixed>>  $fields  campos de todos os formulários do fluxo
     */
    /** Consulta de formulário ligada a uma fonte que não existe neste ambiente (ex.: pacote importado com operação pendente). */
    private function validateLookupSources(Stage $s): void
    {
        $sources = null;
        $walk = function (array $components) use (&$walk, &$sources, $s): void {
            foreach ($components as $c) {
                if (($c['type'] ?? '') === 'axlookup') {
                    $sources ??= FieldCatalog::lookupSources();
                    if (! isset($sources[(string) ($c['lookupSource'] ?? '')])) {
                        $this->error('lookup_source', 'O campo “'.($c['label'] ?? $c['key'] ?? 'consulta').'” do formulário de “'.$s->name.'” consulta uma fonte que não existe neste ambiente. Mapeie a consulta em Integrações → Mapeamentos ou troque o campo.', $s);
                    }
                }
                $walk(FormioSchema::children($c));
            }
        };
        $walk((array) ($s->form?->schema['components'] ?? []));
    }

    private function validateFormConditions(Stage $s, FlowGraph $g, array $fields): void
    {
        if (! $s->form) {
            return;
        }
        $components = (array) ($s->form->schema['components'] ?? []);
        // chaves que o ConditionalEvaluator resolve: as do formulário, "repetidor.filho" e o filho na própria linha
        $keys = [];
        $rowKeys = [];
        foreach (FormioSchema::dataComponents($components) as $c) {
            $keys[$c['key']] = true;
            if ($c['type'] === 'datagrid') {
                foreach (FormioSchema::dataComponents((array) ($c['components'] ?? [])) as $child) {
                    $keys[$c['key'].'.'.$child['key']] = true;
                    $rowKeys[$child['key']] = true;
                }
            }
        }

        $reported = [];
        foreach (self::allComponents($components) as $c) {
            $cond = $c['conditional'] ?? null;
            if (! is_array($cond)) {
                continue;
            }
            $refs = array_column(array_filter((array) ($cond['conditions'] ?? []), 'is_array'), 'component');
            $refs[] = $cond['when'] ?? null;
            foreach ($refs as $ref) {
                if (! is_string($ref) || $ref === '') {
                    continue;
                }
                $path = (string) preg_replace('/^data\./', '', $ref);
                $last = str_contains($path, '.') ? substr($path, strrpos($path, '.') + 1) : $path;
                $id = ($c['key'] ?? '').'|'.$path;
                if (isset($keys[$path]) || isset($rowKeys[$last]) || isset($reported[$id])) {
                    continue;
                }
                $reported[$id] = true;
                $name = FormioSchema::messageLabel((string) ($c['label'] ?? ''), FormioSchema::messageLabel((string) ($c['title'] ?? ''), (string) ($c['key'] ?? '')));

                // outra etapa com a chave (ou, para "repetidor.filho", com o repetidor)
                $origin = $fields[$path] ?? (str_contains($path, '.') ? ($fields[strstr($path, '.', true)] ?? null) : null);
                $originStage = null;
                foreach ((array) ($origin['stages'] ?? []) as $stageKey) {
                    if ($stageKey !== $s->stage_key) {
                        $originStage = $g->byKey((string) $stageKey);
                        break;
                    }
                }
                if (! $originStage) {
                    $this->warning('form_condition_field', "\"{$s->name}\": a condição do campo \"$name\" usa \"$path\", que não existe em nenhum formulário deste fluxo. Ela dá sempre o mesmo resultado, porque o campo é lido como vazio. Escolha outro campo na aba Condicional.", $s);

                    continue;
                }
                $originLabel = isset($fields[$path]) ? FormioSchema::messageLabel((string) $fields[$path]['label']) : '';
                $field = $originLabel !== '' && $originLabel !== $path ? "\"$originLabel\" ($path)" : "\"$path\"";
                $stage = FormioSchema::messageLabel((string) $originStage->name, (string) $originStage->stage_key);
                $this->warning('form_condition_field', "\"{$s->name}\": a condição do campo \"$name\" usa $field, que só existe na etapa \"$stage\". Neste formulário esse campo é lido como vazio, então a condição dá sempre o mesmo resultado. Inclua o campo aqui, como somente leitura, ou escolha outro na aba Condicional.", $s);
            }
        }
    }

    /**
     * Todos os componentes do formulário, inclusive layouts e filhos de repetidor.
     *
     * @param  array<mixed>  $components
     * @return list<array<string,mixed>>
     */
    private static function allComponents(array $components): array
    {
        $out = [];
        foreach ($components as $c) {
            if (is_array($c)) {
                $out[] = $c;
            if (! empty($outs[0]->condition) && ! $outs[0]->is_default) {
                $this->error('gateway_single_condition', "Decisão \"{$s->name}\": remova a condição do caminho único ou adicione outra saída.", $s);

                return;
            }

                array_push($out, ...self::allComponents(FormioSchema::children($c)));
            }
        }

        return $out;
    }

    /** @param list<ProcessTransitionVersion> $outs */
    private function validateExclusive(Stage $s, array $outs, array $fields, FlowGraph $g): void
    {
        $approvalFields = array_filter(VirtualFields::of($g), fn ($f) => $f['kind'] === 'approval');
        $decision = (array) $s->configValue('decision');
        $decisionVersion = null;
        $virtual = DecisionRuntime::variableFor($s->stage_key);
        if (($decision['mode'] ?? null) === 'decision_table') {
            $decisionVersion = $this->publishedDecision($s, (string) ($decision['decisionTableId'] ?? ''));
            if ($decisionVersion) {
                $this->validateDecisionInputs($s, $decisionVersion, (array) ($decision['inputs'] ?? []), $g);
                $covered = [];
                foreach ($outs as $t) {
                    foreach ((array) ($t->condition['rules'] ?? []) as $rule) {
                        if ($rule['field'] === $virtual && $rule['operator'] === 'eq') {
                            $covered[(string) $rule['value']] = true;
                        }
                    }
                }
                $hasDefault = array_filter($outs, fn ($t) => $t->is_default) !== [];
                foreach (app(DecisionTableService::class)->results($decisionVersion->definition()) as $result) {
                    if (! isset($covered[$result]) && ! $hasDefault) {
                        $this->warning('decision_result_uncovered', "Decisão \"{$s->name}\": o resultado \"$result\" da regra não tem caminho; use \"caso contrário\" ou crie uma saída para ele.", $s);
                    }
                }
            }
        }
        if (count($outs) <= 1) {
            // Gateway de convergência (merge): uma saída sem condição.
            if (count($g->in[$s->id]) < 2) {
                $this->warning('gateway_single', "Decisão \"{$s->name}\" tem só um caminho de entrada e de saída.", $s);
            }

            return;
        }
        $defaults = array_filter($outs, fn ($t) => $t->is_default);
        if (count($defaults) > 1) {
            $this->error('multiple_defaults', "Decisão \"{$s->name}\" tem mais de um caminho padrão.", $s);
        }
        if (count($defaults) === 0) {
            $this->warning('no_default', "Decisão \"{$s->name}\" não tem caminho \"caso contrário\"; se nenhuma condição for atendida o processo para com erro.", $s);
        }
        $fieldTypes = array_map(fn ($f) => $f['type'], $fields + $approvalFields);
        foreach ($outs as $t) {
            if ($t->is_default) {
                continue;
            }
            $target = $g->stages[$t->target_stage_id]->name ?? '?';
            if (! $t->condition) {
                $this->error('condition_missing', "Decisão \"{$s->name}\" → \"$target\": defina a condição ou marque como caminho padrão.", $s);

                continue;
            }
            try {
                ConditionCompiler::compile($t->condition, $fieldTypes);
            } catch (InvalidArgumentException $e) {
                $this->error('condition_invalid', "Decisão \"{$s->name}\" → \"$target\": {$e->getMessage()}", $s);

                continue;
            }
            foreach ($t->condition['rules'] as $rule) {
                if ($decisionVersion && $rule['field'] === $virtual) {
                    // campo virtual: o resultado da regra de decisão desta decisão
                    $results = app(DecisionTableService::class)->results($decisionVersion->definition());
                    if (! in_array($rule['operator'], ['eq', 'neq'], true)) {
                        $this->error('condition_numeric', "Decisão \"{$s->name}\": o resultado da regra só pode ser comparado com \"é igual a\" ou \"é diferente de\".", $s);
                    } elseif (! in_array((string) $rule['value'], $results, true)) {
                        $this->error('condition_value', "Decisão \"{$s->name}\": \"{$rule['value']}\" não é um resultado da regra \"{$decisionVersion->name}\".", $s);
                    }

                    continue;
                }
                $f = $fields[$rule['field']] ?? null;
                if (! $f && ($approvalField = $approvalFields[$rule['field']] ?? null)) {
                    $f = $approvalField; // N11: resultado, aprovações e reprovações de uma aprovação múltipla
                }
                if (! $f) {
                    $this->error('condition_field', "Decisão \"{$s->name}\" → \"$target\": o campo \"{$rule['field']}\" não existe em nenhum formulário.", $s);

                    continue;
                }
                if (in_array($f['type'], ['datagrid', 'file', 'selectboxes'], true)) {
                    $this->error('condition_field_type', "Decisão \"{$s->name}\": o campo \"{$f['label']}\" não pode ser usado em condição.", $s);
                }
                if (in_array($rule['operator'], ['eq', 'neq'], true) && $f['values'] !== [] && ! in_array((string) $rule['value'], $f['values'], true)) {
                    $this->error('condition_value', "Decisão \"{$s->name}\": \"{$rule['value']}\" não é uma opção de \"{$f['label']}\".", $s);
                }
                if (in_array($rule['operator'], ['gt', 'gte', 'lt', 'lte'], true) && ! in_array($f['type'], ['number', 'currency'], true)) {
                    $this->error('condition_numeric', "Decisão \"{$s->name}\": maior/menor só se aplica a campos numéricos (\"{$f['label']}\").", $s);
                }
            }
        }
    }

    private function validateTimer(Stage $s, array $fields): void
    {
        $mode = $s->configValue('mode', 'duration');
        if ($mode === 'date') {
            $field = (string) $s->configValue('dateField', '');
            if (! isset($fields[$field]) || $fields[$field]['type'] !== 'datetime') {
                $this->error('timer_field', "Timer \"{$s->name}\": selecione um campo de data existente.", $s);
            }
        } elseif (! preg_match('/^P(?!$)(\d+Y)?(\d+M)?(\d+W)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+S)?)?$/', (string) $s->configValue('duration', ''))) {
            $this->error('timer_duration', "Timer \"{$s->name}\": duração inválida (use, por exemplo, P2D ou PT4H).", $s);
        }
    }

    private function validateFieldConsistency(FlowGraph $g): void
    {
        $types = [];
        foreach ($g->ordered() as $s) {
            if (! $s->form) {
                continue;
            }
            foreach (FormioSchema::dataComponents((array) ($s->form->schema['components'] ?? [])) as $c) {
                $key = $c['key'];
                $baseType = match ($c['type']) {
                    'axlookup', 'textfield', 'textarea', 'email', 'phoneNumber', 'cpf', 'cnpj', 'cep', 'person' => 'text',
                    'currency' => 'number',
                    default => $c['type'],
                };
                if (isset($types[$key]) && $types[$key][0] !== $baseType) {
                    $this->error('field_type_conflict', "A chave \"$key\" é usada com tipos diferentes em \"{$types[$key][1]}\" e \"{$s->name}\". Mesma chave = mesmo dado no fluxo.", $s);
                } else {
                    $types[$key] ??= [$baseType, $s->name];
                }
                if (isset($c['properties']['tmsaAuto']) && ! FieldCatalog::isValidAuto((string) $c['properties']['tmsaAuto'])) {
                    $this->error('auto_invalid', "Campo automático inválido em \"{$s->name}\" ({$key}).", $s);
                }
            }
        }
    }

    private function validateReachability(FlowGraph $g): void
    {
        $start = $g->start();
        if (! $start) {
            return;
        }
        $reached = [$start->id => true];
        $queue = [$start->id];
        while ($queue) {
            $id = array_shift($queue);
            foreach ($g->out[$id] as $t) {
                if (! isset($reached[$t->target_stage_id])) {
                    $reached[$t->target_stage_id] = true;
                    $queue[] = $t->target_stage_id;
                }
            }
        }
        // caminho até um fim (busca reversa)
        $canEnd = [];
        $queue = [];
        foreach ($g->stages as $id => $s) {
            if ($s->stage_type === Stage::END) {
                $canEnd[$id] = true;
                $queue[] = $id;
            }
        }
        while ($queue) {
            $id = array_shift($queue);
            foreach ($g->in[$id] as $t) {
                if (! isset($canEnd[$t->source_stage_id])) {
                    $canEnd[$t->source_stage_id] = true;
                    $queue[] = $t->source_stage_id;
                }
            }
        }
        foreach ($g->ordered() as $s) {
            if (! isset($reached[$s->id]) && $g->in[$s->id] !== []) {
                $this->error('unreachable', "\"{$s->name}\" não é alcançável a partir do início.", $s);
            }
            if (isset($reached[$s->id]) && ! isset($canEnd[$s->id])) {
                $this->error('no_path_to_end', "A partir de \"{$s->name}\" não existe caminho até um fim.", $s);
            }
        }
    }

    private function error(string $code, string $message, ?Stage $s = null): void
    {
        $this->problems[] = ['severity' => 'error', 'code' => $code, 'message' => $message, 'stageKey' => $s?->stage_key];
    }

    private function warning(string $code, string $message, ?Stage $s = null): void
    {
        $this->problems[] = ['severity' => 'warning', 'code' => $code, 'message' => $message, 'stageKey' => $s?->stage_key];
    }

    private function info(string $code, string $message, ?Stage $s = null): void
    {
        $this->problems[] = ['severity' => 'info', 'code' => $code, 'message' => $message, 'stageKey' => $s?->stage_key];
    }
}
