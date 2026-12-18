<?php

namespace Database\Seeders\Blueprints;

use App\Flow\AssignmentRule;
use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Models\ProcessStageVersion as S;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * FOR-1264 — Adiantamento de fornecedores (migrado do portal antigo).
 *
 * Instalado pela migration 2026_11_16_000200 (bases existentes) e pelo DatabaseSeeder (instalação nova).
 * Premissas [VALIDAR]:
 *  - membros dos seis grupos: o administrador associa os grupos do Entra; nenhum membro é criado aqui;
 *  - prefixo (ADF) e categoria (Financeiro) são sugestões, ficam em constantes;
 *  - aprova o gestor imediato do Entra (ADR-0020); ADTO_GESTOR é a contingência quando o solicitante não tem
 *    gestor e precisa ter membros. O formulário não tem campo de aprovador;
 *  - quem abriu a solicitação não assume nem conclui nenhuma das três aprovações (config.separation); se for o único
 *    membro do grupo que poderia aprovar, a tarefa sobe uma alçada (CONTINGENCIA): o gestor imediato cai em
 *    ADTO_GESTOR, o Gestor Financeiro em ADTO_DIRETORIA e a Diretoria em ADTO_DIRETORIA_CONTINGENCIA, para que
 *    ninguém aprove abaixo da alçada exigida. Os membros de ADTO_DIRETORIA_CONTINGENCIA são definidos pela área;
 *  - alçadas do portal: acima de R$ 4.999,99, o Gestor Financeiro; acima de R$ 100.000,00, também a Diretoria;
 *  - um só grupo (ADTO_FINANCEIRO) faz a avaliação fiscal e o registro do pagamento;
 *  - o comprovante do pagamento é obrigatório só quando o solicitante marcou "Sim" em "Comprovante de pagamento
 *    obrigatório?" (no registro, o campo só aparece nesse caso);
 *  - sem prazo por etapa (o portal não tinha) e sem integração de escrita no AX;
 *  - o cancelamento é o "Cancelar solicitação" do BPM (N01): o solicitante cancela até a primeira aprovação ser
 *    concluída; depois disso, quem tem a permissão de gerenciar processos;
 *  - validações novas (fim da compensação depois do início, percentual de 1 a 100) e a data do pagamento "hoje ou
 *    depois" dependem do que o motor de formulários já faz: a faixa do percentual vale no servidor; as datas não
 *    têm regra relativa e ficam sem validação;
 *  - a OC é consultada só pelo número (a consulta do AX não filtra por fornecedor); o fornecedor da OC aparece
 *    para conferência;
 *  - não há migração de solicitações antigas: o portal e o BPM convivem até a data de corte.
 */
final class For1264
{
    public const KEY = 'for1264_adiantamento_fornecedores';

    public const PREFIX = 'ADF';

    public const CATEGORY = 'Financeiro';

    /** Alçadas em reais: o valor precisa ser MAIOR que o limite para exigir a aprovação. */
    public const LIMITE_GESTOR_FINANCEIRO = 4999.99;

    public const LIMITE_DIRETORIA = 100000;

    /** Grupo que recebe cada aprovação quando quem abriu a solicitação seria o único a poder aprová-la: sobe uma alçada. */
    public const CONTINGENCIA = [
        'aprovar_gestor' => 'ADTO_GESTOR',
        'aprovar_financeiro' => 'ADTO_DIRETORIA',
        'aprovar_diretoria' => 'ADTO_DIRETORIA_CONTINGENCIA',
    ];

    public const GROUPS = [
        'ADTO_SOLICITANTE' => ['Solicitante — Adiantamento', 'FOR-1264: abre solicitações de adiantamento'],
        'ADTO_GESTOR' => ['Gestor — Adiantamento', 'FOR-1264: aprova quando o solicitante não tem gestor imediato ou quando o gestor imediato é quem abriu a solicitação; precisa ter membros'],
        'ADTO_GESTOR_FINANCEIRO' => ['Gestor Financeiro — Adiantamento', 'FOR-1264: aprova adiantamentos acima de R$ 4.999,99 (no portal: "Form-1264 Gestor Financeiro")'],
        'ADTO_DIRETORIA' => ['Diretoria — Adiantamento', 'FOR-1264: aprova adiantamentos acima de R$ 100.000,00 (no portal: "Form-1264 Diretoria") e, em contingência, os abertos pelo Gestor Financeiro'],
        'ADTO_DIRETORIA_CONTINGENCIA' => ['Contingência da Diretoria — Adiantamento', 'FOR-1264: aprova quando quem abriu a solicitação é o único membro da Diretoria; membros definidos pela área'],
        'ADTO_FINANCEIRO' => ['Financeiro — Adiantamento', 'FOR-1264: avaliação fiscal e registro do pagamento (no portal: responsáveis do formulário 1264)'],
    ];

