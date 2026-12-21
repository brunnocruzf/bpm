<?php

namespace App\Flow\History;

use App\FlowDoc\FlowDocStore;
use App\Models\FormSchemaVersion;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as Stage;
use App\Models\ProcessTransitionVersion as Transition;

/**
 * Leva o rascunho ao estado descrito por um mapa de entidades (o `before` de um evento, para desfazer).
 * Valor nulo = a entidade não existe naquele estado. A ordem dos passos respeita as chaves estrangeiras:
 * formulários que saem, etapas (criar/atualizar), rotas, etapas que saem, formulários que entram, ordem.
 */
final class DraftStateApplier
{
    /** @param array<string,mixed> $map */
    public function apply(ProcessDefinitionVersion $version, array $map): void
    {
        if ($version->catalog?->isDocumentation()) {
            app(FlowDocStore::class)->apply($version, $map);

            return;
        }
        $vid = $version->id;
        if (array_key_exists('settings', $map)) {
            $version->forceFill(['settings' => (array) ($map['settings'] ?? [])])->save();
        }
        $entries = fn (string $prefix) => array_filter($map, fn ($k) => str_starts_with((string) $k, $prefix), ARRAY_FILTER_USE_KEY);
        $stages = $entries('stage:');
        $forms = $entries('form:');
        $transitions = $entries('transition:');

        // 1. formulários que deixam de existir
        foreach ($forms as $key => $state) {
            if ($state === null && ($form = FormSchemaVersion::where('definition_version_id', $vid)->where('form_key', substr((string) $key, 5))->first())) {
                Stage::where('form_schema_version_id', $form->id)->update(['form_schema_version_id' => null]);
                $form->delete();
            }
        }
        // 2. etapas que passam a existir ou mudam
        foreach ($stages as $key => $state) {
            if ($state === null) {
                continue;
            }
            $attrs = ['element_id' => $state['elementId'], 'name' => $state['name'], 'stage_type' => $state['type'], 'lane' => $state['lane'], 'description' => $state['description'], 'config' => $state['config']];
            $stage = Stage::where('definition_version_id', $vid)->where('stage_key', substr((string) $key, 6))->first();
            $stage ? $stage->update($attrs) : Stage::create([...$attrs, 'definition_version_id' => $vid, 'stage_key' => $state['key'], 'position' => 9999]);
        }
        $ids = Stage::where('definition_version_id', $vid)->pluck('id', 'stage_key');
        // 3. rotas que passam a existir ou mudam
        foreach ($transitions as $key => $state) {
            if ($state === null) {
                continue;
            }
            $attrs = ['source_stage_id' => $ids[$state['source']] ?? null, 'target_stage_id' => $ids[$state['target']] ?? null, 'condition' => $state['condition'], 'is_default' => $state['isDefault'], 'label' => $state['label'], 'position' => $state['position']];
            if ($attrs['source_stage_id'] === null || $attrs['target_stage_id'] === null) {
                continue;
            }
            $row = Transition::where('definition_version_id', $vid)->where('element_id', $state['elementId'])->first();
            $row ? $row->update($attrs) : Transition::create([...$attrs, 'definition_version_id' => $vid, 'element_id' => $state['elementId']]);
        }
        // 4. rotas e etapas que deixam de existir
        foreach ($transitions as $key => $state) {
            if ($state === null) {
                Transition::where('definition_version_id', $vid)->where('element_id', substr((string) $key, 11))->delete();
            }
        }
        foreach ($stages as $key => $state) {
            if ($state === null && ($stage = Stage::where('definition_version_id', $vid)->where('stage_key', substr((string) $key, 6))->first())) {
                Transition::where('source_stage_id', $stage->id)->orWhere('target_stage_id', $stage->id)->delete();
                $stage->update(['form_schema_version_id' => null]);
                FormSchemaVersion::where('stage_version_id', $stage->id)->delete();
                $stage->delete();
            }
        }
        // 5. formulários que passam a existir ou mudam
        $ids = Stage::where('definition_version_id', $vid)->pluck('id', 'stage_key');
        foreach ($forms as $key => $state) {
            if ($state === null || ! isset($ids[$state['stageKey']])) {
                continue;
            }
            $attrs = ['stage_version_id' => $ids[$state['stageKey']], 'title' => $state['title'], 'schema' => $state['schema'], 'hash' => $state['hash'], 'status' => $state['status']];
            $form = FormSchemaVersion::where('definition_version_id', $vid)->where('form_key', $state['formKey'])->first();
            $form ? $form->update($attrs) : ($form = FormSchemaVersion::create([...$attrs, 'definition_version_id' => $vid, 'form_key' => $state['formKey']]));
            Stage::whereKey($ids[$state['stageKey']])->update(['form_schema_version_id' => $form->id]);
        }
        // 6. ordem
        $order = array_key_exists('order', $map) ? (array) $map['order'] : null;
        $this->reorder($version, $order);
    }

    /** @param list<string>|null $order null = só compacta as posições */
    private function reorder(ProcessDefinitionVersion $version, ?array $order): void
    {
        $stages = Stage::where('definition_version_id', $version->id)->get()->keyBy('stage_key');
        $current = $stages->sortBy('position')->keys()->all();
        $wanted = array_values(array_filter($order ?? $current, fn ($k) => $stages->has($k)));
        $final = [...$wanted, ...array_values(array_diff($current, $wanted))];
        foreach ($final as $i => $key) {
            if ($stages[$key]->position !== $i) {
                $stages[$key]->update(['position' => $i]);
            }
        }
    }
}
