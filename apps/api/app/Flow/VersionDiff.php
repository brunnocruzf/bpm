<?php

namespace App\Flow;

use App\Flow\History\DraftSnapshot;
use App\Forms\FormioSchemaSanitizer;
use App\Models\BpmGroup;
use App\Models\ProcessDefinitionVersion;
use App\Notifications\NotificationTemplate;
use App\Support\ApiProblem;

/**
 * "O que muda da versão publicada para esta" (M03). Compara dois retratos (DraftSnapshot) por chave estável: etapa,
 * formulário e campo; renomear uma etapa ou um campo é alteração, nunca remover e adicionar. O texto sai em
 * linguagem de negócio (sem chaves técnicas), igual ao do histórico do rascunho.
 *
 * Selo "incompatível": mudança que não se aplicaria sozinha a uma solicitação em andamento (migração entre versões, N14):
 * etapa removida, tipo da etapa trocado e caminho que passou a levar a outro destino ou deixou de existir.
 */
final class VersionDiff
{
    private const TYPES = [
        'start' => 'Início', 'user_task' => 'Tarefa humana', 'exclusive_gateway' => 'Decisão', 'parallel_gateway' => 'Caminhos paralelos',
        'service_task' => 'Integração', 'timer' => 'Timer', 'end' => 'Fim',
    ];

    private const FIELD_TYPES = [
        'textfield' => 'Texto', 'textarea' => 'Área de texto', 'number' => 'Número', 'currency' => 'Moeda', 'checkbox' => 'Caixa de seleção',
        'selectboxes' => 'Múltipla escolha', 'select' => 'Lista', 'radio' => 'Opções', 'email' => 'E-mail', 'phoneNumber' => 'Telefone',
        'datetime' => 'Data e hora', 'time' => 'Hora', 'file' => 'Anexo', 'datagrid' => 'Tabela', 'axlookup' => 'Consulta',
        'cpf' => 'CPF', 'cnpj' => 'CNPJ', 'cep' => 'Endereço por CEP', 'person' => 'Pessoa ou grupo', 'consent' => 'Ciência',
    ];

    private const CONFIG_LABELS = [
        'assignment' => 'Regra de atribuição alterada', 'separation' => 'Regra "quem abriu não executa a etapa" alterada', 'notifyOnComplete' => 'Avisos ao concluir alterados', 'notify' => 'Quem é avisado alterado', 'actionPlan' => 'Plano de ação alterado',
        'operation' => 'Integração alterada', 'onDue' => 'O que ocorre ao vencer o prazo alterado', 'dueTargetKey' => 'O que ocorre ao vencer o prazo alterado', 'dueAnswers' => 'O que ocorre ao vencer o prazo alterado',
        'escalation' => 'Escalonamento alterado', 'reminders' => 'Lembretes alterados', 'duration' => 'Tempo de espera alterado', 'mode' => 'Tempo de espera alterado', 'dateField' => 'Tempo de espera alterado',
        'result' => 'Resultado do fim alterado', 'terminate' => 'Resultado do fim alterado',
        'allowPass' => 'Opção de passar a tarefa a um colega alterada',
        'allowReturn' => 'Opção de devolver à etapa anterior alterada',
        'simpleApproval' => 'Opção de aprovação simples alterada',
        'visibility' => 'Visibilidade da etapa alterada',
    ];

    /** Chaves de prazo e de e-mail tratadas à parte (prazo no detalhe da etapa; e-mail na seção Notificações). */
    private const SLA_KEYS = ['slaDays', 'slaValue', 'slaUnit'];

    /** @var array<string,string> */
    private array $groups = [];

    public function __construct(private readonly FormioSchemaSanitizer $sanitizer) {}

