<?php

namespace App\Flow;

use App\Approval\MultiApproval;
use App\Audit\AuditDiff;
use App\CallFlow\CallFlowConfig;
use App\Models\BpmGroup;
use App\Models\FormSchemaVersion;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as Stage;
use App\Models\ProcessTransitionVersion as Transition;
use App\Models\User;
use App\Notifications\NotificationTemplate;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Edição de etapas e rotas do rascunho. Tarefa humana sempre nasce com formulário
 * vazio associado; gateways, timers, integrações e fins nunca têm formulário.
 */
class StageService
{
    private const DEFAULT_NAMES = [
        Stage::USER_TASK => 'Etapa %d',
        Stage::EXCLUSIVE_GATEWAY => 'Nova decisão',
        Stage::PARALLEL_GATEWAY => 'Caminhos paralelos',
        Stage::SERVICE_TASK => 'Nova integração',
        Stage::TIMER => 'Aguardar',
        Stage::END => 'Fim',
    ];

    private const KEY_BASES = [
        Stage::USER_TASK => 'etapa_%d',
        Stage::EXCLUSIVE_GATEWAY => 'decisao',
        Stage::PARALLEL_GATEWAY => 'paralelo',
        Stage::SERVICE_TASK => 'integracao',
        Stage::TIMER => 'timer',
        Stage::END => 'fim',
    ];

    public static function assertDraft(ProcessDefinitionVersion $version, ?int $lockVersion = null): void
    {
        if (! $version->isDraft()) {
            throw ApiProblem::conflict('Versões publicadas são imutáveis. Crie uma nova versão para editar.', 'version_not_draft');
        }
        if ($lockVersion !== null && $lockVersion !== (int) $version->lock_version) {
            throw ApiProblem::conflict('O rascunho foi alterado por outra pessoa. Recarregue para ver a versão atual.', 'stale_version', ['lockVersion' => $version->lock_version]);
        }
    }

    public function add(ProcessDefinitionVersion $version, string $type, ?string $afterStageKey, ?string $name, User $user): Stage
    {
        self::assertDraft($version);
        // N11: "aprovação múltipla" é uma tarefa humana com config.multiApproval
        $multiApproval = $type === 'multi_approval';
        $callFlow = $type === 'call_flow'; // N12: "chamar fluxo" é uma etapa de integração com config.callFlow
        $type = $multiApproval ? Stage::USER_TASK : ($callFlow ? Stage::SERVICE_TASK : $type);
        $name = $name ?: ($callFlow ? 'Chamar fluxo' : null);
        if (! array_key_exists($type, self::DEFAULT_NAMES)) {
            throw ApiProblem::validation(['type' => ['Tipo de etapa inválido.']]);
        }

        return DB::transaction(function () use ($version, $type, $afterStageKey, $name, $user, $multiApproval, $callFlow) {
            $g = FlowGraph::load($version);
            $after = $afterStageKey ? $g->byKey($afterStageKey) : null;
            if ($afterStageKey && ! $after) {
                throw ApiProblem::notFound('Etapa de referência não encontrada.');
            }
            if (! $after) {
                // padrão: depois da última etapa não-final
                foreach (array_reverse($g->ordered()) as $s) {
                    if ($s->stage_type !== Stage::END) {
                        $after = $s;
                        break;
                    }
                }
            }

            $humanCount = count(array_filter($g->stages, fn ($s) => $s->isHuman())) + 1;
            $displayName = $name ?: sprintf(self::DEFAULT_NAMES[$type], $humanCount);
            $key = Keys::uniqueStageKey($version, sprintf(self::KEY_BASES[$type], $humanCount));
            $position = $after ? $after->position + 1 : count($g->stages);
            Stage::where('definition_version_id', $version->id)->where('position', '>=', $position)->increment('position');

            $stage = Stage::create([
                'definition_version_id' => $version->id,
                'stage_key' => $key,
                'element_id' => $key,
                'name' => mb_substr($displayName, 0, 120),
                'stage_type' => $type,
                'lane' => in_array($type, [Stage::USER_TASK, Stage::SERVICE_TASK], true) ? null : $after?->lane,
                'position' => $position,
                'config' => $multiApproval ? ['multiApproval' => MultiApproval::defaults()] : ($callFlow ? ['operation' => null, 'callFlow' => CallFlowConfig::defaults()] : $this->defaultConfig($type)),
            ]);
            if ($type === Stage::USER_TASK) {
                $this->createForm($version, $stage);
            }

            $this->wireNewStage($version, $g, $after, $stage);
            $this->touch($version, $user);
            AuditLogger::record('stage.added', 'process_stage_version', $stage->id, ['key' => $key, 'type' => $type]);

            return $stage->fresh('form');
        });
    }

