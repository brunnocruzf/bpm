<?php

namespace App\Packages;

/**
 * Pacote de integração: traz fontes de consulta dos formulários e operações de etapa automática já prontas, com
 * transporte próprio (simulado ou real). O núcleo do BPM só conhece esta interface (M17).
 */
interface IntegrationPackage
{
    /** Chave do pacote em FormPackages (a mesma que a paleta e o catálogo usam para esconder ou mostrar). */
    public function key(): string;

    /** Sistema registrado nas execuções (integration_execution.system). */
    public function system(): string;

    /** @return array<string, array{label:string, operation:string, fields:array<string,string>}> */
    public function lookupSources(): array;

    /** @return array<string, array{label:string, system:string, axOperation:string, inputs:list<string>, outputs:list<string>}> */
    public function serviceOperations(): array;

    /** Operação de escrita: nunca usa leitura direta de banco. */
    public function isWrite(string $operation): bool;

    /** @return list<string> operações fixas do pacote, na ordem do painel de integrações */
    public function fixedOperations(): array;

    /** Operação fixa do pacote (tem transporte configurado)? */
    public function owns(string $operation): bool;

    /** Nome do transporte configurado para a operação (MOCK por padrão). */
    public function configuredTransport(string $operation): string;

    public function transportFor(string $operation): OperationTransport;
}
