<?php

namespace App\Groups;

use App\Models\DecisionTable;
use App\Models\FormSchemaVersion;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion as Version;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as Stage;
use App\Models\TaskProjection;
use Illuminate\Database\Eloquent\Builder;

/**
 * Onde cada chave de grupo/raia é usada: versões de fluxo (rascunho, publicada, suspensa e substituída), formulários,
 * grupo iniciador do catálogo e tarefas encaminhadas ao grupo. Cada item já traz o texto da tela (whereLabel).
 *
 * Classificação (decisões D1 e D2 da revisão de produto, ainda à espera do usuário: se mudarem, mudam só as
 * constantes ACTIVE_STATES e OPERATIONAL_STATES e o método isOperational()):
 * - em_uso: algum uso em rascunho, versão publicada ou suspensa, ou no grupo iniciador do catálogo; bloqueia
 *   exclusão e arquivamento;
 * - historico: só versões substituídas (com ou sem solicitação em andamento) ou tarefas encerradas; bloqueia a
 *   exclusão e permite arquivar;
 * - livre: nenhum uso; permite excluir.
 */
final class GroupUsage
{
    public const IN_USE = 'em_uso';

    public const HISTORY = 'historico';

    public const FREE = 'livre';

    /** Estados de versão em que o uso é vigente (D1: a suspensa conta como a publicada). */
    public const ACTIVE_STATES = [Version::STATUS_DRAFT, Version::STATUS_PUBLISHED, Version::STATUS_SUSPENDED];

    /** Estados em que a etapa está em operação (D2), além da substituída que ainda tem solicitação em andamento. */
    public const OPERATIONAL_STATES = [Version::STATUS_PUBLISHED, Version::STATUS_SUSPENDED];

    /** Solicitação que ainda depende da versão em que começou. */
    public const RUNNING = [ProcessInstance::STARTING, ProcessInstance::RUNNING, ProcessInstance::ERROR];

    private const STATE_LABELS = [
        Version::STATUS_DRAFT => 'rascunho',
        Version::STATUS_PUBLISHED => 'publicada',
        Version::STATUS_SUSPENDED => 'suspensa',
        Version::STATUS_RETIRED => 'substituída',
    ];

    /**
     * Usos de uma chave.
     *
     * @return array{kind:string, total:int, summary:string, inProgress:int, items:list<array<string,mixed>>}
     */
    public function of(string $key): array
    {
        return $this->scan([$key])[$key];
    }

