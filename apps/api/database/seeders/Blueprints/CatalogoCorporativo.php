<?php

namespace Database\Seeders\Blueprints;

use App\Flow\AssignmentRule;
use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Forms\FormioSchema;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Models\ProcessStageVersion as S;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Catálogo de 15 fluxos corporativos reutilizáveis entre empresas (homologação de fornecedor, férias, ajuste de ponto,
 * requisição de compra, reembolso, viagem, vaga, onboarding, desligamento, acesso, incidente de TI, contrato, nota
 * fiscal, não conformidade e controle de documentos).
 *
 * Instalado pelo comando `bpm:catalogo:instalar --tenant=<slug>`, dentro do contexto do tenant: grupos, fluxos e versões
 * nascem só nele, e os outros tenants não são tocados. Pelo DatabaseSeeder, roda nas organizações listadas em
 * ORGANIZATIONS (ADR-0019). A instalação é idempotente: se o fluxo já existe e o blueprint mudou, publica uma nova
 * versão (instâncias abertas seguem na versão em que começaram).
 *
 * Premissas [VALIDAR] (modelo genérico; cada empresa ajusta pelo editor, não por este arquivo):
 *  - raias são GRUPOS genéricos (GROUPS). O administrador associa os grupos do Entra ou adiciona membros; nenhum membro
 *    é criado aqui. SOLICITANTES precisa conter quem pode abrir solicitações (todos os colaboradores, em geral);
 *  - aprovação "do gestor" é o gestor imediato do Entra (ADR-0020); GESTORES é a contingência e precisa ter membros.
 *    Quem abriu a solicitação não aprova a própria (config.separation) — sobe para o grupo de contingência;
 *  - alçadas por valor (LIMITE_*) e prazos (slaDays) são valores provisórios de exemplo, não política aprovada;
 *  - sem integração de escrita com ERP, ponto, folha ou provisionamento: "registrar no ERP/sistema" é uma tarefa
 *    humana com o comprovante (número do lançamento, protocolo). Integrações AX/ERP dependem de contrato real (ADR-0006);
 *  - o motor não calcula regras de calendário (férias, ponto), duplicidade de recibo, prioridade por matriz
 *    impacto × urgência nem expiração/revisão periódica de acesso e documento: ficam como campos preenchidos por quem
 *    decide e como pendência de automação (timers) a validar com cada empresa;
 *  - tarefas "do gestor da pessoa contratada/desligada" (onboarding, desligamento) vão ao grupo GESTORES, porque o
 *    gestor da pessoa ainda não é o solicitante; restrinja o grupo ou use visibilidade por empresa;
 *  - o cancelamento é o "Cancelar solicitação" do BPM; formulários, alçadas e regras seguem a política e a legislação
 *    de cada empresa antes de ir a produção.
 */
final class CatalogoCorporativo
{
    /** Organizações (BPM_ORGANIZATION_KEY) em que o catálogo é instalado pelo DatabaseSeeder. */
    public const ORGANIZATIONS = ['dinamize'];

    /** Alçadas em reais: o valor precisa ser MAIOR que o limite para exigir a aprovação [VALIDAR]. */
    public const LIMITE_COMPRA_APROVADORES = 10000;

    public const LIMITE_COMPRA_DIRETORIA = 50000;

    public const LIMITE_VIAGEM_DIRETORIA = 15000;

    public const LIMITE_CONTRATO_DIRETORIA = 100000;

    public const GROUPS = [
        'SOLICITANTES' => ['Solicitantes', 'Quem pode abrir solicitações dos fluxos corporativos (em geral, todos os colaboradores)'],
        'GESTORES' => ['Gestores', 'Contingência da aprovação do gestor imediato; precisa ter membros'],
        'APROVADORES' => ['Aprovadores', 'Aprovador responsável conforme alçada da empresa'],
        'DIRETORIA' => ['Diretoria', 'Aprovações de alçada superior, exceções e contingência'],
        'SUPRIMENTOS' => ['Suprimentos', 'Compras, cadastro e cotação de fornecedores'],
        'FISCAL' => ['Fiscal', 'Validação de dados fiscais, certidões e notas fiscais'],
        'FINANCEIRO' => ['Financeiro', 'Dados bancários, orçamento, pagamentos e conciliação'],
        'CONTROLADORIA' => ['Controladoria', 'Saldo orçamentário e centros de custo'],
        'QUALIDADE' => ['Qualidade', 'Requisitos de qualidade, não conformidades e eficácia de ações'],
        'COMPLIANCE' => ['Compliance', 'Riscos, conflito de interesses, listas restritivas e treinamentos obrigatórios'],
        'JURIDICO' => ['Jurídico', 'Revisão de contratos, termos e riscos'],
        'RH' => ['Recursos Humanos', 'Férias, ponto, vagas, onboarding e desligamento'],
        'DP' => ['Departamento Pessoal', 'Registros administrativos de pessoal'],
        'TI' => ['Tecnologia da Informação', 'Provisionamento, atendimento de chamados e equipamentos'],
        'GESTAO_TI' => ['Gestão de TI', 'Escalonamento de incidentes críticos e análise de causa raiz'],
        'SERVICE_DESK' => ['Service Desk', 'Classificação e priorização de chamados'],
        'SEGURANCA' => ['Segurança da Informação', 'Acessos privilegiados ou conflitantes e revisão de segurança/privacidade'],
        'DONOS_SISTEMA' => ['Donos de sistema', 'Validam perfil e escopo de acesso aos sistemas'],
        'FACILITIES' => ['Facilities e Administração', 'Espaço, credenciais físicas e recolhimento de ativos'],
        'VIAGENS' => ['Viagens', 'Reservas e organização de viagens corporativas'],
        'AREA_RESPONSAVEL' => ['Área responsável pela não conformidade', 'Contenção, causa raiz e execução do plano de ação'],
        'REVISORES' => ['Revisores técnicos', 'Revisão de documentos controlados'],
        'DOC_CONTROL' => ['Controle de documentos', 'Publicação e arquivamento de versões'],
        'LEITORES' => ['Leitores de documentos', 'Confirmam a leitura de documentos publicados'],
    ];

    /** @return list<array<string,mixed>> */
    public static function specs(): array
    {
        return [
            self::homologacaoFornecedor(), self::ferias(), self::ajustePonto(), self::requisicaoCompra(), self::reembolso(),
            self::viagem(), self::vaga(), self::onboarding(), self::desligamento(), self::acessoSistema(), self::incidenteTi(),
            self::contrato(), self::notaFiscal(), self::naoConformidade(), self::controleDocumentos(),
        ];
    }

    public static function enabled(): bool
    {
        return in_array((string) config('bpm.organization.key'), self::ORGANIZATIONS, true);
    }

    /**
     * Cria os grupos e publica os fluxos (idempotente). Sem usuário para autoria, só cria os grupos.
     *
     * @return list<ProcessCatalog>
     */
    public static function install(): array
    {
        foreach (self::GROUPS as $key => [$name, $description]) {
            BpmGroup::firstOrCreate(['key' => $key], ['name' => $name, 'description' => $description]);
        }

        $owner = User::where('username', 'designer')->first()
            ?? User::where('auth_source', User::SOURCE_SUPERADMIN)->first()
            ?? User::orderBy('created_at')->first();
        if (! $owner) {
            return [];
        }
        $publisher = User::where('username', 'publisher')->first() ?? $owner;

        $installed = [];
        foreach (self::specs() as $spec) {
            $installed[] = self::installOne($spec, $owner, $publisher);
        }

        return $installed;
    }

    /** @param array<string,mixed> $spec */
    private static function installOne(array $spec, User $owner, User $publisher): ProcessCatalog
    {
        if ($catalog = ProcessCatalog::where('key', $spec['key'])->first()) {
            if (! B::differs($catalog, $spec)) {
                return $catalog;
            }
            if ($catalog->draftVersion()) {
                Log::warning("Catálogo corporativo {$spec['key']}: há rascunho em edição; a atualização pelo blueprint não foi aplicada.");

                return $catalog;
            }
            $version = B::newVersion($catalog, $spec, $owner);
        } else {
            $catalog = B::create($spec, $owner);
            $version = $catalog->latestVersion();
        }
        try {
            app(PublishService::class)->publish($version, $publisher);
        } catch (Throwable $e) {
            // política de publicação do ambiente (ex.: publicador distinto): o rascunho fica para publicar pela tela
            Log::warning("Catálogo corporativo {$spec['key']} v{$version->version} criado como rascunho; publique pelo editor.", ['error' => $e->getMessage()]);
        }

        return $catalog->fresh();
    }

    // ------------------------------------------------------------------------------------------------------------
    // 1. Homologação de fornecedor
    // ------------------------------------------------------------------------------------------------------------