    /**
     * @return array{version:int, against:?int, summary:array{added:int,removed:int,changed:int,incompatible:int}, sections:list<array{key:string, items:list<array<string,mixed>>}>}
     */
    public function compare(ProcessDefinitionVersion $to, ?ProcessDefinitionVersion $against): array
    {
        $out = ['version' => $to->version, 'against' => $against?->version, 'summary' => ['added' => 0, 'removed' => 0, 'changed' => 0, 'incompatible' => 0],
            'sections' => [['key' => 'stages', 'items' => []], ['key' => 'forms', 'items' => []], ['key' => 'notifications', 'items' => []]]];
        if (! $against) {
            return $out;
        }
        $this->groups = BpmGroup::pluck('name', 'key')->all();
        $old = DraftSnapshot::take($against);
        $new = DraftSnapshot::take($to);

        $stages = [...$this->stageItems($old, $new), ...$this->routeItems($old, $new), ...$this->settingsItems($old, $new)];
        $forms = $this->formItems($old, $new);
        $notifications = $this->notificationItems($old, $new);
        $out['sections'] = [['key' => 'stages', 'items' => $stages], ['key' => 'forms', 'items' => $forms], ['key' => 'notifications', 'items' => $notifications]];

        foreach ([...$stages, ...$forms, ...$notifications] as $item) {
            $bucket = match ($item['kind']) {
                'added', 'field_added' => 'added',
                'removed', 'field_removed' => 'removed',
                default => 'changed',
            };
            $out['summary'][$bucket]++;
            if ($item['incompatible']) {
                $out['summary']['incompatible']++;
            }
        }

        return $out;
    }

    // ---------- etapas e caminhos ----------

    /** @return list<array<string,mixed>> */
    private function stageItems(array $old, array $new): array
    {
        $items = [];
        foreach ($this->keysOf($new, 'stage:') as $key) {
            $s = $new['stage:'.$key];
            if ($s['type'] === 'start') {
                continue;
            }
            if (! isset($old['stage:'.$key])) {
                $items[] = $this->item('added', $s['name'], $this->stageSummary($s), false, stageKey: $key);

                continue;
            }
            $o = $old['stage:'.$key];
            $parts = $this->stageChanges($o, $s);
            if ($parts) {
                $items[] = $this->item('changed', $s['name'], implode(' · ', $parts), $o['type'] !== $s['type'], stageKey: $key);
            }
        }
        foreach ($this->keysOf($old, 'stage:') as $key) {
            $s = $old['stage:'.$key];
            if ($s['type'] !== 'start' && ! isset($new['stage:'.$key])) {
                $items[] = $this->item('removed', $s['name'], $this->stageSummary($s), true, stageKey: $key);
            }
        }

        return $items;
    }

    /** @return list<string> */
    private function stageChanges(array $o, array $n): array
    {
        $parts = [];
        if ($o['name'] !== $n['name']) {
            $parts[] = 'Nome: '.$o['name'].' → '.$n['name'];
        }
        if ($o['lane'] !== $n['lane']) {
            $parts[] = 'Responsável: '.$this->lane($o['lane']).' → '.$this->lane($n['lane']);
        }
        if ($o['type'] !== $n['type']) {
            $parts[] = 'Tipo: '.(self::TYPES[$o['type']] ?? $o['type']).' → '.(self::TYPES[$n['type']] ?? $n['type']);
        }
        $sla = [$this->sla((array) $o['config']), $this->sla((array) $n['config'])];
        if ($sla[0] !== $sla[1]) {
            $parts[] = 'Prazo: '.($sla[0] ?? 'sem prazo').' → '.($sla[1] ?? 'sem prazo');
        }
        if (($o['description'] ?? null) !== ($n['description'] ?? null)) {
            $parts[] = 'Instrução alterada';
        }
        $labels = [];
        foreach ($this->changedKeys($this->effectiveConfig((array) $o['config']), $this->effectiveConfig((array) $n['config'])) as $k) {
            if (in_array($k, self::SLA_KEYS, true) || $k === 'notifyAssignee') {
                continue;
            }
            $labels[self::CONFIG_LABELS[$k] ?? 'Configuração alterada'] = true;
        }
        foreach (array_keys($labels) as $label) {
            $parts[] = $label;
        }

        return $parts;
    }