    /**
     * Usos de várias chaves (null = todas as chaves encontradas). As chaves pedidas sempre aparecem no resultado.
     *
     * @param  list<string>|null  $keys
     * @return array<string, array{kind:string, total:int, summary:string, inProgress:int, items:list<array<string,mixed>>}>
     */
    public function scan(?array $keys = null): array
    {
        $items = [];
        foreach ($keys ?? [] as $key) {
            $items[$key] = [];
        }
        $wanted = fn (string $group): bool => $keys === null || in_array($group, $keys, true);

        $versions = Version::query()->where('status', '!=', Version::STATUS_TEST)->get(['id', 'catalog_id', 'version', 'status'])->keyBy('id');
        $catalogs = ProcessCatalog::query()->get(['id', 'key', 'name', 'initiator_groups'])->keyBy('id');
        $instances = $this->instanceCounts();

        $stages = $this->stageQuery($keys)->get(['process_stage_version.id', 'process_stage_version.definition_version_id', 'process_stage_version.stage_key',
            'process_stage_version.name', 'process_stage_version.stage_type', 'process_stage_version.lane', 'process_stage_version.config', 'process_stage_version.position']);
        $forms = $this->personForms($keys);
        $tables = null;

        $byStage = [];
        foreach ($stages as $stage) {
            $version = $versions->get($stage->definition_version_id);
            $catalog = $version ? $catalogs->get($version->catalog_id) : null;
            if (! $version || ! $catalog) {
                continue;
            }
            $refs = GroupReferences::ofStage($stage->lane, $stage->stage_type, (array) ($stage->config ?? []), $forms[$stage->id] ?? null);
            foreach ($refs as $ref) {
                if (! $wanted($ref['group'])) {
                    continue;
                }
                if ($ref['where'] === GroupReferences::DECISION_RESULT) {
                    $tables ??= DecisionTable::query()->pluck('name', 'id')->all();
                }
                $items[$ref['group']][] = $this->stageItem($catalog, $version, $stage, $ref, $instances[$version->id] ?? null, $tables ?? []);
                if ($ref['receivesTasks']) {
                    $byStage[$ref['group']][$stage->id] = true;
                }
            }
        }

        // tarefas encaminhadas ao grupo fora da configuração da etapa (escalonamento já executado, reatribuição manual)
        $stageInfo = $stages->keyBy('id');
        foreach ($this->taskCounts($keys) as $group => $perStage) {
            foreach ($perStage as $stageId => $count) {
                if (isset($byStage[$group][$stageId])) {
                    continue;
                }
                $stage = $stageInfo->get($stageId) ?? Stage::query()->find($stageId, ['id', 'definition_version_id', 'stage_key', 'name', 'stage_type', 'position']);
                $version = $stage ? $versions->get($stage->definition_version_id) : null;
                $catalog = $version ? $catalogs->get($version->catalog_id) : null;
                if (! $stage || ! $version || ! $catalog) {
                    continue; // tarefa de "Testar rascunho": a cópia oculta não conta
                }
                $items[$group][] = $this->taskItem($catalog, $version, $stage, $count, $instances[$version->id] ?? null);
            }
        }

        foreach ($catalogs as $catalog) {
            foreach ((array) ($catalog->initiator_groups ?? []) as $group) {
                if ($wanted($group)) {
                    $items[$group][] = [
                        'flowKey' => $catalog->key, 'flowName' => $catalog->name, 'version' => null, 'versionState' => null, 'versionLabel' => null,
                        'stageKey' => null, 'stageName' => null, 'where' => GroupReferences::INITIATOR, 'whereLabel' => 'Catálogo · grupo iniciador',
                        'active' => true, 'receivesTasks' => false, 'operational' => false, 'instances' => null, 'position' => -1,
                    ];
                }
            }
        }

        $out = [];
        foreach ($items as $group => $list) {
            $out[$group] = $this->present($list);
        }

        return $out;
    }

    /**
     * Grupo sem nenhum uso (o scan(null) só traz as chaves encontradas).
     *
     * @return array{kind:string, total:int, summary:string, inProgress:int, items:list<array<string,mixed>>}
     */
    public static function none(): array
    {
        return ['kind' => self::FREE, 'total' => 0, 'summary' => 'Nada usa esta chave hoje.', 'inProgress' => 0, 'items' => []];
    }

    /**
     * Usos em que o grupo recebe tarefas numa etapa em operação (D2): versão publicada ou suspensa, versão
     * substituída que ainda tem solicitação em andamento, ou tarefa em aberto encaminhada ao grupo.
     *
     * @return list<array<string,mixed>>
     */
    public function operational(string $key): array
    {
        return array_values(array_filter($this->of($key)['items'], fn (array $item) => $item['operational']));
    }

    /** Trecho "pela etapa «X» de Fluxo (v3 publicada)" das mensagens de bloqueio. @param array<string,mixed> $item */
    public static function responsibility(array $item): string
    {
        $stage = '«'.$item['stageName'].'»';
        $version = 'v'.$item['version'].' '.self::STATE_LABELS[$item['versionState']];
        $running = (int) ($item['instances']['running'] ?? 0);
        if ($item['versionState'] === Version::STATUS_RETIRED && $running > 0) {
            $version .= ', com '.self::plural($running, 'solicitação em andamento', 'solicitações em andamento');
        }
        if ($item['where'] === GroupReferences::TASKS) {
            return 'pelas tarefas em aberto da etapa '.$stage.' de '.$item['flowName'].' ('.$version.')';
        }

        return 'pela etapa '.$stage.' de '.$item['flowName'].' ('.$version.')';
    }

