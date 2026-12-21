<?php

namespace App\Flow\History;

use App\Flow\StageVisibility;
use App\FlowDoc\FlowDocDiff;
use App\FlowDoc\FlowDocLabels;
use App\Models\BpmGroup;

/**
 * Textos do histórico, gerados no servidor em português com os nomes de etapas e campos (a tela só mostra).
 * Os resumos não levam horário: a tela compõe a hora no fuso de quem lê, a partir de `at`, `reverts` e `restoredTo`.
 */
final class HistoryText
{
    private const TYPES = [
        'start' => 'Início', 'user_task' => 'Tarefa', 'exclusive_gateway' => 'Decisão', 'parallel_gateway' => 'Caminhos paralelos',
        'service_task' => 'Integração', 'timer' => 'Espera', 'end' => 'Fim',
    ];

    /** "3-Análise": posição entre as etapas (sem o início) e nome. */
    public static function stageLabel(array $snap, string $key): string
    {
        $stage = $snap['stage:'.$key] ?? null;
        if (! $stage) {
            return $key;
        }
        if ($stage['type'] === 'start') {
            return $stage['name'];
        }
        $n = 0;
        foreach ((array) ($snap['order'] ?? []) as $k) {
            if (($snap['stage:'.$k]['type'] ?? null) !== 'start') {
                $n++;
            }
            if ($k === $key) {
                return $n.'-'.$stage['name'];
            }
        }

        return $stage['name'];
    }

    /**
     * Resumo de uma alteração do rascunho.
     *
     * @param  array<string,mixed>  $before  retrato completo antes
     * @param  array<string,mixed>  $after  retrato completo depois
     */
    public static function summarize(string $kind, array $before, array $after): string
    {
        [$b, $a] = DraftSnapshot::diff($before, $after);
        $snap = $after + $before;

        return match ($kind) {
            'stage_added' => self::stageAdded($a, $after),
            'stage_updated' => self::stageUpdated($b, $a, $before, $after),
            'stage_deleted' => self::stageDeleted($b, $before),
            'stages_reordered' => self::reordered($before, $after),
            'transitions_changed' => self::transitions($b, $a, $snap),
            'form_saved' => self::formSaved($b, $a, $snap),
            'form_copied' => self::formSaved($b, $a, $snap, copied: true),
            'settings_updated' => 'Alterou a meta de prazo do fluxo.',
            'diagram_imported' => self::diagram($b, $a, $before, $after),
            default => 'Alterou o rascunho.',
        };
    }

    /** A etapa que o evento tem como alvo (para o rótulo do alvo e do conflito). */
    public static function target(string $kind, array $before, array $after): array
    {
        [$b, $a] = DraftSnapshot::diff($before, $after);
        $snap = $after + $before;
        $key = null;
        foreach ([$a, $b] as $side) {
            foreach ($side as $k => $v) {
                if (str_starts_with((string) $k, 'stage:') && ($v !== null || $kind === 'stage_deleted')) {
                    $key = substr((string) $k, 6);
                    break 2;
                }
            }
        }
        if ($key === null) {
            if (array_key_exists('settings', $a + $b)) {
                return [null, 'as configurações do fluxo'];
            }
            foreach (array_keys($a + $b) as $k) {
                if (str_starts_with((string) $k, 'form:')) {
                    $key = ($after[$k]['stageKey'] ?? $before[$k]['stageKey'] ?? null);
                    break;
                }
                if (str_starts_with((string) $k, 'transition:')) {
                    $key = ($after[$k]['source'] ?? $before[$k]['source'] ?? null);
                    break;
                }
            }
        }
        $diagram = $kind === 'diagram_imported';
        $label = $diagram ? 'o diagrama' : ($key ? (str_starts_with($kind, 'form_') ? 'o formulário da etapa ' : 'a etapa ').self::stageLabel($snap, $key) : 'a ordem das etapas');

        return [$key, $label];
    }