    private function stageSummary(array $s): string
    {
        $parts = [self::TYPES[$s['type']] ?? $s['type']];
        if ($s['lane']) {
            $parts[] = $this->lane($s['lane']);
        }
        if ($sla = $this->sla((array) $s['config'])) {
            $parts[] = 'prazo de '.$sla;
        }

        return implode(' · ', $parts);
    }

    /** @return list<array<string,mixed>> */
    private function routeItems(array $old, array $new): array
    {
        $items = [];
        foreach ($this->keysOf($new, 'transition:') as $id) {
            $t = $new['transition:'.$id];
            $o = $old['transition:'.$id] ?? null;
            $source = $t['source'];
            if (! $source || ! isset($old['stage:'.$source])) {
                continue; // etapa de origem nova: já aparece como etapa adicionada
            }
            if ($o === null) {
                $items[] = $this->item('route_changed', $this->routeTitle($new, $source), 'Novo caminho'.$this->routeLabel($t).' para '.$this->stageName($new, $t['target']), false, stageKey: $source);

                continue;
            }
            if ($o['target'] !== $t['target'] || ($o['label'] ?? null) !== ($t['label'] ?? null)) {
                $detail = $o['target'] !== $t['target']
                    ? ($this->routeLabel($t) !== '' ? ltrim($this->routeLabel($t)) : 'O caminho').' agora segue para '.$this->stageName($new, $t['target']).' (antes: '.$this->stageName($old, $o['target']).')'
                    : 'Caminho renomeado: '.($o['label'] ?: 'sem nome').' → '.($t['label'] ?: 'sem nome');
                $items[] = $this->item('route_changed', $this->routeTitle($new, $source), $detail, $o['target'] !== $t['target'], stageKey: $source);
            }
        }
        foreach ($this->keysOf($old, 'transition:') as $id) {
            $o = $old['transition:'.$id];
            if (isset($new['transition:'.$id]) || ! $o['source'] || ! isset($new['stage:'.$o['source']])) {
                continue; // etapa de origem removida: já aparece como etapa removida
            }
            $items[] = $this->item('route_changed', $this->routeTitle($new, $o['source']), 'Caminho'.$this->routeLabel($o).' para '.$this->stageName($old, $o['target']).' foi removido', true, stageKey: $o['source']);
        }

        return $items;
    }

    private function routeTitle(array $snap, string $source): string
    {
        $s = $snap['stage:'.$source];

        return in_array($s['type'], ['exclusive_gateway', 'parallel_gateway'], true) ? 'Decisão “'.$s['name'].'”' : 'Depois da etapa '.$s['name'];
    }

    private function routeLabel(array $t): string
    {
        return ($t['label'] ?? '') !== '' ? ' “'.$t['label'].'”' : '';
    }

    private function stageName(array $snap, ?string $key): string
    {
        return $key && isset($snap['stage:'.$key]) ? $snap['stage:'.$key]['name'] : 'outra etapa';
    }

    /** @return list<array<string,mixed>> */
    private function settingsItems(array $old, array $new): array
    {
        $a = $old['settings']['targetDurationDays'] ?? null;
        $b = $new['settings']['targetDurationDays'] ?? null;
        if ($a === $b) {
            return [];
        }
        $fmt = fn ($v) => $v === null ? 'sem meta' : $v.' dia'.((int) $v === 1 ? '' : 's');

        return [$this->item('changed', 'Meta de prazo do fluxo', $fmt($a).' → '.$fmt($b), false)];
    }

    // ---------- formulários ----------