    /** @param array<string,mixed> $attrs */
    public function update(Stage $stage, array $attrs, User $user): Stage
    {
        $version = $stage->definitionVersion;
        self::assertDraft($version, isset($attrs['lockVersion']) ? (int) $attrs['lockVersion'] : null);

        return DB::transaction(function () use ($stage, $attrs, $user, $version) {
            $before = $stage->only(['name', 'stage_type', 'lane', 'description', 'config']);
            if (array_key_exists('type', $attrs) && $attrs['type'] !== $stage->stage_type) {
                $this->changeType($stage, (string) $attrs['type']);
            }
            if (array_key_exists('name', $attrs)) {
                $name = trim((string) $attrs['name']);
                if ($name === '' || mb_strlen($name) > 120) {
                    throw ApiProblem::validation(['name' => ['Informe um nome com até 120 caracteres.']]);
                }
                $form = $stage->form;
                if ($form && $form->title === 'Formulário da '.$stage->name) {
                    $form->update(['title' => mb_substr('Formulário da '.$name, 0, 160)]);
                }
                $stage->name = $name;
            }
            if (array_key_exists('lane', $attrs)) {
                $lane = $attrs['lane'] ?: null;
                if ($lane && ! BpmGroup::where('key', $lane)->exists()) {
                    throw ApiProblem::validation(['lane' => ['Grupo/raia inexistente.']]);
                }
                $stage->lane = $lane;
            }
            if (array_key_exists('description', $attrs)) {
                $stage->description = $attrs['description'] !== null ? mb_substr(strip_tags((string) $attrs['description']), 0, 2000) : null;
            }
            if (array_key_exists('config', $attrs)) {
                $this->assertSlaConfig($stage, (array) $attrs['config']);
                $this->assertVisibilityConfig($stage, (array) $attrs['config']);
                $stage->config = $this->sanitizeConfig($stage->stage_type, (array) $attrs['config']);
                if (($stage->config['simpleApproval'] ?? null) === true) {
                    $check = SimpleApproval::forMarkedStage($stage);
                    if (! $check['ok']) {
                        throw ApiProblem::validation(['config.simpleApproval' => ['Esta etapa não pode ser aprovação simples: '.SimpleApproval::REASONS[(string) $check['reason']]]]);
                    }
                }
            }
            $stage->save();
            $this->touch($version, $user);
            AuditLogger::record('stage.updated', 'process_stage_version', $stage->id, ['fields' => array_keys($attrs)],
                diff: AuditDiff::between($before, $stage->only(array_keys($before))),
                context: ['object_name' => $stage->name, 'stage_key' => $stage->stage_key, 'flow_key' => $version->catalog->key ?? null, 'definition_version' => $version->version]);

            return $stage->fresh('form');
        });
    }