    /**
     * Linhas "o que mudou" do detalhe, sem XML.
     *
     * @return list<array{label:string,before:?string,after:?string}>
     */
    public static function changes(array $before, array $after): array
    {
        [$b, $a] = DraftSnapshot::diff($before, $after);
        if (array_key_exists('diagram', $a + $b) || array_key_exists('flowdoc', $a + $b) || array_filter(array_keys($a + $b), fn ($k) => str_starts_with((string) $k, 'element:'))) {
            return self::docChanges($b, $a);
        }
        $groups = BpmGroup::pluck('name', 'key')->all();
        $out = [];
        foreach ($a + $b as $key => $_) {
            $old = $b[$key] ?? null;
            $new = $a[$key] ?? null;
            $kind = explode(':', (string) $key)[0];
            if ($kind === 'stage') {
                $name = ($new ?? $old)['name'];
                if ($old === null || $new === null) {
                    $out[] = ['label' => 'Etapa '.$name, 'before' => $old ? 'Existia' : null, 'after' => $new ? 'Existe' : null];

                    continue;
                }
                foreach ([['name', 'Nome'], ['description', 'Instrução']] as [$f, $label]) {
                    if ($old[$f] !== $new[$f]) {
                        $out[] = ['label' => $label.' da etapa '.$name, 'before' => $old[$f], 'after' => $new[$f]];
                    }
                }
                if ($old['lane'] !== $new['lane']) {
                    $out[] = ['label' => 'Grupo responsável de '.$name, 'before' => self::lane($groups, $old['lane']), 'after' => self::lane($groups, $new['lane'])];
                }
                if ($old['type'] !== $new['type']) {
                    $out[] = ['label' => 'Tipo de '.$name, 'before' => self::TYPES[$old['type']] ?? $old['type'], 'after' => self::TYPES[$new['type']] ?? $new['type']];
                }
                if (json_encode($old['config']) !== json_encode($new['config'])) {
                    $out[] = ['label' => 'Configuração de '.$name, 'before' => 'anterior', 'after' => 'alterada'];
                }
            } elseif ($kind === 'form') {
                $title = ($new ?? $old)['title'];
                if ($old === null || $new === null) {
                    $out[] = ['label' => 'Formulário '.$title, 'before' => $old ? self::fieldCount($old).' campos' : null, 'after' => $new ? self::fieldCount($new).' campos' : null];

                    continue;
                }
                if ($old['title'] !== $new['title']) {
                    $out[] = ['label' => 'Título do formulário', 'before' => $old['title'], 'after' => $new['title']];
                }
                foreach (self::fieldChanges($old['schema'], $new['schema']) as $c) {
                    $out[] = $c;
                }
            } elseif ($kind === 'settings') {
                $beforeDays = $old['targetDurationDays'] ?? null;
                $afterDays = $new['targetDurationDays'] ?? null;
                if ($beforeDays !== $afterDays) {
                    $out[] = ['label' => 'Meta de prazo do fluxo', 'before' => $beforeDays === null ? null : $beforeDays.' dias', 'after' => $afterDays === null ? null : $afterDays.' dias'];
                }
            }
        }
        $moved = array_filter(array_keys($a + $b), fn ($k) => str_starts_with((string) $k, 'transition:'));
        if ($moved) {
            $out[] = ['label' => 'Caminhos entre etapas', 'before' => null, 'after' => count($moved).' alterado'.(count($moved) === 1 ? '' : 's')];
        }
        if (array_key_exists('order', $a + $b)) {
            $snap = $after + $before;
            $fmt = fn ($order) => $order === null ? null : implode(', ', array_map(fn ($k) => self::stageLabel($snap, $k), array_values(array_filter((array) $order, fn ($k) => ($snap['stage:'.$k]['type'] ?? null) !== 'start'))));
            $out[] = ['label' => 'Ordem das etapas', 'before' => $fmt($b['order'] ?? null), 'after' => $fmt($a['order'] ?? null)];
        }

        return array_slice($out, 0, 50);
    }