    public static function homologacaoFornecedor(): array
    {
        $campos = [
            F::text('razaoSocial', 'Razão social', ['required' => true]),
            F::text('cnpj', 'CNPJ ou identificador fiscal', ['required' => true]),
            F::columns([[F::text('contatoNome', 'Contato', ['required' => true])], [F::text('contatoEmail', 'E-mail do contato', ['required' => true])]]),
            F::select('categoriaFornecimento', 'Categoria de fornecimento', ['materia_prima' => 'Matéria-prima', 'componente' => 'Componente', 'servico' => 'Serviço', 'outros' => 'Outros'], ['required' => true]),
            F::columns([[F::text('banco', 'Banco', ['required' => true])], [F::text('agencia', 'Agência', ['required' => true])], [F::text('conta', 'Conta', ['required' => true])]]),
            F::file('documentosFornecedor', 'Documentos (contrato social, certidões, comprovante bancário)', ['required' => true]),
            F::textarea('justificativaCadastro', 'Justificativa da solicitação', ['required' => true]),
        ];

        return self::fluxo([
            'key' => 'cat_homologacao_fornecedor', 'name' => 'Homologação de fornecedor', 'category' => 'Compras', 'prefix' => 'HFO',
            'description' => 'Avalia e aprova fornecedores antes de comprar ou contratar: cadastro, fiscal, financeiro, qualidade, compliance e aprovação final.',
            'fimOk' => 'Fornecedor homologado', 'fimReprova' => 'Fornecedor recusado', 'tituloForm' => 'Cadastro do fornecedor',
        ], $campos, [
            ['key' => 'suprimentos', 'name' => 'Suprimentos verifica cadastro e documentação', 'lane' => 'SUPRIMENTOS', 'sla' => 3, 'extra' => [
                F::yesNo('requerAvaliacaoTecnica', 'Exige avaliação de qualidade/área técnica?', ['required' => true]),
            ]],
            ['key' => 'fiscal', 'name' => 'Fiscal valida dados e certidões', 'lane' => 'FISCAL', 'sla' => 3, 'extra' => [
                F::yesNo('certidoesValidas', 'Certidões e dados fiscais válidos?', ['required' => true]),
                F::date('vencimentoCertidoes', 'Vencimento da certidão mais próxima'),
            ]],
            ['key' => 'financeiro', 'name' => 'Financeiro confere dados bancários', 'lane' => 'FINANCEIRO', 'sla' => 3, 'extra' => [
                F::yesNo('dadosBancariosConferidos', 'Dados bancários conferidos?', ['required' => true]),
                F::text('condicaoPagamento', 'Condição de pagamento'),
            ]],
            ['key' => 'qualidade', 'name' => 'Qualidade avalia requisitos e certificações', 'lane' => 'QUALIDADE', 'sla' => 5,
                'when' => B::when(['requerAvaliacaoTecnica' => 'sim']), 'extra' => [F::textarea('certificacoes', 'Certificações e capacidade avaliadas')]],
            ['key' => 'compliance', 'name' => 'Compliance avalia riscos', 'lane' => 'COMPLIANCE', 'sla' => 5, 'extra' => [
                F::select('riscoCompliance', 'Classificação de risco', ['baixo' => 'Baixo', 'medio' => 'Médio', 'alto' => 'Alto'], ['required' => true]),
                F::yesNo('conflitoInteresse', 'Há conflito de interesses?', ['required' => true]),
                F::yesNo('constaListaRestritiva', 'Consta em lista restritiva?', ['required' => true]),
            ]],
            ['key' => 'aprovador', 'name' => 'Aprovador decide a homologação', 'lane' => 'APROVADORES', 'sla' => 3,
                'labels' => ['aprovar' => 'Homologar', 'devolver' => 'Solicitar complementação', 'reprovar' => 'Recusar']],
            ['key' => 'cadastro_erp', 'name' => 'Criar ou atualizar cadastro no ERP', 'lane' => 'SUPRIMENTOS', 'sla' => 2, 'decide' => false, 'extra' => [
                F::text('codigoFornecedorErp', 'Código do fornecedor no ERP', ['required' => true]),
                F::date('dataCadastro', 'Data do cadastro', ['required' => true]),
                F::date('vencimentoDocumentos', 'Próximo vencimento de documentos (para tarefa de renovação)'),
            ]],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 2. Solicitação de férias
    // ------------------------------------------------------------------------------------------------------------

    public static function ferias(): array
    {
        $campos = [
            F::columns([[F::date('periodoInicio', 'Início das férias', ['required' => true])], [F::date('periodoFim', 'Fim das férias', ['required' => true])], [F::number('diasFerias', 'Quantidade de dias', ['required' => true])]]),
            F::yesNo('dividirPeriodos', 'Dividir em períodos?', ['required' => true]),
            F::textarea('periodosDivisao', 'Períodos da divisão', ['when' => ['dividirPeriodos' => 'sim'], 'required' => true]),
            F::text('substituto', 'Pessoa que cobrirá as atividades'),
            F::textarea('observacoes', 'Observações'),
        ];

        return self::fluxo([
            'key' => 'cat_solicitacao_ferias', 'name' => 'Solicitação de férias', 'category' => 'Recursos Humanos', 'prefix' => 'FER',
            'description' => 'Recebe, avalia e registra o período de férias: gestor (cobertura), RH (saldo e calendário) e registro.',
            'fimOk' => 'Férias aprovadas e registradas', 'fimReprova' => 'Férias recusadas', 'tituloForm' => 'Período de férias',
        ], $campos, [
            ['key' => 'gestor', 'name' => 'Gestor avalia cobertura da equipe', 'lane' => 'GESTORES', 'sla' => 3, 'config' => self::gestor(),
                'extra' => [F::yesNo('coberturaAdequada', 'A cobertura da equipe e a continuidade estão garantidas?', ['required' => true])],
                'labels' => ['devolver' => 'Devolver para ajuste de datas', 'reprovar' => 'Recusar']],
            ['key' => 'rh', 'name' => 'RH verifica saldo, regras e calendário', 'lane' => 'RH', 'sla' => 3, 'extra' => [
                F::number('saldoDiasDisponivel', 'Saldo de dias disponível', ['required' => true]),
                F::yesNo('compativelCalendario', 'Compatível com as regras internas e o calendário?', ['required' => true]),
            ], 'labels' => ['devolver' => 'Devolver para ajuste de datas']],
            ['key' => 'registrar', 'name' => 'RH registra o período e comunica', 'lane' => 'RH', 'sla' => 2, 'decide' => false, 'extra' => [
                F::date('dataRegistro', 'Data do registro no sistema', ['required' => true]),
                F::yesNo('partesComunicadas', 'Colaborador e gestor comunicados?', ['required' => true]),
            ]],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 3. Ajuste de ponto
    // ------------------------------------------------------------------------------------------------------------

    public static function ajustePonto(): array
    {
        $campos = [
            F::date('dataOcorrencia', 'Data da ocorrência', ['required' => true]),
            F::select('tipoAjuste', 'Tipo de ajuste', ['marcacao_incorreta' => 'Marcação incorreta', 'marcacao_ausente' => 'Marcação ausente'], ['required' => true]),
            F::columns([[F::time('marcacaoOriginal', 'Marcação original')], [F::time('horarioSolicitado', 'Horário solicitado', ['required' => true])]]),
            F::textarea('justificativaAjuste', 'Justificativa', ['required' => true]),
            F::file('evidenciaAjuste', 'Evidência (opcional)'),
        ];

        return self::fluxo([
            'key' => 'cat_ajuste_ponto', 'name' => 'Ajuste de ponto', 'category' => 'Recursos Humanos', 'prefix' => 'AJP',
            'description' => 'Trata correções de marcações de jornada com justificativa, aprovação do gestor, revisão do RH quando necessária e trilha de auditoria.',
            'fimOk' => 'Ajuste aprovado e registrado', 'fimReprova' => 'Ajuste recusado', 'tituloForm' => 'Ajuste de marcação',
        ], $campos, [
            ['key' => 'gestor', 'name' => 'Gestor valida a justificativa', 'lane' => 'GESTORES', 'sla' => 2, 'config' => self::gestor(), 'extra' => [
                F::yesNo('requerValidacaoRh', 'Exige validação adicional do RH/Administração de Pessoal?', ['required' => true]),
            ]],
            ['key' => 'rh', 'name' => 'RH revisa o caso', 'lane' => 'RH', 'sla' => 2, 'when' => B::when(['requerValidacaoRh' => 'sim'])],
            ['key' => 'registrar_ponto', 'name' => 'Registrar a correção no sistema de ponto', 'lane' => 'DP', 'sla' => 2, 'decide' => false, 'extra' => [
                F::time('horarioAplicado', 'Horário aplicado', ['required' => true]),
                F::text('protocoloSistemaPonto', 'Protocolo/identificador no sistema de ponto'),
            ]],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 4. Requisição de compra
    // ------------------------------------------------------------------------------------------------------------

    public static function requisicaoCompra(): array
    {
        $campos = [
            F::text('itemDescricao', 'Item ou serviço', ['required' => true]),
            F::columns([[F::number('quantidade', 'Quantidade', ['required' => true])], [self::moeda('valorEstimado', 'Valor estimado total (R$)', ['required' => true])]]),
            F::textarea('especificacao', 'Especificação'),
            F::columns([[F::text('centroCusto', 'Centro de custo', ['required' => true])], [F::text('projeto', 'Projeto')], [F::date('dataNecessaria', 'Data necessária', ['required' => true])]]),
            F::text('fornecedorSugerido', 'Fornecedor sugerido'),
            F::file('orcamentoAnexo', 'Orçamento (se disponível)'),
            F::textarea('justificativaCompra', 'Justificativa', ['required' => true]),
            F::yesNo('urgente', 'Pedido urgente?', ['required' => true]),
            F::textarea('justificativaUrgencia', 'Justificativa da urgência', ['required' => true, 'when' => ['urgente' => 'sim']]),
        ];

        return self::fluxo([
            'key' => 'cat_requisicao_compra', 'name' => 'Requisição de compra', 'category' => 'Compras', 'prefix' => 'RCP',
            'description' => 'Aprova a necessidade de bens ou serviços antes da compra: gestor, orçamento, cotação, validação técnica, alçadas por valor e geração do pedido.',
            'fimOk' => 'Pedido criado', 'fimReprova' => 'Requisição recusada', 'tituloForm' => 'Requisição de compra',
        ], $campos, [
            ['key' => 'gestor', 'name' => 'Gestor confirma necessidade e prioridade', 'lane' => 'GESTORES', 'sla' => 2, 'config' => self::gestor()],
            ['key' => 'orcamento', 'name' => 'Controladoria verifica saldo orçamentário', 'lane' => 'CONTROLADORIA', 'sla' => 2, 'extra' => [
                F::yesNo('orcamentoDisponivel', 'Há saldo orçamentário?', ['required' => true]),
                self::moeda('saldoOrcamentario', 'Saldo disponível (R$)'),
            ]],
            ['key' => 'excecao_orcamento', 'name' => 'Exceção: compra sem saldo orçamentário', 'lane' => 'DIRETORIA', 'sla' => 3, 'when' => B::when(['orcamentoDisponivel' => 'nao']),
                'description' => 'Sem saldo, a compra só segue por decisão especial; a recusa encerra a requisição.'],
            ['key' => 'cotacao', 'name' => 'Suprimentos define cotação e fornecedores', 'lane' => 'SUPRIMENTOS', 'sla' => 5, 'decide' => false, 'extra' => [
                F::textarea('estrategiaCotacao', 'Estratégia de cotação', ['required' => true]),
                F::textarea('fornecedoresCotados', 'Fornecedores cotados e valores', ['required' => true]),
                F::yesNo('requerValidacaoTecnica', 'Exige validação técnica das especificações?', ['required' => true]),
            ]],
            ['key' => 'validacao_tecnica', 'name' => 'Área técnica valida especificações', 'lane' => 'QUALIDADE', 'sla' => 3, 'when' => B::when(['requerValidacaoTecnica' => 'sim']),
                'description' => 'A área técnica responsável é configurável: associe ao grupo Qualidade o time que valida especificações.'],
            ['key' => 'aprovacao', 'name' => 'Aprovador autoriza a compra (acima do limite do gestor)', 'lane' => 'APROVADORES', 'sla' => 3,
                'when' => self::cond('valorEstimado', 'gt', self::LIMITE_COMPRA_APROVADORES)],
            ['key' => 'aprovacao_diretoria', 'name' => 'Diretoria autoriza a compra (alçada superior)', 'lane' => 'DIRETORIA', 'sla' => 3,
                'when' => self::cond('valorEstimado', 'gt', self::LIMITE_COMPRA_DIRETORIA)],
            ['key' => 'gerar_pedido', 'name' => 'Suprimentos gera o pedido no ERP', 'lane' => 'SUPRIMENTOS', 'sla' => 2, 'decide' => false, 'extra' => [
                F::text('numeroPedidoErp', 'Número do pedido no ERP', ['required' => true]),
                F::text('fornecedorFinal', 'Fornecedor escolhido', ['required' => true]),
                self::moeda('valorFinal', 'Valor final do pedido (R$)', ['required' => true]),
            ]],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 5. Reembolso de despesas
    // ------------------------------------------------------------------------------------------------------------

    public static function reembolso(): array
    {
        $campos = [
            F::datagrid('despesas', 'Despesas', [
                F::select('tipoDespesa', 'Tipo', ['transporte' => 'Transporte', 'alimentacao' => 'Alimentação', 'hospedagem' => 'Hospedagem', 'outros' => 'Outros'], ['required' => true]),
                F::date('dataDespesa', 'Data', ['required' => true]),
                F::number('valorDespesa', 'Valor', ['required' => true]),
                F::select('moeda', 'Moeda', ['BRL' => 'BRL', 'USD' => 'USD', 'EUR' => 'EUR'], ['required' => true]),
                F::text('centroCusto', 'Centro de custo', ['required' => true]),
                F::text('finalidade', 'Finalidade', ['required' => true]),
                F::text('numeroComprovante', 'Nº do comprovante'),
            ], ['required' => true, 'description' => 'Uma linha por despesa; cada linha é auditável.']),
            self::moeda('totalReembolso', 'Total solicitado (R$)', ['required' => true]),
            F::file('recibos', 'Recibos e comprovantes', ['required' => true]),
        ];

        return self::fluxo([
            'key' => 'cat_reembolso_despesas', 'name' => 'Reembolso de despesas', 'category' => 'Financeiro', 'prefix' => 'RDS',
            'description' => 'Revisa e reembolsa despesas de colaboradores: gestor, conferência do Financeiro, exceções à política e registro do pagamento.',
            'fimOk' => 'Reembolso pago', 'fimReprova' => 'Reembolso recusado', 'tituloForm' => 'Despesas a reembolsar',
        ], $campos, [
            ['key' => 'gestor', 'name' => 'Gestor aprova finalidade e vínculo com o trabalho', 'lane' => 'GESTORES', 'sla' => 3, 'config' => self::gestor()],
            ['key' => 'financeiro', 'name' => 'Financeiro confere comprovantes, limites e dados de pagamento', 'lane' => 'FINANCEIRO', 'sla' => 3, 'extra' => [
                F::yesNo('duplicidadeVerificada', 'Duplicidade de recibos verificada?', ['required' => true]),
                F::yesNo('dentroDaPolitica', 'Despesas dentro da política?', ['required' => true]),
                F::textarea('justificativaPolitica', 'Justificativa da exceção', ['required' => true, 'when' => ['dentroDaPolitica' => 'nao']]),
            ]],
            ['key' => 'excecao', 'name' => 'Aprovação excepcional de despesa fora da política', 'lane' => 'DIRETORIA', 'sla' => 3, 'when' => B::when(['dentroDaPolitica' => 'nao'])],
            ['key' => 'pagamento', 'name' => 'Financeiro registra o pagamento', 'lane' => 'FINANCEIRO', 'sla' => 5, 'decide' => false, 'extra' => [
                F::date('dataPagamento', 'Data do pagamento', ['required' => true]),
                F::file('comprovantePagamento', 'Comprovante do pagamento'),
            ]],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 6. Solicitação de viagem corporativa
    // ------------------------------------------------------------------------------------------------------------

    public static function viagem(): array
    {
        $campos = [
            F::columns([[F::text('destino', 'Destino', ['required' => true])], [F::date('dataIda', 'Ida', ['required' => true])], [F::date('dataVolta', 'Volta', ['required' => true])]]),
            F::textarea('motivoViagem', 'Motivo da viagem', ['required' => true]),
            F::columns([[F::text('centroCusto', 'Centro de custo', ['required' => true])], [F::textarea('participantes', 'Participantes')]]),
            F::columns([[F::select('transporte', 'Transporte', ['aereo' => 'Aéreo', 'rodoviario' => 'Rodoviário', 'veiculo_proprio' => 'Veículo próprio', 'outro' => 'Outro'], ['required' => true])], [F::yesNo('hospedagem', 'Hospedagem?', ['required' => true])]]),
            self::moeda('estimativaCusto', 'Estimativa de custo (R$)', ['required' => true]),
            F::yesNo('urgenteViagem', 'Urgente?', ['required' => true]),
        ];

        return self::fluxo([
            'key' => 'cat_viagem_corporativa', 'name' => 'Solicitação de viagem corporativa', 'category' => 'Financeiro', 'prefix' => 'VIA',
            'description' => 'Aprova e organiza viagens a trabalho: gestor, orçamento, alçada por custo, reserva e prestação de contas após a viagem.',
            'fimOk' => 'Viagem concluída', 'fimReprova' => 'Viagem recusada', 'tituloForm' => 'Dados da viagem',
        ], $campos, [
            ['key' => 'gestor', 'name' => 'Gestor valida propósito e necessidade', 'lane' => 'GESTORES', 'sla' => 2, 'config' => self::gestor()],
            ['key' => 'orcamento', 'name' => 'Financeiro confere disponibilidade orçamentária', 'lane' => 'FINANCEIRO', 'sla' => 2, 'extra' => [
                F::yesNo('orcamentoDisponivel', 'Há orçamento disponível?', ['required' => true]),
            ]],
            ['key' => 'aprovacao', 'name' => 'Aprovador decide conforme custo e política', 'lane' => 'APROVADORES', 'sla' => 3],
            ['key' => 'aprovacao_superior', 'name' => 'Alçada superior (custo acima do limite)', 'lane' => 'DIRETORIA', 'sla' => 3,
                'when' => self::cond('estimativaCusto', 'gt', self::LIMITE_VIAGEM_DIRETORIA)],
            ['key' => 'reservar', 'name' => 'Reservar a viagem (ou autorizar o colaborador a reservar)', 'lane' => 'VIAGENS', 'sla' => 3, 'decide' => false, 'extra' => [
                F::textarea('detalhesReserva', 'Detalhes da reserva ou autorização', ['required' => true]),
                self::moeda('custoReservado', 'Custo reservado (R$)', ['required' => true]),
            ]],
            ['key' => 'prestar_contas', 'name' => 'Prestar contas da viagem', 'lane' => 'SOLICITANTES', 'sla' => 10, 'decide' => false, 'config' => self::solicitante(), 'extra' => [
                self::moeda('custoReal', 'Custo real (R$)', ['required' => true]),
                F::file('comprovantesViagem', 'Comprovantes', ['required' => true]),
                F::textarea('relatorioViagem', 'Relatório / resultados'),
                F::yesNo('iniciarReembolso', 'Há despesas a reembolsar (abrir o fluxo de reembolso)?', ['required' => true]),
            ], 'description' => 'Mudanças de data ou valor após a aprovação podem exigir nova aprovação (a validar com a política).'],
            ['key' => 'conferir_prestacao', 'name' => 'Financeiro confere a prestação de contas', 'lane' => 'FINANCEIRO', 'sla' => 5,
                'opcoes' => ['aprovar', 'devolver'], 'retorno' => 'prestar_contas', 'labels' => ['aprovar' => 'Prestação aprovada']],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 7. Abertura de vaga e contratação
    // ------------------------------------------------------------------------------------------------------------

    public static function vaga(): array
    {
        $campos = [
            F::columns([[F::text('cargo', 'Cargo', ['required' => true])], [F::select('motivoVaga', 'Motivo', ['substituicao' => 'Substituição', 'expansao' => 'Expansão'], ['required' => true])]]),
            F::textarea('justificativaVaga', 'Justificativa', ['required' => true]),
            F::columns([[F::text('localizacao', 'Localização', ['required' => true])], [F::select('tipoContrato', 'Tipo de contrato', ['clt' => 'CLT', 'pj' => 'PJ', 'estagio' => 'Estágio', 'temporario' => 'Temporário'], ['required' => true])]]),
            F::columns([[self::moeda('salarioMin', 'Faixa salarial — mínimo (R$)', ['required' => true])], [self::moeda('salarioMax', 'Faixa salarial — máximo (R$)', ['required' => true])]]),
            F::columns([[F::text('centroCusto', 'Centro de custo', ['required' => true])], [F::date('dataDesejada', 'Data desejada de início')]]),
        ];

        return self::fluxo([
            'key' => 'cat_abertura_vaga', 'name' => 'Abertura de vaga e contratação', 'category' => 'Recursos Humanos', 'prefix' => 'VAG',
            'description' => 'Controla a aprovação da vaga (gestor, RH, orçamento e diretoria), o recrutamento e a aprovação da proposta antes de formalizar.',
            'fimOk' => 'Vaga preenchida', 'fimReprova' => 'Vaga recusada ou cancelada', 'resultadoReprova' => 'cancelado', 'tituloForm' => 'Solicitação de vaga',
        ], $campos, [
            ['key' => 'gestor', 'name' => 'Gestor da área aprova a necessidade', 'lane' => 'GESTORES', 'sla' => 3, 'config' => self::gestor()],
            ['key' => 'rh_valida', 'name' => 'RH valida descrição, nível e estratégia', 'lane' => 'RH', 'sla' => 3, 'extra' => [
                F::textarea('estrategiaRecrutamento', 'Estratégia de recrutamento', ['required' => true]),
            ]],
            ['key' => 'financeiro', 'name' => 'Financeiro confirma orçamento', 'lane' => 'FINANCEIRO', 'sla' => 3, 'extra' => [
                F::yesNo('orcamentoDisponivel', 'Há orçamento para a vaga?', ['required' => true]),
            ]],
            ['key' => 'diretoria', 'name' => 'Diretoria aprova conforme alçada (inclui exceção sem orçamento)', 'lane' => 'DIRETORIA', 'sla' => 5,
                'description' => 'Se o Financeiro informou que não há orçamento, esta decisão é a exceção: aprove só com justificativa.'],
            ['key' => 'recrutar', 'name' => 'RH conduz o recrutamento', 'lane' => 'RH', 'sla' => 30, 'opcoes' => ['aprovar', 'reprovar'],
                'labels' => ['aprovar' => 'Candidato selecionado', 'reprovar' => 'Cancelar a vaga'], 'extra' => [
                    F::text('candidatoSelecionado', 'Candidato selecionado', ['required' => true, 'when' => ['decisao_recrutar' => 'aprovar']]),
                ]],
            ['key' => 'proposta_gestor', 'name' => 'Gestor aprova a proposta', 'lane' => 'GESTORES', 'sla' => 2, 'config' => self::gestor(), 'opcoes' => ['aprovar', 'reprovar'], 'extra' => [
                self::moeda('salarioProposto', 'Salário proposto (R$)', ['required' => true]),
            ]],
            ['key' => 'proposta_rh', 'name' => 'RH aprova a proposta', 'lane' => 'RH', 'sla' => 2, 'opcoes' => ['aprovar', 'reprovar']],
            ['key' => 'formalizar', 'name' => 'RH formaliza a contratação', 'lane' => 'RH', 'sla' => 5, 'decide' => false, 'extra' => [
                F::date('dataFormalizacao', 'Data da formalização', ['required' => true]),
            ]],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 8. Onboarding de colaborador (tarefas em paralelo)
    // ------------------------------------------------------------------------------------------------------------

    public static function onboarding(): array
    {
        return [
            'key' => 'cat_onboarding_colaborador', 'name' => 'Onboarding de colaborador', 'category' => 'Recursos Humanos', 'prefix' => 'ONB',
            'description' => 'Coordena a chegada de uma nova pessoa: TI, Facilities, gestor e Compliance preparam em paralelo; RH confirma a documentação.',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'RH'],
                self::tarefa('iniciar', 'RH inicia o checklist e confirma dados', 'RH', 'Dados da pessoa contratada', [
                    F::columns([[F::text('nomeColaborador', 'Nome da pessoa contratada', ['required' => true])], [F::text('cargo', 'Cargo', ['required' => true])]]),
                    F::columns([[F::text('gestorNome', 'Gestor', ['required' => true])], [F::text('unidade', 'Unidade', ['required' => true])]]),
                    F::columns([[F::date('dataInicio', 'Data de início', ['required' => true])], [F::select('tipoVinculo', 'Tipo de vínculo', ['clt' => 'CLT', 'pj' => 'PJ', 'estagio' => 'Estágio', 'temporario' => 'Temporário'], ['required' => true])]]),
                    F::textarea('equipamentosNecessarios', 'Equipamentos necessários'),
                    F::textarea('acessosNecessarios', 'Acessos necessários (menor privilégio, conforme o cargo)'),
                ]),
                ['key' => 'p_fork', 'name' => 'Preparar em paralelo', 'type' => S::PARALLEL_GATEWAY, 'lane' => 'RH'],
                self::tarefa('ti_preparar', 'TI prepara conta, equipamentos e acessos', 'TI', 'Preparação de TI', [
                    F::yesNo('contaCriada', 'Conta criada?', ['required' => true]),
                    F::yesNo('equipamentoSeparado', 'Equipamento separado?', ['required' => true]),
                    F::textarea('acessosConfigurados', 'Acessos aprovados e configurados', ['required' => true]),
                ], ['slaDays' => 3]),
                self::tarefa('fac_preparar', 'Facilities prepara espaço e credenciais', 'FACILITIES', 'Preparação de Facilities', [
                    F::yesNo('espacoPreparado', 'Espaço de trabalho preparado?', ['required' => true]),
                    F::yesNo('credencialEmitida', 'Credencial física emitida?', ['required' => true]),
                ], ['slaDays' => 3]),
                self::tarefa('gestor_plano', 'Gestor define plano inicial, equipe e treinamento', 'GESTORES', 'Plano inicial do gestor', [
                    F::textarea('planoInicial', 'Plano dos primeiros dias', ['required' => true]),
                    F::textarea('equipeTreinamento', 'Equipe de apoio e treinamentos técnicos'),
                ], ['slaDays' => 3]),
                self::tarefa('seg_treinamentos', 'Compliance atribui treinamentos obrigatórios', 'COMPLIANCE', 'Treinamentos obrigatórios', [
                    F::textarea('treinamentosAtribuidos', 'Treinamentos atribuídos', ['required' => true]),
                ], ['slaDays' => 3]),
                ['key' => 'p_join', 'name' => 'Preparações concluídas', 'type' => S::PARALLEL_GATEWAY, 'lane' => 'RH'],
                self::tarefa('rh_encerrar', 'RH confirma documentação e encerra o checklist', 'RH', 'Confirmação do RH', [
                    F::yesNo('documentacaoCompleta', 'Documentação completa?', ['required' => true]),
                    F::textarea('pendenciasOnboarding', 'Pendências registradas', ['required' => true, 'when' => ['documentacaoCompleta' => 'nao']]),
                ], ['slaDays' => 3]),
                ['key' => 'g_documentacao', 'name' => 'Documentação completa?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'RH'],
                ['key' => 'fim_ok', 'name' => 'Onboarding concluído', 'type' => S::END, 'lane' => 'RH', 'config' => ['result' => 'concluido']],
                ['key' => 'fim_pendencias', 'name' => 'Concluído com pendências registradas', 'type' => S::END, 'lane' => 'RH', 'config' => ['result' => 'concluido']],
            ],
            'transitions' => [
                ['inicio', 'iniciar'], ['iniciar', 'p_fork'],
                ['p_fork', 'ti_preparar'], ['p_fork', 'fac_preparar'], ['p_fork', 'gestor_plano'], ['p_fork', 'seg_treinamentos'],
                ['ti_preparar', 'p_join'], ['fac_preparar', 'p_join'], ['gestor_plano', 'p_join'], ['seg_treinamentos', 'p_join'],
                ['p_join', 'rh_encerrar'], ['rh_encerrar', 'g_documentacao'],
                ['g_documentacao', 'fim_ok', ['when' => B::when(['documentacaoCompleta' => 'sim']), 'label' => 'Completa']],
                ['g_documentacao', 'fim_pendencias', ['default' => true, 'label' => 'Com pendências']],
            ],
        ];
    }

    // ------------------------------------------------------------------------------------------------------------
    // 9. Desligamento de colaborador (acesso restrito)
    // ------------------------------------------------------------------------------------------------------------

    public static function desligamento(): array
    {
        $restrito = ['visibility' => ['show' => true, 'by' => 'people', 'groups' => ['RH', 'GESTORES', 'TI', 'FACILITIES', 'DP']]];

        return [
            'key' => 'cat_desligamento_colaborador', 'name' => 'Desligamento de colaborador', 'category' => 'Recursos Humanos', 'prefix' => 'DSL',
            'description' => 'Coordena o encerramento do vínculo, a devolução de ativos e a revogação de acessos; informações confidenciais, só para perfis autorizados.',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'RH'],
                self::tarefa('registrar', 'RH confirma informações e datas', 'RH', 'Dados do desligamento', [
                    F::columns([[F::text('colaboradorDesligado', 'Colaborador', ['required' => true])], [F::text('matricula', 'Matrícula')]]),
                    F::columns([[F::date('dataEfetiva', 'Data efetiva', ['required' => true])], [F::date('dataHoraRevogacao', 'Data e hora da revogação de acessos', ['required' => true, 'time' => true])]]),
                    F::select('tipoDesligamento', 'Tipo de desligamento', ['pedido_demissao' => 'Pedido de demissão', 'sem_justa_causa' => 'Sem justa causa', 'justa_causa' => 'Justa causa', 'termino_contrato' => 'Término de contrato', 'acordo' => 'Acordo', 'outro' => 'Outro'], ['required' => true]),
                    F::textarea('planoTransicao', 'Plano de transição', ['required' => true]),
                ], ['slaDays' => 1]),
                self::tarefa('gestor_transicao', 'Gestor define transferência de atividades e arquivos', 'GESTORES', 'Transição do gestor', [
                    F::textarea('atividadesTransferidas', 'Atividades transferidas e para quem', ['required' => true]),
                    F::textarea('arquivosTransferidos', 'Arquivos e acessos a preservar ou transferir'),
                ], ['slaDays' => 2] + $restrito),
                ['key' => 'p_fork', 'name' => 'Encerrar em paralelo', 'type' => S::PARALLEL_GATEWAY, 'lane' => 'RH'],
                self::tarefa('ti_acessos', 'TI bloqueia ou remove acessos na data autorizada', 'TI', 'Revogação de acessos', [
                    F::yesNo('acessosRevogados', 'Acessos revogados?', ['required' => true]),
                    F::date('dataHoraRevogacaoExecutada', 'Data e hora da revogação executada', ['required' => true, 'time' => true]),
                    F::yesNo('contaDesativadaSemApagar', 'Conta desativada sem apagar autoria e histórico?', ['required' => true]),
                ], ['slaDays' => 1] + $restrito),
                self::tarefa('fac_ativos', 'Facilities recolhe equipamentos e credenciais', 'FACILITIES', 'Recolhimento de ativos', [
                    F::yesNo('ativosDevolvidos', 'Equipamentos e credenciais devolvidos?', ['required' => true]),
                    F::textarea('ativosNaoDevolvidos', 'Ativos não devolvidos', ['required' => true, 'when' => ['ativosDevolvidos' => 'nao']]),
                ], ['slaDays' => 2] + $restrito),
                self::tarefa('dp_admin', 'Departamento Pessoal conclui atividades administrativas', 'DP', 'Atividades administrativas', [
                    F::yesNo('atividadesAdministrativasConcluidas', 'Atividades administrativas aplicáveis concluídas?', ['required' => true]),
                    F::textarea('observacoesAdministrativas', 'Observações'),
                ], ['slaDays' => 3] + $restrito),
                ['key' => 'p_join', 'name' => 'Frentes concluídas', 'type' => S::PARALLEL_GATEWAY, 'lane' => 'RH'],
                self::tarefa('rh_encerrar', 'RH verifica o checklist e encerra', 'RH', 'Verificação final', [
                    F::yesNo('checklistCompleto', 'Checklist completo?', ['required' => true]),
                    F::textarea('pendenciasDesligamento', 'Pendências registradas', ['required' => true, 'when' => ['checklistCompleto' => 'nao']]),
                ], ['slaDays' => 1] + $restrito),
                ['key' => 'g_checklist', 'name' => 'Checklist completo?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'RH'],
                ['key' => 'fim_ok', 'name' => 'Desligamento concluído', 'type' => S::END, 'lane' => 'RH', 'config' => ['result' => 'concluido']],
                ['key' => 'fim_pendencias', 'name' => 'Concluído com pendências registradas', 'type' => S::END, 'lane' => 'RH', 'config' => ['result' => 'concluido']],
            ],
            'transitions' => [
                ['inicio', 'registrar'], ['registrar', 'gestor_transicao'], ['gestor_transicao', 'p_fork'],
                ['p_fork', 'ti_acessos'], ['p_fork', 'fac_ativos'], ['p_fork', 'dp_admin'],
                ['ti_acessos', 'p_join'], ['fac_ativos', 'p_join'], ['dp_admin', 'p_join'],
                ['p_join', 'rh_encerrar'], ['rh_encerrar', 'g_checklist'],
                ['g_checklist', 'fim_ok', ['when' => B::when(['checklistCompleto' => 'sim']), 'label' => 'Completo']],
                ['g_checklist', 'fim_pendencias', ['default' => true, 'label' => 'Com pendências']],
            ],
        ];
    }

    // ------------------------------------------------------------------------------------------------------------
    // 10. Solicitação de acesso a sistema ou recurso
    // ------------------------------------------------------------------------------------------------------------

    public static function acessoSistema(): array
    {
        $campos = [
            F::text('beneficiario', 'Pessoa beneficiada', ['required' => true]),
            F::columns([[F::text('sistema', 'Sistema ou recurso', ['required' => true])], [F::text('perfilPretendido', 'Perfil pretendido', ['required' => true])]]),
            F::yesNo('acessoPrivilegiado', 'Acesso privilegiado ou elevado?', ['required' => true]),
            F::textarea('justificativaAcesso', 'Justificativa', ['required' => true]),
            F::select('duracaoAcesso', 'Duração', ['permanente' => 'Permanente', 'temporario' => 'Temporário'], ['required' => true]),
            F::date('dataFimAcesso', 'Válido até', ['required' => true, 'when' => ['duracaoAcesso' => 'temporario']]),
        ];

        return self::fluxo([
            'key' => 'cat_acesso_sistema', 'name' => 'Solicitação de acesso a sistema ou recurso', 'category' => 'Tecnologia da Informação', 'prefix' => 'ACS',
            'description' => 'Concede, altera ou remove acesso conforme função e necessidade, com menor privilégio e sem autoaprovação.',
            'fimOk' => 'Acesso concedido', 'fimReprova' => 'Acesso recusado', 'tituloForm' => 'Pedido de acesso',
        ], $campos, [
            ['key' => 'gestor', 'name' => 'Gestor confirma a necessidade', 'lane' => 'GESTORES', 'sla' => 2, 'config' => self::gestor()],
            ['key' => 'dono_sistema', 'name' => 'Dono do sistema valida perfil e escopo', 'lane' => 'DONOS_SISTEMA', 'sla' => 3,
                'config' => self::semAutoaprovacao('SEGURANCA'), 'extra' => [F::text('perfilConcedido', 'Perfil aprovado', ['required' => true])]],
            ['key' => 'seguranca', 'name' => 'Segurança avalia acesso privilegiado ou conflitante', 'lane' => 'SEGURANCA', 'sla' => 3,
                'config' => self::semAutoaprovacao('DIRETORIA'), 'when' => B::when(['acessoPrivilegiado' => 'sim']), 'extra' => [
                    F::yesNo('conflitoSegregacao', 'Há conflito de segregação de funções?', ['required' => true]),
                ]],
            ['key' => 'provisionar', 'name' => 'TI provisiona o acesso', 'lane' => 'TI', 'sla' => 2, 'decide' => false, 'extra' => [
                F::date('dataProvisionamento', 'Data do provisionamento', ['required' => true]),
                F::date('dataExpiracaoRegistrada', 'Expiração registrada (acessos temporários)'),
            ], 'description' => 'Acessos temporários: registre a expiração. A revisão periódica e a expiração automática dependem de configuração a validar.'],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 11. Gestão de incidente ou solicitação de TI
    // ------------------------------------------------------------------------------------------------------------

    public static function incidenteTi(): array
    {
        return [
            'key' => 'cat_incidente_ti', 'name' => 'Gestão de incidente ou solicitação de TI', 'category' => 'Tecnologia da Informação', 'prefix' => 'TIC',
            'description' => 'Registra, prioriza e resolve incidentes e pedidos de serviço, com escalonamento de críticos, confirmação do usuário e análise de causa raiz.',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'SOLICITANTES'],
                self::tarefa('registrar', 'Registrar chamado', 'SOLICITANTES', 'Novo chamado', [
                    F::columns([[F::select('tipoChamado', 'Tipo', ['incidente' => 'Incidente', 'solicitacao' => 'Solicitação de serviço'], ['required' => true])], [F::text('categoriaChamado', 'Categoria', ['required' => true])]]),
                    F::textarea('descricaoChamado', 'Descrição', ['required' => true]),
                    F::text('servicoAfetado', 'Serviço afetado', ['required' => true]),
                    F::columns([
                        [F::select('impacto', 'Impacto', ['alto' => 'Alto', 'medio' => 'Médio', 'baixo' => 'Baixo'], ['required' => true])],
                        [F::select('urgencia', 'Urgência', ['alta' => 'Alta', 'media' => 'Média', 'baixa' => 'Baixa'], ['required' => true])],
                        [F::number('pessoasAfetadas', 'Pessoas afetadas')],
                    ]),
                    F::file('anexoChamado', 'Anexos (opcional)'),
                ]),
                self::tarefa('classificar', 'Service Desk classifica prioridade e categoria', 'SERVICE_DESK', 'Classificação do chamado', [
                    F::select('prioridade', 'Prioridade (considere impacto e urgência)', ['P1' => 'P1 — Crítica', 'P2' => 'P2 — Alta', 'P3' => 'P3 — Média', 'P4' => 'P4 — Baixa'], ['required' => true]),
                    F::text('categoriaFinal', 'Categoria final'),
                ], ['slaDays' => 1]),
                ['key' => 'g_critico', 'name' => 'Incidente crítico?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'SERVICE_DESK'],
                self::tarefa('escalonar', 'Gestão de TI escalona o incidente crítico', 'GESTAO_TI', 'Escalonamento de incidente crítico', [
                    F::textarea('acionamentoEquipe', 'Equipe e pessoas acionadas', ['required' => true]),
                    F::yesNo('partesComunicadas', 'Partes interessadas comunicadas?', ['required' => true]),
                ], ['slaDays' => 1]),
                self::tarefa('atender', 'Equipe responsável investiga e registra ações', 'TI', 'Atendimento', [
                    F::textarea('acoesRealizadas', 'Ações realizadas', ['required' => true]),
                    F::select('resultadoAtendimento', 'Resultado', ['resolvido' => 'Resolvido', 'aguardando_usuario' => 'Aguardando informação do usuário', 'encaminhar' => 'Encaminhar para análise adicional'], ['required' => true]),
                    F::textarea('solucaoAplicada', 'Solução aplicada', ['required' => true, 'when' => ['resultadoAtendimento' => 'resolvido']]),
                    F::textarea('informacaoSolicitada', 'Informação solicitada ao usuário', ['required' => true, 'when' => ['resultadoAtendimento' => 'aguardando_usuario']]),
                    F::yesNo('problemaRecorrente', 'Problema recorrente (iniciar análise de causa raiz)?', ['required' => true]),
                ], ['slaDays' => 3]),
                ['key' => 'g_atendimento', 'name' => 'Resultado do atendimento', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'TI'],
                self::tarefa('responder', 'Usuário fornece a informação solicitada', 'SOLICITANTES', 'Resposta ao atendimento', [
                    F::copied(F::textarea('informacaoSolicitada', 'Informação solicitada')),
                    F::textarea('respostaUsuario', 'Sua resposta', ['required' => true]),
                ], ['slaDays' => 3] + self::solicitante()),
                self::tarefa('confirmar', 'Usuário confirma a resolução', 'SOLICITANTES', 'Confirmação da resolução', [
                    F::copied(F::textarea('solucaoAplicada', 'Solução aplicada')),
                    F::yesNo('resolucaoConfirmada', 'O problema foi resolvido?', ['required' => true]),
                    F::textarea('comentarioUsuario', 'Comentário', ['required' => true, 'when' => ['resolucaoConfirmada' => 'nao']]),
                ], ['slaDays' => 3] + self::solicitante()),
                ['key' => 'g_confirmacao', 'name' => 'Resolução confirmada?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'SOLICITANTES'],
                ['key' => 'g_recorrente', 'name' => 'Problema recorrente?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'TI'],
                self::tarefa('causa_raiz', 'Análise de causa raiz', 'GESTAO_TI', 'Análise de causa raiz', [
                    F::textarea('causaRaizIncidente', 'Causa raiz', ['required' => true]),
                    F::textarea('acaoPermanente', 'Ação permanente recomendada', ['required' => true]),
                ], ['slaDays' => 10]),
                ['key' => 'fim_resolvido', 'name' => 'Chamado resolvido', 'type' => S::END, 'lane' => 'TI', 'config' => ['result' => 'concluido']],
                ['key' => 'fim_analise', 'name' => 'Encaminhado para análise adicional', 'type' => S::END, 'lane' => 'GESTAO_TI', 'config' => ['result' => 'concluido']],
            ],
            'transitions' => [
                ['inicio', 'registrar'], ['registrar', 'classificar'], ['classificar', 'g_critico'],
                ['g_critico', 'escalonar', ['when' => B::when(['prioridade' => 'P1']), 'label' => 'Crítico (P1)']],
                ['g_critico', 'atender', ['default' => true, 'label' => 'Demais prioridades']],
                ['escalonar', 'atender'], ['atender', 'g_atendimento'],
                ['g_atendimento', 'confirmar', ['when' => B::when(['resultadoAtendimento' => 'resolvido']), 'label' => 'Resolvido']],
                ['g_atendimento', 'responder', ['when' => B::when(['resultadoAtendimento' => 'aguardando_usuario']), 'label' => 'Aguardando usuário']],
                ['g_atendimento', 'causa_raiz', ['default' => true, 'label' => 'Encaminhar']],
                ['responder', 'atender'], ['confirmar', 'g_confirmacao'],
                ['g_confirmacao', 'g_recorrente', ['when' => B::when(['resolucaoConfirmada' => 'sim']), 'label' => 'Sim']],
                ['g_confirmacao', 'atender', ['default' => true, 'label' => 'Não — reabrir']],
                ['g_recorrente', 'causa_raiz', ['when' => B::when(['problemaRecorrente' => 'sim']), 'label' => 'Recorrente']],
                ['g_recorrente', 'fim_resolvido', ['default' => true, 'label' => 'Pontual']],
                ['causa_raiz', 'fim_analise'],
            ],
        ];
    }

    // ------------------------------------------------------------------------------------------------------------
    // 12. Aprovação de contrato
    // ------------------------------------------------------------------------------------------------------------

    public static function contrato(): array
    {
        $campos = [
            F::columns([[F::text('contraparte', 'Contraparte', ['required' => true])], [F::select('tipoContrato', 'Tipo', ['contrato' => 'Contrato', 'aditivo' => 'Aditivo', 'renovacao' => 'Renovação'], ['required' => true])]]),
            F::columns([[self::moeda('valorContrato', 'Valor (R$)', ['required' => true])], [F::number('prazoMeses', 'Prazo (meses)', ['required' => true])], [F::yesNo('renovacaoAutomatica', 'Renovação automática?', ['required' => true])]]),
            F::columns([[F::text('centroCusto', 'Centro de custo', ['required' => true])], [F::date('dataVencimento', 'Vencimento previsto')]]),
            F::textarea('justificativaContrato', 'Justificativa', ['required' => true]),
            F::file('minuta', 'Minuta', ['required' => true]),
        ];

        return self::fluxo([
            'key' => 'cat_aprovacao_contrato', 'name' => 'Aprovação de contrato', 'category' => 'Jurídico', 'prefix' => 'CTR',
            'description' => 'Revisa e aprova contratos, aditivos e renovações antes da assinatura: gestor, financeiro, jurídico, segurança/privacidade e alçada.',
            'fimOk' => 'Contrato assinado', 'fimReprova' => 'Contrato recusado', 'tituloForm' => 'Dados do contrato',
        ], $campos, [
            ['key' => 'gestor', 'name' => 'Gestor aprova a necessidade comercial', 'lane' => 'GESTORES', 'sla' => 3, 'config' => self::gestor()],
            ['key' => 'financeiro', 'name' => 'Financeiro revisa impacto e orçamento', 'lane' => 'FINANCEIRO', 'sla' => 3],
            ['key' => 'juridico', 'name' => 'Jurídico revisa termos, riscos e minuta', 'lane' => 'JURIDICO', 'sla' => 7, 'extra' => [
                F::select('riscoContrato', 'Risco', ['baixo' => 'Baixo', 'medio' => 'Médio', 'alto' => 'Alto'], ['required' => true]),
                F::yesNo('requerRevisaoSegurancaPrivacidade', 'Exige revisão de segurança, privacidade ou compliance?', ['required' => true]),
                F::file('minutaRevisada', 'Minuta revisada (nova versão)'),
            ], 'labels' => ['devolver' => 'Devolver ao solicitante com ajustes']],
            ['key' => 'seguranca_privacidade', 'name' => 'Segurança, privacidade ou Compliance revisa', 'lane' => 'COMPLIANCE', 'sla' => 5,
                'when' => B::when(['requerRevisaoSegurancaPrivacidade' => 'sim'])],
            ['key' => 'aprovacao', 'name' => 'Aprovador autoriza conforme valor e risco', 'lane' => 'APROVADORES', 'sla' => 3],
            ['key' => 'aprovacao_diretoria', 'name' => 'Diretoria autoriza (valor acima do limite)', 'lane' => 'DIRETORIA', 'sla' => 5,
                'when' => self::cond('valorContrato', 'gt', self::LIMITE_CONTRATO_DIRETORIA)],
            ['key' => 'assinatura', 'name' => 'Responsável coleta assinaturas e registra a versão assinada', 'lane' => 'SOLICITANTES', 'sla' => 10, 'decide' => false,
                'config' => self::solicitante(), 'extra' => [
                    F::date('dataAssinatura', 'Data da assinatura', ['required' => true]),
                    F::file('contratoAssinado', 'Versão assinada', ['required' => true]),
                    F::text('numeroContratoRegistro', 'Número do contrato (registro)'),
                ], 'description' => 'Alterações materiais na minuta após a aprovação exigem reabrir as revisões: abra nova solicitação com a nova versão.'],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 13. Aprovação e pagamento de nota fiscal
    // ------------------------------------------------------------------------------------------------------------

    public static function notaFiscal(): array
    {
        $campos = [
            F::columns([[F::text('fornecedorNota', 'Fornecedor', ['required' => true])], [F::text('numeroNota', 'Número da nota', ['required' => true])], [F::date('dataEmissao', 'Emissão', ['required' => true])]]),
            F::columns([[self::moeda('valorNota', 'Valor (R$)', ['required' => true])], [F::date('vencimentoNota', 'Vencimento', ['required' => true])], [F::text('pedidoCompra', 'Pedido de compra')]]),
            F::text('centroCusto', 'Centro de custo', ['required' => true]),
            F::file('documentosNota', 'Nota fiscal e documentos', ['required' => true]),
        ];

        return self::fluxo([
            'key' => 'cat_aprovacao_pagamento_nf', 'name' => 'Aprovação e pagamento de nota fiscal', 'category' => 'Financeiro', 'prefix' => 'NFP',
            'description' => 'Verifica documentos e aprovações antes do pagamento: fiscal, recebimento, gestor, financeiro, registro no ERP e conciliação.',
            'fimOk' => 'Pagamento encaminhado e conciliado', 'fimReprova' => 'Nota bloqueada', 'tituloForm' => 'Dados da nota fiscal',
        ], $campos, [
            ['key' => 'fiscal', 'name' => 'Fiscal confere dados fiscais e documentação', 'lane' => 'FISCAL', 'sla' => 2, 'labels' => ['reprovar' => 'Bloquear a nota'], 'extra' => [
                F::yesNo('divergenciaNotaPedido', 'Há divergência entre nota, pedido e recebimento?', ['required' => true]),
                F::textarea('justificativaDivergencia', 'Descrição da divergência', ['required' => true, 'when' => ['divergenciaNotaPedido' => 'sim']]),
            ]],
            ['key' => 'recebimento', 'name' => 'Suprimentos confirma recebimento do bem ou serviço', 'lane' => 'SUPRIMENTOS', 'sla' => 3, 'extra' => [
                F::yesNo('recebimentoConfirmado', 'Recebimento confirmado?', ['required' => true]),
            ]],
            ['key' => 'gestor', 'name' => 'Gestor aprova a despesa e o centro de custo', 'lane' => 'GESTORES', 'sla' => 3, 'config' => self::gestor()],
            ['key' => 'financeiro', 'name' => 'Financeiro valida duplicidade, vencimento e dados de pagamento', 'lane' => 'FINANCEIRO', 'sla' => 2, 'labels' => ['reprovar' => 'Bloquear a nota'], 'extra' => [
                F::yesNo('duplicidadeVerificada', 'Duplicidade verificada (não há)?', ['required' => true]),
                F::yesNo('vencimentoConferido', 'Vencimento conferido?', ['required' => true]),
            ]],
            ['key' => 'registrar_erp', 'name' => 'Registrar a nota no ERP e programar o pagamento', 'lane' => 'FINANCEIRO', 'sla' => 2, 'decide' => false, 'extra' => [
                F::text('numeroLancamentoErp', 'Número do lançamento no ERP', ['required' => true]),
                F::date('dataProgramacaoPagamento', 'Data programada do pagamento', ['required' => true]),
            ]],
            ['key' => 'conciliar', 'name' => 'Conciliar o pagamento', 'lane' => 'FINANCEIRO', 'sla' => 5, 'opcoes' => ['aprovar', 'devolver'], 'retorno' => 'registrar_erp',
                'labels' => ['aprovar' => 'Pagamento conciliado', 'devolver' => 'Devolver pendência'], 'extra' => [
                    F::date('dataPagamentoEfetivo', 'Data do pagamento efetivo', ['required' => true, 'when' => ['decisao_conciliar' => 'aprovar']]),
                ]],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 14. Não conformidade e ação corretiva
    // ------------------------------------------------------------------------------------------------------------

    public static function naoConformidade(): array
    {
        $acoes = F::datagrid('acoes', 'Plano de ação', [
            F::text('acao', 'Ação', ['required' => true]),
            F::text('responsavel', 'Responsável', ['required' => true]),
            F::date('prazo', 'Prazo', ['required' => true]),
            F::text('evidenciaEsperada', 'Evidência esperada', ['required' => true]),
        ], ['required' => true, 'description' => 'Cada ação é concluída individualmente na execução, com evidência.']);

        $campos = [
            F::columns([[F::select('origemNc', 'Origem', ['auditoria' => 'Auditoria', 'cliente' => 'Reclamação de cliente', 'processo' => 'Processo interno', 'fornecedor' => 'Fornecedor'], ['required' => true])], [F::date('dataOcorrencia', 'Data da ocorrência', ['required' => true])]]),
            F::columns([[F::text('produtoProcesso', 'Produto ou processo afetado', ['required' => true])], [F::text('fornecedorNc', 'Fornecedor (se aplicável)')]]),
            F::textarea('descricaoNc', 'Descrição', ['required' => true]),
            F::textarea('impactoNc', 'Impacto'),
            F::file('evidenciasNc', 'Evidências'),
            F::textarea('contencaoImediata', 'Contenção imediata', ['required' => true]),
            F::text('responsavelInicial', 'Responsável inicial', ['required' => true]),
        ];

        return self::fluxo([
            'key' => 'cat_nao_conformidade', 'name' => 'Não conformidade e ação corretiva', 'category' => 'Qualidade', 'prefix' => 'NCA',
            'description' => 'Registra desvios e acompanha análise de causa, plano de ação, execução e verificação de eficácia até o encerramento.',
            'fimOk' => 'Ação eficaz — não conformidade encerrada', 'tituloForm' => 'Registro da não conformidade',
        ], $campos, [
            ['key' => 'classificar', 'name' => 'Classificar gravidade e risco', 'lane' => 'AREA_RESPONSAVEL', 'sla' => 2, 'decide' => false, 'extra' => [
                F::select('gravidade', 'Gravidade', ['baixa' => 'Baixa', 'media' => 'Média', 'alta' => 'Alta', 'critica' => 'Crítica'], ['required' => true]),
                F::textarea('riscoNc', 'Risco associado', ['required' => true]),
            ]],
            ['key' => 'contencao', 'name' => 'Executar contenção e registrar evidências', 'lane' => 'AREA_RESPONSAVEL', 'sla' => 2, 'decide' => false, 'extra' => [
                F::textarea('acoesContencao', 'Ações de contenção realizadas', ['required' => true]),
                F::file('evidenciasContencao', 'Evidências da contenção'),
            ]],
            ['key' => 'causa_plano', 'name' => 'Analisar causa raiz e definir plano de ação', 'lane' => 'AREA_RESPONSAVEL', 'sla' => 10, 'decide' => false,
                'config' => ['actionPlan' => ['mode' => 'capture', 'field' => 'acoes']], 'extra' => [
                    F::textarea('causaRaiz', 'Causa raiz', ['required' => true]),
                    $acoes,
                ]],
            ['key' => 'aprovar_plano', 'name' => 'Qualidade ou gestor aprova o plano', 'lane' => 'QUALIDADE', 'sla' => 3, 'opcoes' => ['aprovar', 'devolver'], 'retorno' => 'causa_plano',
                'labels' => ['aprovar' => 'Aprovar o plano', 'devolver' => 'Devolver para revisão do plano']],
            ['key' => 'executar', 'name' => 'Executar as ações do plano', 'lane' => 'AREA_RESPONSAVEL', 'sla' => 30, 'decide' => false,
                'config' => ['actionPlan' => ['mode' => 'execute', 'field' => 'acoes']],
                'description' => 'Conclua cada ação individualmente, anexando evidências. A tarefa só termina quando todas estiverem concluídas.', 'extra' => [
                    F::textarea('observacoesExecucao', 'Observações da execução', ['required' => true]),
                ]],
            ['key' => 'verificar', 'name' => 'Qualidade verifica implementação e eficácia', 'lane' => 'QUALIDADE', 'sla' => 30, 'opcoes' => ['aprovar', 'devolver'], 'retorno' => 'causa_plano',
                'labels' => ['aprovar' => 'Ação eficaz — encerrar', 'devolver' => 'Ineficaz — definir nova ação'], 'extra' => [
                    F::textarea('evidenciaEficacia', 'Evidência da eficácia', ['required' => true]),
                ]],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // 15. Controle de documentos e revisão
    // ------------------------------------------------------------------------------------------------------------

    public static function controleDocumentos(): array
    {
        $campos = [
            F::columns([[F::select('tipoDocumento', 'Tipo de documento', ['politica' => 'Política', 'procedimento' => 'Procedimento', 'instrucao' => 'Instrução de trabalho', 'formulario' => 'Formulário', 'outro' => 'Outro'], ['required' => true])], [F::text('areaDocumento', 'Área', ['required' => true])]]),
            F::textarea('finalidadeDocumento', 'Finalidade', ['required' => true]),
            F::columns([[F::select('motivoDocumento', 'Motivo', ['criacao' => 'Criação', 'revisao' => 'Revisão'], ['required' => true])], [F::text('documentoAtual', 'Documento atual (código/versão)')]]),
            F::textarea('descricaoMotivo', 'Descrição da criação ou da revisão', ['required' => true]),
            F::file('minutaDocumento', 'Minuta', ['required' => true]),
        ];

        return self::fluxo([
            'key' => 'cat_controle_documentos', 'name' => 'Controle de documentos e revisão', 'category' => 'Qualidade', 'prefix' => 'DOC',
            'description' => 'Cria, revisa, aprova e publica documentos controlados, com confirmação de leitura e arquivamento da versão anterior.',
            'fimOk' => 'Documento publicado', 'fimReprova' => 'Documento recusado', 'tituloForm' => 'Documento controlado',
        ], $campos, [
            ['key' => 'preparar', 'name' => 'Autor prepara ou atualiza o documento', 'lane' => 'SOLICITANTES', 'sla' => 5, 'decide' => false, 'config' => self::solicitante(), 'extra' => [
                F::text('versaoDocumento', 'Versão proposta', ['required' => true]),
                F::file('minutaFinal', 'Minuta para revisão', ['required' => true]),
            ]],
            ['key' => 'revisao', 'name' => 'Revisores técnicos e áreas impactadas avaliam', 'lane' => 'REVISORES', 'sla' => 5, 'retorno' => 'preparar',
                'labels' => ['devolver' => 'Devolver ao autor'], 'extra' => [F::textarea('comentariosRevisao', 'Comentários da revisão')]],
            ['key' => 'aprovacao_final', 'name' => 'Aprovador final autoriza a publicação', 'lane' => 'APROVADORES', 'sla' => 3, 'retorno' => 'preparar',
                'description' => 'Se houver mudança no documento depois da revisão, devolva ao autor para reiniciar as revisões pertinentes.'],
            ['key' => 'publicar', 'name' => 'Controle de documentos publica a versão vigente', 'lane' => 'DOC_CONTROL', 'sla' => 2, 'decide' => false, 'extra' => [
                F::text('versaoPublicada', 'Versão publicada', ['required' => true]),
                F::columns([[F::date('dataVigencia', 'Vigência a partir de', ['required' => true])], [F::date('proximaRevisao', 'Próxima revisão', ['required' => true])]]),
                F::text('prazoRetencao', 'Prazo de retenção'),
                F::yesNo('versaoAnteriorArquivada', 'Versão anterior arquivada conforme a política?', ['required' => true]),
            ]],
            ['key' => 'confirmar_leitura', 'name' => 'Usuários responsáveis confirmam a leitura', 'lane' => 'LEITORES', 'sla' => 10, 'decide' => false, 'extra' => [
                F::checkbox('cienteLeitura', 'Li e estou ciente do documento publicado', ['required' => true]),
            ]],
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Construtor dos fluxos de aprovação em cadeia
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Monta um fluxo "solicitar → etapas em sequência → fim". Cada etapa é uma tarefa; se `decide` (padrão) tem
     * decisão aprovar/devolver/reprovar. Opções da etapa: key, name, lane, sla, config, description, extra (campos),
     * decide, opcoes, labels, retorno (etapa de destino da devolução; padrão: ajuste do solicitante), when (condição
     * para a etapa ser executada; fora dela é pulada).
     *
     * @param  array<string,mixed>  $meta
     * @param  list<array<string,mixed>>  $campos
     * @param  list<array<string,mixed>>  $steps
     * @return array<string,mixed>
     */
    private static function fluxo(array $meta, array $campos, array $steps): array
    {
        $labelsPadrao = ['aprovar' => 'Aprovar', 'devolver' => 'Devolver para ajuste', 'reprovar' => 'Reprovar'];
        $n = count($steps);
        $usaReprova = false;
        $usaAjuste = false;
        foreach ($steps as $s) {
            if (($s['decide'] ?? true) === false) {
                continue;
            }
            $opcoes = $s['opcoes'] ?? ['aprovar', 'devolver', 'reprovar'];
            $usaReprova = $usaReprova || in_array('reprovar', $opcoes, true);
            $usaAjuste = $usaAjuste || (in_array('devolver', $opcoes, true) && empty($s['retorno']));
        }

        $entry = fn (int $i): string => isset($steps[$i]['when']) ? 'p_'.$steps[$i]['key'] : $steps[$i]['key'];
        $next = fn (int $i): string => $i + 1 < $n ? $entry($i + 1) : 'fim_ok';

        $stages = [['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'SOLICITANTES']];
        $transitions = [['inicio', 'solicitar']];

        $stages[] = self::tarefa('solicitar', 'Registrar solicitação', 'SOLICITANTES', $meta['tituloForm'] ?? 'Solicitação', array_merge([
            F::columns([
                [F::auto('solicitante', 'Solicitante', 'user.name')],
                [F::auto('dataSolicitacao', 'Data da solicitação', 'now.date')],
            ]),
        ], $campos));
        $transitions[] = ['solicitar', $entry(0)];

        foreach ($steps as $i => $s) {
            $k = $s['key'];
            $decide = ($s['decide'] ?? true) !== false;
            $opcoes = $s['opcoes'] ?? ['aprovar', 'devolver', 'reprovar'];
            $labels = ($s['labels'] ?? []) + $labelsPadrao;

            $components = [self::resumo($campos)];
            foreach ((array) ($s['extra'] ?? []) as $c) {
                $components[] = $c;
            }
            if ($decide) {
                $options = [];
                foreach ($opcoes as $o) {
                    $options[$o] = $labels[$o];
                }
                $components[] = F::radio("decisao_$k", 'Decisão', $options, ['required' => true]);
                if (in_array('devolver', $opcoes, true)) {
                    $components[] = F::textarea('motivoDevolucao', 'Motivo da devolução / o que ajustar', ['required' => true, 'when' => ["decisao_$k" => 'devolver']]);
                }
                if (in_array('reprovar', $opcoes, true)) {
                    $components[] = F::textarea('motivoReprovacao', 'Motivo da recusa', ['required' => true, 'when' => ["decisao_$k" => 'reprovar']]);
                }
                $components[] = F::textarea("parecer_$k", 'Parecer / observações');
            }

            $stages[] = self::tarefa($k, $s['name'], $s['lane'], $s['title'] ?? $s['name'], $components, ['slaDays' => $s['sla'] ?? 3] + ($s['config'] ?? []), $s['description'] ?? null);

            if (isset($s['when'])) {
                $stages[] = ['key' => "p_$k", 'name' => 'Aplica: '.$s['name'].'?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => $s['lane']];
                $transitions[] = ["p_$k", $k, ['when' => $s['when'], 'label' => 'Sim']];
                $transitions[] = ["p_$k", $next($i), ['default' => true, 'label' => 'Não se aplica']];
            }

            if (! $decide) {
                $transitions[] = [$k, $next($i)];

                continue;
            }

            $stages[] = ['key' => "g_$k", 'name' => 'Resultado: '.$s['name'], 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => $s['lane']];
            $transitions[] = [$k, "g_$k"];
            $destinos = [
                'aprovar' => [$next($i), 'Aprovado'],
                'devolver' => [$s['retorno'] ?? 'ajustar', 'Devolvido'],
                'reprovar' => ['fim_reprovado', 'Recusado'],
            ];
            $padrao = in_array('reprovar', $opcoes, true) ? 'reprovar' : (in_array('devolver', $opcoes, true) ? 'devolver' : 'aprovar');
            foreach ($opcoes as $o) {
                [$to, $label] = $destinos[$o];
                $transitions[] = $o === $padrao
                    ? ["g_$k", $to, ['default' => true, 'label' => $label]]
                    : ["g_$k", $to, ['when' => B::when(["decisao_$k" => $o]), 'label' => $label]];
            }
        }

        if ($usaAjuste) {
            $stages[] = self::tarefa('ajustar', 'Solicitante ajusta e reenvia', 'SOLICITANTES', 'Ajuste da solicitação', array_merge([
                F::panel('Motivo da devolução', [F::copied(F::textarea('motivoDevolucao', 'Motivo da devolução'))]),
            ], $campos), ['slaDays' => 5] + self::solicitante());
            $transitions[] = ['ajustar', $entry(0)];
        }

        $stages[] = ['key' => 'fim_ok', 'name' => $meta['fimOk'], 'type' => S::END, 'lane' => 'SOLICITANTES', 'config' => ['result' => 'concluido']];
        if ($usaReprova) {
            $stages[] = ['key' => 'fim_reprovado', 'name' => $meta['fimReprova'], 'type' => S::END, 'lane' => 'SOLICITANTES', 'config' => ['result' => $meta['resultadoReprova'] ?? 'reprovado']];
        }

        return [
            'key' => $meta['key'], 'name' => $meta['name'], 'category' => $meta['category'], 'prefix' => $meta['prefix'],
            'description' => $meta['description'], 'stages' => $stages, 'transitions' => $transitions,
        ];
    }

    // ------------------------------------------------------------------------------------------------------------
    // Auxiliares
    // ------------------------------------------------------------------------------------------------------------

    /** @return array{enabled:bool,groupPolicy:string,onReassign:bool} */
    private static function aviso(): array
    {
        return ['enabled' => true, 'groupPolicy' => 'members', 'onReassign' => true];
    }

    /**
     * @param  list<array<string,mixed>>  $components
     * @param  array<string,mixed>  $config
     * @return array<string,mixed>
     */
    private static function tarefa(string $key, string $name, string $lane, string $title, array $components, array $config = [], ?string $description = null): array
    {
        $stage = [
            'key' => $key, 'name' => $name, 'type' => S::USER_TASK, 'lane' => $lane,
            'config' => ['notifyAssignee' => self::aviso()] + $config,
            'form' => ['title' => $title, 'components' => $components],
        ];
        if ($description !== null) {
            $stage['description'] = $description;
        }

        return $stage;
    }

    /** Aprovação do gestor imediato do solicitante; quem abriu não aprova a própria (sobe para a Diretoria). */
    private static function gestor(): array
    {
        return [
            'assignment' => ['mode' => AssignmentRule::REQUESTER_MANAGER, 'fallbackGroup' => 'GESTORES'],
            'separation' => ['blockRequester' => true, 'fallbackGroup' => 'DIRETORIA'],
        ];
    }

    /** Tarefa do próprio solicitante (ajuste, prestação de contas, resposta, assinatura). */
    private static function solicitante(): array
    {
        return ['assignment' => ['mode' => AssignmentRule::REQUESTER, 'fallbackGroup' => 'SOLICITANTES']];
    }

    /** Quem abriu a solicitação não executa a etapa; se for o único que poderia, sobe para o grupo de contingência. */
    private static function semAutoaprovacao(string $fallbackGroup): array
    {
        return ['separation' => ['blockRequester' => true, 'fallbackGroup' => $fallbackGroup]];
    }

    /** @return array<string,mixed> condição "campo operador valor" (o valor precisa ser MAIOR para 'gt') */
    private static function cond(string $field, string $operator, float|int $value): array
    {
        return ['match' => 'all', 'rules' => [['field' => $field, 'operator' => $operator, 'value' => $value]]];
    }

    /**
     * Resumo somente leitura da solicitação para quem decide.
     *
     * @param  list<array<string,mixed>>  $campos
     * @return array<string,mixed>
     */
    private static function resumo(array $campos): array
    {
        return F::panel('Solicitação', array_map([F::class, 'copied'], FormioSchema::dataComponents($campos)));
    }

    /** Moeda em R$: número com duas casas, mostrado como moeda (o mesmo desenho do FOR-1264). */
    private static function moeda(string $key, string $label, array $o = []): array
    {
        $c = F::number($key, $label, $o);
        $c['decimalLimit'] = 2;
        $c['prefix'] = 'R$ ';
        $c['properties'] = ['tmsaDisplay' => 'currency'];

        return $c;
    }
}
