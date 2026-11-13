<?php

namespace App\Integrations;

use App\Integrations\Rest\RestIntegration;
use App\Models\IntegrationBinding;
use App\Models\IntegrationExecution;
use App\Packages\IntegrationPackages;
use App\Packages\OperationTransport;
use App\Support\Correlation;
use App\Support\Masker;
use Throwable;

/**
 * Adaptador único das operações de integração (consultas dos formulários e etapas automáticas). Toda chamada
 * é registrada em integration_execution com dados mascarados.
 *
 * Vínculo ativo no catálogo de integrações (Administração → Integrações → Mapeamentos) tem prioridade: a operação
 * passa a chamar o endpoint REST vinculado, com de/para de entrada e saída. Sem vínculo, as operações fixas de um
 * pacote de integração (ex.: AX 2012) usam o transporte configurado do pacote (MOCK por padrão) e as demais falham.
 */
class OperationGateway
{
    /** Vínculo ativo da operação com um endpoint do catálogo (ou null). */
    public function binding(string $operation): ?IntegrationBinding
    {
        return IntegrationBinding::with('endpoint.connection')->where('operation', $operation)->where('enabled', true)->first();
    }

    /** Nome do transporte efetivo (exibido nas consultas e no painel). Mapeamento personalizado sem vínculo ativo: INATIVO. */
    public function transportName(string $operation): string
    {
        $binding = $this->binding($operation);
        if ($binding?->endpoint) {
            return 'REST:'.$binding->endpoint->connection->key;
        }

        return BpmOperations::isFixed($operation) ? $this->transportFor($operation)->name() : 'INATIVO';
    }

    /** Transporte configurado de uma operação fixa. */
    public static function configuredTransport(string $operation): string
    {
        return IntegrationPackages::owning($operation)?->configuredTransport($operation) ?? 'MOCK';
    }

    public function transportFor(string $operation): OperationTransport
    {
        $package = IntegrationPackages::owning($operation);
        if (! $package) {
            // mapeamento personalizado: não há dados simulados; inativo, falha (nunca inventa resultado)
            throw new IntegrationUnavailable("O mapeamento \"$operation\" está inativo: ative-o em Integrações → Mapeamentos.", 'not_configured');
        }

        return $package->transportFor($operation);
    }

    /** @return array<string,mixed>|null */
    public function lookup(string $operation, string $value, ?string $processInstanceId = null): ?array
    {
        if ($binding = $this->binding($operation)) {
            return app(RestIntegration::class)->lookupBound($binding, $value, $processInstanceId);
        }
        $transport = $this->transportFor($operation);
        $started = hrtime(true);
        try {
            $result = $transport->lookup($operation, $value);
            $this->record($operation, $transport->name(), ['value' => $value], $result, $result === null ? 'not_found' : 'success', $started, null, $processInstanceId);

            return $result;
        } catch (Throwable $e) {
            $reason = $e instanceof IntegrationUnavailable ? $e->reason : 'error';
            $this->record($operation, $transport->name(), ['value' => $value], ['error' => Masker::error($e)], $reason, $started, null, $processInstanceId);
            throw $e instanceof IntegrationUnavailable ? $e : new IntegrationUnavailable('Não foi possível consultar o sistema externo. Tente de novo; se continuar, avise quem administra as integrações.', 'error');
        }
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function execute(string $operation, array $payload, string $idempotencyKey, ?string $processInstanceId = null): array
    {
        if ($binding = $this->binding($operation)) {
            return app(RestIntegration::class)->executeBound($binding, $payload, $idempotencyKey, $processInstanceId);
        }
        $transport = $this->transportFor($operation);
        if (IntegrationPackages::owning($operation)?->isWrite($operation) && $transport->name() === 'SQL_READONLY_VIEW') {
            // Escritas em sistema externo nunca usam SQL direto (seção 7.2).
            throw new IntegrationUnavailable('Esta operação não pode gravar no sistema externo por SQL. Use uma operação de integração que grave pela API do sistema.', 'not_configured');
        }
        $started = hrtime(true);
        try {
            $result = $transport->execute($operation, $payload, $idempotencyKey);
            $this->record($operation, $transport->name(), $payload, $result, 'success', $started, $idempotencyKey, $processInstanceId);

            return $result;
        } catch (Throwable $e) {
            $reason = $e instanceof IntegrationUnavailable ? $e->reason : 'error';
            $this->record($operation, $transport->name(), $payload, ['error' => Masker::error($e)], $reason, $started, $idempotencyKey, $processInstanceId);
            throw $e instanceof IntegrationUnavailable ? $e : new IntegrationUnavailable('Não foi possível concluir a operação no sistema externo. Tente de novo; se continuar, avise quem administra as integrações.', 'error');
        }
    }

    private function record(string $operation, string $transport, array $request, ?array $response, string $result, int $started, ?string $key, ?string $instanceId): void
    {
        $attempt = $key ? IntegrationExecution::where('idempotency_key', $key)->count() + 1 : 1;
        IntegrationExecution::create([
            'system' => IntegrationPackages::owning($operation)?->system() ?? 'externo',
            'operation' => $operation,
            'transport' => $transport,
            'idempotency_key' => $key,
            'request_masked' => Masker::mask($request),
            'response_masked' => $response === null ? null : Masker::mask($response),
            'result' => $result,
            'attempt' => $attempt,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'correlation_id' => Correlation::id(),
            'process_instance_id' => $instanceId,
            'created_at' => now('UTC'),
        ]);
    }
}