    /**
     * Cria os grupos e o fluxo publicado (idempotente). Se o fluxo já existe e o blueprint mudou, publica uma nova
     * versão. Sem usuário para autoria, não cria nem atualiza o fluxo.
     */
    public static function install(): ?ProcessCatalog
    {
        foreach (self::GROUPS as $key => [$name, $description]) {
            BpmGroup::firstOrCreate(['key' => $key], ['name' => $name, 'description' => $description]);
        }

        $owner = User::where('username', 'designer')->first()
            ?? User::where('auth_source', User::SOURCE_SUPERADMIN)->first()
            ?? User::orderBy('created_at')->first();
        if (! $owner) {
            return ProcessCatalog::where('key', self::KEY)->first();
        }
        $publisher = User::where('username', 'publisher')->first() ?? $owner;

        if ($catalog = ProcessCatalog::where('key', self::KEY)->first()) {
            // Já instalado: publica nova versão só quando o blueprint mudou (instâncias abertas seguem na versão delas).
            if (! B::differs($catalog, self::spec())) {
                return $catalog;
            }
            if ($catalog->draftVersion()) {
                Log::warning('FOR-1264: há rascunho em edição; a atualização pelo blueprint não foi aplicada.');

                return $catalog;
            }
            $version = B::newVersion($catalog, self::spec(), $owner);
        } else {
            $catalog = B::create(self::spec(), $owner);
            $version = $catalog->latestVersion();
        }

        try {
            app(PublishService::class)->publish($version, $publisher);
        } catch (Throwable $e) {
            // política de publicação do ambiente (ex.: publicador distinto): o rascunho fica para publicar pela tela
            Log::warning("FOR-1264 v{$version->version} criado como rascunho; publique pelo editor.", ['error' => $e->getMessage()]);
        }

        return $catalog->fresh();
    }

    /** Moeda em R$: número com duas casas, mostrado como moeda (o mesmo desenho do componente "Moeda" do editor). */
    private static function moeda(string $key, string $label, array $o = [], ?float $min = null): array
    {
        $c = F::number($key, $label, $o);
        $c['decimalLimit'] = 2;
        $c['prefix'] = 'R$ ';
        $c['properties'] = ['tmsaDisplay' => 'currency'];
        if ($min !== null) {
            $c['validate']['min'] = $min;
        }

        return $c;
    }

    /** @return array<string,mixed> regra de saída "valor acima do limite" */
    private static function acima(float|int $limite): array
    {
        return ['match' => 'all', 'rules' => [['field' => 'valorAdiantamento', 'operator' => 'gt', 'value' => $limite]]];
    }

