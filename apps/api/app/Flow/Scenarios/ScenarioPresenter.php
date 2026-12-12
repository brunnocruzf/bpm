<?php

namespace App\Flow\Scenarios;

use App\Flow\FlowGraph;
use App\Flow\StageCatalog;
use App\Models\DraftTestScenario;
use App\Models\DraftTestScenarioRun as Run;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;

/** Cenários e reexecuções como a tela lê: situação (passou, falhou, desatualizado) e caminho esperado x obtido. */
final class ScenarioPresenter
{
    /**
     * @param  Run|null  $run  última reexecução contra o rascunho
     * @return array<string,mixed>
     */
    public static function scenario(DraftTestScenario $s, ?Run $run, ?FlowGraph $graph): array
    {
        $path = (array) ($s->expected['path'] ?? []);
        $result = $s->expected['result'] ?? null;
        $final = (string) ($s->expected['finalStatus'] ?? '');
        $summary = count($path).' etapa'.(count($path) === 1 ? '' : 's').' · '.self::ending($final, $result);

        return [
            'id' => $s->id,
            'name' => $s->name,
            'createdBy' => $s->created_by ? ['id' => $s->created_by, 'name' => $s->created_by_name] : ['id' => null, 'name' => $s->created_by_name],
            'createdAt' => $s->created_at?->toIso8601String(),
            'sourceVersion' => $s->source_version,
            'steps' => count((array) $s->steps),
            'expected' => ['summary' => $summary, 'stages' => count($path), 'result' => $result, 'resultLabel' => $result ? (StageCatalog::END_RESULTS[$result] ?? $result) : null, 'finalStatus' => $final, 'path' => self::path($path, $graph, null)],
            'situation' => $run ? self::situation($run) : 'never',
            'run' => $run ? self::run($s, $run, $graph) : null,
        ];
    }

    /** @return array<string,mixed> */
    public static function run(DraftTestScenario $s, Run $run, ?FlowGraph $graph): array
    {
        $diverges = $run->diff['divergesAt'] ?? null;

        return [
            'id' => $run->id,
            'status' => $run->status,
            'situation' => self::situation($run),
            'message' => $run->message,
            'startedAt' => $run->started_at?->toIso8601String(),
            'endedAt' => $run->ended_at?->toIso8601String(),
            'draftVersion' => $run->draftVersion?->version,
            'progress' => ['done' => $run->cursor, 'total' => count((array) $s->steps)],
            'expectedPath' => self::path((array) ($s->expected['path'] ?? []), $graph, $diverges),
            'actualPath' => $run->actual === null ? null : self::path((array) $run->actual, $graph, $diverges),
            'divergesAt' => $diverges,
            'expectedResult' => $run->diff['expectedResult'] ?? ($s->expected['result'] ?? null),
            'actualResult' => $run->diff['actualResult'] ?? null,
        ];
    }

    /** passou | falhou | desatualizado | executando | erro (o motor ou o teste não terminou) */
    public static function situation(Run $run): string
    {
        return match ($run->status) {
            Run::PASSED => 'passed', Run::FAILED => 'failed', Run::OUTDATED => 'outdated', Run::ERROR => 'error', default => 'running',
        };
    }

    /**
     * @param  list<array<string,mixed>>  $path
     * @return list<array<string,mixed>>
     */
    private static function path(array $path, ?FlowGraph $graph, ?int $diverges): array
    {
        $out = [];
        foreach ($path as $i => $e) {
            $out[] = ['stageKey' => $e['stageKey'], 'name' => $graph?->byKey($e['stageKey'])->name ?? $e['name'], 'kind' => $e['kind'], 'differs' => $diverges !== null && $i >= $diverges];
        }

        return $out;
    }

    private static function ending(string $final, ?string $result): string
    {
        return match ($final) {
            'completed' => 'resultado: '.($result ? mb_strtolower(StageCatalog::END_RESULTS[$result] ?? $result) : 'concluída'),
            'paused_ax' => 'resultado: aguardando integração',
            'waiting_timer' => 'resultado: aguardando um prazo',
            default => 'resultado: aguardando uma etapa humana',
        };
    }

    /**
     * Resumo da lista de cenários de um fluxo contra o rascunho aberto.
     *
     * @param  list<array<string,mixed>>  $items
     * @return array<string,int>
     */
    public static function summary(array $items): array
    {
        $count = fn (string $s) => count(array_filter($items, fn ($i) => $i['situation'] === $s));

        return ['total' => count($items), 'passed' => $count('passed'), 'failed' => $count('failed'), 'outdated' => $count('outdated'), 'running' => $count('running'), 'error' => $count('error'), 'never' => $count('never')];
    }

    public static function graphOf(?ProcessDefinitionVersion $draft): ?FlowGraph
    {
        return $draft ? FlowGraph::load($draft) : null;
    }

    public static function flag(ProcessCatalog $catalog): bool
    {
        return (bool) $catalog->block_publish_on_failing_scenarios;
    }
}