    /**
     * Detalhe do histórico do N37, sem devolver o XML inteiro à tela.
     *
     * @param  array<string,mixed>  $b
     * @param  array<string,mixed>  $a
     * @return list<array{label:string,before:?string,after:?string}>
     */
    private static function docChanges(array $b, array $a): array
    {
        $out = [];
        foreach ($a + $b as $key => $_) {
            $old = $b[$key] ?? null;
            $new = $a[$key] ?? null;
            if ($key === 'diagram') {
                $diff = FlowDocDiff::xml((string) $old, (string) $new);
                if ($diff['moved'] > 0) {
                    $out[] = ['label' => 'Posição e tamanho no diagrama', 'before' => 'Disposição anterior', 'after' => 'Disposição reorganizada'];
                }
                $labels = ['added' => 'Elemento adicionado', 'removed' => 'Elemento removido', 'renamed' => 'Elemento renomeado', 'retyped' => 'Tipo do elemento alterado', 'linked' => 'Ligação adicionada', 'unlinked' => 'Ligação removida'];
                foreach ($diff['elements'] as $change) {
                    $out[] = [
                        'label' => $labels[$change['change']] ?? 'Elemento do diagrama',
                        'before' => $change['change'] === 'added' || $change['change'] === 'linked' ? null : ($change['was'] ?? $change['name']),
                        'after' => in_array($change['change'], ['removed', 'unlinked'], true) ? null : $change['name'],
                    ];
                }

                continue;
            }
            $element = str_starts_with((string) $key, 'element:');
            if ($key !== 'flowdoc' && ! $element) {
                continue;
            }
            $where = $element ? ' do elemento' : ' do fluxo';
            if ($old === null || $new === null) {
                $out[] = ['label' => 'Documentação'.$where, 'before' => $old === null ? null : 'Preenchida', 'after' => $new === null ? null : 'Preenchida'];

                continue;
            }
            $fields = array_unique([...array_keys((array) $old), ...array_keys((array) $new)]);
            foreach ($fields as $field) {
                $beforeValue = $old[$field] ?? null;
                $afterValue = $new[$field] ?? null;
                if (json_encode($beforeValue) === json_encode($afterValue)) {
                    continue;
                }
                $out[] = [
                    'label' => FlowDocLabels::field((string) $field, $element),
                    'before' => FlowDocLabels::value($beforeValue),
                    'after' => FlowDocLabels::value($afterValue),
                ];
            }
        }

        return array_slice($out, 0, 50);
    }

    // ---------- resumos por tipo ----------

    private static function stageAdded(array $a, array $after): string
    {
        foreach ($a as $k => $v) {
            if (str_starts_with((string) $k, 'stage:') && $v) {
                $kind = $v['type'] === 'user_task' ? 'a etapa' : (in_array($v['type'], ['exclusive_gateway', 'parallel_gateway'], true) ? 'a decisão' : 'a etapa');

                return 'Adicionou '.$kind.' '.self::stageLabel($after, $v['key']).'.';
            }
        }

        return 'Adicionou uma etapa.';
    }

