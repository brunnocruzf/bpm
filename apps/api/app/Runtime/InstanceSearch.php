<?php

namespace App\Runtime;

use App\Forms\FormioSchema;
use App\Models\InstanceSearchEntry;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use App\Support\SensitiveData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * M11: busca global no topo. Acha solicitações pelo protocolo (exato ou prefixo), pelo nome do solicitante e pelos
 * campos que o designer marcou como pesquisáveis (properties.tmsaSearchable; campo sensível nunca). O resultado
 * passa sempre por Access::visibleInstances (quem não vê a solicitação não a acha nem pelo número) e nunca traz
 * solicitação de teste. Os fluxos aparecem à parte, pelo nome.
 */
class InstanceSearch
{
    public const MIN_LENGTH = 3;

    public static function normalize(string $value): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($value)))), 0, 300);
    }

    /** @param array<string,mixed> $component */
    public static function searchable(array $component): bool
    {
        return in_array(strtolower((string) ($component['properties']['tmsaSearchable'] ?? '')), ['true', '1', 'sim', 'yes'], true);
    }

    public static function indexInstance(ProcessInstance $instance): void
    {
        if ($instance->is_test) {
            return;
        }
        foreach (['number' => $instance->number, 'requester' => $instance->requester_name] as $kind => $value) {
            self::put($instance->id, $kind, '', null, (string) $value);
        }
    }

    /**
     * Valores dos campos pesquisáveis desta submissão (o mais recente de cada campo vale).
     *
     * @param  array<string,mixed>  $schema
     * @param  array<string,mixed>  $payload
     */
    public static function indexSubmission(ProcessInstance $instance, array $schema, array $payload): void
    {
        if ($instance->is_test) {
            return;
        }
        foreach (FormioSchema::dataComponents((array) ($schema['components'] ?? [])) as $c) {
            $key = (string) ($c['key'] ?? '');
            $value = $payload[$key] ?? null;
            if (! self::searchable($c) || SensitiveData::isSensitive($c) || ! (is_string($value) || is_int($value) || is_float($value))) {
                continue;
            }
            self::put($instance->id, 'field', $key, mb_substr((string) ($c['label'] ?? $key), 0, 120), (string) $value);
        }
    }

    /**
     * @param  int  $cap  contagem limitada (busca do topo): acima de $cap, total = $cap e totalCapped = true; 0 = exata
     * @return array{data: list<array<string,mixed>>, meta: array{page:int,total:int,totalCapped:bool,lastPage:int}, flows: list<array<string,mixed>>}
     */
    public function search(User $user, string $query, int $page = 1, int $perPage = 20, int $cap = 0): array
    {
        $q = self::normalize($query);
        $like = addcslashes($q, '%_\\');
        $ids = InstanceSearchEntry::query()->select('process_instance_id')->where(fn ($w) => $w
            ->where(fn ($n) => $n->where('kind', 'number')->whereRaw("normalized LIKE ? ESCAPE '\\'", [$like.'%']))
            ->orWhere(fn ($o) => $o->where('kind', '!=', 'number')->whereRaw("normalized LIKE ? ESCAPE '\\'", ['%'.$like.'%'])));
        $base = Access::visibleInstances($user)->whereIn('id', $ids);
        // no topo, contar só até $cap + 1 (sem ordenar) evita percorrer milhares de resultados de um nome comum
        $total = $cap > 0 ? DB::query()->fromSub((clone $base)->select('id')->limit($cap + 1), 'capped')->count() : (clone $base)->count();
        $capped = $cap > 0 && $total > $cap;
        $total = $capped ? $cap : $total;
        $instances = $base->with('catalog')
            ->orderByRaw("CASE WHEN LOWER(number) = ? THEN 0 WHEN LOWER(number) LIKE ? ESCAPE '\\' THEN 1 ELSE 2 END", [$q, $like.'%'])
            ->orderByDesc('started_at')->forPage($page, $perPage)->get();

        $entries = InstanceSearchEntry::whereIn('process_instance_id', $instances->pluck('id'))->get()->groupBy('process_instance_id');
        $stages = TaskProjection::whereIn('process_instance_id', $instances->pluck('id'))->whereIn('status', TaskProjection::ACTIVE)
            ->orderBy('created_at')->get(['process_instance_id', 'name'])->groupBy('process_instance_id');
        $order = ['number' => 0, 'requester' => 1, 'field' => 2];

        return [
            'data' => $instances->map(function (ProcessInstance $i) use ($entries, $stages, $order, $q) {
                $match = ($entries[$i->id] ?? collect())
                    ->filter(fn ($e) => $e->kind === 'number' ? str_starts_with($e->normalized, $q) : str_contains($e->normalized, $q))
                    ->sortBy(fn ($e) => $order[$e->kind] ?? 9)->first();

                return [
                    'id' => $i->id, 'number' => $i->number, 'flowKey' => $i->catalog->key, 'flowName' => $i->catalog->name,
                    'requesterName' => $i->requester_name, 'status' => $i->status, 'startedAt' => $i->started_at->toIso8601String(),
                    'currentStages' => ($stages[$i->id] ?? collect())->pluck('name')->unique()->values()->all(),
                    'match' => $match ? ['kind' => $match->kind, 'label' => $match->label, 'value' => $match->value] : null,
                ];
            })->all(),
            'meta' => ['page' => $page, 'total' => $total, 'totalCapped' => $capped, 'lastPage' => max(1, (int) ceil($total / $perPage))],
            'flows' => $page === 1 ? $this->flows($user, $q) : [],
        ];
    }

    /** @return list<array{key:string,name:string,runningCount:int}> */
    private function flows(User $user, string $q): array
    {
        return ProcessCatalog::orderBy('name')->get(['id', 'key', 'name'])
            ->filter(fn (ProcessCatalog $c) => str_contains(self::normalize($c->name), $q))->take(5)
            ->map(fn (ProcessCatalog $c) => ['key' => $c->key, 'name' => $c->name,
                'runningCount' => Access::visibleInstances($user)->where('catalog_id', $c->id)->where('status', ProcessInstance::RUNNING)->count()])
            ->values()->all();
    }

    private static function put(string $instanceId, string $kind, string $fieldKey, ?string $label, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            InstanceSearchEntry::where(['process_instance_id' => $instanceId, 'kind' => $kind, 'field_key' => $fieldKey])->delete();

            return;
        }
        InstanceSearchEntry::updateOrCreate(
            ['process_instance_id' => $instanceId, 'kind' => $kind, 'field_key' => $fieldKey],
            ['label' => $label, 'value' => mb_substr($value, 0, 300), 'normalized' => self::normalize($value)],
        );
    }
}