    public function delete(Stage $stage, User $user): void
    {
        $version = $stage->definitionVersion;
        self::assertDraft($version);
        $g = FlowGraph::load($version);

        if ($stage->stage_type === Stage::START) {
            throw ApiProblem::conflict('O evento de início não pode ser removido.', 'cannot_delete_start');
        }
        if ($stage->isHuman() && count(array_filter($g->stages, fn ($s) => $s->isHuman())) <= 1) {
            throw ApiProblem::conflict('Um fluxo precisa manter pelo menos uma etapa humana.', 'last_human_task');
        }
        if ($stage->stage_type === Stage::END && count(array_filter($g->stages, fn ($s) => $s->stage_type === Stage::END)) <= 1) {
            throw ApiProblem::conflict('Um fluxo precisa manter pelo menos um fim.', 'last_end');
        }

        DB::transaction(function () use ($stage, $g, $version, $user) {
            $outs = $g->out[$stage->id];
            $ins = $g->in[$stage->id];
            if (! $stage->isGateway() && count($outs) === 1) {
                // reconecta predecessores ao sucessor, preservando condições
                $targetId = $outs[0]->target_stage_id;
                foreach ($ins as $t) {
                    if ($t->source_stage_id === $targetId) {
                        $t->delete();
                    } else {
                        $t->update(['target_stage_id' => $targetId]);
                    }
                }
            }
            Transition::where('source_stage_id', $stage->id)->orWhere('target_stage_id', $stage->id)->delete();
            $stage->update(['form_schema_version_id' => null]);
            FormSchemaVersion::where('stage_version_id', $stage->id)->delete();
            $stage->delete();
            $this->compactPositions($version);
            $this->touch($version, $user);
            AuditLogger::record('stage.deleted', 'process_stage_version', $stage->id, ['key' => $stage->stage_key]);
        });
    }

    /** @param list<string> $orderedKeys */
    public function reorder(ProcessDefinitionVersion $version, array $orderedKeys, User $user): void
    {
        self::assertDraft($version);
        DB::transaction(function () use ($version, $orderedKeys, $user) {
            $stages = Stage::where('definition_version_id', $version->id)->get()->keyBy('stage_key');
            $pos = 0;
            foreach ($orderedKeys as $key) {
                if ($stage = $stages->pull($key)) {
                    $stage->update(['position' => $pos++]);
                }
            }
            foreach ($stages->sortBy('position') as $stage) {
                $stage->update(['position' => $pos++]);
            }
            $this->touch($version, $user);
        });
    }

    /**
     * Substitui as saídas da etapa ("O que ocorre depois?").
     *
     * @param  array<int, array<string,mixed>>  $items  validado no controller; revalidado aqui
     */
    public function setTransitions(Stage $stage, array $items, User $user): void
    {
        $version = $stage->definitionVersion;
        self::assertDraft($version);
        if ($stage->stage_type === Stage::END) {
            throw ApiProblem::validation(['transitions' => ['Um fim não possui saídas.']]);
        }
        $g = FlowGraph::load($version);
        $errors = [];
        $normalized = [];
        $defaults = 0;
        $targets = [];

        if (! $stage->isGateway() && count($items) > 1) {
            $errors['transitions'][] = 'Esta etapa só pode ter um próximo passo. Use uma decisão para ramificar.';
        }
        foreach (array_values($items) as $i => $item) {
            $target = $g->byKey((string) ($item['target'] ?? ''));
            if (! $target) {
                $errors["transitions.$i.target"][] = 'Etapa de destino inexistente.';

                continue;
            }
            if ($target->id === $stage->id || $target->stage_type === Stage::START) {
                $errors["transitions.$i.target"][] = 'Destino inválido.';

                continue;
            }
            if (isset($targets[$target->id])) {
                $errors["transitions.$i.target"][] = 'Destino repetido.';

                continue;
            }
            $targets[$target->id] = true;
            $isDefault = (bool) ($item['isDefault'] ?? false);
            $condition = null;
            if ($stage->stage_type === Stage::EXCLUSIVE_GATEWAY && ! $isDefault) {
                try {
                    $condition = ConditionCompiler::normalize($item['condition'] ?? null);
                } catch (InvalidArgumentException $e) {
                    $errors["transitions.$i.condition"][] = $e->getMessage();
                }
            }
            if ($stage->stage_type !== Stage::EXCLUSIVE_GATEWAY) {
                $isDefault = false;
            }
            $defaults += $isDefault ? 1 : 0;
            $normalized[] = ['target' => $target, 'condition' => $condition, 'isDefault' => $isDefault, 'label' => isset($item['label']) ? mb_substr(strip_tags((string) $item['label']), 0, 120) : null];
        }
        if ($defaults > 1) {
            $errors['transitions'][] = 'Apenas um caminho pode ser "caso contrário".';
        }
        if ($errors) {
            throw ApiProblem::validation($errors);
        }

        DB::transaction(function () use ($stage, $g, $normalized, $version, $user) {
            $previous = [];
            foreach ($g->out[$stage->id] as $t) {
                $previous[$t->target_stage_id] = $t->element_id;
                $t->delete();
            }
            foreach ($normalized as $i => $n) {
                Transition::create([
                    'definition_version_id' => $version->id,
                    'element_id' => $previous[$n['target']->id] ?? Keys::flowId($version),
                    'source_stage_id' => $stage->id,
                    'target_stage_id' => $n['target']->id,
                    'condition' => $n['condition'],
                    'is_default' => $n['isDefault'],
                    'label' => $n['label'],
                    'position' => $i,
                ]);
            }
            $this->touch($version, $user);
            AuditLogger::record('stage.transitions_updated', 'process_stage_version', $stage->id, ['count' => count($normalized)]);
        });
    }

