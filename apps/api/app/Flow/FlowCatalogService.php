<?php

namespace App\Flow;

use App\Audit\AuditDiff;
use App\Models\ProcessCatalog;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Atualização dos dados do fluxo no catálogo (nome, área, descrição, ícone, prefixo, quem inicia, cancelamento, calendário e bloqueio de
 * publicação). Vem do `PATCH /flows/{key}` e também é usada pelo agente de BPMN para preencher descrição e ícone (ADR-0030, B08), então
 * ambos passam pela mesma regra e pela mesma auditoria (`flow.updated`).
 */
final class FlowCatalogService
{
    /**
     * @param  array<string,mixed>  $data  já validado: name, category, description, instancePrefix, initiatorGroups, requesterCanCancel, blockPublishOnFailingScenarios, calendarId, icon
     */
    public function update(ProcessCatalog $catalog, array $data): ProcessCatalog
    {
        return DB::transaction(function () use ($catalog, $data) {
            $areas = app(CatalogAreas::class);
            $areas->lock();
            $catalog = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            if (array_key_exists('category', $data)) {
                $areas->validate($data['category'], $areas->effective($catalog->category));
            }
            $before = $catalog->only(['name', 'category', 'description', 'icon', 'instance_prefix', 'initiator_groups', 'requester_can_cancel', 'calendar_id', 'block_publish_on_failing_scenarios']);
            $catalog->fill(array_filter([
                'name' => $data['name'] ?? null,
                'category' => $data['category'] ?? null,
                'instance_prefix' => isset($data['instancePrefix']) ? strtoupper($data['instancePrefix']) : null,
            ], fn ($v) => $v !== null));
            if (array_key_exists('description', $data)) {
                $catalog->description = $data['description'];
            }
            if (array_key_exists('initiatorGroups', $data)) {
                $catalog->initiator_groups = $data['initiatorGroups'] ?: null;
            }
            if (array_key_exists('requesterCanCancel', $data)) {
                $catalog->requester_can_cancel = (bool) $data['requesterCanCancel']; // vale na hora, inclusive para solicitações em andamento (N01)
            }
            if (array_key_exists('blockPublishOnFailingScenarios', $data)) {
                $catalog->block_publish_on_failing_scenarios = (bool) $data['blockPublishOnFailingScenarios']; // M04
            }
            if (array_key_exists('calendarId', $data)) {
                $catalog->calendar_id = $data['calendarId'];
            }
            if (array_key_exists('icon', $data)) {
                $catalog->icon = $data['icon']; // propriedade do fluxo: não cria versão nem muda hash; null limpa
            }
            $catalog->save();
            AuditLogger::record('flow.updated', 'process_catalog', $catalog->id, ['fields' => array_keys($data)], diff: AuditDiff::between($before, $catalog->only(array_keys($before))), context: ['object_name' => $catalog->name, 'flow_key' => $catalog->key]);

            return $catalog;
        });
    }
}
