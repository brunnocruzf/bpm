<?php

namespace App\Decision;

use App\Models\DecisionTable;
use App\Models\DecisionTableVersion;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Tenancy\TenantDB;
use Illuminate\Support\Facades\DB;

/** Regras de decisão editáveis (N13): rascunho, publicação por versão, teste, diff e "usada em". */
class DecisionTableService
{
    /** @return list<array<string,mixed>> */
    public function list(): array
    {
        $usage = $this->usageCounts();

        return DecisionTable::orderBy('name')->get()->map(function (DecisionTable $t) use ($usage) {
            $def = $this->working($t);

            return [
                'id' => $t->id, 'name' => $this->workingName($t), 'description' => $this->workingDescription($t),
                'columnsSummary' => $this->columnsSummary($def),
                'publishedVersion' => $t->published_version, 'draftVersion' => $t->draft_version, 'hasDraft' => $t->draft !== null,
                'usedInFlowsCount' => $usage[$t->id] ?? 0, 'updatedAt' => $t->updated_at?->toIso8601String(),
            ];
        })->all();
    }

    /** @return array<string,mixed> */
    public function present(DecisionTable $t): array
    {
        $def = $this->working($t);
        $published = $t->publishedVersion();
        $usedIn = $this->usedIn($t->id);

        return [
            'id' => $t->id, 'name' => $this->workingName($t), 'description' => $this->workingDescription($t),
            'inputs' => $def['inputs'], 'output' => $def['output'], 'rows' => $def['rows'], 'defaultRow' => $def['defaultRow'],
            'results' => $this->results($def),
            'publishedVersion' => $t->published_version, 'draftVersion' => $t->draft_version, 'hasDraft' => $t->draft !== null,
            'usedInFlowsCount' => count(array_unique(array_column($usedIn, 'flowKey'))), 'updatedAt' => $t->updated_at?->toIso8601String(),
            'usedIn' => $usedIn,
            'versions' => $t->versions()->pluck('version')->all(),
            'published' => $published ? $this->presentVersion($published) : null,
            'draft' => $t->draft ? [
                'version' => $t->draft_version, 'name' => (string) ($t->draft['name'] ?? $t->name), 'description' => $t->draft['description'] ?? null,
                'inputs' => $t->draft['inputs'], 'output' => $t->draft['output'], 'rows' => $t->draft['rows'], 'defaultRow' => $t->draft['defaultRow'],
                'results' => $this->results($t->draft), 'updatedAt' => $t->updated_at?->toIso8601String(),
            ] : null,
        ];
    }

    /** @return array<string,mixed> */
    public function presentVersion(DecisionTableVersion $v): array
    {
        return [
            'version' => $v->version, 'name' => $v->name, 'description' => $v->description,
            'inputs' => $v->inputs, 'output' => $v->output, 'rows' => $v->rows, 'defaultRow' => $v->default_row,
            'results' => $this->results($v->definition()),
            'publishedAt' => $v->published_at->toIso8601String(), 'publishedBy' => ['name' => $v->published_by_name ?? 'Sistema'],
        ];
    }

    /** @param array<string,mixed> $payload */
    public function create(array $payload, User $user): DecisionTable
    {
        $name = $this->name($payload['name'] ?? null);
        $description = $this->description($payload['description'] ?? null);
        $def = DecisionDefinition::sanitize($payload + ['inputs' => [], 'output' => ['key' => 'resultado', 'label' => 'Resultado'], 'rows' => [], 'defaultRow' => ['result' => '']]);

        return DB::transaction(function () use ($name, $description, $def, $user) {
            $this->assertNameFree($name, null);
            $table = DecisionTable::create([
                'name' => $name, 'description' => $description, 'draft_version' => 1, 'draft' => $def + ['name' => $name, 'description' => $description],
                'created_by' => $user->id, 'updated_by' => $user->id,
            ]);
            AuditLogger::record('decision_table.created', 'decision_table', $table->id, ['name' => $name], context: ['object_name' => $name]);

            return $table;
        });
    }