    public static function spec(): array
    {
        // Abertura: cada campo é construído uma vez; as etapas seguintes mostram a cópia somente leitura.
        $fornecedor = F::lookup('codigoFornecedor', 'Código do fornecedor', 'supplier',
            ['supplierName' => 'nomeFornecedor', 'cnpj' => 'cnpjFornecedor'],
            ['required' => true, 'maxLength' => 30, 'description' => 'Digite o código do fornecedor no ERP e consulte para confirmar o nome e o CNPJ.']);
        $nomeFornecedor = F::text('nomeFornecedor', 'Fornecedor', ['disabled' => true]);
        $cnpjFornecedor = F::text('cnpjFornecedor', 'CNPJ do fornecedor', ['disabled' => true]);
        $nomeContato = F::text('nomeContato', 'Nome do contato', ['required' => true, 'maxLength' => 120]);
        $telefoneContato = F::text('telefoneContato', 'Telefone do contato', ['required' => true, 'maxLength' => 30]);
        $emailContato = ['type' => 'email'] + F::text('emailContato', 'E-mail do contato', ['required' => true, 'maxLength' => 160]);

        $numeroOc = F::lookup('numeroOc', 'Nº da ordem de compra (OC)', 'purchaseOrder',
            ['supplierName' => 'fornecedorOc'],
            ['required' => true, 'maxLength' => 30, 'description' => 'Digite o número da OC e consulte. Confira se o fornecedor da OC é o mesmo do adiantamento.']);
        $fornecedorOc = F::text('fornecedorOc', 'Fornecedor da OC', ['disabled' => true]);
        $projeto = F::text('projeto', 'Projeto', ['maxLength' => 120]);
        $especificacao = F::radio('especificacaoCompra', 'Tipo da compra', ['produto' => 'Produto', 'servico' => 'Serviço'], ['required' => true]);
        $tipoServico = F::text('codigoTipoServico', 'Código do tipo de serviço', ['required' => true, 'maxLength' => 30, 'when' => ['especificacaoCompra' => 'servico']]);

        $dataPagamento = F::date('dataPagamento', 'Data do pagamento', ['required' => true]);
        $valor = self::moeda('valorAdiantamento', 'Valor do adiantamento (R$)', ['required' => true, 'description' => 'Valor em reais, maior que zero. Define quem precisa aprovar.'], 0.01);
        $inicioCompensacao = F::date('inicioCompensacao', 'Início da compensação', ['required' => true]);
        $fimCompensacao = F::date('fimCompensacao', 'Fim da compensação', ['required' => true, 'description' => 'Deve ser igual ou posterior ao início.']);
        $percentual = F::number('percentualNfCompensar', '% da NF a compensar', ['required' => true, 'description' => 'De 1 a 100.']);
        $percentual['decimalLimit'] = 2;
        $percentual['properties'] = ['tmsaDisplay' => 'percent'];
        $percentual['validate'] += ['min' => 1, 'max' => 100];
        $metodo = F::radio('metodoPagamento', 'Método de pagamento', ['deposito' => 'Depósito', 'boleto' => 'Boleto'], ['required' => true]);
        $boleto = F::file('boleto', 'Boleto', ['required' => true, 'multiple' => false, 'when' => ['metodoPagamento' => 'boleto']]);

        $garantia = F::select('garantia', 'Garantia', [
            'carta_fianca' => 'Carta fiança',
            'seguro_garantia' => 'Seguro garantia',
            'nota_promissoria' => 'Nota promissória',
            'dispensa_garantia' => 'Dispensa de garantia',
        ], ['required' => true]);
        $garantia['defaultValue'] = 'dispensa_garantia';
        // obrigatório quando a garantia não é a dispensa: uma condição por valor, qualquer uma basta
        $documentoGarantia = F::file('documentoGarantia', 'Documento da garantia', [
            'required' => true,
            'description' => 'Anexe a carta fiança, o seguro garantia ou a nota promissória.',
            'whenAny' => ['garantia' => 'carta_fianca'],
        ]);
        $documentoGarantia['conditional']['conditions'] = array_map(
            fn (string $v) => ['component' => 'garantia', 'operator' => 'isEqual', 'value' => $v],
            ['carta_fianca', 'seguro_garantia', 'nota_promissoria'],
        );

        $justificativa = F::textarea('justificativa', 'Justificativa', ['required' => true]);
        $observacao = F::textarea('observacao', 'Observação');
        $comprovanteObrigatorio = F::radio('necessarioComprovante', 'Comprovante de pagamento obrigatório?', ['sim' => 'Sim', 'nao' => 'Não'], [
            'required' => true,
            'description' => 'Define se o comprovante de pagamento é obrigatório no registro do pagamento.',
        ]);

        $criadoPor = F::text('criadoPor', 'Criado por');
        $criadoEm = F::date('criadoEm', 'Criado em');
        $numero = F::text('numeroSolicitacao', 'Nº da solicitação');

        /** Os painéis da solicitação; $copy = true mostra tudo somente leitura (etapas depois da abertura). */
        $painelSolicitacao = function (bool $copy) use (
            $criadoPor, $criadoEm, $numero, $fornecedor, $nomeFornecedor, $cnpjFornecedor, $nomeContato, $telefoneContato, $emailContato,
            $numeroOc, $fornecedorOc, $projeto, $especificacao, $tipoServico, $dataPagamento, $valor, $inicioCompensacao, $fimCompensacao,
            $percentual, $metodo, $boleto, $garantia, $documentoGarantia, $justificativa, $observacao, $comprovanteObrigatorio,
        ): array {
            // a cópia somente leitura não repete as instruções de preenchimento (só a do comprovante, que explica a etapa de pagamento)
            $c = function (array $component) use ($copy): array {
                if (! $copy) {
                    return $component;
                }
                $copied = F::copied($component);
                if ($copied['key'] === 'valorAdiantamento') {
                    $copied['description'] = 'Define quem precisa aprovar.';
                } elseif ($copied['key'] !== 'necessarioComprovante') {
                    unset($copied['description']);
                }

                return $copied;
            };
            $solicitante = $copy
                ? [F::columns([[F::copied($numero)], [F::copied($criadoPor)], [F::copied($criadoEm)]])]
                : [F::columns([
                    [F::auto('criadoPor', 'Criado por', 'instance.requesterName')],
                    [F::auto('criadoEm', 'Criado em', 'instance.startedAt')],
                    [F::auto('numeroSolicitacao', 'Nº da solicitação', 'instance.number')],
                ])];

            return [
                F::panel('Solicitante', $solicitante, ['key' => 'panel_solicitante']),
                F::panel('Fornecedor', [
                    F::columns([[$c($fornecedor)], [$c($nomeFornecedor)], [$c($cnpjFornecedor)]]),
                    F::columns([[$c($nomeContato)], [$c($telefoneContato)], [$c($emailContato)]]),
                ], ['key' => 'panel_fornecedor']),
                F::panel('Compra', [
                    F::columns([[$c($numeroOc)], [$c($fornecedorOc)], [$c($projeto)]]),
                    $c($especificacao),
                    $c($tipoServico),
                ], ['key' => 'panel_compra']),
                F::panel('Pagamento', [
                    F::columns([[$c($dataPagamento)], [$c($valor)], [$c($percentual)]]),
                    F::columns([[$c($inicioCompensacao)], [$c($fimCompensacao)]]),
                    $c($metodo),
                    $c($boleto),
                ], ['key' => 'panel_pagamento']),
                F::panel('Garantia', [$c($garantia), $c($documentoGarantia)], ['key' => 'panel_garantia']),
                F::panel('Justificativa', [$c($justificativa), $c($observacao), $c($comprovanteObrigatorio)], ['key' => 'panel_justificativa']),
            ];
        };

        $decisao = fn (string $key, string $label) => F::radio($key, $label, ['aprovado' => 'Aprovar', 'reprovado' => 'Reprovar'], ['required' => true]);
        $motivo = fn (string $key, string $decisionKey) => F::textarea($key, 'Motivo da reprovação', ['required' => true, 'when' => [$decisionKey => 'reprovado']]);
        // Decisão de uma aprovação anterior, somente leitura. Opcional = a etapa pode não ter acontecido (alçada): o painel
        // só aparece quando há decisão registrada.
        $aprovacaoAnterior = function (string $title, string $key, string $decisaoKey, string $parecerKey, bool $opcional = false): array {
            $panel = F::panel($title, array_map([F::class, 'copied'], [
                F::radio($decisaoKey, 'Decisão', ['aprovado' => 'Aprovar', 'reprovado' => 'Reprovar']),
                F::textarea($parecerKey, 'Parecer'),
            ]), ['key' => $key]);
            if ($opcional) {
                $panel['conditional'] = [
                    'show' => true,
                    'conjunction' => 'any',
                    'conditions' => array_map(fn (string $v) => ['component' => $decisaoKey, 'operator' => 'isEqual', 'value' => $v], ['aprovado', 'reprovado']),
                ];
            }

            return $panel;
        };
        $painelGestor = $aprovacaoAnterior('Aprovação do gestor imediato', 'panel_aprovacao_gestor', 'decisaoGestor', 'parecerGestor');
        $painelFinanceiro = $aprovacaoAnterior('Aprovação do Gestor Financeiro', 'panel_aprovacao_financeiro', 'decisaoFinanceiro', 'parecerFinanceiro');
        $historicoAprovacoes = [
            $painelGestor,
            $aprovacaoAnterior('Aprovação do Gestor Financeiro', 'panel_aprovacao_financeiro', 'decisaoFinanceiro', 'parecerFinanceiro', true),
            $aprovacaoAnterior('Aprovação da Diretoria', 'panel_aprovacao_diretoria', 'decisaoDiretoria', 'parecerDiretoria', true),
        ];
        $avisoTarefa = ['enabled' => true, 'groupPolicy' => 'members', 'onReassign' => true];
        // Quem abriu a solicitação nunca executa a própria aprovação; se for o único membro do grupo, sobe uma alçada.
        $aprovacao = fn (string $key, string $name, string $lane, string $decisaoKey, string $motivoKey, string $parecerKey, array $anteriores, array $assignment = []) => [
            'key' => $key, 'name' => $name, 'type' => S::USER_TASK, 'lane' => $lane,
            'config' => ['notifyAssignee' => $avisoTarefa, 'separation' => ['blockRequester' => true, 'fallbackGroup' => self::CONTINGENCIA[$key]]] + ($assignment === [] ? [] : ['assignment' => $assignment]),
            'description' => 'Confira a solicitação, aprove ou reprove. Em caso de reprovação, informe o motivo.',
            'form' => ['title' => $name, 'components' => [
                ...$painelSolicitacao(true),
                ...$anteriores,
                F::panel('Sua decisão', [
                    $decisao($decisaoKey, 'Decisão'),
                    $motivo($motivoKey, $decisaoKey),
                    F::textarea($parecerKey, 'Parecer'),
                ], ['key' => 'panel_decisao']),
            ]],
        ];

        // Avaliação fiscal: com retenção, o valor líquido é digitado; sem retenção, o valor pago é o do adiantamento.
        $retencao = F::radio('retencaoTributaria', 'Há retenção tributária?', ['sim' => 'Sim', 'nao' => 'Não'], [
            'required' => true,
            'description' => 'Sem retenção, o valor a pagar é o valor do adiantamento. Com retenção, informe o valor líquido.',
        ]);
        $detalhamento = F::textarea('detalhamentoFiscal', 'Detalhamento fiscal');
        $liquido = self::moeda('valorLiquido', 'Valor líquido a pagar (R$)', [
            'required' => true,
            'when' => ['retencaoTributaria' => 'sim'],
            'description' => 'Valor a pagar depois das retenções.',
        ], 0.01);

        return [
            'key' => self::KEY,
            'name' => 'FOR-1264 - Adiantamento de fornecedores',
            'category' => self::CATEGORY,
            'prefix' => self::PREFIX,
            'description' => 'Solicitação de adiantamento a fornecedor, com aprovação do gestor imediato, alçadas do Gestor Financeiro e da Diretoria, avaliação fiscal e registro do pagamento.',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'ADTO_SOLICITANTE'],
                [
                    'key' => 'solicitar', 'name' => 'Solicitar adiantamento', 'type' => S::USER_TASK, 'lane' => 'ADTO_SOLICITANTE',
                    'description' => 'Informe o fornecedor, a ordem de compra, o pagamento e a garantia. A solicitação segue para o seu gestor imediato.',
                    'form' => ['title' => 'Solicitação de adiantamento a fornecedor', 'components' => $painelSolicitacao(false)],
                ],
                $aprovacao('aprovar_gestor', 'Aprovar adiantamento — Gestor imediato', 'ADTO_GESTOR', 'decisaoGestor', 'motivoReprovacaoGestor', 'parecerGestor', [], [
                    'mode' => AssignmentRule::REQUESTER_MANAGER,
                    'fallbackGroup' => 'ADTO_GESTOR',
                    'excludeRequester' => true,
                ]),
                ['key' => 'g_decisao_gestor', 'name' => 'Decisão do gestor', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'ADTO_GESTOR'],
                ['key' => 'g_alcada_financeiro', 'name' => 'Valor acima de R$ 4.999,99?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'ADTO_GESTOR_FINANCEIRO'],
                $aprovacao('aprovar_financeiro', 'Aprovar adiantamento — Gestor Financeiro', 'ADTO_GESTOR_FINANCEIRO', 'decisaoFinanceiro', 'motivoReprovacaoFinanceiro', 'parecerFinanceiro', [$painelGestor]),
                ['key' => 'g_decisao_financeiro', 'name' => 'Decisão do Gestor Financeiro', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'ADTO_GESTOR_FINANCEIRO'],
                ['key' => 'g_alcada_diretoria', 'name' => 'Valor acima de R$ 100.000,00?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'ADTO_DIRETORIA'],
                $aprovacao('aprovar_diretoria', 'Aprovar adiantamento — Diretoria', 'ADTO_DIRETORIA', 'decisaoDiretoria', 'motivoReprovacaoDiretoria', 'parecerDiretoria', [$painelGestor, $painelFinanceiro]),
                ['key' => 'g_decisao_diretoria', 'name' => 'Decisão da Diretoria', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'ADTO_DIRETORIA'],
                [
                    'key' => 'avaliacao_fiscal', 'name' => 'Avaliação fiscal', 'type' => S::USER_TASK, 'lane' => 'ADTO_FINANCEIRO',
                    'config' => ['notifyAssignee' => $avisoTarefa],
                    'description' => 'Informe se há retenção tributária e, havendo, o valor líquido a pagar.',
                    'form' => ['title' => 'Avaliação fiscal', 'components' => [
                        ...$painelSolicitacao(true),
                        ...$historicoAprovacoes,
                        F::panel('Avaliação fiscal', [$retencao, $detalhamento, $liquido], ['key' => 'panel_avaliacao_fiscal']),
                    ]],
                ],
                [
                    'key' => 'registrar_pagamento', 'name' => 'Registrar pagamento', 'type' => S::USER_TASK, 'lane' => 'ADTO_FINANCEIRO',
                    'config' => ['notifyAssignee' => $avisoTarefa],
                    'description' => 'Registre o pagamento do adiantamento. O comprovante é exigido quando o solicitante marcou que ele é obrigatório.',
                    'form' => ['title' => 'Registrar pagamento', 'components' => [
                        ...$painelSolicitacao(true),
                        ...$historicoAprovacoes,
                        F::panel('Avaliação fiscal', array_map([F::class, 'copied'], [$retencao, $detalhamento, $liquido]), ['key' => 'panel_avaliacao_fiscal_copia']),
                        F::panel('Registro do pagamento', [
                            F::file('comprovantePagamento', 'Comprovante de pagamento', ['required' => true, 'when' => ['necessarioComprovante' => 'sim']]),
                            F::radio('decisaoPagamento', 'Resultado do pagamento', ['concluido' => 'Concluir', 'rejeitado' => 'Rejeitar'], ['required' => true]),
                            F::textarea('motivoRejeicaoPagamento', 'Motivo da rejeição', ['required' => true, 'when' => ['decisaoPagamento' => 'rejeitado']]),
                        ], ['key' => 'panel_registro_pagamento']),
                    ]],
                ],
                ['key' => 'g_pagamento', 'name' => 'Pagamento registrado?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'ADTO_FINANCEIRO'],
                ['key' => 'fim_concluido', 'name' => 'Concluído', 'type' => S::END, 'lane' => 'ADTO_FINANCEIRO', 'config' => ['result' => 'concluido']],
                ['key' => 'fim_reprovado', 'name' => 'Reprovado ou rejeitado', 'type' => S::END, 'lane' => 'ADTO_GESTOR', 'config' => ['result' => 'reprovado']],
            ],
            'transitions' => [
                ['inicio', 'solicitar'],
                ['solicitar', 'aprovar_gestor'],
                ['aprovar_gestor', 'g_decisao_gestor'],
                ['g_decisao_gestor', 'g_alcada_financeiro', ['when' => B::when(['decisaoGestor' => 'aprovado']), 'label' => 'Aprovado']],
                ['g_decisao_gestor', 'fim_reprovado', ['default' => true, 'label' => 'Reprovado']],

                ['g_alcada_financeiro', 'aprovar_financeiro', ['when' => self::acima(self::LIMITE_GESTOR_FINANCEIRO), 'label' => 'Acima de R$ 4.999,99']],
                ['g_alcada_financeiro', 'avaliacao_fiscal', ['default' => true, 'label' => 'Até R$ 4.999,99']],
                ['aprovar_financeiro', 'g_decisao_financeiro'],
                ['g_decisao_financeiro', 'g_alcada_diretoria', ['when' => B::when(['decisaoFinanceiro' => 'aprovado']), 'label' => 'Aprovado']],
                ['g_decisao_financeiro', 'fim_reprovado', ['default' => true, 'label' => 'Reprovado']],

                ['g_alcada_diretoria', 'aprovar_diretoria', ['when' => self::acima(self::LIMITE_DIRETORIA), 'label' => 'Acima de R$ 100.000,00']],
                ['g_alcada_diretoria', 'avaliacao_fiscal', ['default' => true, 'label' => 'Até R$ 100.000,00']],
                ['aprovar_diretoria', 'g_decisao_diretoria'],
                ['g_decisao_diretoria', 'avaliacao_fiscal', ['when' => B::when(['decisaoDiretoria' => 'aprovado']), 'label' => 'Aprovado']],
                ['g_decisao_diretoria', 'fim_reprovado', ['default' => true, 'label' => 'Reprovado']],

                ['avaliacao_fiscal', 'registrar_pagamento'],
                ['registrar_pagamento', 'g_pagamento'],
                ['g_pagamento', 'fim_concluido', ['when' => B::when(['decisaoPagamento' => 'concluido']), 'label' => 'Concluído']],
                ['g_pagamento', 'fim_reprovado', ['default' => true, 'label' => 'Rejeitado']],
            ],
        ];
    }
}