    /** @return Builder<Stage> */
    private function stageQuery(?array $keys): Builder
    {
        $query = Stage::query()
            ->join('process_definition_version as v', 'v.id', '=', 'process_stage_version.definition_version_id')
            ->where('v.status', '!=', Version::STATUS_TEST);
        if ($keys !== null) {
            // pré-filtro textual; a conferência exata é do GroupReferences
            $query->where(function (Builder $q) use ($keys) {
                $q->whereIn('process_stage_version.lane', $keys);
                foreach ($keys as $key) {
                    $q->orWhereRaw("CAST(process_stage_version.config AS TEXT) LIKE ? ESCAPE '!'", ['%"'.self::likeEscape($key).'"%']);
                }
            });
        }

        return $query;
    }

    /**
     * Esquemas dos formulários com campo pessoa limitado a grupo, por etapa.
     *
     * @param  list<string>|null  $keys
     * @return array<string, array<string,mixed>>
     */
    private function personForms(?array $keys): array
    {
        $query = FormSchemaVersion::query()
            ->join('process_definition_version as v', 'v.id', '=', 'form_schema_version.definition_version_id')
            ->where('v.status', '!=', Version::STATUS_TEST)
            ->whereRaw("CAST(form_schema_version.schema AS TEXT) LIKE ? ESCAPE '!'", ['%limitGroup%']);
        if ($keys !== null) {
            $query->where(function (Builder $q) use ($keys) {
                foreach ($keys as $key) {
                    $q->orWhereRaw("CAST(form_schema_version.schema AS TEXT) LIKE ? ESCAPE '!'", ['%"'.self::likeEscape($key).'"%']);
                }
            });
        }
        $out = [];
        foreach ($query->get(['form_schema_version.stage_version_id', 'form_schema_version.schema']) as $form) {
            $out[(string) $form->stage_version_id] = (array) $form->schema;
        }

        return $out;
    }

    /** @return array<string, array{running:int, closed:int}> por versão */
    private function instanceCounts(): array
    {
        $out = [];
        foreach (ProcessInstance::query()->selectRaw('definition_version_id, status, count(*) as total')->groupBy('definition_version_id', 'status')->get() as $row) {
            $id = (string) $row->getAttribute('definition_version_id');
            $out[$id] ??= ['running' => 0, 'closed' => 0];
            $out[$id][in_array($row->getAttribute('status'), self::RUNNING, true) ? 'running' : 'closed'] += (int) $row->getAttribute('total');
        }

        return $out;
    }

    /**
     * Tarefas com o grupo como candidato, por etapa.
     *
     * @param  list<string>|null  $keys
     * @return array<string, array<string, array{open:int, closed:int}>>
     */
    private function taskCounts(?array $keys): array
    {
        $rows = TaskProjection::query()->whereNotNull('candidate_group')
            ->when($keys !== null, fn (Builder $q) => $q->whereIn('candidate_group', $keys))
            ->selectRaw('candidate_group, stage_version_id, status, count(*) as total')
            ->groupBy('candidate_group', 'stage_version_id', 'status')->get();
        $out = [];
        foreach ($rows as $row) {
            $group = (string) $row->getAttribute('candidate_group');
            $stage = (string) $row->getAttribute('stage_version_id');
            $out[$group][$stage] ??= ['open' => 0, 'closed' => 0];
            $out[$group][$stage][in_array($row->getAttribute('status'), TaskProjection::ACTIVE, true) ? 'open' : 'closed'] += (int) $row->getAttribute('total');
        }

        return $out;
    }