    /** @param array<string,mixed> $payload */
    public function saveDraft(DecisionTable $table, array $payload, User $user): DecisionTable
    {
        $name = $this->name($payload['name'] ?? $this->workingName($table));
        $description = array_key_exists('description', $payload) ? $this->description($payload['description']) : $this->workingDescription($table);
        $def = DecisionDefinition::sanitize($payload + $this->working($table));

        return DB::transaction(function () use ($table, $name, $description, $def, $user) {
            $locked = DecisionTable::whereKey($table->id)->lockForUpdate()->firstOrFail();
            $this->assertNameFree($name, $locked->id);
            $before = $this->working($locked);
            $locked->update([
                'draft' => $def + ['name' => $name, 'description' => $description],
                'draft_version' => $locked->draft_version ?? (($locked->published_version ?? 0) + 1),
                'lock_version' => $locked->lock_version + 1, 'updated_by' => $user->id,
            ]);
            AuditLogger::record('decision_table.draft_saved', 'decision_table', $locked->id, ['name' => $name, 'rows' => count($def['rows']), 'inputs' => count($def['inputs'])], context: ['object_name' => $name],
                diff: $before === $def ? null : ['rows' => ['from' => count($before['rows']), 'to' => count($def['rows'])]]);

            return $locked->fresh();
        });
    }

    public function discardDraft(DecisionTable $table, User $user): DecisionTable
    {
        if ($table->published_version === null) {
            throw ApiProblem::conflict('Esta regra ainda não tem versão publicada; não há o que restaurar. Edite o rascunho ou publique.', 'no_published_version');
        }
        if ($table->draft === null) {
            return $table;
        }
        $table->update(['draft' => null, 'draft_version' => null, 'lock_version' => $table->lock_version + 1, 'updated_by' => $user->id]);
        AuditLogger::record('decision_table.draft_discarded', 'decision_table', $table->id, ['name' => $table->name], context: ['object_name' => $table->name]);

        return $table->fresh();
    }

    /**
     * Apaga a regra (B15): só quem nunca foi publicada e não é usada em nenhum fluxo — inclusive em
     * rascunho. Sem isso, a regra criada pelo agente e nunca publicada ficaria órfã, porque o
     * `discardDraft` exige versão publicada. A auditoria guarda só o nome, sem o conteúdo das linhas.
     */
    public function deleteUnused(DecisionTable $table): void
    {
        DB::transaction(function () use ($table) {
            $locked = DecisionTable::whereKey($table->id)->lockForUpdate()->firstOrFail();
            if ($locked->published_version !== null || $this->usedIn($locked->id) !== []) {
                throw ApiProblem::conflict('Esta regra já foi publicada ou está em uso e não pode ser apagada.', 'decision_table_not_deletable');
            }
            $name = $this->workingName($locked);
            $locked->delete();
            AuditLogger::record('decision_table.deleted', 'decision_table', $locked->id, ['name' => $name], context: ['object_name' => $name]);
        });
    }

    /**
     * Testa a regra: a versão publicada ou o rascunho.
     *
     * @param  array<string,mixed>  $inputs
     * @return array<string,mixed>
     */
    public function test(DecisionTable $table, array $inputs, bool $useDraft): array
    {
        $def = $useDraft && $table->draft ? $table->draft : ($table->publishedVersion()?->definition() ?? ($table->draft ?: null));
        if ($def === null) {
            throw ApiProblem::conflict('Esta regra ainda não tem linhas para testar.', 'nothing_to_test');
        }
        $errors = [];
        foreach ($def['inputs'] as $in) {
            $value = $inputs[$in['key']] ?? null;
            if ($value === null || $value === '') {
                continue; // vazio é permitido: nenhuma condição casa com valor vazio
            }
            $probe = $this->probe($in, $value);
            if ($probe !== null) {
                $errors["inputs.{$in['key']}"][] = $probe;
            }
        }
        if ($errors) {
            throw ApiProblem::validation($errors);
        }
        $r = DecisionEvaluator::evaluate($def, $inputs);

        return [
            'matchedRow' => $r['rowNumber'] ?? 'default', 'matchedRowId' => $r['rowId'], 'result' => $r['result'],
            'alsoMatchedRows' => $r['alsoMatchedRows'], 'alsoMatchedRowIds' => $r['alsoMatchedRowIds'],
            'matchedConditions' => $r['matchedConditions'], 'message' => DecisionEvaluator::message($r),
            'usedDraft' => $useDraft && $table->draft !== null,
        ];
    }

