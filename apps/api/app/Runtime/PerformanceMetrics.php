<?php

namespace App\Runtime;

use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Aba "Desempenho" do /monitor: indicadores de um fluxo no período, só sobre o que o usuário vê
 * (Access::visibleInstances) e sem as etapas restritas a ele (ADR-0029). Medianas calculadas em PHP
 * para não depender do banco (PostgreSQL em produção, SQLite nos testes).
 */
class PerformanceMetrics
{
    /** Amostra mínima para exibir um percentual ou mediana; abaixo disso o valor vem null. */
    public const MIN_SAMPLE = 5;

    /** Etapa ativa há mais que isso (dias) entra em "Solicitações paradas". */
    public const STALLED_DAYS = 5;

    public function __construct(private readonly RuntimePresenter $presenter) {}

    /** @param array{flow: string, version?: ?int, period: int, area?: ?string} $filter */
    public function for(User $user, array $filter): array
    {
        $since = now()->subDays($filter['period'])->startOfDay();
        $base = Access::visibleInstances($user)->whereHas('catalog', fn ($q) => $q->where('key', $filter['flow']));
        if (! empty($filter['version'])) {
            $base->whereHas('definitionVersion', fn ($q) => $q->where('version', $filter['version']));
        }
        if (! empty($filter['area'])) {
            $base->whereRaw('LOWER(requester_area) LIKE ?', ['%'.mb_strtolower($filter['area']).'%']);
        }

        // Instâncias que tocam o período: abertas nele, encerradas nele ou ainda em andamento.
        $instances = (clone $base)->where(fn ($q) => $q->where('started_at', '>=', $since)->orWhere('ended_at', '>=', $since)
            ->orWhereIn('status', [ProcessInstance::STARTING, ProcessInstance::RUNNING]))
            ->get(['id', 'number', 'status', 'started_at', 'due_at', 'ended_at']);
        $ids = $instances->pluck('id');
        $hidden = StageVisibility::hiddenTaskIdsFor($user, $ids);
        $tasks = TaskProjection::whereIn('process_instance_id', $ids)->whereNotIn('id', $hidden)->with('assignee:id,name')
            ->get(['id', 'process_instance_id', 'stage_key', 'name', 'candidate_group', 'assignee_id', 'status', 'due_at', 'engine_created_at', 'claimed_at', 'completed_at']);

        return [
            'summary' => $this->summary($instances, $tasks, $since),
            'stages' => $this->stages($tasks, $since),
            'weekly' => $this->weekly($instances, $since),
            'load' => $this->load($tasks),
            'stalled' => $this->stalled($tasks, $instances),
            'versions' => $this->versions($user, $filter['flow']),
        ];
    }

    private function summary(Collection $instances, Collection $tasks, Carbon $since): array
    {
        $completed = $instances->filter(fn ($i) => $i->status === ProcessInstance::COMPLETED && $i->ended_at?->gte($since));
        $withDue = $completed->filter(fn ($i) => $i->due_at !== null);
        $ended = $instances->filter(fn ($i) => in_array($i->status, [ProcessInstance::COMPLETED, ProcessInstance::CANCELLED], true) && $i->ended_at?->gte($since));
        // Retrabalho: a mesma etapa ocorreu mais de uma vez na solicitação (devolução ou volta no fluxo).
        $rework = $ended->filter(fn ($i) => $tasks->where('process_instance_id', $i->id)->countBy('stage_key')->contains(fn ($n) => $n > 1));

        return [
            'medianTotalDays' => $completed->count() >= self::MIN_SAMPLE ? $this->median($completed->map(fn ($i) => $this->days($i->started_at, $i->ended_at))) : null,
            'onTimePercent' => $withDue->count() >= self::MIN_SAMPLE ? (int) round(100 * $withDue->filter(fn ($i) => $i->ended_at <= $i->due_at)->count() / $withDue->count()) : null,
            'opened' => $instances->filter(fn ($i) => $i->started_at->gte($since))->count(),
            'completed' => $completed->count(),
            'cancelled' => $instances->filter(fn ($i) => $i->status === ProcessInstance::CANCELLED && $i->ended_at?->gte($since))->count(),
            'reworkPercent' => $ended->count() >= self::MIN_SAMPLE ? (int) round(100 * $rework->count() / $ended->count()) : null,
            'sample' => $completed->count(),
            'minSample' => self::MIN_SAMPLE,
        ];
    }