    /** @return list<array<string,mixed>> */
    private function formItems(array $old, array $new): array
    {
        $items = [];
        foreach ($this->keysOf($new, 'form:') as $key) {
            $f = $new['form:'.$key];
            $stageKey = $f['stageKey'];
            if (! isset($old['form:'.$key])) {
                $n = count($this->fields($f['schema']));
                $items[] = $this->item('added', $f['title'], 'Formulário com '.$n.' campo'.($n === 1 ? '' : 's'), false, stageKey: $stageKey, formKey: $key);

                continue;
            }
            $o = $old['form:'.$key];
            $title = $f['title'];
            if ($o['title'] !== $title) {
                $items[] = $this->item('changed', $o['title'], 'Título do formulário: '.$o['title'].' → '.$title, false, stageKey: $stageKey, formKey: $key);
            }
            $oldFields = $this->fields($this->normalized($o['schema']));
            $newFields = $this->fields($this->normalized($f['schema']));
            foreach (array_diff_key($newFields, $oldFields) as $fld) {
                $items[] = $this->item('field_added', $title.' · '.$fld['label'], $fld['type'].($fld['required'] ? ' · obrigatório' : ''), false, stageKey: $stageKey, formKey: $key);
            }
            foreach (array_diff_key($oldFields, $newFields) as $fld) {
                $items[] = $this->item('field_removed', $title.' · '.$fld['label'], $fld['type'], false, stageKey: $stageKey, formKey: $key);
            }
            foreach (array_intersect_key($newFields, $oldFields) as $fk => $fld) {
                $was = $oldFields[$fk];
                if (! $was['required'] && $fld['required']) {
                    $items[] = $this->item('field_required', $title.' · '.$fld['label'], 'Passou a ser obrigatório', false, stageKey: $stageKey, formKey: $key);
                } elseif ($was['required'] && ! $fld['required']) {
                    $items[] = $this->item('changed', $title.' · '.$fld['label'], 'Deixou de ser obrigatório', false, stageKey: $stageKey, formKey: $key);
                }
                if ($was['hash'] !== $fld['hash'] && ($detail = $this->propertyChanges($was['props'], $fld['props']))) {
                    $items[] = $this->item('changed', $title.' · '.$fld['label'], $detail, false, stageKey: $stageKey, formKey: $key);
                }
            }
        }
        foreach ($this->keysOf($old, 'form:') as $key) {
            if (! isset($new['form:'.$key])) {
                $o = $old['form:'.$key];
                $n = count($this->fields($o['schema']));
                $items[] = $this->item('removed', $o['title'], 'Formulário com '.$n.' campo'.($n === 1 ? '' : 's'), false, stageKey: $o['stageKey'], formKey: $key);
            }
        }

        return $items;
    }

    /**
     * O schema como o saneador atual o deixaria: uma mudança só do saneador (propriedade derivada, ordem de chaves) não é
     * mudança do formulário. Se o saneador recusar o schema antigo, compara como está.
     */
    private function normalized(mixed $schema): mixed
    {
        try {
            return $this->sanitizer->sanitize((array) $schema);
        } catch (ApiProblem) {
            return $schema;
        }
    }