    public function touch(ProcessDefinitionVersion $version, User $user): void
    {
        $version->forceFill(['lock_version' => $version->lock_version + 1, 'updated_by' => $user->id, 'validation_result' => null])->save();
    }

    public function createForm(ProcessDefinitionVersion $version, Stage $stage): FormSchemaVersion
    {
        $base = Keys::formKeyFor($stage->stage_key);
        $formKey = $base;
        $i = 2;
        while (FormSchemaVersion::where('definition_version_id', $version->id)->where('form_key', $formKey)->exists()) {
            $formKey = $base.'_'.$i++;
        }
        $form = FormSchemaVersion::create([
            'definition_version_id' => $version->id,
            'stage_version_id' => $stage->id,
            'form_key' => $formKey,
            'title' => mb_substr('Formulário da '.$stage->name, 0, 160),
            'schema' => FormSchemaVersion::emptySchema(),
            'status' => 'draft',
        ]);
        $stage->update(['form_schema_version_id' => $form->id]);

        return $form;
    }

    private function wireNewStage(ProcessDefinitionVersion $version, FlowGraph $g, ?Stage $after, Stage $stage): void
    {
        $firstEnd = null;
        foreach ($g->ordered() as $s) {
            if ($s->stage_type === Stage::END) {
                $firstEnd = $s;
                break;
            }
        }
        $link = fn (Stage $from, Stage $to, int $pos = 0) => Transition::create([
            'definition_version_id' => $version->id, 'element_id' => Keys::flowId($version),
            'source_stage_id' => $from->id, 'target_stage_id' => $to->id, 'position' => $pos,
        ]);

        if ($after && $after->isGateway()) {
            // nova ramificação da decisão (condição a definir)
            $link($after, $stage, count($g->out[$after->id]));
            if ($stage->stage_type !== Stage::END && $firstEnd) {
                $link($stage, $firstEnd);
            }

            return;
        }
        if ($stage->stage_type === Stage::END) {
            return;
        }
        if ($after && $after->stage_type !== Stage::END && count($g->out[$after->id]) === 1) {
            // insere na sequência: after → nova → (destino anterior)
            $old = $g->out[$after->id][0];
            $link($stage, $g->stages[$old->target_stage_id]);
            $old->update(['target_stage_id' => $stage->id]);

            return;
        }
        if ($firstEnd) {
            $link($stage, $firstEnd);
        }
    }

    private function changeType(Stage $stage, string $type): void
    {
        $allowed = [Stage::USER_TASK, Stage::EXCLUSIVE_GATEWAY, Stage::PARALLEL_GATEWAY, Stage::SERVICE_TASK, Stage::TIMER];
        if (! in_array($type, $allowed, true) || in_array($stage->stage_type, [Stage::START, Stage::END], true)) {
            throw ApiProblem::validation(['type' => ['Mudança de tipo não permitida.']]);
        }
        $g = FlowGraph::load($stage->definitionVersion);
        if ($stage->isHuman() && count(array_filter($g->stages, fn ($s) => $s->isHuman())) <= 1) {
            throw ApiProblem::conflict('Um fluxo precisa manter pelo menos uma etapa humana.', 'last_human_task');
        }
        if ($stage->isHuman()) {
            $stage->update(['form_schema_version_id' => null]);
            FormSchemaVersion::where('stage_version_id', $stage->id)->delete();
        }
        // condições só existem em decisões exclusivas
        if ($type !== Stage::EXCLUSIVE_GATEWAY) {
            Transition::where('source_stage_id', $stage->id)->update(['condition' => null, 'is_default' => false]);
        }
        $stage->stage_type = $type;
        $stage->config = $this->defaultConfig($type);
        $stage->save();
        if ($type === Stage::USER_TASK) {
            $this->createForm($stage->definitionVersion, $stage);
        }
    }

