<?php

namespace App\Flow\History;

use App\FlowDoc\FlowDocStore;
use App\Models\FormSchemaVersion;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use App\Models\ProcessTransitionVersion;

/**
 * Retrato do rascunho em entidades endereçáveis: `stage:<chave>`, `form:<chave>`, `transition:<elementId>` e `order`
 * (a ordem das etapas). É a base do histórico: cada evento guarda só as entidades que mudaram (antes e depois).
 * As chaves de cada mapa vêm em ordem canônica, para comparar por igualdade de JSON.
 */
final class DraftSnapshot
{
    /** @return array<string,mixed> */
    public static function take(ProcessDefinitionVersion $version): array
    {
        if ($version->catalog?->isDocumentation()) {
            return app(FlowDocStore::class)->snapshot($version);
        }
        $stages = ProcessStageVersion::where('definition_version_id', $version->id)->orderBy('position')->orderBy('stage_key')->get();
        $keyById = $stages->pluck('stage_key', 'id');
        $out = [];
        $order = [];
        foreach ($stages as $s) {
            $order[] = $s->stage_key;
            $out['stage:'.$s->stage_key] = self::canon([
                'key' => $s->stage_key, 'elementId' => $s->element_id, 'name' => $s->name, 'type' => $s->stage_type,
                'lane' => $s->lane, 'description' => $s->description, 'config' => $s->config ?: [],
            ]);
        }
        foreach (FormSchemaVersion::where('definition_version_id', $version->id)->get() as $f) {
            $out['form:'.$f->form_key] = self::canon([
                'formKey' => $f->form_key, 'stageKey' => $keyById[$f->stage_version_id] ?? null, 'title' => $f->title,
                'schema' => $f->schema, 'hash' => $f->hash, 'status' => $f->status,
            ]);
        }
        foreach (ProcessTransitionVersion::where('definition_version_id', $version->id)->get() as $t) {
            $out['transition:'.$t->element_id] = self::canon([
                'elementId' => $t->element_id, 'source' => $keyById[$t->source_stage_id] ?? null, 'target' => $keyById[$t->target_stage_id] ?? null,
                'condition' => $t->condition, 'isDefault' => (bool) $t->is_default, 'label' => $t->label, 'position' => (int) $t->position,
            ]);
        }
        $out['settings'] = self::canon((array) ($version->settings ?? []));
        $out['order'] = $order;
        ksort($out);

        return $out;
    }

    /**
     * Só o que mudou entre dois retratos.
     *
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $after
     * @return array{0: array<string,mixed>, 1: array<string,mixed>} [antes, depois], chave ausente = null
     */
    public static function diff(array $before, array $after): array
    {
        $b = [];
        $a = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (json_encode($before[$key] ?? null) !== json_encode($after[$key] ?? null)) {
                $b[$key] = $before[$key] ?? null;
                $a[$key] = $after[$key] ?? null;
            }
        }
        ksort($b);
        ksort($a);

        return [$b, $a];
    }

    /** @param array<string,mixed> $map */
    public static function matches(array $current, array $map): bool
    {
        foreach ($map as $key => $value) {
            if (json_encode($current[$key] ?? null) !== json_encode($value)) {
                return false;
            }
        }

        return true;
    }

    /** Ordena as chaves dos objetos (listas ficam como estão). */
    public static function canon(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn ($v) => self::canon($v), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