    /** @return array<string,mixed> */
    public function publishDiff(DecisionTable $table): array
    {
        if ($table->draft === null) {
            throw ApiProblem::conflict('Não há rascunho para publicar.', 'no_draft');
        }
        $draft = $table->draft;
        $published = $table->publishedVersion();
        $to = (int) $table->draft_version;
        $problems = DecisionDefinition::publishProblems($draft);
        $usage = $this->usageCounts()[$table->id] ?? 0;

        return [
            'fromVersion' => $published?->version, 'toVersion' => $to,
            'changes' => $this->changes($published?->definition(), $draft, $published && $published->name !== ($draft['name'] ?? '') ? $published->name : null, (string) ($draft['name'] ?? '')),
            'usedInFlowsCount' => $usage,
            'usedInFlowsNotice' => $this->notice($usage, $published?->version, $to),
            'isValid' => $problems === [],
            'validationMessage' => $problems === []
                ? 'A tabela passou na conferência: '.($draft['inputs'] === [] ? '' : 'todas as combinações de '.$this->joinLabels(array_column($draft['inputs'], 'label')).' têm resultado (a linha ★ cobre o resto).')
                : implode(' ', $problems),
            'problems' => $problems,
            'warnings' => DecisionDefinition::warnings($draft),
        ];
    }

    public function publish(DecisionTable $table, User $user): DecisionTable
    {
        return DB::transaction(function () use ($table, $user) {
            $locked = DecisionTable::whereKey($table->id)->lockForUpdate()->firstOrFail();
            if ($locked->draft === null) {
                throw ApiProblem::conflict('Não há rascunho para publicar.', 'no_draft');
            }
            $draft = $locked->draft;
            $problems = DecisionDefinition::publishProblems($draft);
            if ($problems) {
                throw ApiProblem::validation(['draft' => $problems], 'A regra ainda não pode ser publicada.');
            }
            $this->assertNameFree((string) $draft['name'], $locked->id);
            $version = (int) $locked->draft_version;
            DecisionTableVersion::create([
                'decision_table_id' => $locked->id, 'version' => $version, 'name' => (string) $draft['name'], 'description' => $draft['description'] ?? null,
                'inputs' => $draft['inputs'], 'output' => $draft['output'], 'rows' => $draft['rows'], 'default_row' => $draft['defaultRow'],
                'published_by' => $user->id, 'published_by_name' => $user->name, 'published_at' => now('UTC'),
            ]);
            $locked->update([
                'name' => (string) $draft['name'], 'description' => $draft['description'] ?? null,
                'published_version' => $version, 'draft' => null, 'draft_version' => null,
                'lock_version' => $locked->lock_version + 1, 'updated_by' => $user->id,
            ]);
            AuditLogger::record('decision_table.published', 'decision_table', $locked->id, ['name' => $locked->name, 'version' => $version], context: ['object_name' => $locked->name]);

            return $locked->fresh();
        });
    }

    /** @return list<array<string,mixed>> */
    public function usedIn(string $tableId): array
    {
        $rows = TenantDB::table('process_stage_version')
            ->join('process_definition_version as v', 'v.id', '=', 'process_stage_version.definition_version_id')
            ->join('process_catalog as c', 'c.id', '=', 'v.catalog_id')
            ->whereIn('v.status', [ProcessDefinitionVersion::STATUS_DRAFT, ProcessDefinitionVersion::STATUS_PUBLISHED])
            ->where(fn ($q) => $q->where('process_stage_version.config->assignment->decisionTableId', $tableId)->orWhere('process_stage_version.config->decision->decisionTableId', $tableId))
            ->orderBy('c.name')->orderBy('process_stage_version.position')
            ->get(['c.key as flow_key', 'c.name as flow_name', 'process_stage_version.stage_key', 'process_stage_version.name as stage_name', 'process_stage_version.stage_type']);

        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            $k = $r->flow_key.'|'.$r->stage_key;
            if (isset($seen[$k])) {
                continue; // o rascunho e a versão publicada do mesmo fluxo contam uma vez
            }
            $seen[$k] = true;
            $out[] = ['flowKey' => $r->flow_key, 'flowName' => $r->flow_name, 'stageKey' => $r->stage_key, 'stageName' => $r->stage_name, 'stageType' => $r->stage_type];
        }