    /** @return array<string,mixed> */
    private function defaultConfig(string $type): array
    {
        return match ($type) {
            Stage::END => ['result' => 'concluido'],
            Stage::TIMER => ['mode' => 'duration', 'duration' => 'P1D'],
            Stage::SERVICE_TASK => ['operation' => null],
            default => [],
        };
    }

    /** Configuração de etapa só com as chaves conhecidas do tipo (usada pelo editor e pela importação de pacote). @return array<string,mixed> */
    public function sanitizeConfig(string $type, array $config): array
    {
        $groups = fn ($list) => array_values(array_filter(array_map('strval', (array) $list), fn ($g) => preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $g)));

        return match ($type) {
            Stage::USER_TASK => array_filter([
                'notifyAssignee' => $this->notifyAssigneeConfig($config['notifyAssignee'] ?? null),
                'slaDays' => isset($config['slaDays']) && $config['slaDays'] !== '' ? (int) $config['slaDays'] : null,
                'slaValue' => isset($config['slaValue']) && $config['slaValue'] !== '' ? (int) $config['slaValue'] : null,
                'slaUnit' => in_array($config['slaUnit'] ?? null, ['hours', 'days', 'business_hours', 'business_days'], true) ? $config['slaUnit'] : null,
                'escalation' => $this->escalationConfig($config['escalation'] ?? null),
                'onDue' => in_array($config['onDue'] ?? 'none', ['none', 'route', 'auto_complete'], true) ? ($config['onDue'] ?? 'none') : 'none',
                'dueTargetKey' => preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/', (string) ($config['dueTargetKey'] ?? '')) ? $config['dueTargetKey'] : null,
                'dueAnswers' => is_array($config['dueAnswers'] ?? null) ? $config['dueAnswers'] : null,
                'reminders' => $this->remindersConfig($config['reminders'] ?? null),
                'notifyOnComplete' => $groups($config['notifyOnComplete'] ?? []) ?: null,
                'actionPlan' => in_array($config['actionPlan']['mode'] ?? null, ['capture', 'execute'], true)
                    ? ['mode' => $config['actionPlan']['mode'], 'field' => preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/', (string) ($config['actionPlan']['field'] ?? '')) ? $config['actionPlan']['field'] : 'acoes']
                    : null,
                'systemTask' => ($config['systemTask'] ?? null) === true ?: null,
                'assignment' => $this->assignmentConfig($config['assignment'] ?? null),
                'separation' => RequesterSeparation::normalize($config['separation'] ?? null),
                'allowPass' => ($config['allowPass'] ?? null) === true ?: null, // M13
                'allowReturn' => ($config['allowReturn'] ?? null) === true ?: null, // M09
                'simpleApproval' => ($config['simpleApproval'] ?? null) === true ?: null, // M12
                'multiApproval' => MultiApproval::normalize($config['multiApproval'] ?? null), // N11
                'visibility' => StageVisibility::normalize($config['visibility'] ?? null), // ADR-0029
            ], fn ($v) => $v !== null),
            Stage::SERVICE_TASK => array_filter([
                'operation' => array_key_exists((string) ($config['operation'] ?? ''), StageCatalog::serviceOperations()) ? $config['operation'] : null,
                'inputMap' => $this->serviceTaskInputMap((string) ($config['operation'] ?? ''), $config['inputMap'] ?? null),
                'callFlow' => CallFlowConfig::normalize($config['callFlow'] ?? null), // N12
                'visibility' => StageVisibility::normalize($config['visibility'] ?? null), // ADR-0029
            ], fn ($v, $k) => $k === 'operation' || $v !== null, ARRAY_FILTER_USE_BOTH),
            Stage::EXCLUSIVE_GATEWAY => $this->gatewayDecisionConfig($config['decision'] ?? null),
            Stage::TIMER => ($config['mode'] ?? 'duration') === 'date'
                ? ['mode' => 'date', 'dateField' => preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/', (string) ($config['dateField'] ?? '')) ? $config['dateField'] : null]
                : ['mode' => 'duration', 'duration' => strtoupper(substr((string) ($config['duration'] ?? 'P1D'), 0, 20))],
            Stage::END => array_filter([
                'result' => array_key_exists((string) ($config['result'] ?? ''), StageCatalog::END_RESULTS) ? $config['result'] : 'concluido',
                'terminate' => ! empty($config['terminate']) ?: null,
                'notify' => $groups($config['notify'] ?? []) ?: null,
            ], fn ($v) => $v !== null),
            default => [],
        };
    }

    /** @return array<string,string>|null */
    private function serviceTaskInputMap(string $operation, mixed $map): ?array
    {
        if ($map === null || $map === []) {
            return null;
        }
        if (! is_array($map)) {
            throw ApiProblem::validation(['config.inputMap' => ['O de/para da integração deve ser uma lista de entradas da operação.']]);
        }
        $inputs = StageCatalog::serviceOperations()[$operation]['inputs'] ?? [];
        $normalized = [];
        foreach ($map as $input => $field) {
            if (! is_string($input) || ! in_array($input, $inputs, true)
                || ! is_string($field) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/', $field) !== 1) {
                throw ApiProblem::validation(['config.inputMap' => ['O de/para da integração contém uma entrada ou campo inválido.']]);
            }
            $normalized[$input] = $field;
        }

        return $normalized;
    }

    /** ADR-0029: a visibilidade malformada vira 422 no editor (a importação de pacote descarta o que não vale). @param array<string,mixed> $config */
    private function assertVisibilityConfig(Stage $stage, array $config): void
    {
        if (! array_key_exists('visibility', $config) || ! StageVisibility::appliesTo($stage->stage_type)) {
            return;
        }
        $problems = StageVisibility::problems($config['visibility']);
        if ($problems !== []) {
            throw ApiProblem::validation(['config.visibility' => $problems]);
        }
    }

    /** @param array<string,mixed> $config */
    private function assertSlaConfig(Stage $stage, array $config): void
    {
        if ($stage->stage_type !== Stage::USER_TASK || ! array_key_exists('slaValue', $config)) {
            return;
        }
        $unit = $config['slaUnit'] ?? null;
        $value = filter_var($config['slaValue'], FILTER_VALIDATE_INT);
        $max = in_array($unit, ['hours', 'business_hours'], true) ? 8760 : 365;
        if ($value === false || $value < 1 || $value > $max || ! in_array($unit, ['hours', 'days', 'business_hours', 'business_days'], true) || (isset($config['slaDays']) && $config['slaDays'] !== '')) {
            throw ApiProblem::validation(['config.slaValue' => ["O prazo da etapa “{$stage->name}” deve ser de 1 a 8.760 horas ou de 1 a 365 dias."]]);
        }
    }

    /** @return list<array<string,mixed>>|null */
    private function escalationConfig(mixed $escalations): ?array
    {
        if ($escalations === null || $escalations === []) {
            return null;
        }
        if (! is_array($escalations) || count($escalations) > 3) {
            throw ApiProblem::validation(['config.escalation' => ['Configure no máximo três níveis de escalonamento.']]);
        }
        $out = [];
        foreach ($escalations as $i => $item) {
            $trigger = (array) ($item['trigger'] ?? []);
            $action = (array) ($item['action'] ?? []);
            $mode = $trigger['mode'] ?? null;
            $value = filter_var($trigger['value'] ?? null, FILTER_VALIDATE_INT);
            if (! in_array($mode, ['at_due', 'business_hours_after'], true) || ($mode === 'business_hours_after' && ($value === false || $value < 1 || $value > 8760))) {
                throw ApiProblem::validation(["config.escalation.$i.trigger" => ['Configure o gatilho no vencimento ou após um período de horas úteis.']]);
            }
            $type = $action['type'] ?? null;
            $recipient = $action['recipient'] ?? null;
            $group = $action['groupKey'] ?? null;
            $target = $action['targetKey'] ?? null;
            if (! in_array($type, ['notify', 'reassign', 'route'], true)
                || ($type === 'notify' && (! in_array($recipient, ['manager', 'group', 'owner'], true) || ($recipient === 'group' && ! preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', (string) $group))))
                || ($type === 'reassign' && ! preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', (string) $group))
                || ($type === 'route' && ! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/', (string) $target))) {
                throw ApiProblem::validation(["config.escalation.$i.action" => ['Configure uma ação válida para o escalonamento.']]);
            }
            $out[] = [
                'trigger' => ['mode' => $mode, ...($mode === 'business_hours_after' ? ['value' => (int) $value] : [])],
                'action' => array_filter(['type' => $type, 'recipient' => $recipient, 'groupKey' => $group, 'targetKey' => $target], fn ($v) => $v !== null),
            ];
        }

        return $out;
    }

    /**
     * N13: o gateway decide pelo resultado de uma regra de decisão publicada.
     *
     * @return array<string,mixed>
     */
    private function gatewayDecisionConfig(mixed $decision): array
    {
        if (! is_array($decision) || ($decision['mode'] ?? null) !== 'decision_table') {
            return [];
        }
        $id = (string) ($decision['decisionTableId'] ?? '');

        return ['decision' => [
            'mode' => 'decision_table',
            'decisionTableId' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) ? strtolower($id) : null,
            'inputs' => AssignmentRule::fieldMap($decision['inputs'] ?? []),
        ]];
    }

    /** @return array<string,mixed>|null regra de atribuição; modo group não guarda chave */
    private function assignmentConfig(mixed $rule): ?array
    {
        if (! AssignmentRule::isValidMode($rule)) {
            throw ApiProblem::validation(['config.assignment.mode' => ['Modo de atribuição inválido.']]);
        }

        return AssignmentRule::normalize($rule);
    }

    /** @return array{enabled:bool,before:array{mode:string,value:int},overdue:bool}|null */
    private function remindersConfig(mixed $reminders): ?array
    {
        if ($reminders === null) {
            return null;
        }
        if (! is_array($reminders)) {
            throw ApiProblem::validation(['config.reminders' => ['Configuração de lembretes inválida.']]);
        }
        $before = (array) ($reminders['before'] ?? []);
        $mode = $before['mode'] ?? 'percent';
        $value = filter_var($before['value'] ?? 80, FILTER_VALIDATE_INT);
        $min = $mode === 'percent' ? 10 : 1;
        $max = $mode === 'percent' ? 95 : 720;
        if (! in_array($mode, ['percent', 'hours'], true) || $value === false || $value < $min || $value > $max) {
            throw ApiProblem::validation(['config.reminders.before' => ['Informe antecedência entre 10 e 95% ou entre 1 e 720 horas.']]);
        }

        return ['enabled' => (bool) ($reminders['enabled'] ?? false), 'before' => ['mode' => $mode, 'value' => (int) $value], 'overdue' => (bool) ($reminders['overdue'] ?? true)];
    }

    /**
     * "Enviar e-mail ao responsável quando esta etapa receber uma nova tarefa" (desligado por padrão).
     *
     * @return array<string,mixed>|null
     */
    private function notifyAssigneeConfig(mixed $cfg): ?array
    {
        if (! is_array($cfg)) {
            return null;
        }
        $template = NotificationTemplate::validate($cfg['subject'] ?? null, $cfg['body'] ?? null);

        return [
            'enabled' => (bool) ($cfg['enabled'] ?? false),
            'groupPolicy' => in_array($cfg['groupPolicy'] ?? null, ['members', 'group_mailbox'], true) ? $cfg['groupPolicy'] : 'members',
            'onReassign' => (bool) ($cfg['onReassign'] ?? true),
            'subject' => $template['subject'],
            'body' => $template['body'],
        ];
    }

    private function compactPositions(ProcessDefinitionVersion $version): void
    {
        foreach (Stage::where('definition_version_id', $version->id)->orderBy('position')->get()->values() as $i => $s) {
            if ($s->position !== $i) {
                $s->update(['position' => $i]);
            }
        }
    }
}
