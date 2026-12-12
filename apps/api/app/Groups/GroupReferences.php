<?php

namespace App\Groups;

use App\Approval\MultiApproval;
use App\Flow\AssignmentRule;
use App\Flow\RequesterSeparation;
use App\Flow\StageVisibility;
use App\Forms\FormioSchema;
use App\Models\ProcessStageVersion as Stage;

/**
 * Onde uma etapa usa chaves de grupo/raia: a raia, a regra de "Quem executa?" (contingência e resultado de regra
 * de decisão), a segregação de funções, o escalonamento, a aprovação por várias pessoas, a visibilidade da etapa,
 * os avisos por e-mail e o limite de grupo do campo pessoa do formulário.
 *
 * receivesTasks marca o uso em que o grupo RECEBE tarefas (base do bloqueio de remoção do último membro apto);
 * raia de etapa que não é tarefa humana, visibilidade, avisos e limite de campo só bloqueiam exclusão e arquivamento.
 */
final class GroupReferences
{
    public const RAIA = 'raia';

    public const ASSIGNMENT_GROUP = 'assignment_group';

    public const ASSIGNMENT_FALLBACK = 'assignment_fallback';

    public const SEPARATION = 'separation';

    public const ESCALATION = 'contingencia_escalacao';

    public const DECISION_RESULT = 'decisao_resultado';

    public const MULTI_APPROVAL = 'aprovacao_multipla';

    public const VISIBILITY = 'visibilidade';

    public const NOTICE = 'aviso';

    public const PERSON_FIELD = 'campo_pessoa';

    public const INITIATOR = 'catalogo_iniciador';

    public const TASKS = 'tarefa';

    private const PATTERN = '/^[A-Z][A-Z0-9_]{1,39}$/';

    /**
     * @param  array<string,mixed>  $config
     * @param  array<string,mixed>|null  $formSchema  esquema Form.io do formulário da etapa
     * @return list<array{group:string, where:string, receivesTasks:bool, detail:array<string,mixed>}>
     */
    public static function ofStage(?string $lane, string $stageType, array $config, ?array $formSchema = null): array
    {
        $refs = [];
        $seen = [];
        $add = function (mixed $group, string $where, bool $receives, array $detail = []) use (&$refs, &$seen): void {
            if (! is_string($group) || preg_match(self::PATTERN, $group) !== 1) {
                return;
            }
            $signature = $group.'|'.$where.'|'.json_encode($detail);
            if (isset($seen[$signature])) {
                return;
            }
            $seen[$signature] = true;
            $refs[] = ['group' => $group, 'where' => $where, 'receivesTasks' => $receives, 'detail' => $detail];
        };

        $human = $stageType === Stage::USER_TASK;
        $rule = $human ? AssignmentRule::normalize($config['assignment'] ?? null) : null;
        $multi = $human ? MultiApproval::normalize($config['multiApproval'] ?? null) : null;

        if ($lane !== null && $lane !== '') {
            if (! $human || $multi !== null) {
                // raia do diagrama: na aprovação por várias pessoas quem recebe é o grupo dos aprovadores
                $add($lane, self::RAIA, false);
            } elseif ($rule === null) {
                $add($lane, self::ASSIGNMENT_GROUP, true);
            } elseif (empty($rule['fallbackGroup'])) {
                // sem contingência explícita, a raia recebe a tarefa quando a regra não acha responsável
                $add($lane, self::ASSIGNMENT_FALLBACK, true, ['lane' => true]);
            } else {
                $add($lane, self::RAIA, false);
            }
        }
        if ($rule !== null) {
            $add($rule['fallbackGroup'] ?? null, self::ASSIGNMENT_FALLBACK, true);
            foreach ((array) ($rule['resultGroupMap'] ?? []) as $result => $group) {
                $add($group, self::DECISION_RESULT, true, ['result' => (string) $result, 'decisionTableId' => $rule['decisionTableId'] ?? null]);
            }
        }
        if ($human) {
            $add(RequesterSeparation::normalize($config['separation'] ?? null)['fallbackGroup'] ?? null, self::SEPARATION, true);
            foreach (array_values((array) ($config['escalation'] ?? [])) as $i => $level) {
                $action = is_array($level) ? (array) ($level['action'] ?? []) : [];
                if (($action['type'] ?? null) === 'reassign') {
                    $add($action['groupKey'] ?? null, self::ESCALATION, true, ['level' => $i + 1]);
                } elseif (($action['type'] ?? null) === 'notify' && ($action['recipient'] ?? null) === 'group') {
                    $add($action['groupKey'] ?? null, self::NOTICE, false, ['level' => $i + 1]);
                }
            }
            if ($multi !== null && ($multi['approvers']['source'] ?? null) === 'group') {
                $add($multi['approvers']['group'] ?? null, self::MULTI_APPROVAL, true);
            }
            foreach ((array) ($config['notifyOnComplete'] ?? []) as $group) {
                $add($group, self::NOTICE, false, ['on' => 'complete']);
            }
        }
        if ($stageType === Stage::END) {
            foreach ((array) ($config['notify'] ?? []) as $group) {
                $add($group, self::NOTICE, false, ['on' => 'end']);
            }
        }
        $visibility = StageVisibility::normalize($config['visibility'] ?? null);
        if ($visibility !== null && ($visibility['by'] ?? null) === StageVisibility::BY_PEOPLE) {
            foreach ((array) ($visibility['groups'] ?? []) as $group) {
                $add($group, self::VISIBILITY, false);
            }
        }
        if ($formSchema !== null) {
            foreach (FormioSchema::dataComponents((array) ($formSchema['components'] ?? [])) as $component) {
                if (($component['type'] ?? null) === 'person') {
                    $add($component['limitGroup'] ?? null, self::PERSON_FIELD, false, ['field' => (string) ($component['key'] ?? ''), 'label' => (string) ($component['label'] ?? '')]);
                }
            }
        }

        return $refs;
    }

    /**
     * Chaves de grupo citadas na configuração da etapa (sem a raia e sem o formulário).
     *
     * @param  array<string,mixed>  $config
     * @return list<string>
     */
    public static function configKeys(string $stageType, array $config): array
    {
        return array_values(array_unique(array_column(self::ofStage(null, $stageType, $config), 'group')));
    }
}
