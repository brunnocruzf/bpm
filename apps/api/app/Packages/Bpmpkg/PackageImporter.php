<?php

namespace App\Packages\Bpmpkg;

use App\Flow\CatalogAreas;
use App\Flow\ConditionCompiler;
use App\Flow\DraftEditLocks;
use App\Flow\FlowGraph;
use App\Flow\FlowPresenter;
use App\Flow\FlowValidator;
use App\Flow\History\DraftHistory;
use App\Flow\Keys;
use App\Flow\StageCatalog;
use App\Flow\StageService;
use App\Forms\FieldCatalog;
use App\Forms\FormioSchema;
use App\Forms\FormioSchemaSanitizer;
use App\Identity\EmployeeDirectory;
use App\Models\BpmGroup;
use App\Models\FormSchemaVersion;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as Stage;
use App\Models\ProcessTransitionVersion;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Importação de pacote: a conferência (preview) não grava nada; a aplicação cria sempre um RASCUNHO (fluxo novo ou nova
 * versão de fluxo existente), nunca publica. Todo formulário passa pelo FormioSchemaSanitizer, e a configuração de cada
 * etapa pelo mesmo saneamento do editor. O que falta no destino (grupos, operações de integração) vira escolha:
 * criar grupo vazio, mapear para o que já existe ou deixar pendente (a validação do rascunho acusa até resolver).
 */
class PackageImporter
{
    /** @param array<string,mixed> $pkg */
    public function preview(array $pkg): array
    {
        $info = $pkg['manifest']['flow'];
        $catalog = ProcessCatalog::where('key', $info['key'])->first();
        $catalog?->assertExecutable('receber um pacote');
        $draft = $catalog?->draftVersion();
        $this->sanitizeForms($pkg, [], $this->missingSources($pkg));

        $groups = $this->groupRows($pkg);
        $operations = $this->operationRows($pkg);
        $pending = count($groups['missing']) + count($operations['missing']);

        return [
            'package' => [
                'fileName' => $pkg['fileName'], 'hash' => $pkg['manifest']['hash'], 'formatVersion' => (int) $pkg['manifest']['format'],
                'productVersion' => (string) ($pkg['manifest']['productVersion'] ?? ''), 'exportedAt' => $pkg['manifest']['exportedAt'] ?? null,
                'author' => (string) ($pkg['manifest']['author']['name'] ?? ''), 'integrity' => 'ok',
            ],
            'flow' => ['key' => $info['key'], 'name' => $info['name'], 'category' => (string) ($info['category'] ?? ''), 'prefix' => (string) ($info['prefix'] ?? ''), 'sourceVersion' => $info['version'] ?? null],
            'counts' => ['stages' => count($pkg['flow']['stages']), 'forms' => count($pkg['forms']), 'notifications' => count($pkg['notifications']), 'scenarios' => count($pkg['scenarios'])],
            'destination' => [
                'flowExists' => $catalog !== null,
                'flow' => $catalog ? ['key' => $catalog->key, 'name' => $catalog->name] : null,
                'hasDraft' => $draft !== null,
                'nextVersion' => $catalog && ! $draft ? (int) $catalog->versions()->max('version') + 1 : null,
                'defaultMode' => $catalog && ! $draft ? 'new_version' : 'new_flow',
                'newVersionBlockedReason' => $draft ? 'Este fluxo já tem um rascunho em edição. Publique ou descarte o rascunho, ou importe como fluxo novo, com outro código (chave).' : null,
                'suggestedKey' => $catalog ? $this->freeKey($info['key']) : $info['key'],
            ],
            'notIncluded' => PackageFormat::NOT_INCLUDED,
            'groups' => $groups,
            'operations' => $operations,
            'pendingCount' => $pending,
        ];
    }

