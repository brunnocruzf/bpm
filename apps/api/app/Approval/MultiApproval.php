<?php

namespace App\Approval;

use App\Flow\SimpleApproval;
use App\Forms\FormioSchema;
use App\Models\ProcessStageVersion;
use Illuminate\Support\Str;

/**
 * Aprovação múltipla (N11): configuração da etapa (config.multiApproval) e a regra que decide a rodada.
 * A etapa continua sendo uma tarefa humana (user_task); o motor a repete por aprovador (multi-instância).
 */
final class MultiApproval
{
    public const RULES = ['all', 'majority', 'first', 'min'];

    public const MODES = ['parallel', 'sequential'];

    public const SOURCES = ['list', 'group', 'field'];

    public const MAX_APPROVERS = 20;

    public const RESULT_APPROVED = 'aprovado';

    public const RESULT_REJECTED = 'reprovado';

    /** @return array<string,mixed> configuração inicial da etapa nova */
    public static function defaults(): array
    {
        return ['approvers' => ['source' => 'group'], 'mode' => 'parallel', 'rule' => ['type' => 'all'], 'rejectEndsNow' => false, 'showWho' => true];
    }

    /** Configuração normalizada da etapa; null quando a etapa não é aprovação múltipla. */
    public static function of(ProcessStageVersion $stage): ?array
    {
        return self::normalize($stage->configValue('multiApproval'));
    }

    /**
     * @return array{approvers:array<string,mixed>,mode:string,rule:array{type:string,min?:int},rejectEndsNow:bool,showWho:bool,decisionField:?string}|null
     */
    public static function normalize(mixed $cfg): ?array
    {
        if (! is_array($cfg)) {
            return null;
        }
        $in = (array) ($cfg['approvers'] ?? []);
        $source = in_array($in['source'] ?? null, self::SOURCES, true) ? $in['source'] : 'group';
        $approvers = ['source' => $source];
        if ($source === 'list') {
            $users = [];
            foreach ((array) ($in['users'] ?? []) as $id) {
                if (is_string($id) && Str::isUuid($id) && ! in_array(strtolower($id), $users, true)) {
                    $users[] = strtolower($id);
                }
            }
            $approvers['users'] = array_slice($users, 0, self::MAX_APPROVERS);
        } elseif ($source === 'group') {
            $group = (string) ($in['group'] ?? '');
            $approvers['group'] = preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $group) === 1 ? $group : null;
        } else {
            $field = (string) ($in['field'] ?? '');
            $approvers['field'] = preg_match(FormioSchema::KEY_PATTERN, $field) === 1 ? $field : null;
        }
        $rule = (array) ($cfg['rule'] ?? []);
        $type = in_array($rule['type'] ?? null, self::RULES, true) ? $rule['type'] : 'all';
        $outRule = ['type' => $type];
        if ($type === 'min') {
            $outRule['min'] = max(1, min(self::MAX_APPROVERS, (int) ($rule['min'] ?? 1)));
        }
        $decision = (string) ($cfg['decisionField'] ?? '');