    /**
     * O que mudou no campo, em linguagem de negócio: uma propriedade vira frase ("Passou a ser somente leitura"); várias,
     * "Alterados: rótulo e texto de ajuda". Null quando nada mudou.
     *
     * @param  array<string,mixed>  $old
     * @param  array<string,mixed>  $new
     */
    private function propertyChanges(array $old, array $new): ?string
    {
        $differs = fn (string ...$keys) => array_filter($keys, fn ($k) => json_encode($old[$k] ?? null) !== json_encode($new[$k] ?? null)) !== [];
        $phrases = [];
        $claimed = ['key', 'id', 'input'];
        $add = function (string $noun, string $sentence, string ...$keys) use (&$phrases, &$claimed): void {
            $phrases[] = [$noun, $sentence];
            array_push($claimed, ...$keys);
        };
        if ($differs('label')) {
            $add('rótulo', 'Rótulo: '.($old['label'] ?? '').' → '.($new['label'] ?? ''), 'label');
        }
        if ($differs('type')) {
            $add('tipo', 'Tipo: '.(self::FIELD_TYPES[$old['type'] ?? ''] ?? 'Campo').' → '.(self::FIELD_TYPES[$new['type'] ?? ''] ?? 'Campo'), 'type');
        }
        if ($differs('disabled', 'readOnly')) {
            $on = ! empty($new['disabled']) || ! empty($new['readOnly']);
            $add('somente leitura', $on ? 'Passou a ser somente leitura' : 'Deixou de ser somente leitura', 'disabled', 'readOnly');
        }
        if ($differs('hidden')) {
            $add('visibilidade', ! empty($new['hidden']) ? 'Passou a ficar oculto' : 'Deixou de ficar oculto', 'hidden');
        }
        if ($differs('description', 'tooltip')) {
            $add('texto de ajuda', 'Texto de ajuda alterado', 'description', 'tooltip');
        }
        if ($differs('placeholder')) {
            $add('texto de exemplo', 'Texto de exemplo alterado', 'placeholder');
        }
        if ($differs('defaultValue')) {
            $add('valor padrão', 'Valor padrão alterado', 'defaultValue');
        }
        if ($differs('values', 'data')) {
            $add('opções', 'Opções alteradas', 'values', 'data');
        }
        if ($differs('validate')) {
            $add('regras de validação', 'Regras de validação alteradas', 'validate');
        }
        if ($differs('conditional', 'customConditional')) {
            $add('condição de exibição', 'Condição de exibição alterada', 'conditional', 'customConditional');
        }
        if ($differs('lookupSource', 'fillMap')) {
            $add('consulta', 'Consulta alterada', 'lookupSource', 'fillMap');
        }
        $rest = array_filter(array_unique([...array_keys($old), ...array_keys($new)]), fn ($k) => ! in_array($k, $claimed, true) && json_encode($old[$k] ?? null) !== json_encode($new[$k] ?? null));
        if ($rest !== []) {
            $auto = array_intersect(['properties'], $rest) !== [] && json_encode($old['properties']['tmsaAuto'] ?? null) !== json_encode($new['properties']['tmsaAuto'] ?? null);
            $phrases[] = $auto && count($rest) === 1 ? ['preenchimento automático', 'Preenchimento automático alterado'] : ['configuração', 'Configuração do campo alterada'];
        }
        if ($phrases === []) {
            return null;
        }
        if (count($phrases) === 1) {
            return $phrases[0][1];
        }
        $nouns = array_column($phrases, 0);
        $last = array_pop($nouns);

        return 'Alterados: '.implode(', ', $nouns).' e '.$last;
    }

    /** @return array<string, array{label:string,type:string,required:bool,props:array<string,mixed>,hash:string}> campos de dado por chave, na ordem do formulário */
    private function fields(mixed $schema): array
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
                    // a obrigatoriedade tem item próprio: fica fora da comparação das demais propriedades
                    unset($copy['validate']['required']);
                    if (($copy['validate'] ?? null) === []) {
                        unset($copy['validate']);
                    }
                    $out[(string) $c['key']] = [
                        'label' => (string) ($c['label'] ?? $c['key']),
                        'type' => self::FIELD_TYPES[$c['type'] ?? ''] ?? 'Campo',
                        'required' => (bool) ($c['validate']['required'] ?? false),
                        'props' => DraftSnapshot::canon($copy),
                        'hash' => md5((string) json_encode(DraftSnapshot::canon($copy))),
                    ];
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

    // ---------- notificações ----------

    /** @return list<array<string,mixed>> */
    private function notificationItems(array $old, array $new): array
    {
        $items = [];
        foreach ($this->keysOf($new, 'stage:') as $key) {
            if (! isset($old['stage:'.$key])) {
                continue;
            }
            $o = $this->effectiveNotify($old['stage:'.$key]['config']['notifyAssignee'] ?? null);
            $n = $this->effectiveNotify($new['stage:'.$key]['config']['notifyAssignee'] ?? null);
            if (json_encode(DraftSnapshot::canon($o)) === json_encode(DraftSnapshot::canon($n))) {
                continue;
            }
            $title = 'Etapa '.$new['stage:'.$key]['name'].' — e-mail de nova tarefa';
            $wasOn = $o['enabled'];
            $isOn = $n['enabled'];
            if ($wasOn !== $isOn) {
                $items[] = $this->item('text_changed', $title, $isOn ? 'O e-mail foi ligado.' : 'O e-mail foi desligado.', false, stageKey: $key);

                continue;
            }
            $subject = $o['subject'] !== $n['subject'];
            $body = $o['body'] !== $n['body'];
            $detail = match (true) {
                $subject && $body => 'Assunto e corpo mudaram.',
                $subject => 'O assunto mudou.',
                $body => 'O corpo mudou.',
                default => 'As regras de envio mudaram.',
            };
            $items[] = $this->item('text_changed', $title, $detail, false, stageKey: $key);
        }

        return $items;
    }

