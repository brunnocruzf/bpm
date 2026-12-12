<?php

namespace App\Ai\Eval;

use App\Ai\AiFieldSpec;
use App\CallFlow\CallFlowConfig;
use App\Flow\AssignmentRule;
use App\Flow\Keys;
use App\Forms\FormioBuilder;
use App\Identity\EmployeeDirectory;
use App\Models\BpmGroup;
use App\Models\DecisionTable;
use App\Models\DecisionTableVersion;
use App\Models\FormSchemaVersion;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as Stage;
use App\Models\ProcessTransitionVersion;
use App\Models\User;
use App\Notifications\NotificationTemplate;

/**
 * Monta, a partir da definição de um caso de avaliação (formato de AiContextBuilder::build), um fluxo real em rascunho.
 * Só para o `bpm:ai-eval`: roda dentro de uma transação que o chamador desfaz, então nada fica no banco. Os grupos do caso
 * têm chaves sintéticas (prefixo `ev_`); se já existir um grupo com a mesma chave, ele é reaproveitado sem alteração.
 */
final class AiEvalFlowBuilder
{
    /** @param array<string,mixed> $draft */
    public function build(array $draft, User $user, string $caseId): ProcessDefinitionVersion
    {
        foreach ($draft['groups'] ?? [] as $g) {
            BpmGroup::firstOrCreate(['key' => $g['key']], ['name' => $g['name']]);
        }
        foreach ($draft['decisionTables'] ?? [] as $dt) {
            $id = strtolower((string) ($dt['id'] ?? ''));
            if ($id === '' || DecisionTable::find($id) !== null) {
                continue;
            }
            $results = array_values(array_map('strval', (array) ($dt['results'] ?? [])));
            $rows = [];
            foreach (array_slice($results, 0, max(0, count($results) - 1)) as $idx => $res) {
                $rows[] = ['id' => 'row_'.($idx + 1), 'conditions' => [], 'result' => $res];
            }
            $defaultResult = $results !== [] ? (string) end($results) : '';
            $name = (string) ($dt['name'] ?? 'Regra '.$caseId);
            if (DecisionTable::whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
                $name = mb_substr($name, 0, 105).' ('.substr(md5($id), 0, 6).')';
            }
            $table = DecisionTable::unguarded(fn () => DecisionTable::create([
                'id' => $id,
                'name' => $name,
                'published_version' => 1,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]));
            DecisionTableVersion::create([
                'decision_table_id' => $table->id,
                'version' => 1,
                'name' => (string) ($dt['name'] ?? $name),
                'inputs' => array_values((array) ($dt['inputs'] ?? [])),
                'output' => ['key' => 'resultado', 'label' => 'Resultado', 'type' => 'string'],
                'rows' => $rows,
                'default_row' => ['result' => $defaultResult],
                'published_by' => $user->id,
                'published_by_name' => $user->name,
                'published_at' => now('UTC'),
            ]);
        }
        $refsByStage = [];
        foreach ($draft['userRefs'] ?? [] as $ref) {
            if (($ref['userRef'] ?? true) !== true || empty($ref['key'])) {
                continue;
            }
            foreach ((array) ($ref['stages'] ?? []) as $stKey) {
                $refsByStage[(string) $stKey][] = (string) $ref['key'];
            }
        }
        foreach ((array) ($draft['callableFlows'] ?? []) as $flow) {
            $this->callable((array) $flow, $user);
        }
        $catalog = ProcessCatalog::create([
            'key' => 'ev_'.substr(md5($caseId.microtime()), 0, 12), 'name' => (string) ($draft['flow']['name'] ?? 'Fluxo de avaliação'), 'category' => 'Outros',
            'status' => 'active', 'instance_prefix' => 'EV', 'created_by' => $user->id,
        ]);
        $version = ProcessDefinitionVersion::create([
            'catalog_id' => $catalog->id, 'version' => 1, 'status' => ProcessDefinitionVersion::STATUS_DRAFT, 'settings' => [], 'created_by' => $user->id, 'updated_by' => $user->id,
        ]);
        $this->populate($version, $draft, $refsByStage);

        return $version;
    }