        return $out;
    }

    /** @return array<string,int> fluxos distintos por regra */
    private function usageCounts(): array
    {
        $counts = [];
        foreach (DecisionTable::pluck('id') as $id) {
            $counts[$id] = count(array_unique(array_column($this->usedIn($id), 'flowKey')));
        }

        return $counts;
    }

    /** @return array{inputs:list<array<string,mixed>>,output:array<string,mixed>,rows:list<array<string,mixed>>,defaultRow:array<string,mixed>} */
    private function working(DecisionTable $t): array
    {
        if ($t->draft) {
            return ['inputs' => $t->draft['inputs'], 'output' => $t->draft['output'], 'rows' => $t->draft['rows'], 'defaultRow' => $t->draft['defaultRow']];
        }

        return $t->publishedVersion()?->definition() ?? ['inputs' => [], 'output' => ['key' => 'resultado', 'label' => 'Resultado', 'type' => 'string'], 'rows' => [], 'defaultRow' => ['result' => '']];
    }

    private function workingName(DecisionTable $t): string
    {
        return (string) ($t->draft['name'] ?? $t->name);
    }

    private function workingDescription(DecisionTable $t): ?string
    {
        return $t->draft ? ($t->draft['description'] ?? null) : $t->description;
    }

    /** @param array<string,mixed> $def */
    private function columnsSummary(array $def): string
    {
        $in = $this->joinLabels(array_column($def['inputs'], 'label'), ', ');
        $out = (string) ($def['output']['label'] ?? '');

        return $in === '' ? $out : "$in → $out";
    }

    /** @param list<string> $labels */
    private function joinLabels(array $labels, string $last = ' e '): string
    {
        if ($last === ', ' || count($labels) < 2) {
            return implode(', ', $labels);
        }

        return implode(', ', array_slice($labels, 0, -1)).$last.end($labels);
    }

    /**
     * Resultados distintos, na ordem das linhas e com o da linha padrão por último.
     *
     * @param  array<string,mixed>  $def
     * @return list<string>
     */
    public function results(array $def): array
    {
        $out = [];
        foreach ([...array_column($def['rows'], 'result'), $def['defaultRow']['result'] ?? ''] as $r) {
            $r = (string) $r;
            if ($r !== '' && ! in_array($r, $out, true)) {
                $out[] = $r;
            }
        }

        return $out;
    }

    private function notice(int $flows, ?int $from, int $to): string
    {
        $head = $flows === 0 ? '' : ($flows === 1 ? '1 fluxo usa esta tabela e não precisa ser publicado de novo.' : "$flows fluxos usam esta tabela e não precisam ser publicados de novo.");
        $tail = " Solicitações que ainda vão decidir passam a usar a v$to.".($from ? " As que já decidiram guardam a v$from na linha do tempo." : '');

        return $flows === 0 ? ltrim($tail) : $head.$tail;
    }

    /**
     * @param  array<string,mixed>|null  $old
     * @param  array<string,mixed>  $new
     * @return list<array{type:string,row:int|string,description:string}>
     */
    private function changes(?array $old, array $new, ?string $oldName, string $newName): array
    {
        $changes = [];
        $labels = array_column($new['inputs'], 'label', 'key') + ($old ? array_column($old['inputs'], 'label', 'key') : []);
        $types = array_column($new['inputs'], 'type', 'key') + ($old ? array_column($old['inputs'], 'type', 'key') : []);
        $show = function (array $row) use ($new, $labels): string {
            $parts = [];
            foreach ($new['inputs'] as $in) {
                $text = trim((string) ($row['conditions'][$in['key']] ?? ''));
                if ($text !== '') {
                    $parts[] = ($labels[$in['key']] ?? $in['key']).' '.$text;
                }
            }

            return ($parts ? implode(' e ', $parts) : 'qualquer entrada').' → '.$row['result'];
        };
        if ($old === null) {
            foreach ($new['rows'] as $n => $row) {
                $changes[] = ['type' => 'added', 'row' => $n + 1, 'description' => $show($row)];
            }

            return $changes;
        }
        if ($oldName !== null) {
            $changes[] = ['type' => 'modified', 'row' => 'name', 'description' => "Nome: $oldName → $newName"];
        }
        $oldIn = array_column($old['inputs'], null, 'key');
        $newIn = array_column($new['inputs'], null, 'key');
        foreach ($newIn as $key => $in) {
            if (! isset($oldIn[$key])) {
                $changes[] = ['type' => 'added', 'row' => 'column', 'description' => "Coluna de entrada: {$in['label']}"];
            } elseif ($oldIn[$key]['type'] !== $in['type'] || $oldIn[$key]['label'] !== $in['label']) {
                $changes[] = ['type' => 'modified', 'row' => 'column', 'description' => "Coluna {$in['label']}: ajustada"];
            }
        }
        foreach ($oldIn as $key => $in) {
            if (! isset($newIn[$key])) {
                $changes[] = ['type' => 'removed', 'row' => 'column', 'description' => "Coluna de entrada: {$in['label']}"];
            }
        }
        $oldRows = array_column($old['rows'], null, 'id');
        $newRows = array_column($new['rows'], null, 'id');
        foreach ($new['rows'] as $n => $row) {
            $before = $oldRows[$row['id']] ?? null;
            if ($before === null) {
                $changes[] = ['type' => 'added', 'row' => $n + 1, 'description' => $show($row)];

                continue;
            }
            $diffs = [];
            foreach ($new['inputs'] as $in) {
                $a = trim((string) ($before['conditions'][$in['key']] ?? ''));
                $b = trim((string) ($row['conditions'][$in['key']] ?? ''));
                if ($a !== $b) {
                    $diffs[] = $in['label'].': '.($a === '' ? 'qualquer' : $a).' → '.($b === '' ? 'qualquer' : $b);
                }
            }
            if ($before['result'] !== $row['result']) {
                $diffs[] = 'Resultado: '.$before['result'].' → '.$row['result'];
            }
            if ($diffs) {
                $changes[] = ['type' => 'modified', 'row' => $n + 1, 'description' => implode(' · ', $diffs)];
            }
        }
        foreach ($old['rows'] as $n => $row) {
            if (! isset($newRows[$row['id']])) {
                $changes[] = ['type' => 'removed', 'row' => $n + 1, 'description' => $show($row)];
            }
        }
        if (($old['defaultRow']['result'] ?? '') !== ($new['defaultRow']['result'] ?? '')) {
            $changes[] = ['type' => 'modified', 'row' => 'default', 'description' => 'Linha padrão ★: '.($old['defaultRow']['result'] ?? '').' → '.($new['defaultRow']['result'] ?? '')];
        }

        return $changes;
    }

    /** @param array<string,mixed> $in */
    private function probe(array $in, mixed $value): ?string
    {
        try {
            DecisionCell::parse('= '.(is_bool($value) ? ($value ? 'sim' : 'não') : (is_scalar($value) ? '"'.str_replace('"', '', (string) $value).'"' : '')), $in['type']);
        } catch (\InvalidArgumentException) {
            return "O valor de \"{$in['label']}\" não é válido para o tipo da coluna.";
        }

        return null;
    }

    private function name(mixed $name): string
    {
        $name = trim(strip_tags((string) $name));
        if ($name === '' || mb_strlen($name) > 120) {
            throw ApiProblem::validation(['name' => ['Dê um nome à regra (até 120 caracteres).']]);
        }

        return $name;
    }

    private function description(mixed $text): ?string
    {
        $text = trim(strip_tags((string) $text));
        if (mb_strlen($text) > 500) {
            throw ApiProblem::validation(['description' => ['A descrição passa de 500 caracteres.']]);
        }

        return $text === '' ? null : $text;
    }

    private function assertNameFree(string $name, ?string $exceptId): void
    {
        $clash = DecisionTable::whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
        if ($clash) {
            throw ApiProblem::validation(['name' => ['Já existe uma regra com este nome.']]);
        }
    }
}