    private static function stageUpdated(array $b, array $a, array $before, array $after): string
    {
        $key = null;
        foreach ($a as $k => $v) {
            if (str_starts_with((string) $k, 'stage:')) {
                $key = substr((string) $k, 6);
                break;
            }
        }
        if ($key === null) {
            return 'Alterou uma etapa.';
        }
        $old = $b['stage:'.$key];
        $new = $a['stage:'.$key];
        $label = self::stageLabel($before, $key);
        $groups = BpmGroup::pluck('name', 'key')->all();
        $parts = [];
        if ($old['name'] !== $new['name']) {
            $parts[] = 'Renomeou a etapa '.$label.' para "'.$new['name'].'".';
        }
        $label = self::stageLabel($after, $key);
        if ($old['lane'] !== $new['lane']) {
            $parts[] = 'Mudou o grupo responsável da etapa '.$label.' de "'.self::lane($groups, $old['lane']).'" para "'.self::lane($groups, $new['lane']).'".';
        }
        if ($old['type'] !== $new['type']) {
            $parts[] = 'Mudou o tipo da etapa '.$label.' de "'.(self::TYPES[$old['type']] ?? $old['type']).'" para "'.(self::TYPES[$new['type']] ?? $new['type']).'".';
        }
        if ($old['description'] !== $new['description']) {
            $parts[] = 'Alterou a instrução da etapa '.$label.'.';
        }
        if (json_encode($old['config']) !== json_encode($new['config'])) {
            $parts[] = self::configChange((array) $old['config'], (array) $new['config'], $label);
        }

        return $parts ? implode(' ', $parts) : 'Alterou a etapa '.$label.'.';
    }

    private static function stageDeleted(array $b, array $before): string
    {
        foreach ($b as $k => $v) {
            if (str_starts_with((string) $k, 'stage:') && $v) {
                $form = null;
                foreach ($b as $fk => $fv) {
                    if (str_starts_with((string) $fk, 'form:') && $fv && $fv['stageKey'] === $v['key']) {
                        $form = $fv;
                    }
                }
                $tail = $form ? ' e o formulário ligado a ela ('.self::fieldCount($form).' campo'.(self::fieldCount($form) === 1 ? '' : 's').')' : '';

                return 'Excluiu a etapa '.self::stageLabel($before, $v['key']).$tail.'.';
            }
        }

        return 'Excluiu uma etapa.';
    }

    private static function reordered(array $before, array $after): string
    {
        $moved = self::moved((array) $before['order'], (array) $after['order']);
        $snap = $after + $before;

        return match (true) {
            $moved === [] => 'Reorganizou a ordem das etapas.',
            count($moved) === 1 => 'Reorganizou a ordem das etapas: moveu '.self::stageLabel($snap, $moved[0]).'.',
            default => 'Reorganizou a ordem das etapas: moveu '.count($moved).' etapas.',
        };
    }

    private static function transitions(array $b, array $a, array $snap): string
    {
        $key = null;
        foreach ($a + $b as $k => $_) {
            if (str_starts_with((string) $k, 'transition:')) {
                $key = ($a[$k]['source'] ?? $b[$k]['source'] ?? null);
                break;
            }
        }
        $n = count(array_filter(array_keys($a + $b), fn ($k) => str_starts_with((string) $k, 'transition:')));

        return 'Mudou o que acontece depois da etapa '.($key ? self::stageLabel($snap, $key) : '').' ('.$n.' caminho'.($n === 1 ? '' : 's').' alterado'.($n === 1 ? '' : 's').').';
    }