    /**
     * Fluxo que o caso chama como subprocesso (B14): catálogo ativo com a versão publicada e "implantada" (id sintético do motor), o
     * formulário de abertura com as entradas do caso e uma segunda tarefa com as saídas que não são entrada. Uma chave que já existe
     * é reaproveitada sem alteração (a dos casos começa por `ev_`).
     *
     * @param  array<string,mixed>  $flow  item de `callableFlows` (formato do contexto)
     */
    private function callable(array $flow, User $user): void
    {
        $key = (string) ($flow['key'] ?? '');
        if ($key === '' || ProcessCatalog::where('key', $key)->exists()) {
            return;
        }
        $catalog = ProcessCatalog::create(['key' => $key, 'name' => (string) ($flow['name'] ?? $key), 'category' => 'Outros', 'status' => 'active', 'instance_prefix' => 'EV', 'created_by' => $user->id]);
        $version = ProcessDefinitionVersion::create([
            'catalog_id' => $catalog->id, 'version' => (int) ($flow['version'] ?? 1), 'status' => ProcessDefinitionVersion::STATUS_PUBLISHED, 'settings' => [],
            'engine_definition_id' => 'ev-'.$key, 'created_by' => $user->id, 'updated_by' => $user->id,
        ]);
        $catalog->update(['current_published_version_id' => $version->id]);
        $field = fn (array $f, bool $required) => ['key' => (string) $f['key'], 'label' => (string) ($f['label'] ?? $f['key']), 'type' => 'textfield', 'required' => $required];
        $inputs = array_values((array) ($flow['inputs'] ?? []));
        $inputKeys = array_column($inputs, 'key');
        $outputs = array_values(array_filter((array) ($flow['outputs'] ?? []), fn ($o) => ! in_array($o['key'] ?? null, $inputKeys, true)));
        $this->populate($version, [
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => Stage::START, 'group' => null, 'fields' => []],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => Stage::USER_TASK, 'group' => null, 'fields' => array_map(fn ($f) => $field($f, (bool) ($f['required'] ?? false)), $inputs)],
                ['key' => 'tratamento', 'name' => 'Tratamento', 'type' => Stage::USER_TASK, 'group' => null, 'fields' => array_map(fn ($f) => $field($f, false), $outputs)],
                ['key' => 'fim', 'name' => 'Fim', 'type' => Stage::END, 'group' => null, 'fields' => []],
            ],
            'routes' => [['from' => 'inicio', 'to' => 'abertura'], ['from' => 'abertura', 'to' => 'tratamento'], ['from' => 'tratamento', 'to' => 'fim']],
        ], []);
    }

    /**
     * Etapas, formulários e rotas de uma versão a partir da definição do caso.
     *
     * @param  array<string,mixed>  $draft
     * @param  array<string,list<string>>  $refsByStage  referências de usuário (consulta de colaborador) por etapa
     */
    private function populate(ProcessDefinitionVersion $version, array $draft, array $refsByStage): void
    {
        $byKey = [];
        foreach (array_values($draft['stages'] ?? []) as $i => $s) {
            $config = $s['type'] === Stage::END ? ['result' => 'concluido'] : [];
            $assignment = is_array($s['assignment'] ?? null) ? $s['assignment'] : ['mode' => (string) ($s['assignment'] ?? 'group')];
            $mode = (string) ($assignment['mode'] ?? 'group');
            if ($mode !== 'group' && ($normalized = AssignmentRule::normalize($assignment)) !== null) {
                $config['assignment'] = $normalized;
            }
            $config = [...$config, ...$this->config($s)];
            $stage = Stage::create([
                'definition_version_id' => $version->id, 'stage_key' => $s['key'], 'element_id' => $s['key'], 'name' => $s['name'], 'stage_type' => $s['type'],
                'lane' => $mode === 'group' ? ($s['group'] ?? null) : null, 'position' => $i, 'description' => ($s['description'] ?? '') ?: null, 'config' => $config,
            ]);
            $byKey[$s['key']] = $stage;
            if ($s['type'] === Stage::USER_TASK) {
                $definitions = array_values((array) ($s['fields'] ?? []));
                $components = array_map(fn ($f) => $this->component($f), array_values(array_filter($definitions, fn ($f) => empty($f['parent']))));
                foreach (array_filter($definitions, fn ($f) => ! empty($f['parent'])) as $column) {
                    // coluna de um repetidor (B07)
                    foreach ($components as $i => $component) {
                        if (($component['key'] ?? null) === $column['parent'] && ($component['type'] ?? '') === 'datagrid') {
                            $components[$i]['components'][] = $this->component($column);
                        }
                    }
                }
                $mappedRefs = [];
                foreach ($components as $c) {
                    if (($c['type'] ?? '') === 'axlookup') {
                        foreach ((array) ($c['fillMap'] ?? []) as $m) {
                            if (! empty($m['to'])) {
                                $mappedRefs[(string) $m['to']] = true;
                            }
                        }
                    }
                }
                foreach ($refsByStage[$s['key']] ?? [] as $refKey) {
                    if (! isset($mappedRefs[$refKey])) {
                        $components[] = FormioBuilder::lookup('lookup_'.$refKey, 'Colaborador ('.$refKey.')', EmployeeDirectory::SOURCE, ['userId' => $refKey]);
                    }
                }
                $form = FormSchemaVersion::create([
                    'definition_version_id' => $version->id, 'stage_version_id' => $stage->id, 'form_key' => Keys::formKeyFor($s['key']), 'title' => 'Formulário de '.$s['name'],
                    'schema' => ['display' => 'form', 'components' => $components], 'status' => 'draft',
                ]);
                $stage->update(['form_schema_version_id' => $form->id]);
            }
        }
        $position = [];
        foreach ($draft['routes'] ?? [] as $r) {
            ProcessTransitionVersion::create([
                'definition_version_id' => $version->id, 'element_id' => 'flow_'.$r['from'].'_'.$r['to'], 'source_stage_id' => $byKey[$r['from']]->id, 'target_stage_id' => $byKey[$r['to']]->id,
                'label' => $r['label'] ?? null, 'condition' => $r['condition'] ?? null, 'is_default' => (bool) ($r['default'] ?? false), 'position' => $position[$r['from']] = ($position[$r['from']] ?? -1) + 1,
            ]);
        }
    }

    /**
     * Configuração da etapa a partir do bloco `config` do caso (o mesmo que o agente enxerga): prazo, lembrete, integração e espera;
     * B14: e-mail ao responsável (com o texto padrão), devolução, aprovação simples, aprovação por várias pessoas e fluxo chamado.
     *
     * @param  array<string,mixed>  $s
     * @return array<string,mixed>
     */
    private function config(array $s): array
    {
        $c = (array) ($s['config'] ?? []);
        $config = [];
        if (! empty($c['sla'])) {
            $config['slaValue'] = $c['sla']['value'];
            $config['slaUnit'] = $c['sla']['unit'];
        }
        if (! empty($c['reminders'])) {
            $config['reminders'] = ['enabled' => (bool) $c['reminders']['enabled'], 'before' => ['mode' => 'percent', 'value' => $c['reminders']['beforePercent'] ?? 80], 'overdue' => true];
        }
        if (! empty($c['operation'])) {
            $config['operation'] = $c['operation'];
        }
        foreach (['onDue', 'dueTargetKey'] as $key) {
            if (! empty($c[$key])) {
                $config[$key] = $c[$key]; // só para os casos de avaliação: ação ao vencer o prazo e a etapa de destino dela
            }
        }
        if (is_array($c['notify'] ?? null)) {
            $config['notifyAssignee'] = ['enabled' => (bool) ($c['notify']['enabled'] ?? false), 'groupPolicy' => (string) ($c['notify']['groupPolicy'] ?? 'members'), 'onReassign' => true,
                'subject' => NotificationTemplate::DEFAULT_SUBJECT, 'body' => NotificationTemplate::DEFAULT_BODY];
        }
        foreach (['allowReturn', 'simpleApproval'] as $key) {
            if (($c[$key] ?? null) === true) {
                $config[$key] = true;
            }
        }
        if (is_array($c['multiApproval'] ?? null)) {
            $config['multiApproval'] = $c['multiApproval'];
        }
        if (is_array($c['callFlow'] ?? null)) {
            $config['callFlow'] = $c['callFlow'] + CallFlowConfig::defaults();
        }
        if (! empty($c['timer'])) {
            $config = $c['timer']; // a config de uma espera só tem o modo e a duração (ou o campo de data)
        }

        return $config;
    }

    /**
     * @param  array<string,mixed>  $f
     * @return array<string,mixed>
     */
    private function component(array $f): array
    {
        $o = ['required' => (bool) ($f['required'] ?? false)];
        $c = in_array($f['type'], AiFieldSpec::TYPES, true) ? AiFieldSpec::component($f + (array) ($f['validate'] ?? [])) : match ($f['type']) {
            'textarea' => FormioBuilder::textarea($f['key'], $f['label'], $o),
            'number' => FormioBuilder::number($f['key'], $f['label'], $o),
            'checkbox' => FormioBuilder::checkbox($f['key'], $f['label'], $o),
            'datetime' => FormioBuilder::date($f['key'], $f['label'], $o),
            'email' => ['type' => 'email', 'key' => $f['key'], 'label' => $f['label'], 'input' => true, 'tableView' => true, 'validate' => ['required' => $o['required']]],
            'person' => ['type' => 'person', 'key' => $f['key'], 'label' => $f['label'], 'input' => true, 'tableView' => true, 'validate' => ['required' => $o['required']]],
            'cpf' => ['type' => 'cpf', 'key' => $f['key'], 'label' => $f['label'], 'input' => true, 'tableView' => true, 'validate' => ['required' => $o['required']]],
            'phoneNumber' => ['type' => 'phoneNumber', 'key' => $f['key'], 'label' => $f['label'], 'input' => true, 'tableView' => true, 'validate' => ['required' => $o['required']]],
            'datagrid' => FormioBuilder::datagrid($f['key'], $f['label'], [], $o),
            'axlookup' => FormioBuilder::lookup($f['key'], $f['label'], (string) ($f['lookupSource'] ?? EmployeeDirectory::SOURCE), (array) ($f['fill'] ?? ['userId' => $f['key'].'_id']), $o),
            default => FormioBuilder::text($f['key'], $f['label'], $o),
        };
        foreach (['description', 'placeholder'] as $prop) {
            if (($f[$prop] ?? '') !== '') {
                $c[$prop] = $f[$prop];
            }
        }
        if (! empty($f['sensitive'])) {
            $c['properties'] = [...(array) ($c['properties'] ?? []), 'tmsaSensitive' => 'true'];
        }

        return $c;
    }
}