    /**
     * @param  array<string,mixed>  $pkg
     * @param  array<string,mixed>  $resolutions  {groups: {CHAVE: {action, to?}}, operations: {operação: {action, to?}}}
     * @param  array<string,mixed>  $target  {mode: new_version|new_flow, key?, name?, prefix?, category?}
     */
    public function apply(array $pkg, array $resolutions, array $target, User $by, ?string $sessionId): array
    {
        $info = $pkg['manifest']['flow'];
        $groupMap = [];
        $createGroups = [];
        $pendingGroups = [];
        $groupRows = $this->groupRows($pkg);
        foreach ($groupRows['missing'] as $g) {
            $r = (array) ($resolutions['groups'][$g['key']] ?? []);
            match ($r['action'] ?? 'pending') {
                'create_empty' => $createGroups[$g['key']] = $g['name'],
                'map' => $groupMap[$g['key']] = $this->existingGroup($r['to'] ?? null, $g['key']),
                'pending' => $pendingGroups[] = $g,
                default => throw ApiProblem::validation(['resolutions.groups.'.$g['key'] => ['Escolha criar o grupo vazio, usar um grupo existente ou deixar pendente.']]),
            };
        }
        $opMap = [];
        $pendingOps = [];
        $opRows = $this->operationRows($pkg);
        foreach ($opRows['missing'] as $o) {
            $r = (array) ($resolutions['operations'][$o['operation']] ?? []);
            match ($r['action'] ?? 'pending') {
                'map' => $opMap[$o['operation']] = $this->existingOperation($o, $r['to'] ?? null),
                'pending' => $pendingOps[] = $o,
                default => throw ApiProblem::validation(['resolutions.operations.'.$o['operation'] => ['Escolha mapear para uma operação existente ou deixar pendente.']]),
            };
        }
        $pendingSources = array_values(array_map(fn ($o) => $o['operation'], array_filter($pendingOps, fn ($o) => $o['kind'] === 'lookup')));
        $forms = $this->sanitizeForms($pkg, $opMap, $pendingSources);

        $mode = (string) ($target['mode'] ?? '');
        $existing = ProcessCatalog::where('key', (string) ($target['key'] ?? $info['key']))->first();
        $existing?->assertExecutable('receber um pacote');
        if (! in_array($mode, ['new_version', 'new_flow'], true)) {
            throw ApiProblem::validation(['target.mode' => ['Escolha criar uma nova versão do fluxo existente ou um fluxo novo.']]);
        }
        if ($mode === 'new_version') {
            if (! $existing) {
                throw ApiProblem::validation(['target.key' => ['Não existe um fluxo com esta chave para receber uma nova versão.']]);
            }
            if ($existing->draftVersion()) {
                throw ApiProblem::conflict('Este fluxo já tem um rascunho em edição. Publique ou descarte o rascunho, ou importe como fluxo novo, com outro código (chave).', 'draft_exists');
            }
        } else {
            $newKey = (string) ($target['key'] ?? $info['key']);
            if (! preg_match('/^[a-z][a-z0-9_]{2,63}$/', $newKey)) {
                throw ApiProblem::validation(['target.key' => ['Chave inválida: use minúsculas, números e _ (3 a 64 caracteres, iniciando por letra).']]);
            }
            if ($existing) {
                throw ApiProblem::conflict("Já existe um fluxo com a chave \"$newKey\".", 'duplicate_key');
            }
        }

        $result = DB::transaction(function () use ($pkg, $info, $target, $mode, $existing, $createGroups, $groupMap, $opMap, $forms, $by) {
            $areas = app(CatalogAreas::class);
            $areas->lock();
            foreach ($createGroups as $key => $name) {
                BpmGroup::firstOrCreate(['key' => $key], ['name' => $name, 'description' => 'Criado pela importação do pacote; sem membros.']);
                AuditLogger::record('group.created', 'bpm_group', $key, ['key' => $key, 'source' => 'package_import'], null, $by, context: ['object_name' => $name]);
            }
            if ($mode === 'new_flow') {
                $catalog = ProcessCatalog::create([
                    'key' => (string) ($target['key'] ?? $info['key']),
                    'name' => mb_substr((string) ($target['name'] ?? $info['name']), 0, 90),
                    'category' => $areas->effective((string) ($target['category'] ?? ($info['category'] ?? ''))),
                    'description' => isset($info['description']) ? mb_substr((string) $info['description'], 0, 240) : null,
                    'status' => 'active',
                    'instance_prefix' => $this->prefix((string) ($target['prefix'] ?? ($info['prefix'] ?? '')), (string) $info['name']),
                    'created_by' => $by->id,
                ]);
                $number = 1;
            } else {
                $catalog = $existing;
                $number = (int) $catalog->versions()->max('version') + 1;
            }
            $version = $this->build($catalog, $number, $pkg, $groupMap, $opMap, $forms, $by);
            $scenarios = app(PackageScenarios::class)->import($catalog, $pkg['scenarios'], $by);
            AuditLogger::record('flow.package_imported', 'process_definition_version', $version->id, [
                'key' => $catalog->key, 'version' => $version->version, 'mode' => $mode, 'hash' => $pkg['manifest']['hash'], 'sourceFormat' => (int) $pkg['manifest']['format'],
                'groupsCreated' => count($createGroups), 'groupsMapped' => count($groupMap), 'operationsMapped' => count($opMap), 'scenarios' => $scenarios,
            ], null, $by, context: ['object_name' => $catalog->name]);
            app(DraftHistory::class)->note($version, $by, 'draft_created', 'Criou o rascunho v'.$version->version.' a partir do pacote “'.$pkg['fileName'].'”.');

            return [$catalog, $version, $scenarios];
        });
        [$catalog, $version, $scenarios] = $result;

        $locks = app(DraftEditLocks::class);
        if ($sessionId !== null) {
            $locks->acquire($version, $by, $sessionId);
        }
        $problems = app(FlowValidator::class)->validate(FlowGraph::load($version));

        return [
            'flow' => FlowPresenter::catalog($catalog),
            'version' => FlowPresenter::version($version),
            'mode' => $mode,
            'created' => ['groups' => count($createGroups), 'scenarios' => $scenarios],
            'pending' => [
                'groups' => array_map(fn ($g) => ['key' => $g['key'], 'name' => $g['name'], 'usedIn' => $g['usedIn']], $pendingGroups),
                'operations' => array_map(fn ($o) => ['operation' => $o['operation'], 'label' => $o['label'], 'usedIn' => $o['usedIn']], $pendingOps),
            ],
            'validation' => ['errors' => count(array_filter($problems, fn ($p) => $p['severity'] === 'error')), 'warnings' => count(array_filter($problems, fn ($p) => $p['severity'] === 'warning'))],
            'edit' => $sessionId !== null ? $locks->state($version, $by, $sessionId) : null,
        ];
    }

