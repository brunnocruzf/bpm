<?php

namespace App\Tour;

use App\Flow\FlowBlueprint as B;
use App\Forms\FormioBuilder as F;
use App\Models\ProcessStageVersion as S;

/**
 * Modelo fixo do exemplo do tour (ADR-0031): cópia desacoplada do Homologação de fornecedor da demonstração. Mudanças no HF do
 * catálogo, ou a falta dele em TMSA e IMS, não a afetam. Sem dado real: nada aqui nomeia pessoa ou empresa verdadeira.
 */
final class HomologacaoExemplo
{
    public const NAME = 'Homologação de fornecedor (exemplo do tour)';

    public const CATEGORY = 'Exemplo do tour';

    /**
     * @param  string  $key  chave do fluxo (tour_<id curto da pessoa>)
     * @param  string  $requestGroup  grupo da etapa de solicitação (existente na organização)
     * @param  string  $reviewGroup  grupo da avaliação (Qualidade quando existe)
     * @return array<string,mixed>
     */
    public static function spec(string $key, string $requestGroup, string $reviewGroup): array
    {
        return [
            'key' => $key,
            'name' => self::NAME,
            'category' => self::CATEGORY,
            'prefix' => 'HF',
            'description' => 'Exemplo do tour guiado: só você o vê e ele não envia e-mail nem chama outros sistemas.',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => $requestGroup],
                [
                    'key' => 'solicitar', 'name' => 'Solicitar homologação', 'type' => S::USER_TASK, 'lane' => $requestGroup,
                    'form' => ['title' => 'Cadastro inicial do fornecedor', 'components' => [
                        F::text('razaoSocial', 'Razão social', ['required' => true]),
                        F::text('cnpj', 'CNPJ', ['required' => true, 'placeholder' => '00.000.000/0000-00']),
                        F::select('categoriaFornecimento', 'Categoria de fornecimento', ['mp' => 'Matéria-prima', 'componente' => 'Componente', 'servico' => 'Serviço'], ['required' => true]),
                        F::file('documentosFornecedor', 'Documentos (contrato social, certidões)'),
                    ]],
                ],
                [
                    'key' => 'avaliar', 'name' => 'Avaliar documentação', 'type' => S::USER_TASK, 'lane' => $reviewGroup, 'config' => ['slaDays' => 5],
                    'form' => ['title' => 'Avaliação documental', 'components' => [
                        F::panel('Fornecedor', array_map([F::class, 'copied'], [F::text('razaoSocial', 'Razão social'), F::text('cnpj', 'CNPJ')])),
                        F::yesNo('aprovado', 'Fornecedor aprovado?', ['required' => true]),
                        F::textarea('parecer', 'Parecer', ['required' => true]),
                    ]],
                ],
                ['key' => 'g_aprovado', 'name' => 'Aprovado?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => $reviewGroup],
                ['key' => 'fim_homologado', 'name' => 'Homologado', 'type' => S::END, 'lane' => $reviewGroup, 'config' => ['result' => 'concluido', 'notify' => [$requestGroup]]],
                ['key' => 'fim_reprovado', 'name' => 'Não homologado', 'type' => S::END, 'lane' => $reviewGroup, 'config' => ['result' => 'encerrado_sem_acao', 'notify' => [$requestGroup]]],
            ],
            'transitions' => [
                ['inicio', 'solicitar'],
                ['solicitar', 'avaliar'],
                ['avaliar', 'g_aprovado'],
                ['g_aprovado', 'fim_homologado', ['when' => B::when(['aprovado' => 'sim']), 'label' => 'Sim']],
                ['g_aprovado', 'fim_reprovado', ['default' => true, 'label' => 'Não']],
            ],
        ];
    }
}