    private function stages(Collection $tasks, Carbon $since): array
    {
        return $tasks->filter(fn ($t) => $t->status === TaskProjection::COMPLETED && $t->completed_at?->gte($since))
            ->groupBy('stage_key')
            ->map(function (Collection $g) {
                $start = fn ($t) => $t->engine_created_at;
                $claimed = $g->filter(fn ($t) => $t->claimed_at && $start($t));
                $withDue = $g->filter(fn ($t) => $t->due_at);

                return [
                    'key' => $g->first()->stage_key,
                    'name' => $g->first()->name,
                    'waitingDays' => $claimed->count() ? $this->median($claimed->map(fn ($t) => $this->days($start($t), $t->claimed_at))) : null,
                    'executionDays' => $this->median($g->map(fn ($t) => $this->days($t->claimed_at ?? $start($t), $t->completed_at))->filter(fn ($d) => $d !== null)),
                    'onTimePercent' => $withDue->count() ? (int) round(100 * $withDue->filter(fn ($t) => $t->completed_at <= $t->due_at)->count() / $withDue->count()) : null,
                    'occurrences' => $g->count(),
                    'lowSample' => $g->count() < self::MIN_SAMPLE,
                ];
            })
            ->sortByDesc('occurrences')->values()->all();
    }

    private function weekly(Collection $instances, Carbon $since): array
    {
        $weeks = [];
        for ($w = $since->copy()->startOfWeek(); $w->lte(now()); $w->addWeek()) {
            $weeks[$w->toDateString()] = ['week' => $w->toDateString(), 'opened' => 0, 'completed' => 0];
        }
        foreach ($instances as $i) {
            if ($i->started_at->gte($since)) {
                $weeks[$i->started_at->copy()->startOfWeek()->toDateString()]['opened']++;
            }
            if ($i->status === ProcessInstance::COMPLETED && $i->ended_at?->gte($since)) {
                $weeks[$i->ended_at->copy()->startOfWeek()->toDateString()]['completed']++;
            }
        }

        return array_values($weeks);
    }

    private function load(Collection $tasks): array
    {
        return $tasks->filter(fn ($t) => in_array($t->status, TaskProjection::ACTIVE, true))
            ->groupBy(fn ($t) => $t->stage_key.'|'.($t->assignee_id ?? 'g:'.$t->candidate_group))
            ->map(fn (Collection $g) => [
                'stage' => $g->first()->name,
                'assignee' => $g->first()->assignee?->name ?? $this->presenter->groupName($g->first()->candidate_group),
                'open' => $g->count(),
                'overdue' => $g->filter(fn ($t) => $t->due_at && $t->due_at->isPast())->count(),
            ])
            ->sortByDesc('open')->values()->take(20)->all();
    }

    private function stalled(Collection $tasks, Collection $instances): array
    {
        $byId = $instances->keyBy('id');

        return $tasks->filter(fn ($t) => in_array($t->status, TaskProjection::ACTIVE, true) && $t->engine_created_at?->lte(now()->subDays(self::STALLED_DAYS)))
            ->sortBy('engine_created_at')->take(20)
            ->map(fn ($t) => [
                'instanceId' => $t->process_instance_id,
                'number' => $byId[$t->process_instance_id]->number,
                'stage' => $t->name,
                'assignee' => $t->assignee?->name ?? $this->presenter->groupName($t->candidate_group),
                'idleDays' => (int) floor($t->engine_created_at->diffInDays(now(), true)),
                'overdue' => $t->due_at !== null && $t->due_at->isPast(),
            ])->values()->all();
    }

    private function versions(User $user, string $flow): array
    {
        return Access::visibleInstances($user)->whereHas('catalog', fn ($q) => $q->where('key', $flow))
            ->with('definitionVersion:id,version')->get(['id', 'definition_version_id'])
            ->map(fn ($i) => $i->definitionVersion?->version)->filter()->unique()->sortDesc()->values()->all();
    }

    private function days(?Carbon $from, ?Carbon $to): ?float
    {
        return $from && $to ? $from->diffInSeconds($to, true) / 86400 : null;
    }

    private function median(Collection $values): ?float
    {
        $v = $values->filter(fn ($x) => $x !== null)->sort()->values();
        if ($v->isEmpty()) {
            return null;
        }
        $mid = intdiv($v->count(), 2);

        return round($v->count() % 2 ? $v[$mid] : ($v[$mid - 1] + $v[$mid]) / 2, 1);
    }
}
