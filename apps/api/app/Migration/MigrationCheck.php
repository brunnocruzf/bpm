<?php

namespace App\Migration;

use App\Approval\MultiApproval;
use App\Flow\VersionDiff;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\TaskProjection;
use Illuminate\Database\Eloquent\Builder;

/**
 * N14: a nova versão pode ser aplicada às solicitações em andamento da versão atual?
 * Compatível = mesmas etapas e rotas (texto, prazo, responsável, notificações e campos novos opcionais mudam à vontade).
 * Incompatível = etapa removida ou de outro tipo, rota alterada, aprovação múltipla com outro modo ou campo novo
 * obrigatório numa etapa em que há tarefa aberta.
 */
class MigrationCheck
{
    public function __construct(private readonly VersionDiff $diff) {}

    /**
     * @return array{fromVersion:?int,toVersion:int,runningCount:int,compatible:bool,reasons:list<array{code:string,text:string,count:int}>,changes:list<array{kind:string,title:string,detail:string}>}
     */
    public function for(ProcessCatalog $catalog, ProcessDefinitionVersion $to): array
    {
        $from = $this->baseline($catalog, $to);
        $out = ['fromVersion' => $from?->version, 'toVersion' => $to->version, 'runningCount' => 0, 'compatible' => true, 'reasons' => [], 'changes' => []];
        if (! $from) {
            return $out;
        }
        $running = self::running($from)->count();
        $out['runningCount'] = $running;
        $diff = $this->diff->compare($to, $from);
        $reasons = [];
        foreach ($diff['sections'] as $section) {
            foreach ($section['items'] as $item) {
                $stageKey = $item['stageKey'] ?? null;
                if ($item['kind'] === 'removed' && ($item['formKey'] ?? null) === null) {
                    $reasons[] = ['code' => 'stage_removed', 'text' => 'Etapa removida: «'.$item['title'].'»', 'count' => $running];
                } elseif ($item['kind'] === 'route_changed' && $item['incompatible']) {
                    $reasons[] = ['code' => 'route_changed', 'text' => 'Rota alterada: '.$item['title'].' · '.$item['detail'], 'count' => $running];
                } elseif ($item['kind'] === 'changed' && $item['incompatible'] && $stageKey) {
                    $reasons[] = ['code' => 'stage_type', 'text' => 'Tipo da etapa alterado: «'.$item['title'].'»', 'count' => $running];
                } elseif (($item['kind'] === 'field_required' || ($item['kind'] === 'field_added' && str_contains((string) $item['detail'], 'obrigatório'))) && $stageKey) {
                    $open = $this->openAt($from, $stageKey);
                    if ($open > 0) {
                        $reasons[] = ['code' => 'required_field', 'text' => 'Campo novo obrigatório em etapa já aberta: '.$item['title'], 'count' => $open];
                    } else {
                        $out['changes'][] = ['kind' => $item['kind'], 'title' => $item['title'], 'detail' => $item['detail']];
                    }
                } else {
                    $out['changes'][] = ['kind' => $item['kind'], 'title' => $item['title'], 'detail' => $item['detail']];
                }
            }
        }
        array_push($reasons, ...$this->configReasons($from, $to, $running));
        $out['reasons'] = $reasons;
        $out['compatible'] = $reasons === [];

        return $out;
    }

    /** Versão cujas solicitações seriam migradas: a publicada hoje (a nova ainda é rascunho) ou, para uma publicada, a anterior. */
    public function baseline(ProcessCatalog $catalog, ProcessDefinitionVersion $to): ?ProcessDefinitionVersion
    {
        if ($to->isDraft()) {
            return $catalog->publishedVersion;
        }

        return ProcessDefinitionVersion::where('catalog_id', $catalog->id)->where('version', '<', $to->version)
            ->whereIn('status', [ProcessDefinitionVersion::STATUS_PUBLISHED, ProcessDefinitionVersion::STATUS_RETIRED])->orderByDesc('version')->first();
    }

    /** @return Builder<ProcessInstance> solicitações reais em andamento nessa versão */
    public static function running(ProcessDefinitionVersion $version): Builder
    {
        return ProcessInstance::real()->where('definition_version_id', $version->id)
            ->whereNotIn('status', [ProcessInstance::COMPLETED, ProcessInstance::CANCELLED])
            ->whereNull('cancel_requested_at')->whereNotNull('engine_process_instance_id');
    }

    private function openAt(ProcessDefinitionVersion $from, string $stageKey): int
    {
        return TaskProjection::where('stage_key', $stageKey)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])
            ->whereIn('process_instance_id', self::running($from)->select('id'))->distinct()->count('process_instance_id');
    }

    /**
     * Mudanças que o diff não vê: aprovação múltipla com outro modo ou ligada/desligada, e elemento do motor com outro id.
     *
     * @return list<array{code:string,text:string,count:int}>
     */
    private function configReasons(ProcessDefinitionVersion $from, ProcessDefinitionVersion $to, int $running): array
    {
        $old = ProcessStageVersion::where('definition_version_id', $from->id)->get()->keyBy('stage_key');
        $new = ProcessStageVersion::where('definition_version_id', $to->id)->get()->keyBy('stage_key');
        $out = [];
        foreach ($old as $key => $o) {
            $n = $new[$key] ?? null;
            if (! $n) {
                continue;
            }
            $oa = MultiApproval::of($o);
            $na = MultiApproval::of($n);
            if (($oa === null) !== ($na === null) || ($oa && $na && $oa['mode'] !== $na['mode'])) {
                $out[] = ['code' => 'approval_changed', 'text' => 'Aprovação múltipla alterada na etapa «'.$n->name.'»: o modo ou o tipo da etapa mudou', 'count' => $running];
            }
            if ($o->element_id !== $n->element_id) {
                $out[] = ['code' => 'stage_type', 'text' => 'A etapa «'.$n->name.'» mudou de elemento no processo', 'count' => $running];
            }
        }

        return $out;
    }
}