    // ---------- apoio ----------

    /**
     * A configuração como o sistema a entende: ausente, nulo e o padrão valem o mesmo. Sem isso, um rascunho criado depois
     * de o saneador passar a gravar `onDue: none` ou `reminders` desligado aparece como alterado em etapas que ninguém tocou.
     *
     * @param  array<string,mixed>  $config
     * @return array<string,mixed>
     */
    private function effectiveConfig(array $config): array
    {
        unset($config['notifyAssignee']);
        if (($config['onDue'] ?? null) === 'none') {
            unset($config['onDue']);
        }
        if (empty($config['reminders']['enabled'] ?? false)) {
            unset($config['reminders']);
        }
        foreach ($config as $k => $v) {
            if ($v === null || $v === []) {
                unset($config[$k]);
            }
        }

        return $config;
    }

    /**
     * E-mail de nova tarefa com os padrões do sistema aplicados (assunto e corpo ausentes = texto padrão).
     *
     * @return array{enabled:bool,subject:string,body:string,groupPolicy:string,onReassign:bool}
     */
    private function effectiveNotify(mixed $cfg): array
    {
        $cfg = is_array($cfg) ? $cfg : [];

        return [
            'enabled' => (bool) ($cfg['enabled'] ?? false),
            'subject' => (string) (($cfg['subject'] ?? null) ?: NotificationTemplate::DEFAULT_SUBJECT),
            'body' => (string) (($cfg['body'] ?? null) ?: NotificationTemplate::DEFAULT_BODY),
            'groupPolicy' => (string) ($cfg['groupPolicy'] ?? 'members'),
            'onReassign' => (bool) ($cfg['onReassign'] ?? true),
        ];
    }

    /** @return array<string,mixed> */
    private function item(string $kind, string $title, string $detail, bool $incompatible, ?string $stageKey = null, ?string $formKey = null): array
    {
        return ['kind' => $kind, 'title' => $title, 'detail' => $detail, 'incompatible' => $incompatible, 'stageKey' => $stageKey, 'formKey' => $formKey];
    }

    /** @return list<string> */
    private function keysOf(array $snap, string $prefix): array
    {
        $keys = [];
        foreach (array_keys($snap) as $k) {
            if (str_starts_with((string) $k, $prefix)) {
                $keys[] = substr((string) $k, strlen($prefix));
            }
        }

        return $keys;
    }

    /** @return list<string> */
    private function changedKeys(array $old, array $new): array
    {
        return array_values(array_filter(array_unique([...array_keys($old), ...array_keys($new)]),
            fn ($k) => json_encode($old[$k] ?? null) !== json_encode($new[$k] ?? null)));
    }

    private function lane(?string $lane): string
    {
        return $lane ? ($this->groups[$lane] ?? $lane) : 'sem grupo';
    }

    /** "5 dias úteis", "8 horas", ou null sem prazo (aceita o legado slaDays). */
    private function sla(array $config): ?string
    {
        $value = $config['slaValue'] ?? $config['slaDays'] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        $unit = $config['slaUnit'] ?? 'days';
        $n = (int) $value;
        $one = $n === 1;

        return $n.' '.match ($unit) {
            'hours' => $one ? 'hora' : 'horas',
            'business_hours' => $one ? 'hora útil' : 'horas úteis',
            'business_days' => $one ? 'dia útil' : 'dias úteis',
            default => $one ? 'dia' : 'dias',
        };
    }
}