    /**
     * @param  array{group:string, where:string, receivesTasks:bool, detail:array<string,mixed>}  $ref
     * @param  array{running:int, closed:int}|null  $instances
     * @param  array<string,string>  $tables
     * @return array<string,mixed>
     */
    private function stageItem(ProcessCatalog $catalog, Version $version, Stage $stage, array $ref, ?array $instances, array $tables): array
    {
        $instances = $this->instancesFor($version, $instances);
        $active = in_array($version->status, self::ACTIVE_STATES, true);

        return [
            'flowKey' => $catalog->key, 'flowName' => $catalog->name, 'version' => (int) $version->version,
            'versionState' => $version->status, 'versionLabel' => self::versionLabel($version),
            'stageKey' => $stage->stage_key, 'stageName' => $stage->name,
            'where' => $ref['where'], 'whereLabel' => $this->whereLabel($stage, $ref, $tables),
            'active' => $active, 'receivesTasks' => $ref['receivesTasks'],
            'operational' => $ref['receivesTasks'] && $this->isOperational($version->status, $instances),
            'instances' => $instances, 'position' => (int) $stage->position,
        ];
    }

    /**
     * @param  array{open:int, closed:int}  $count
     * @param  array{running:int, closed:int}|null  $instances
     * @return array<string,mixed>
     */
    private function taskItem(ProcessCatalog $catalog, Version $version, Stage $stage, array $count, ?array $instances): array
    {
        $parts = [];
        if ($count['open'] > 0) {
            $parts[] = self::plural($count['open'], 'em aberto', 'em aberto');
        }
        if ($count['closed'] > 0) {
            $parts[] = self::plural($count['closed'], 'encerrada', 'encerradas');
        }
        $operationalVersion = in_array($version->status, self::OPERATIONAL_STATES, true) || $version->status === Version::STATUS_RETIRED;

        return [
            'flowKey' => $catalog->key, 'flowName' => $catalog->name, 'version' => (int) $version->version,
            'versionState' => $version->status, 'versionLabel' => self::versionLabel($version),
            'stageKey' => $stage->stage_key, 'stageName' => $stage->name,
            'where' => GroupReferences::TASKS,
            'whereLabel' => 'Etapa «'.$stage->name.'» · tarefas encaminhadas ao grupo ('.implode(', ', $parts).')',
            'active' => $count['open'] > 0 && in_array($version->status, self::OPERATIONAL_STATES, true),
            'receivesTasks' => $count['open'] > 0,
            'operational' => $count['open'] > 0 && $operationalVersion,
            'instances' => $this->instancesFor($version, $instances), 'position' => (int) $stage->position,
        ];
    }

    /** D2: a etapa recebe tarefas de verdade nesta versão? @param array{running:int, closed:int}|null $instances */
    private function isOperational(string $status, ?array $instances): bool
    {
        return in_array($status, self::OPERATIONAL_STATES, true)
            || ($status === Version::STATUS_RETIRED && ($instances['running'] ?? 0) > 0);
    }

    /**
     * Solicitações só fazem sentido para versões publicadas em algum momento (o rascunho não tem).
     *
     * @param  array{running:int, closed:int}|null  $instances
     * @return array{running:int, closed:int}|null
     */
    private function instancesFor(Version $version, ?array $instances): ?array
    {
        return $version->status === Version::STATUS_DRAFT ? null : ($instances ?? ['running' => 0, 'closed' => 0]);
    }

    /**
     * @param  array{group:string, where:string, receivesTasks:bool, detail:array<string,mixed>}  $ref
     * @param  array<string,string>  $tables
     */
    private function whereLabel(Stage $stage, array $ref, array $tables): string
    {
        $prefix = ($stage->stage_type === Stage::END ? 'Fim «' : 'Etapa «').$stage->name.'» · ';
        $detail = $ref['detail'];

        return $prefix.match ($ref['where']) {
            GroupReferences::ASSIGNMENT_GROUP => 'Quem executa',
            GroupReferences::ASSIGNMENT_FALLBACK => ! empty($detail['lane']) ? 'contingência de Quem executa (raia)' : 'contingência de Quem executa',
            GroupReferences::SEPARATION => 'contingência de “quem abriu não executa”',
            GroupReferences::ESCALATION => 'escalonamento nível '.$detail['level'].' (reatribuir)',
            GroupReferences::DECISION_RESULT => 'regra «'.($tables[(string) ($detail['decisionTableId'] ?? '')] ?? 'regra de decisão').'» resultado «'.$detail['result'].'»',
            GroupReferences::MULTI_APPROVAL => 'aprovadores da aprovação por várias pessoas',
            GroupReferences::VISIBILITY => 'quem vê a etapa',
            GroupReferences::NOTICE => isset($detail['level']) ? 'escalonamento nível '.$detail['level'].' (aviso por e-mail)' : (($detail['on'] ?? null) === 'end' ? 'aviso por e-mail' : 'aviso por e-mail ao concluir'),
            GroupReferences::PERSON_FIELD => 'campo «'.($detail['label'] !== '' ? $detail['label'] : $detail['field']).'» (só pessoas do grupo)',
            default => 'raia do diagrama',
        };
    }