    // ---------- construção do rascunho ----------

    /**
     * @param  array<string,mixed>  $pkg
     * @param  array<string,string>  $groupMap
     * @param  array<string,string>  $opMap
     * @param  array<string,array<string,mixed>>  $forms  schemas já saneados por formKey
     */
    private function build(ProcessCatalog $catalog, int $number, array $pkg, array $groupMap, array $opMap, array $forms, User $by): ProcessDefinitionVersion
    {
        $settings = [];
        $days = $pkg['flow']['settings']['targetDurationDays'] ?? null;
        if (is_int($days) && $days >= 1 && $days <= 3650) {
            $settings['targetDurationDays'] = $days;
        }
        $version = ProcessDefinitionVersion::create([
            'catalog_id' => $catalog->id, 'version' => $number, 'status' => ProcessDefinitionVersion::STATUS_DRAFT,
            'settings' => $settings, 'created_by' => $by->id, 'updated_by' => $by->id,
        ]);
        $notify = [];
        foreach ($pkg['notifications'] as $n) {
            $notify[(string) ($n['stageKey'] ?? '')] = array_diff_key($n, ['stageKey' => true]);
        }
        $formByStage = [];
        foreach ($pkg['forms'] as $form) {
            $formByStage[(string) $form['stageKey']] = $form;
        }
        $stageService = app(StageService::class);
        $ids = [];
        foreach (array_values($pkg['flow']['stages']) as $position => $s) {
            [$lane, $config] = GroupRefs::remap($s['lane'] ?? null, (array) $s['config'], $groupMap);
            if (isset($notify[$s['key']])) {
                $config['notifyAssignee'] = $notify[$s['key']];
            }
            if (isset($config['operation']) && is_string($config['operation']) && isset($opMap[$config['operation']])) {
                $config['operation'] = $opMap[$config['operation']];
            }
            $element = preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,100}$/', (string) ($s['elementId'] ?? '')) ? (string) $s['elementId'] : (string) $s['key'];
            $stage = Stage::create([
                'definition_version_id' => $version->id, 'stage_key' => $s['key'], 'element_id' => $element, 'name' => mb_substr((string) $s['name'], 0, 200),
                'stage_type' => $s['type'], 'lane' => is_string($lane) && preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $lane) ? $lane : null, 'position' => $position,
                'description' => isset($s['description']) ? mb_substr((string) $s['description'], 0, 2000) : null,
                'config' => $this->stageConfig($stageService, $s, $config),
            ]);
            $ids[$s['key']] = $stage->id;
            if ($s['type'] === Stage::USER_TASK) {
                $form = $formByStage[$s['key']] ?? null;
                $schema = $form ? $forms[$form['formKey']] : FormSchemaVersion::emptySchema();
                $created = FormSchemaVersion::create([
                    'definition_version_id' => $version->id, 'stage_version_id' => $stage->id,
                    'form_key' => $form ? (string) $form['formKey'] : Keys::formKeyFor($s['key']),
                    'title' => mb_substr($form ? (string) $form['title'] : 'Formulário da '.$s['name'], 0, 200),
                    'schema' => $schema, 'hash' => FormioSchema::hash($schema), 'status' => 'draft',
                ]);
                $stage->update(['form_schema_version_id' => $created->id]);
            }
        }
        foreach (array_values($pkg['flow']['transitions']) as $i => $t) {
            try {
                $condition = ConditionCompiler::normalize($t['condition'] ?? null);
            } catch (InvalidArgumentException) {
                throw PackageFormat::malformed('condição de um caminho');
            }
            ProcessTransitionVersion::create([
                'definition_version_id' => $version->id,
                'element_id' => preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,120}$/', (string) ($t['elementId'] ?? '')) ? (string) $t['elementId'] : 'flow_'.$t['source'].'__'.$t['target'],
                'source_stage_id' => $ids[$t['source']], 'target_stage_id' => $ids[$t['target']], 'condition' => $condition,
                'is_default' => (bool) ($t['isDefault'] ?? false), 'label' => isset($t['label']) ? mb_substr((string) $t['label'], 0, 120) : null, 'position' => $i,
            ]);
        }

        return $version;
    }

    /**
     * Configuração da etapa pelo mesmo saneamento do editor; recusa nomeia a etapa.
     *
     * @param  array<string,mixed>  $s
     * @param  array<string,mixed>  $config
     * @return array<string,mixed>
     */
    private function stageConfig(StageService $service, array $s, array $config): array
    {
        try {
            return $service->sanitizeConfig((string) $s['type'], $config);
        } catch (ApiProblem $e) {
            $why = implode(' ', array_map(fn ($m) => implode(' ', (array) $m), $e->errors));
            throw new ApiProblem(422, 'Pacote recusado', 'A configuração da etapa “'.$s['name'].'” do pacote não passou na validação: '.($why ?: $e->getMessage()), 'package_stage_invalid');
        }
    }

    /**
     * Passa cada formulário do pacote pelo FormioSchemaSanitizer. Consulta mapeada troca a fonte antes; consulta pendente
     * é saneada com uma fonte provisória e volta à original depois (a validação do rascunho acusa até resolver).
     *
     * @param  array<string,mixed>  $pkg
     * @param  array<string,string>  $opMap
     * @param  list<string>  $pendingSources
     * @return array<string,array<string,mixed>>
     */
    private function sanitizeForms(array $pkg, array $opMap, array $pendingSources): array
    {
        $sanitizer = app(FormioSchemaSanitizer::class);
        $placeholder = array_key_first(FieldCatalog::lookupSources());
        $out = [];
        foreach ($pkg['forms'] as $key => $form) {
            $restore = [];
            $schema = $form['schema'];
            $schema['components'] = $this->swapSources((array) ($schema['components'] ?? []), $opMap, $pendingSources, (string) $placeholder, $restore);
            try {
                $clean = $sanitizer->sanitize($schema);
            } catch (ApiProblem $e) {
                $why = implode(' ', array_map(fn ($m) => implode(' ', (array) $m), $e->errors));
                throw new ApiProblem(422, 'Pacote recusado', 'O formulário “'.$form['title'].'” do pacote não passou na validação: '.($why ?: $e->getMessage()), 'package_form_invalid');
            }
            $clean['components'] = $this->restoreSources((array) ($clean['components'] ?? []), $restore);
            $out[$key] = $clean;
        }

        return $out;
    }

    /**
     * @param  list<array<string,mixed>>  $components
     * @param  array<string,string>  $opMap
     * @param  list<string>  $pending
     * @param  array<string,array{lookupSource:string,fillMap:mixed}>  $restore
     * @return list<array<string,mixed>>
     */
    private function swapSources(array $components, array $opMap, array $pending, string $placeholder, array &$restore): array
    {
        foreach ($components as $i => $c) {
            if (($c['type'] ?? '') === 'axlookup' && is_string($c['lookupSource'] ?? null)) {
                if (isset($opMap[$c['lookupSource']])) {
                    $components[$i]['lookupSource'] = $opMap[$c['lookupSource']];
                } elseif (in_array($c['lookupSource'], $pending, true)) {
                    $restore[(string) ($c['key'] ?? '')] = ['lookupSource' => $c['lookupSource'], 'fillMap' => $c['fillMap'] ?? []];
                    $components[$i]['lookupSource'] = $placeholder;
                    $components[$i]['fillMap'] = [];
                }
            }
            if (isset($c['components']) && is_array($c['components'])) {
                $components[$i]['components'] = $this->swapSources($c['components'], $opMap, $pending, $placeholder, $restore);
            }
            if (isset($c['columns']) && is_array($c['columns'])) {
                foreach ($c['columns'] as $j => $col) {
                    $components[$i]['columns'][$j]['components'] = $this->swapSources((array) ($col['components'] ?? []), $opMap, $pending, $placeholder, $restore);
                }
            }
        }

        return $components;
    }

    /**
     * @param  list<array<string,mixed>>  $components
     * @param  array<string,array{lookupSource:string,fillMap:mixed}>  $restore
     * @return list<array<string,mixed>>
     */
    private function restoreSources(array $components, array $restore): array
    {
        foreach ($components as $i => $c) {
            if (($c['type'] ?? '') === 'axlookup' && isset($restore[(string) ($c['key'] ?? '')])) {
                $components[$i]['lookupSource'] = $restore[$c['key']]['lookupSource'];
                $components[$i]['fillMap'] = $restore[$c['key']]['fillMap'];
            }
            if (isset($c['components']) && is_array($c['components'])) {
                $components[$i]['components'] = $this->restoreSources($c['components'], $restore);
            }
            if (isset($c['columns']) && is_array($c['columns'])) {
                foreach ($c['columns'] as $j => $col) {
                    $components[$i]['columns'][$j]['components'] = $this->restoreSources((array) ($col['components'] ?? []), $restore);
                }
            }
        }

        return $components;
    }

    // ---------- o que falta no destino ----------

    /**
     * @param  array<string,mixed>  $pkg
     * @return array{missing:list<array<string,mixed>>, present:list<array<string,mixed>>}
     */
    private function groupRows(array $pkg): array
    {
        $names = [];
        foreach ($pkg['groups'] as $g) {
            $names[$g['key']] = $g['name'];
        }
        $used = [];
        foreach ($pkg['flow']['stages'] as $s) {
            foreach (GroupRefs::collect($s['lane'] ?? null, (array) $s['config']) as $g) {
                $used[$g] = ($used[$g] ?? 0) + 1;
            }
        }
        $existing = BpmGroup::whereIn('key', array_keys($used))->pluck('name', 'key');
        $missing = [];
        $present = [];
        foreach ($used as $key => $count) {
            $row = ['key' => $key, 'name' => $names[$key] ?? $key, 'usedIn' => $count];
            if (isset($existing[$key])) {
                $present[] = $row + ['existingName' => $existing[$key]];
            } else {
                $missing[] = $row + ['options' => ['create_empty', 'map', 'pending'], 'default' => 'create_empty'];
            }
        }

        return ['missing' => $missing, 'present' => $present];
    }

    /**
     * @param  array<string,mixed>  $pkg
     * @return array{missing:list<array<string,mixed>>, present:list<array<string,mixed>>}
     */
    private function operationRows(array $pkg): array
    {
        $used = [];
        $kinds = [];
        foreach ($pkg['flow']['stages'] as $s) {
            if (is_string($s['config']['operation'] ?? null)) {
                $used[$s['config']['operation']] = ($used[$s['config']['operation']] ?? 0) + 1;
                $kinds[$s['config']['operation']] = 'task';
            }
        }
        foreach ($pkg['forms'] as $form) {
            foreach (PackageExporter::lookupSources((array) $form['schema']) as $source) {
                $used[$source] = ($used[$source] ?? 0) + 1;
                $kinds[$source] ??= 'lookup';
            }
        }
        $declared = [];
        foreach ($pkg['integrations'] as $o) {
            if (is_string($o['operation'] ?? null)) {
                $declared[$o['operation']] = $o;
            }
        }
        $missing = [];
        $present = [];
        foreach ($used as $op => $count) {
            $d = $declared[$op] ?? null;
            $kind = $kinds[$op];
            $expects = ['inputs' => array_values(array_map('strval', (array) ($d['inputs'] ?? []))), 'outputs' => array_values(array_map('strval', (array) ($d['outputs'] ?? [])))];
            $row = ['operation' => $op, 'label' => (string) ($d['label'] ?? $op), 'kind' => $kind, 'usedIn' => $count, 'expects' => $expects];
            $found = $this->operations($kind)[$op] ?? null;
            if ($found) {
                $present[] = $row + ['existingLabel' => $found['label'], 'matches' => $this->matches($expects, $found)];
            } else {
                $candidates = [];
                foreach ($this->operations($kind) as $key => $def) {
                    $candidates[] = ['operation' => $key, 'label' => $def['label'], 'matches' => $this->matches($expects, $def)];
                }
                usort($candidates, fn ($a, $b) => [$b['matches'], $a['label']] <=> [$a['matches'], $b['label']]);
                $missing[] = $row + ['candidates' => $candidates, 'options' => ['map', 'pending'], 'default' => 'pending'];
            }
        }

        return ['missing' => $missing, 'present' => $present];
    }

    /**
     * Operações que existem no destino, por tipo: consulta de formulário ou etapa automática.
     *
     * @return array<string,array{label:string,inputs:list<string>,outputs:list<string>}>
     */
    private function operations(string $kind): array
    {
        $out = [];
        if ($kind === 'lookup') {
            foreach (FieldCatalog::lookupSources() as $key => $def) {
                if ($key !== EmployeeDirectory::SOURCE) {
                    $out[$key] = ['label' => $def['label'], 'inputs' => ['value'], 'outputs' => array_keys($def['fields'])];
                }
            }
        } else {
            foreach (StageCatalog::serviceOperations() as $key => $def) {
                $out[$key] = ['label' => $def['label'], 'inputs' => $def['inputs'], 'outputs' => $def['outputs']];
            }
        }

        return $out;
    }

    /**
     * Bate com o contrato: o destino oferece pelo menos as entradas e saídas que o pacote espera.
     *
     * @param  array{inputs:list<string>,outputs:list<string>}  $expects
     * @param  array{inputs:list<string>,outputs:list<string>}  $def
     */
    private function matches(array $expects, array $def): bool
    {
        return array_diff($expects['inputs'], $def['inputs']) === [] && array_diff($expects['outputs'], $def['outputs']) === [];
    }

    /** @return list<string> */
    private function missingSources(array $pkg): array
    {
        return array_values(array_map(fn ($o) => $o['operation'], array_filter($this->operationRows($pkg)['missing'], fn ($o) => $o['kind'] === 'lookup')));
    }

    private function existingGroup(mixed $to, string $key): string
    {
        if (! is_string($to) || ! BpmGroup::where('key', $to)->exists()) {
            throw ApiProblem::validation(['resolutions.groups.'.$key => ['Escolha um grupo que exista neste ambiente.']]);
        }

        return $to;
    }

    /** @param array<string,mixed> $op */
    private function existingOperation(array $op, mixed $to): string
    {
        if (! is_string($to) || ! isset($this->operations($op['kind'])[$to])) {
            throw ApiProblem::validation(['resolutions.operations.'.$op['operation'] => ['Escolha uma operação que exista neste ambiente.']]);
        }

        return $to;
    }

    private function freeKey(string $base): string
    {
        $base = substr($base, 0, 58);
        $i = 2;
        while (ProcessCatalog::where('key', "{$base}_$i")->exists()) {
            $i++;
        }

        return "{$base}_$i";
    }

    private function prefix(string $given, string $name): string
    {
        $given = strtoupper($given);

        return preg_match('/^[A-Z]{2,6}$/', $given) ? $given : Keys::instancePrefix($name);
    }
}
