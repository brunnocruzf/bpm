<?php

namespace App\Packages\Ax2012;

use App\Integrations\IntegrationUnavailable;
use App\Packages\FormPackages;
use App\Packages\IntegrationPackage;
use App\Packages\OperationTransport;

/**
 * Pacote "AX 2012" (M17): as consultas e a tarefa de integração do PO 159 sobre o Dynamics AX 2012 R3, com o
 * transporte simulado (MOCK) disponível enquanto não há vínculo no catálogo de integrações. Tudo o que é do AX mora
 * aqui; as chaves (tpr, item, purchaseOrder, supplier e ax.transferAndBlock) continuam resolvendo para não quebrar
 * formulários e fluxos já publicados.
 */
final class Ax2012Package implements IntegrationPackage
{
    public const SYSTEM = 'AX2012R3';

    public const LOOKUP_SOURCES = [
        'tpr' => [
            'label' => 'TPR → Cliente',
            'operation' => 'tpr.lookup',
            'fields' => ['customerCode' => 'Código do cliente', 'customerName' => 'Cliente'],
        ],
        'item' => [
            'label' => 'Código do item → Material',
            'operation' => 'item.lookup',
            'fields' => ['itemDescription' => 'Descrição do material', 'unit' => 'Unidade'],
        ],
        'purchaseOrder' => [
            'label' => 'Ordem de compra',
            'operation' => 'purchaseOrder.lookup',
            'fields' => ['supplierCode' => 'Código do fornecedor', 'supplierName' => 'Fornecedor', 'status' => 'Situação da OC'],
        ],
        'supplier' => [
            'label' => 'Código do fornecedor → Contato',
            'operation' => 'supplier.lookup',
            'fields' => ['supplierName' => 'Fornecedor', 'cnpj' => 'CNPJ', 'contactName' => 'Contato', 'phone' => 'Telefone', 'email' => 'E-mail'],
        ],
    ];

    public const SERVICE_OPERATIONS = [
        'ax.transferAndBlock' => [
            'label' => 'ERP: diário de transferência, marcação da OCDev na OC e bloqueio do item',
            'system' => 'ERP',
            'axOperation' => 'transferAndBlock',
            'inputs' => ['numeroOcdev', 'codigoItem', 'ordemCompra'],
            'outputs' => ['numeroDiarioTransferencia', 'ocdevMarcadaNaOc', 'itemBloqueado'],
        ],
    ];

    public const WRITE_OPERATIONS = ['transferAndBlock'];

    public function key(): string
    {
        return FormPackages::AX2012;
    }

    public function system(): string
    {
        return self::SYSTEM;
    }

    public function lookupSources(): array
    {
        return self::LOOKUP_SOURCES;
    }

    public function serviceOperations(): array
    {
        return self::SERVICE_OPERATIONS;
    }

    public function isWrite(string $operation): bool
    {
        return in_array($operation, self::WRITE_OPERATIONS, true);
    }

    public function fixedOperations(): array
    {
        return array_keys($this->transports());
    }

    public function owns(string $operation): bool
    {
        return in_array($operation, $this->fixedOperations(), true);
    }

    public function configuredTransport(string $operation): string
    {
        return (string) ($this->transports()[$operation] ?? 'MOCK');
    }

    public function transportFor(string $operation): OperationTransport
    {
        $name = $this->configuredTransport($operation);

        return match ($name) {
            'MOCK' => app(MockAxTransport::class),
            'REST_FACADE', 'AIF_WCF', 'SQL_READONLY_VIEW' => new UnconfiguredAxTransport($name),
            default => throw new IntegrationUnavailable("Transporte desconhecido para $operation.", 'not_configured'),
        };
    }

    /** As chaves têm ponto: não dá para usar config("...$operation"). @return array<string,string> */
    private function transports(): array
    {
        return (array) config('bpm.ax.transports');
    }
}
