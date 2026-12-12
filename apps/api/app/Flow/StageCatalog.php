<?php

namespace App\Flow;

use App\Integrations\BpmOperations;
use App\Packages\IntegrationPackages;

/** Operações de integração e resultados de encerramento suportados pelo produto. */
final class StageCatalog
{
    public const END_RESULTS = [
        'concluido' => 'Concluído',
        'nao_procedente' => 'Encerrado — não procedente',
        'reprovado' => 'Reprovado',
        'cancelado' => 'Cancelado',
        'encerrado_sem_acao' => 'Encerrado sem ação',
        'encerramento_administrativo' => 'Encerramento administrativo',
    ];

    /**
     * Operações dos pacotes de integração (resolvem mesmo com o pacote desativado) + etapas automáticas criadas em Integrações → Mapeamentos ("map:<chave>").
     *
     * @return array<string, array{label:string, system:string, axOperation:string, inputs:list<string>, outputs:list<string>, active?:bool}>
     */
    public static function serviceOperations(bool $onlyActive = false): array
    {
        return IntegrationPackages::serviceOperations($onlyActive) + BpmOperations::customServiceOperations();
    }

    /** @return array<string,mixed> */
    public static function describe(): array
    {
        // o catálogo do editor só oferece as operações dos pacotes ativos
        $ops = self::serviceOperations(true);

        return [
            'serviceOperations' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v['label'], 'inputs' => $v['inputs'], 'outputs' => $v['outputs'], 'active' => $v['active'] ?? true], array_keys($ops), $ops),
            'endResults' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v], array_keys(self::END_RESULTS), self::END_RESULTS),
            'conditionOperators' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v], array_keys(ConditionCompiler::OPERATORS), ConditionCompiler::OPERATORS),
        ];
    }
}