    private static function formSaved(array $b, array $a, array $snap, bool $copied = false): string
    {
        $fk = null;
        foreach ($a + $b as $k => $_) {
            if (str_starts_with((string) $k, 'form:')) {
                $fk = $k;
                break;
            }
        }
        if ($fk === null || ! $a[$fk] || ! $b[$fk]) {
            return 'Alterou o formulário.';
        }
        $stage = self::stageLabel($snap, (string) $a[$fk]['stageKey']);
        $where = 'no formulário da etapa '.$stage;
        if ($copied) {
            return 'Usou o formulário "'.$a[$fk]['title'].'" como modelo '.$where.'.';
        }
        $old = self::fields($b[$fk]['schema']);
        $new = self::fields($a[$fk]['schema']);
        $added = array_values(array_diff_key($new, $old));
        $removed = array_values(array_diff_key($old, $new));
        $parts = [];
        if ($added) {
            $parts[] = count($added) === 1 ? 'Adicionou o campo '.$added[0]['label'].' '.$where.'.' : 'Adicionou '.count($added).' campos ao formulário da etapa '.$stage.'.';
        }
        if ($removed) {
            $parts[] = count($removed) === 1 ? 'Removeu o campo '.$removed[0]['label'].' '.$where.'.' : 'Removeu '.count($removed).' campos do formulário da etapa '.$stage.'.';
        }
        $changed = [];
        foreach (array_intersect_key($new, $old) as $key => $f) {
            if ($f['label'] !== $old[$key]['label']) {
                $changed[] = 'Alterou o rótulo do campo '.$f['label'].' de "'.$old[$key]['label'].'" para "'.$f['label'].'" '.$where.'.';
            } elseif ($f['hash'] !== $old[$key]['hash']) {
                $changed[] = 'Alterou o campo '.$f['label'].' '.$where.'.';
            }
        }
        if ($changed) {
            $parts[] = count($changed) === 1 ? $changed[0] : 'Alterou '.count($changed).' campos '.$where.'.';
        }
        if ($b[$fk]['title'] !== $a[$fk]['title']) {
            $parts[] = 'Renomeou o formulário da etapa '.$stage.' de "'.$b[$fk]['title'].'" para "'.$a[$fk]['title'].'".';
        }

        return $parts ? implode(' ', $parts) : 'Alterou o formulário da etapa '.$stage.'.';
    }

    private static function diagram(array $b, array $a, array $before, array $after): string
    {
        $snap = $after + $before;
        $parts = [];
        $moved = array_values(array_filter(self::moved((array) $before['order'], (array) $after['order']), fn ($k) => isset($after['stage:'.$k], $before['stage:'.$k])));
        if ($moved) {
            $parts[] = count($moved) === 1 ? 'moveu '.self::stageLabel($snap, $moved[0]) : 'moveu '.count($moved).' etapas';
        }
        $added = count(array_filter(array_keys($a), fn ($k) => str_starts_with((string) $k, 'stage:') && $a[$k] !== null && ($b[$k] ?? null) === null));
        $removed = count(array_filter(array_keys($b), fn ($k) => str_starts_with((string) $k, 'stage:') && $b[$k] !== null && ($a[$k] ?? null) === null));
        $edited = count(array_filter(array_keys($a), fn ($k) => str_starts_with((string) $k, 'stage:') && $a[$k] !== null && ($b[$k] ?? null) !== null));
        if ($added) {
            $parts[] = 'adicionou '.$added.' etapa'.($added === 1 ? '' : 's');
        }
        if ($removed) {
            $parts[] = 'removeu '.$removed.' etapa'.($removed === 1 ? '' : 's');
        }
        if ($edited) {
            $parts[] = 'alterou '.$edited.' etapa'.($edited === 1 ? '' : 's');
        }
        $arrows = count(array_filter(array_keys($a + $b), fn ($k) => str_starts_with((string) $k, 'transition:')));
        if ($arrows) {
            $parts[] = 'reconectou '.$arrows.' seta'.($arrows === 1 ? '' : 's');
        }

        return 'Reorganizou o diagrama'.($parts ? ': '.self::join($parts).'.' : '.');
    }

    // ---------- apoio ----------

