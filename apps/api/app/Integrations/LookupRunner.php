<?php

namespace App\Integrations;

use App\Forms\FieldCatalog;
use App\Identity\EmployeeDirectory;
use App\Integrations\Rest\RestIntegration;
use App\Models\IntegrationEndpoint;
use App\Packages\IntegrationPackages;

/**
 * Executa a consulta de um campo "axlookup" dos formulários:
 *  - fontes fixas dos pacotes de integração (ex.: AX 2012: tpr, item, purchaseOrder, supplier) → OperationGateway (vínculo REST ou MOCK);
 *  - fontes "map:<chave>" criadas em Mapeamentos → OperationGateway (vínculo REST; inativo falha);
 *  - fontes "api:<identificador>" → endpoint de leitura publicado no catálogo de integrações;
 *  - fonte interna "employee" → cadastro de usuários do BPM (matrícula e gestor sincronizados do Entra).
 */
class LookupRunner
{
    public function __construct(private readonly OperationGateway $gateway, private readonly RestIntegration $rest, private readonly EmployeeDirectory $employees) {}

    /** @return array<string,mixed>|null */
    public function run(string $source, string $value, ?string $processInstanceId = null): ?array
    {
        if ($source === EmployeeDirectory::SOURCE) {
            return $this->employees->lookup($value);
        }
        if (str_starts_with($source, FieldCatalog::API_PREFIX)) {
            return $this->rest->lookup($this->endpoint($source), $value, $processInstanceId);
        }

        return $this->gateway->lookup($this->operation($source), $value, $processInstanceId);
    }

    public function transportName(string $source): string
    {
        if ($source === EmployeeDirectory::SOURCE) {
            return 'BPM:usuarios';
        }
        if (str_starts_with($source, FieldCatalog::API_PREFIX)) {
            return 'REST:'.$this->endpoint($source)->connection->key;
        }

        return $this->gateway->transportName($this->operation($source));
    }

    private function operation(string $source): string
    {
        $def = IntegrationPackages::lookupSources()[$source] ?? BpmOperations::customLookupSources()[$source] ?? null;

        return $def['operation'] ?? throw new IntegrationUnavailable('Fonte de consulta inexistente.', 'not_configured');
    }

    private function endpoint(string $source): IntegrationEndpoint
    {
        $endpoint = IntegrationEndpoint::with('connection')->where('key', substr($source, strlen(FieldCatalog::API_PREFIX)))->first();
        if (! $endpoint || $endpoint->method !== 'GET' || empty($endpoint->lookup['expose'])) {
            throw new IntegrationUnavailable('Consulta não publicada no catálogo de integrações.', 'not_configured');
        }

        return $endpoint;
    }
}
