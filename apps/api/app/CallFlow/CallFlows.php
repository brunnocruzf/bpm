<?php

namespace App\CallFlow;

use App\Models\InstanceLink;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\User;
use App\Notifications\Notifier;
use App\Runtime\InstanceService;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Executa a etapa "Chamar fluxo" (N12) para um job do motor: abre a solicitação filha uma única vez, espera o fim dela
 * (se a etapa pede) e traz os campos de saída de volta para a mãe.
 */
class CallFlows
{
    public function __construct(private readonly InstanceService $instances) {}

    /**
     * @param  array<string,mixed>  $job
     * @return array{done:bool,outputs:array<string,mixed>,message:?string}
     */
    public function run(ProcessInstance $parent, ProcessStageVersion $stage, array $job): array
    {
        $cfg = CallFlowConfig::of($stage) ?? throw new RuntimeException('Etapa sem chamada de fluxo.');
        $link = InstanceLink::where('parent_instance_id', $parent->id)->where('job_key', (string) $job['id'])->first() ?? $this->reserve($parent, $stage, $cfg, (string) $job['id']);
        if ($link->child_instance_id === null) {
            $link = $this->open($link, $parent, $stage, $cfg);
        }
        if (! $cfg['wait']) {
            return ['done' => true, 'outputs' => [], 'message' => null];
        }

        $child = ProcessInstance::findOrFail($link->child_instance_id);
        if ($child->status === ProcessInstance::COMPLETED) {
            return ['done' => true, 'outputs' => $this->bringBack($link, $parent, $child, $cfg), 'message' => null];
        }
        if (in_array($child->status, [ProcessInstance::CANCELLED, ProcessInstance::ERROR], true)) {
            if ($link->status !== InstanceLink::CANCELLED) {
                $link->update(['status' => InstanceLink::CANCELLED, 'finished_at' => now('UTC')]);
                AuditLogger::record('call_flow.child_cancelled', 'instance_link', $link->id, ['childNumber' => $child->number, 'stageName' => $stage->name], $parent->id, context: ['stage_key' => $stage->stage_key]);
                app(Notifier::class)->callFlowFailed($parent, $stage->name, 'link:'.$link->id, $stage->stage_key);
            }

            return ['done' => false, 'outputs' => [], 'message' => 'A solicitação filha '.$child->number.' foi cancelada. A etapa segue esperando uma providência.'];
        }

        return ['done' => false, 'outputs' => [], 'message' => 'Aguardando a solicitação filha '.$child->number.'.'];
    }

    /** Linha do job reservada antes de abrir a filha: a restrição única impede duas filhas para o mesmo job. */
    private function reserve(ProcessInstance $parent, ProcessStageVersion $stage, array $cfg, string $jobKey): InstanceLink
    {
        $version = CallFlowConfig::targetVersion($cfg) ?? throw new RuntimeException('O fluxo chamado não tem versão publicada e implantada.');
        try {
            return InstanceLink::create([
                'parent_instance_id' => $parent->id, 'stage_version_id' => $stage->id, 'stage_key' => $stage->stage_key, 'stage_name' => $stage->name,
                'job_key' => $jobKey, 'child_flow_key' => (string) $cfg['flowKey'], 'child_version' => $version->version, 'wait' => $cfg['wait'],
                'status' => InstanceLink::RUNNING, 'created_at' => now('UTC'),
            ]);
        } catch (UniqueConstraintViolationException) {
            return InstanceLink::where('parent_instance_id', $parent->id)->where('job_key', $jobKey)->firstOrFail();
        }
    }

    /** @param array<string,mixed> $cfg */
    private function open(InstanceLink $link, ProcessInstance $parent, ProcessStageVersion $stage, array $cfg): InstanceLink
    {
        $version = CallFlowConfig::targetVersion(array_merge($cfg, ['version' => $link->child_version])) ?? throw new RuntimeException('O fluxo chamado não tem versão publicada e implantada.');
        $data = [];
        foreach ($cfg['inputs'] as $pair) {
            $value = ($parent->data ?? [])[$pair['from']] ?? null;
            if ($value !== null && $value !== '') {
                $data[$pair['to']] = $value;
            }
        }
        // a filha é aberta em nome de quem abriu a mãe; a permissão de iniciar o fluxo vale na configuração da etapa, não aqui
        $requester = User::find($parent->requester_id) ?? throw new RuntimeException('Quem abriu a solicitação mãe não existe mais.');
        try {
            $child = $this->instances->open($requester, $version->catalog, $version, $data);
        } catch (ApiProblem $e) {
            throw new RuntimeException('Não foi possível abrir a solicitação filha: '.$e->getMessage());
        }
        DB::transaction(function () use ($link, $child, $parent, $stage, $version) {
            $link->update(['child_instance_id' => $child->id]);
            AuditLogger::record('call_flow.started', 'instance_link', $link->id, [
                'childId' => $child->id, 'childNumber' => $child->number, 'childFlowKey' => $link->child_flow_key, 'childFlowName' => $version->catalog->name,
                'childVersion' => $version->version, 'stageName' => $stage->name, 'wait' => $link->wait,
            ], $parent->id, context: ['stage_key' => $stage->stage_key, 'object_name' => $child->number]);
        });

        return $link->fresh();
    }

    /**
     * Traz da filha para a mãe os campos mapeados (uma vez só) e devolve os valores escalares para o motor.
     *
     * @param  array<string,mixed>  $cfg
     * @return array<string,mixed>
     */
    private function bringBack(InstanceLink $link, ProcessInstance $parent, ProcessInstance $child, array $cfg): array
    {
        $outputs = [];
        foreach ($cfg['outputs'] as $pair) {
            $value = ($child->data ?? [])[$pair['from']] ?? null;
            if ($value !== null) {
                $outputs[$pair['to']] = $value;
            }
        }
        if (! $link->outputs_applied) {
            DB::transaction(function () use ($link, $parent, $child, $outputs) {
                $locked = ProcessInstance::whereKey($parent->id)->lockForUpdate()->firstOrFail();
                $locked->update(['data' => array_merge($locked->data ?? [], $outputs)]);
                $link->update(['status' => InstanceLink::FINISHED, 'outputs_applied' => true, 'finished_at' => now('UTC')]);
                AuditLogger::record('call_flow.finished', 'instance_link', $link->id, [
                    'childId' => $child->id, 'childNumber' => $child->number, 'stageName' => $link->stage_name, 'outputs' => array_keys($outputs),
                ], $parent->id, context: ['stage_key' => $link->stage_key, 'object_name' => $child->number]);
            });
        }

        return array_filter($outputs, fn ($v) => is_scalar($v));
    }
}