        return [
            'approvers' => $approvers,
            'mode' => in_array($cfg['mode'] ?? null, self::MODES, true) ? $cfg['mode'] : 'parallel',
            'rule' => $outRule,
            'rejectEndsNow' => ! empty($cfg['rejectEndsNow']),
            'showWho' => ! array_key_exists('showWho', $cfg) || ! empty($cfg['showWho']),
            'decisionField' => preg_match(FormioSchema::KEY_PATTERN, $decision) === 1 ? $decision : null,
        ];
    }

    /** Variável do motor desta etapa: n, decidida, resultado, aprovacoes ou reprovacoes. */
    public static function variable(string $stageKey, string $name): string
    {
        return 'aprovacao_'.preg_replace('/[^A-Za-z0-9_]/', '_', $stageKey).'_'.$name;
    }

    /**
     * Decisão da rodada com as respostas até agora; null enquanto não dá para decidir.
     *
     * @param  array{type:string,min?:int,rejectEndsNow?:bool}  $rule
     */
    public static function outcome(array $rule, int $total, int $approvals, int $rejections): ?string
    {
        $pending = max(0, $total - $approvals - $rejections);
        if (! empty($rule['rejectEndsNow']) && $rejections > 0) {
            return self::RESULT_REJECTED;
        }
        $verdict = match ($rule['type']) {
            'first' => $approvals > 0 ? self::RESULT_APPROVED : ($rejections > 0 ? self::RESULT_REJECTED : null),
            'majority' => $approvals * 2 > $total ? self::RESULT_APPROVED : ($rejections * 2 > $total ? self::RESULT_REJECTED : null),
            'min' => $approvals >= (int) ($rule['min'] ?? 1) ? self::RESULT_APPROVED : ($total - $rejections < (int) ($rule['min'] ?? 1) ? self::RESULT_REJECTED : null),
            default => $rejections > 0 ? ($pending === 0 ? self::RESULT_REJECTED : null) : ($approvals >= $total ? self::RESULT_APPROVED : null),
        };

        // todos responderam e a regra não decidiu (empate na maioria): não aprova
        return $verdict ?? ($pending === 0 ? self::RESULT_REJECTED : null);
    }

    /** Texto da regra para o aprovador e para a solicitação. */
    public static function ruleText(array $rule, int $total, bool $rejectEndsNow): string
    {
        $end = ' e as tarefas que sobrarem são canceladas';

        return match ($rule['type']) {
            'first' => 'Vale a primeira resposta: ela decide a etapa'.$end.'.',
            'majority' => 'Vale a maioria: quando '.self::count(intdiv($total, 2) + 1).' respostas forem iguais, a etapa é decidida'.$end.'.',
            'min' => 'Vale o mínimo de '.self::count((int) ($rule['min'] ?? 1)).' aprovações: com '.self::count((int) ($rule['min'] ?? 1)).' aprovações a etapa é aprovada'.$end.'.',
            default => $rejectEndsNow
                ? 'Todos precisam aprovar. Uma reprovação já reprova a etapa'.$end.'.'
                : 'Todos precisam aprovar. Com uma reprovação, a etapa é reprovada quando todos responderem.',
        };
    }

    /** Nome curto da regra ("Maioria · decide com 2 respostas iguais"). */
    public static function ruleLabel(array $rule, int $total): string
    {
        return match ($rule['type']) {
            'first' => 'O primeiro que responder',
            'majority' => 'Maioria · decide com '.self::count(intdiv($total, 2) + 1).' respostas iguais',
            'min' => 'Pelo menos '.self::count((int) ($rule['min'] ?? 1)).' aprovações',
            default => 'Todos aprovam',
        };
    }

    /**
     * Campo de decisão do formulário da etapa: o configurado, ou o primeiro obrigatório que tenha as opções Aprovar e Reprovar.
     *
     * @return array{field:string,approve:string,reject:string}|null
     */
    public static function decisionChoice(ProcessStageVersion $stage, ?string $configured): ?array
    {
        $components = (array) ($stage->form?->schema['components'] ?? []);
        foreach (FormioSchema::dataComponents($components) as $c) {
            if ($configured !== null && ($c['key'] ?? null) !== $configured) {
                continue;
            }
            if ($configured === null && empty($c['validate']['required'])) {
                continue;
            }
            $choice = SimpleApproval::choice($c);
            if ($choice !== null) {
                return ['field' => (string) $c['key'], ...$choice];
            }
        }

        return null;
    }

    /**
     * Justificativa do voto: o primeiro campo de texto preenchido que não é a decisão.
     *
     * @param  array<string,mixed>  $schema
     * @param  array<string,mixed>  $data
     */
    public static function justification(array $schema, array $data, string $decisionField): ?string
    {
        foreach (FormioSchema::dataComponents((array) ($schema['components'] ?? [])) as $c) {
            if (($c['key'] ?? '') === $decisionField || ! in_array($c['type'] ?? '', ['textfield', 'textarea'], true)) {
                continue;
            }
            $value = trim((string) ($data[$c['key']] ?? ''));
            if ($value !== '') {
                return mb_substr($value, 0, 1000);
            }
        }

        return null;
    }

    private static function count(int $n): string
    {
        return (string) $n;
    }
}