    /** Frase do item de configuração que mudou; vários de uma vez = frase geral. */
    private static function configChange(array $old, array $new, string $label): string
    {
        // o saneamento grava o padrão "nada ao vencer o prazo": não é uma escolha de quem editou
        foreach ([&$old, &$new] as &$config) {
            if (($config['onDue'] ?? null) === 'none') {
                unset($config['onDue']);
            }
        }
        unset($config);
        $changed = array_values(array_filter(array_unique([...array_keys($old), ...array_keys($new)]), fn ($k) => json_encode($old[$k] ?? null) !== json_encode($new[$k] ?? null)));
        // prazo em dias (legado) e prazo com valor e unidade (M14) são o mesmo item: mudar o prazo mexe em mais de uma chave
        if ($changed !== [] && array_diff($changed, ['slaDays', 'slaValue', 'slaUnit']) === []) {
            return 'Mudou o prazo da etapa '.$label.' de '.(self::slaText($old) ?? 'sem prazo').' para '.(self::slaText($new) ?? 'sem prazo').'.';
        }
        if (count($changed) !== 1) {
            return 'Alterou a configuração da etapa '.$label.'.';
        }
        $days = fn ($v) => $v === null ? 'sem prazo' : $v.' dia'.((int) $v === 1 ? '' : 's');

        return match ($changed[0]) {
            'slaDays' => 'Mudou o prazo da etapa '.$label.' de '.$days($old['slaDays'] ?? null).' para '.$days($new['slaDays'] ?? null).'.',
            'assignment' => 'Mudou a regra de atribuição da etapa '.$label.'.',
            'separation' => 'Mudou a regra "quem abriu não executa a etapa" da etapa '.$label.'.',
            'visibility' => self::visibilityText($new['visibility'] ?? null, $label),
            'notifyAssignee' => 'Alterou o e-mail ao responsável da etapa '.$label.'.',
            'notifyOnComplete', 'notify' => 'Alterou quem é avisado na etapa '.$label.'.',
            'actionPlan' => 'Alterou o plano de ação da etapa '.$label.'.',
            'allowPass' => (empty($new['allowPass']) ? 'Deixou de permitir' : 'Permitiu').' que o responsável passe a tarefa da etapa '.$label.' a um colega.',
            'allowReturn' => 'Na etapa '.$label.', '.(empty($new['allowReturn']) ? 'deixou de permitir' : 'permitiu').' devolver a solicitação a uma etapa anterior.',
            'simpleApproval' => 'Na etapa '.$label.', '.(empty($new['simpleApproval']) ? 'deixou de permitir' : 'permitiu').' concluir várias tarefas de uma vez (aprovação simples).',
            'operation' => 'Mudou a integração da etapa '.$label.'.',
            'duration', 'mode', 'dateField' => 'Mudou o tempo de espera da etapa '.$label.'.',
            'result', 'terminate' => 'Mudou o resultado do fim '.$label.'.',
            default => 'Alterou a configuração da etapa '.$label.'.',
        };
    }

    /** ADR-0029: o que a nova visibilidade da etapa diz, sem resolver nomes (a lista pode ter usuários que mudaram depois). */
    private static function visibilityText(mixed $new, string $label): string
    {
        $cfg = is_array($new) ? StageVisibility::normalize($new) : null;
        if ($cfg === null) {
            return 'Voltou a visibilidade da etapa '.$label.' para todos.';
        }
        $hide = ($cfg['show'] ?? true) === false;
        if ($cfg['by'] === StageVisibility::BY_FIELD) {
            $n = count($cfg['conditions']);
            $conditions = $n.' condiç'.($n === 1 ? 'ão' : 'ões').' do formulário';

            return $hide
                ? 'Passou a ocultar a etapa '.$label.' quando '.$conditions.' for atendida.'
                : 'Passou a mostrar a etapa '.$label.' só quando '.$conditions.' for atendida.';
        }
        $parts = [];
        if ($cfg['users'] !== []) {
            $parts[] = count($cfg['users']).' usuário'.(count($cfg['users']) === 1 ? '' : 's');
        }
        if ($cfg['groups'] !== []) {
            $parts[] = count($cfg['groups']).' grupo'.(count($cfg['groups']) === 1 ? '' : 's');
        }
        $who = $parts === [] ? 'ninguém escolhido ainda' : self::join($parts);

        return $hide
            ? 'Ocultou a etapa '.$label.' de '.$who.'.'
            : 'Restringiu a visibilidade da etapa '.$label.' a '.$who.'.';
    }