    /**
     * @param  list<array<string,mixed>>  $items
     * @return array{kind:string, total:int, summary:string, inProgress:int, items:list<array<string,mixed>>}
     */
    private function present(array $items): array
    {
        usort($items, fn (array $a, array $b) => [! $a['active'], $a['flowName'], -($a['version'] ?? PHP_INT_MAX), $a['position'], $a['whereLabel']]
            <=> [! $b['active'], $b['flowName'], -($b['version'] ?? PHP_INT_MAX), $b['position'], $b['whereLabel']]);
        $kind = $items === [] ? self::FREE : (array_filter($items, fn ($i) => $i['active']) !== [] ? self::IN_USE : self::HISTORY);
        // solicitações em andamento das versões substituídas que usam a chave (cada versão uma vez)
        $retired = [];
        foreach ($items as $item) {
            if ($item['versionState'] === Version::STATUS_RETIRED) {
                $retired[$item['flowKey'].'|'.$item['version']] = $item;
            }
        }
        $inProgress = array_sum(array_map(fn ($i) => (int) ($i['instances']['running'] ?? 0), $retired));

        return [
            'kind' => $kind,
            'total' => count($items),
            'summary' => $this->summary($kind, $items, array_values($retired)),
            'inProgress' => $inProgress,
            'items' => array_map(function (array $item) {
                unset($item['position']);

                return $item;
            }, $items),
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $items
     * @param  list<array<string,mixed>>  $retired
     */
    private function summary(string $kind, array $items, array $retired): string
    {
        if ($kind === self::FREE) {
            return 'Nada usa esta chave hoje.';
        }
        if ($kind === self::IN_USE) {
            $flows = array_values(array_unique(array_map(fn ($i) => $i['flowName'], array_filter($items, fn ($i) => $i['active']))));

            return (count($flows) === 1 ? 'Fluxo que usa: ' : 'Fluxos que usam: ').self::listWithMore($flows, 2).'.';
        }
        $parts = [];
        foreach ($retired as $item) {
            $counts = [];
            if (($item['instances']['running'] ?? 0) > 0) {
                $counts[] = $item['instances']['running'].' em andamento';
            }
            $counts[] = self::plural((int) ($item['instances']['closed'] ?? 0), 'encerrada', 'encerradas');
            $parts[] = $item['flowName'].' v'.$item['version'].' (substituída) · '.implode(' · ', $counts);
        }
        if ($parts === []) {
            return 'Só em registros antigos.';
        }

        return 'Só histórico: '.self::listWithMore($parts, 1).'.';
    }

    private static function versionLabel(Version $version): string
    {
        return (self::STATE_LABELS[$version->status] ?? $version->status).' v'.$version->version;
    }

    /** "A, B e mais 3" @param list<string> $values */
    private static function listWithMore(array $values, int $shown): string
    {
        $head = array_slice($values, 0, $shown);
        $rest = count($values) - count($head);
        if ($rest > 0) {
            return implode(', ', $head).' e mais '.$rest;
        }
        if (count($head) <= 1) {
            return (string) ($head[0] ?? '');
        }

        return implode(', ', array_slice($head, 0, -1)).' e '.end($head);
    }

    private static function plural(int $n, string $one, string $many): string
    {
        return $n.' '.($n === 1 ? $one : $many);
    }

    private static function likeEscape(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
