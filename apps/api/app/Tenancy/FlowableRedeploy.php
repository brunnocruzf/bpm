<?php

namespace App\Tenancy;

use App\Engine\FlowableRestClient;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\Tenant;
use App\Support\AuditLogger;
use Throwable;

/**
 * Decisão D6 do roadmap: reimplanta no Flowable, com o tenantId, a definição ATIVA (versão publicada vigente) de cada fluxo.
 * O Flowable não permite reescrever o tenant de um deployment já feito; o que se faz é um deployment NOVO (mesmo nome, mesmo BPMN,
 * agora com tenantId) e apontar a versão para ele. O deployment antigo fica intacto no engine, e os ids anteriores ficam na auditoria
 * (engine.tenant_redeployed) para reverter. Instâncias em andamento continuam na definição antiga: não têm tenantId e pertencem ao
 * tenant legado (FlowableRestClient::ownedByTenant). É idempotente: rodar de novo reaproveita o deployment que já existe.
 */
final class FlowableRedeploy
{
    public function __construct(private readonly FlowableRestClient $engine) {}

    /** @return list<array<string, mixed>> */
    public function plan(Tenant $tenant): array
    {
        $rows = [];
        foreach (ProcessCatalog::query()->whereNotNull('current_published_version_id')->orderBy('key')->get() as $catalog) {
            $version = ProcessDefinitionVersion::query()->find($catalog->current_published_version_id);
            if ($version === null || $version->engine_definition_id === null || $version->bpmn_xml === null) {
                continue;
            }
            $name = self::deploymentName($catalog, $version);
            $existing = $this->existing($tenant, $name);
            $rows[] = [
                'catalogKey' => $catalog->key,
                'versionId' => $version->id,
                'version' => $version->version,
                'deploymentName' => $name,
                'currentDeploymentId' => $version->engine_deployment_id,
                'tenantDeploymentId' => $existing['deploymentId'] ?? null,
                'runningInstances' => ProcessInstance::query()->where('definition_version_id', $version->id)->where('status', ProcessInstance::RUNNING)->count(),
                'state' => $existing === null ? 'pending' : ($existing['deploymentId'] === $version->engine_deployment_id ? 'done' : 'deployed_not_linked'),
            ];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> o plano, com o resultado de cada fluxo */
    public function apply(Tenant $tenant): array
    {
        $client = $this->engine->asTenant((string) $tenant->id);
        $result = [];
        foreach ($this->plan($tenant) as $row) {
            if ($row['state'] === 'done') {
                $result[] = $row + ['result' => 'unchanged'];

                continue;
            }
            $version = ProcessDefinitionVersion::query()->findOrFail($row['versionId']);
            $deployed = $row['tenantDeploymentId'] !== null
                ? $client->findDeploymentByName($row['deploymentName'])
                : $client->deploy($row['deploymentName'], $row['catalogKey'].'.bpmn20.xml', (string) $version->bpmn_xml);
            if ($deployed === null) {
                $result[] = $row + ['result' => 'failed'];

                continue;
            }
            $previous = ['deploymentId' => $version->engine_deployment_id, 'definitionId' => $version->engine_definition_id];
            $version->forceFill(['engine_deployment_id' => $deployed['deploymentId'], 'engine_definition_id' => $deployed['definitionId']])->save();
            AuditLogger::record('engine.tenant_redeployed', 'process_definition_version', $version->id, [
                'key' => $row['catalogKey'], 'version' => $version->version, 'tenantId' => $tenant->id,
                'previousDeploymentId' => $previous['deploymentId'], 'previousDefinitionId' => $previous['definitionId'],
                'deploymentId' => $deployed['deploymentId'], 'definitionId' => $deployed['definitionId'],
            ]);
            $result[] = $row + ['result' => 'redeployed'];
        }

        return $result;
    }

    /** Mesmo nome que o PublishService usa na publicação: o deployment novo é o mesmo conteúdo, com o tenant. */
    private static function deploymentName(ProcessCatalog $catalog, ProcessDefinitionVersion $version): string
    {
        return substr("{$catalog->key}:v{$version->version}:".substr((string) $version->hash, 0, 12), 0, 120);
    }

    /** @return array{deploymentId: string, definitionId: string}|null null também quando o engine não responde (aí o plano marca pending) */
    private function existing(Tenant $tenant, string $name): ?array
    {
        try {
            return $this->engine->asTenant((string) $tenant->id)->findDeploymentByName($name);
        } catch (Throwable) {
            return null;
        }
    }
}