    /** "5 dias úteis", "8 horas" ou null sem prazo (aceita o legado slaDays). @param array<string,mixed> $config */
    private static function slaText(array $config): ?string
    {
        $value = $config['slaValue'] ?? $config['slaDays'] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        $n = (int) $value;
        $one = $n === 1;

        return $n.' '.match ($config['slaUnit'] ?? 'days') {
            'hours' => $one ? 'hora' : 'horas',
            'business_hours' => $one ? 'hora útil' : 'horas úteis',
            'business_days' => $one ? 'dia útil' : 'dias úteis',
            default => $one ? 'dia' : 'dias',
        };
    }

    /** @param list<string> $parts */
    private static function join(array $parts): string
    {
        $last = array_pop($parts);

        return $parts ? implode(', ', $parts).' e '.$last : (string) $last;
    }

    /** @param array<string,string> $groups */
    private static function lane(array $groups, ?string $lane): string
    {
        return $lane ? ($groups[$lane] ?? $lane) : 'sem grupo';
    }

    /** Etapas que mudaram de lugar (as que ficam fora da maior subsequência comum das duas ordens). */
    private static function moved(array $old, array $new): array
    {
        $common = array_values(array_intersect($old, $new));
        $seq = array_values(array_intersect($new, $old));
        $n = count($common);
        $m = count($seq);
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $dp[$i][$j] = $common[$i] === $seq[$j] ? $dp[$i + 1][$j + 1] + 1 : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }
        $keep = [];
        for ($i = 0, $j = 0; $i < $n && $j < $m;) {
            if ($common[$i] === $seq[$j]) {
                $keep[$common[$i]] = true;
                $i++;
                $j++;
            } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return array_values(array_filter($seq, fn ($k) => ! isset($keep[$k])));
    }

    private static function fieldCount(array $form): int
    {
        return count(self::fields($form['schema']));
    }

    /** @return array<string,array{label:string,hash:string}> campos do schema Form.io por chave */
    private static function fields(mixed $schema): array
    {
        $out = [];
        $walk = function (array $list) use (&$out, &$walk): void {
            foreach ($list as $c) {
                if (! is_array($c)) {
                    continue;
                }
                if (isset($c['key']) && ($c['input'] ?? false) && ! in_array($c['type'] ?? '', ['button', 'content', 'htmlelement'], true)) {
                    $copy = $c;
                    unset($copy['components'], $copy['columns']);
                    $out[(string) $c['key']] = ['label' => (string) ($c['label'] ?? $c['key']), 'hash' => md5((string) json_encode(DraftSnapshot::canon($copy)))];
                }
                $walk((array) ($c['components'] ?? []));
                foreach ((array) ($c['columns'] ?? []) as $col) {
                    $walk((array) ($col['components'] ?? []));
                }
            }
        };
        $walk((array) (is_array($schema) ? ($schema['components'] ?? []) : []));

        return $out;
    }

    /** @return list<array{label:string,before:?string,after:?string}> */
    private static function fieldChanges(mixed $old, mixed $new): array
    {
        $o = self::fields($old);
        $n = self::fields($new);
        $out = [];
        foreach (array_diff_key($n, $o) as $f) {
            $out[] = ['label' => 'Campo adicionado', 'before' => null, 'after' => $f['label']];
        }
        foreach (array_diff_key($o, $n) as $f) {
            $out[] = ['label' => 'Campo removido', 'before' => $f['label'], 'after' => null];
        }
        foreach (array_intersect_key($n, $o) as $k => $f) {
            if ($f['label'] !== $o[$k]['label']) {
                $out[] = ['label' => 'Rótulo do campo '.$k, 'before' => $o[$k]['label'], 'after' => $f['label']];
            } elseif ($f['hash'] !== $o[$k]['hash']) {
                $out[] = ['label' => 'Campo '.$f['label'], 'before' => 'anterior', 'after' => 'alterado'];
            }
        }

        return $out;
    }
}
