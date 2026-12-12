/**
 * Roteiro do Tour guiado (N30). Textos do Designer (roteiro-dos-baloes); `data-tour` são ganchos estáveis, nunca o texto da tela.
 * Partes 1, 2 e 3. Os passos 0.1 a 0.3 são diálogos do motor.
 */
import type { PartId, TourPart, TourStep } from './types'

/** O que o tour NUNCA aciona; um teste varre o roteiro atrás destes alvos e gestos. */
export const FORBIDDEN_TARGETS = [
  'testar-conexao', 'sincronizar-diretorio', 'enviar-email-teste', 'restaurar-backup', 'salvar-configuracao',
  'config-salvar', 'integracao-testar', 'backup-restaurar', 'email-testar', 'diretorio-sincronizar',
]

const part1: TourStep[] = [
  { id: '1.1', kind: 'agir', target: 'menu-catalogo', title: 'Clique em Catálogo de fluxos', text: 'O Catálogo reúne os fluxos por área. A busca ajuda a encontrar um fluxo e **Novo fluxo** cria ou importa um pacote.', term: { name: 'Fluxo', text: 'a receita de um trabalho que se repete: quem faz o quê, em que ordem.' }, gesture: { click: 'menu-catalogo' } },
  { id: '1.2', kind: 'agir', target: 'catalogo-exemplo-abrir', title: 'Abra o Homologação de fornecedor', text: 'Clique em **Editar fluxo** na linha marcada com **Exemplo do tour**. Esta cópia é só sua; tem prefixo HF, área Compras e uma versão publicada.', gesture: { route: { name: 'flow-editor' } } },
  { id: '1.3', kind: 'explicar', target: 'editor-cabecalho', title: 'O nome e a versão do fluxo', text: 'Aqui estão o nome, o selo do exemplo e a versão. A **Publicado v1** fica congelada: para mudar, crie outra versão. Se já fez isso, verá o seu rascunho.', term: { name: 'Versão publicada', text: 'a versão em uso; só se altera criando outra.' }, why: 'Ninguém altera por engano um processo que outras pessoas estão usando.' },
  { id: '1.4', kind: 'agir', target: ['editor-nova-versao', 'editor-retomar', 'editor-barra'], title: 'Crie ou retome o rascunho', text: 'Clique em **Nova versão** para criar o rascunho v2. Se ele já existe, abra o rascunho e use **Editar** ou **Continuar aqui**, se necessário. Se já está com a edição, use **Já fiz**.', why: 'A edição é exclusiva; após 15 minutos sem atividade ela é liberada.', gesture: { event: 'draft-ready' }, workspace: true },
  { id: '1.5', kind: 'explicar', target: 'editor-barra', title: 'Salvar, validar, testar e publicar', text: '**Salvar rascunho** guarda suas alterações; também há salvamento automático. **Validar** aponta problemas e **Testar rascunho** executa um teste isolado. Desfazer e Refazer ficam ao lado das abas. **Publicar** coloca uma versão em uso; não publicaremos o exemplo.', why: 'O teste não cria solicitações reais.' },
  { id: '1.6', kind: 'explicar', target: 'editor-abas', title: 'As seis abas do editor', text: '**Etapas** e **Formulários** montam o processo. **Diagrama BPMN** mostra o desenho. **Configurações** guarda os dados do fluxo. **Histórico** lista mudanças e **Testes** guarda cenários.' },
  { id: '1.7', kind: 'explicar', target: 'etapas-lista', title: 'As etapas do exemplo', text: 'Há Início, Solicitar homologação, Avaliar documentação, a decisão Aprovado? e os fins Homologado e Não homologado. O ícone mostra o tipo. Se retomou o tour, suas etapas novas também aparecem.', term: { name: 'Etapa', text: 'um passo do processo, com um símbolo no desenho.' } },
  { id: '1.8', kind: 'agir', target: 'etapa-avaliar', title: 'Clique na etapa Avaliar documentação', text: 'Cada linha da lista é uma **etapa**. Clique em **Avaliar documentação** para ver sua configuração.', gesture: { event: 'evaluation-selected' } },
  { id: '1.9', kind: 'explicar', target: 'etapa-quem-executa', title: 'Quem executa a etapa', text: 'A tarefa pode ir para um **grupo fixo**, uma pessoa indicada no formulário, o **gestor imediato** ou o resultado de uma **regra de decisão**. No exemplo, o grupo é **{grupo}**.', term: { name: 'Raia = grupo', text: 'a faixa do desenho BPMN indica o grupo de pessoas responsável pelas etapas.' } },
  { id: '1.10', kind: 'explicar', target: 'etapa-prazo', title: 'Prazo e o que acontece se vencer', text: 'Veja o prazo da etapa. Ao vencer, o sistema pode avisar, desviar a tarefa ou **escalonar** em até três níveis para ela não ficar parada.' },
  { id: '1.11', kind: 'explicar', target: 'etapa-acoes', title: 'Ações do executor e avisos', text: 'Aqui você define ações como devolver à etapa anterior e passar a tarefa. Os avisos de conclusão também são configurados nesta etapa.' },
  { id: '1.12', kind: 'agir', target: 'aba-formularios', title: 'Toda tarefa humana tem um formulário', text: 'A avaliação usa o formulário **Avaliação documental**. Quem executa preenche esse formulário. Clique na aba **Formulários** para ver como ele é montado.', gesture: { event: 'tab-forms' } },
  { id: '1.13', kind: 'explicar', target: 'formularios-visao', title: 'A aba Formulários', text: 'À esquerda há um formulário por tarefa humana. A área de construção reúne componentes e campos. O painel **Fornecedor** da avaliação mostra dados copiados da etapa anterior, só para leitura.' },
  { id: '1.14', kind: 'agir', target: 'formulario-cadastro', title: 'Abra o Cadastro inicial do fornecedor', text: 'Clique no formulário da etapa **Solicitar homologação**. Ele tem Razão social, CNPJ, Categoria e Documentos.', gesture: { event: 'opening-selected' } },
  { id: '1.15', kind: 'agir', target: 'formulario-construtor', title: 'Adicione o componente Texto', text: 'Arraste **Texto** da paleta para baixo de Documentos. Pelo teclado, use Tab para chegar ao componente e Enter para adicioná-lo. A janela de propriedades abrirá. Se o gesto não for detectado, use **Já fiz**.', why: 'A paleta só oferece o que o sistema sabe validar e guardar.', gesture: { event: 'field-opened' }, workspace: true },
  { id: '1.16', kind: 'agir', target: 'campo-propriedades', side: 'left', title: 'Dê um nome ao campo', text: 'No **Rótulo**, digite **Telefone de contato**. A chave técnica se preenche sozinha. **Obrigatório** exige resposta; o texto de ajuda aparece junto do campo. Depois clique em **Aplicar ao campo**.', gesture: { event: 'field-saved' }, workspace: true },
  { id: '1.17', kind: 'explicar', target: 'formulario-construtor', title: 'Como o solicitante vê', text: 'O campo novo aparece no formulário. Use **Pré-visualizar como usuário** para conferir e **Voltar ao editor** para continuar. O rascunho é salvo automaticamente; o botão **Salvar formulário** também está disponível.', workspace: true },
  { id: '1.18', kind: 'agir', target: 'aba-diagrama', title: 'Abra a aba Diagrama BPMN', text: 'O mesmo fluxo aparece desenhado. A decisão **Aprovado?** é o losango. Use **Ajustar** e o minimapa para navegar.', term: { name: 'BPMN', text: 'o padrão de desenho de processos; o gateway (losango) escolhe o caminho conforme uma resposta.' }, gesture: { event: 'tab-diagram' } },
  { id: '1.19', kind: 'explicar', target: 'diagrama-area', title: 'Editar o desenho', text: 'Clique em **Editar** no próximo passo. Você pode mover, ligar e adicionar **Início, Tarefa humana, Integração, Decisão, Caminhos paralelos, Timer e Fim**.', why: 'Assim, tudo o que você desenha pode ser executado pelo sistema.' },
  { id: '1.20', kind: 'agir', target: 'diagrama-area', title: 'Adicione e nomeie uma Tarefa humana', text: 'Entre em **Editar**. Arraste **Tarefa humana** para a seta entre Solicitar homologação e Avaliar documentação. Dê o nome **Validar CNPJ** com duplo clique e confirme. Depois clique em **Aplicar edições ao rascunho**. Se preferir usar o teclado, Tab alcança a paleta e Enter insere a etapa.', gesture: { event: 'diagram-applied' }, workspace: true },
  { id: '1.21', kind: 'agir', target: 'aba-etapas', title: 'Volte para Etapas', text: 'Clique em **Etapas**: a tarefa **Validar CNPJ** aparece na lista com formulário vazio. Diagrama e lista mostram o mesmo fluxo de dois jeitos.', gesture: { event: 'tab-stages' } },
  { id: '1.22', kind: 'explicar', target: 'editor-abas', title: 'Configurações, Histórico, Testes e Publicar', text: 'Você pode consultar **Configurações**, **Histórico** e **Testes** pelas abas. Nos fluxos reais, **Publicar** valida e coloca a versão em uso. O exemplo não pode ser publicado: seu rascunho fica guardado e a Parte 2 usa a v1 publicada.', workspace: true },
]

const part2: TourStep[] = [
  { id: '2.1', kind: 'agir', target: 'menu-area-compras', side: 'right', title: 'Clique na área Compras', text: 'As **áreas** agrupam os fluxos. Clique em **Compras**, no menu, para filtrar o Catálogo. Para achar algo mais rápido, use também a busca da barra superior.', gesture: { route: { name: 'catalog', query: { category: 'Compras' } }, click: 'menu-area-compras' } },
  { id: '2.2', kind: 'agir', target: 'catalogo-exemplo-iniciar', side: 'left', title: 'Inicie a Homologação de fornecedor', text: 'Clique em **Iniciar** no fluxo marcado com **Exemplo do tour**.', gesture: { route: { name: 'flow-start' } } },
  { id: '2.3', kind: 'explicar', target: 'abertura-formulario', side: 'left', title: 'A tela de abertura', text: 'É o formulário da primeira etapa. Os campos com asterisco são obrigatórios, os anexos passam por verificação de antivírus e **Salvar rascunho** guarda o que você digitou sem enviar.' },
  { id: '2.4', kind: 'agir', target: 'abertura-formulario', side: 'right', title: 'Preencha a solicitação', text: 'Preencha **Razão social, CNPJ, Categoria** e **Documentos**. Deixe um campo obrigatório vazio e veja o aviso. Se preferir, use o botão abaixo: ele preenche com dados fictícios.', why: 'No dia a dia, quem abre a solicitação preenche este mesmo formulário.', action: { id: 'fill-example', label: 'Preencher com exemplo' }, hint: 'Se o anexo for pedido, use um arquivo inofensivo ou toque em “Pular anexo” quando o campo permitir. Uma rejeição do antivírus não é erro do tour.' },
  { id: '2.5', kind: 'agir', target: 'abertura-enviar', side: 'top', title: 'Abra a solicitação', text: 'Clique em **Abrir solicitação**. Em seguida o tour espera o sistema.', term: { name: 'Solicitação', text: 'uma execução do fluxo, com número próprio. Um fluxo, muitas solicitações.' }, gesture: { click: 'abertura-enviar' }, afterClick: { route: 'instance', title: 'Enviando a solicitação', text: 'Estamos registrando a solicitação. Ela ganha um número (aqui, **HF-T0001**) e entra na próxima etapa.' } },
  { id: '2.6', kind: 'explicar', target: 'instancia-cabecalho', side: 'bottom', title: 'A tela da solicitação', text: 'Ela tem número, situação e as abas **Linha do tempo, Comentários** e **Anexos**. O diagrama mostra em que etapa a solicitação está.' },
  { id: '2.7', kind: 'agir', target: 'menu-minhas-tarefas', side: 'right', title: 'Clique em Minhas tarefas', text: 'O número ao lado do nome diz quantas tarefas esperam por você. A solicitação que você acabou de enviar já gerou uma delas.', gesture: { route: { name: 'inbox' }, click: 'menu-minhas-tarefas' } },
  { id: '2.8', kind: 'explicar', target: 'tarefas-recursos', side: 'bottom', title: 'O que mais há em Minhas tarefas', text: 'Filtros salvos, busca, prazo, ações em lote e passar a tarefa a um colega. Aqui só mostramos; não vamos usar agora.' },
  { id: '2.9', kind: 'agir', target: 'tarefa-abrir', side: 'bottom', title: 'Abra a tarefa Avaliar documentação', text: 'No dia a dia só o grupo **{grupo}** vê esta tarefa. No exemplo você pode agir mesmo sem ser do grupo.', gesture: { route: { name: 'task' } }, slow: true, wait: { title: 'Aguardando a tarefa aparecer…', text: 'Estamos esperando o sistema criar a sua tarefa. Costuma levar poucos segundos.' } },
  { id: '2.10', kind: 'explicar', target: 'tarefa-painel', side: 'left', title: 'Dados da etapa anterior e a decisão', text: 'O painel **Fornecedor** mostra o que foi enviado, só para leitura. Abaixo estão **Fornecedor aprovado?** e **Parecer**. O prazo e a instrução da etapa aparecem no alto.' },
  { id: '2.11', kind: 'agir', target: 'tarefa-concluir', side: 'top', title: 'Responda e conclua', text: 'Marque **Sim**, escreva um parecer curto e conclua a tarefa. A decisão **Aprovado?** envia a solicitação a Homologado se a resposta for Sim, ou a Não homologado se for Não.', gesture: { click: 'tarefa-concluir' } },
  { id: '2.12', kind: 'explicar', target: 'sino', side: 'bottom', title: 'Avisos no sino', text: 'O sino avisa de novas tarefas e conclusões, em tempo real. No exemplo nenhum e-mail real é enviado.' },
  { id: '2.13', kind: 'agir', target: 'menu-acompanhar', side: 'right', title: 'Clique em Acompanhar', text: 'Aqui você vê onde cada solicitação está, quem é o responsável e o prazo, e pode filtrar.', gesture: { route: { name: 'monitor' }, click: 'menu-acompanhar' } },
  { id: '2.14', kind: 'explicar', target: 'acompanhar-desempenho', side: 'bottom', title: 'A aba Desempenho', text: 'Mostra o tempo por etapa e o volume do processo. O exemplo não entra nesses números.' },
  { id: '2.15', kind: 'agir', target: 'acompanhar-abrir', side: 'bottom', title: 'Abra a solicitação concluída', text: 'A **Linha do tempo** mostra quem fez o quê e quando: é o registro de auditoria. Dali também é possível comentar ou cancelar uma solicitação.', gesture: { route: { name: 'instance' } } },
  { id: '2.16', kind: 'explicar', target: 'busca-global', side: 'bottom', title: 'Busca global', text: 'Procure por número, fornecedor ou palavra. Os resultados mostram só o que você pode ver.' },
  { id: '2.17', kind: 'explicar', target: 'menu-analise', side: 'right', title: 'Relatórios e Auditoria', text: '**Relatórios** geram PDF, CSV e XLSX, inclusive agendados. **Auditoria** guarda um registro que não pode ser alterado. Só aparecem para quem tem permissão; sem permissão, o passo é pulado.', routes: ['reports', 'audit'] },
  { id: '2.18', kind: 'explicar', end: true, title: 'Você completou o ciclo', text: 'Abrir, executar, acompanhar: é o ciclo de toda solicitação. A Parte 3 mostra o que há por trás: usuários, integrações, regras e configurações.' },
]

const part3: TourStep[] = [
  { id: '3.0', kind: 'explicar', target: 'menu-base-conhecimento', side: 'right', title: 'Existe uma área só para administradores', text: 'Usuários e grupos, integrações, regras de decisão e configurações ficam numa área que o seu perfil não abre, então o tour não entra lá. Se precisar de algo dessa área, peça ao administrador. Para entender como as coisas funcionam, consulte a **Base de conhecimento**, aqui no menu.', withoutRoutes: ['admin-groups', 'admin-integrations', 'admin-decision-tables', 'settings'] },
  { id: '3.1', kind: 'agir', target: 'menu-usuarios-grupos', side: 'right', title: 'Clique em Usuários e grupos', text: 'Aqui estão as pessoas, os grupos e os papéis (Designer, Publisher, Executor, Administrador). Os grupos são as raias dos fluxos. As pessoas vêm do Entra ID ou de contas locais. Quem está no grupo responsável por uma etapa vê a tarefa dela.', gesture: { route: { name: 'admin-groups' }, click: 'menu-usuarios-grupos' }, routes: ['admin-groups'] },
  { id: '3.2', kind: 'explicar', target: 'grupos-tabela', side: 'left', title: 'Sem grupo, a tarefa fica parada', text: 'Se um grupo não tem membros, ninguém recebe as tarefas dele. Mantenha os grupos com pessoas.', routes: ['admin-groups'] },
  { id: '3.3', kind: 'agir', target: 'menu-integracoes', side: 'right', title: 'Clique em Integrações e entregas', text: 'Aqui ficam as conexões com outros sistemas (importadas de Swagger), o AX como conector opcional e o painel de entregas: e-mails e avisos enviados, com falhas e novas tentativas.', gesture: { route: { name: 'admin-integrations' }, click: 'menu-integracoes' }, routes: ['admin-integrations'] },
  { id: '3.4', kind: 'explicar', target: 'integracoes-uso', side: 'bottom', title: 'Onde isso entra no fluxo', text: 'Uma etapa do tipo **Integração** chama uma conexão, e um campo de formulário pode consultar dados nela. O tour não testa conexão nem sincroniza nada.', routes: ['admin-integrations'] },
  { id: '3.5', kind: 'agir', target: 'menu-regras', side: 'right', title: 'Clique em Regras de decisão', text: 'Tabelas com entradas, regras e saída, mantidas sem código.', gesture: { route: { name: 'admin-decision-tables' }, click: 'menu-regras' }, routes: ['admin-decision-tables'] },
  { id: '3.6', kind: 'explicar', target: 'regras-tabela', side: 'bottom', title: 'Onde aplicar uma regra de decisão', text: 'Uma regra de decisão entra no fluxo em dois pontos: (1) na **decisão** (o losango), campo **Como decide?**, para escolher o caminho; (2) na **tarefa humana**, campo **Quem executa?**, para o resultado virar o grupo responsável. No Homologação de fornecedor, o losango Aprovado? hoje usa uma pergunta simples; se o critério passasse a depender de categoria e valor, entraria uma regra de decisão.', routes: ['admin-decision-tables'] },
  { id: '3.7', kind: 'agir', target: 'menu-configuracoes', side: 'right', title: 'Clique em Configurações', text: 'Os ajustes da organização, agrupados: **Identidade**, **Comunicação**, **Governança**, **Dados** e **Modelagem**.', gesture: { route: { name: 'settings' }, click: 'menu-configuracoes' }, routes: ['settings'] },
  { id: '3.8', kind: 'explicar', target: 'configuracoes-cartoes', side: 'left', title: 'Três exemplos', text: '**Publicação de fluxos**: quem publica o que foi desenhado? **Calendários úteis**: como o prazo conta dias úteis? **Backup e recuperação**: e se o sistema cair? O tour só olha; nada é alterado.', routes: ['settings'] },
  { id: '3.9', kind: 'agir', target: 'menu-base-conhecimento', side: 'right', title: 'Clique em Base de conhecimento', text: 'Guias de integrações e de regras de decisão, para consultar quando quiser.', gesture: { route: { name: 'docs-knowledge-home' }, click: 'menu-base-conhecimento' } },
  { id: '3.10', kind: 'explicar', end: true, title: 'O que você viu', text: 'Você conheceu a administração: usuários e grupos, integrações, regras de decisão, configurações e a Base de conhecimento.' },
]

export const PARTS: TourPart[] = [
  {
    id: 1, title: 'Desenhar um fluxo', minutes: 12, needsDesign: true,
    summary: 'Edite o exemplo Homologação de fornecedor: crie um campo, uma etapa e passe por todas as abas do editor.',
    seen: ['Criou ou retomou um rascunho do exemplo', 'Conheceu responsáveis, prazos e ações das etapas', 'Adicionou um campo e uma tarefa humana; conheceu as abas do editor'], steps: part1,
  },
  {
    id: 2, title: 'Usar o sistema', minutes: 10,
    summary: 'Abra uma solicitação, execute a tarefa, acompanhe o andamento e veja o histórico.',
    seen: ['Abriu uma solicitação, com formulário e número próprio', 'Executou a tarefa Avaliar documentação em Minhas tarefas', 'Acompanhou o andamento e leu a linha do tempo da solicitação'],
    steps: part2,
  },
  {
    id: 3, title: 'Conhecer a administração', minutes: 6,
    summary: 'Visite usuários e grupos, integrações, regras de decisão e configurações, só olhando.',
    seen: ['Viu onde ficam pessoas, grupos e papéis', 'Viu as conexões, as regras de decisão e as configurações da organização', 'Sabe onde consultar a Base de conhecimento'],
    steps: part3,
  },
]

export const partById = (id: number): TourPart | undefined => PARTS.find((p) => p.id === id)
/** Todos os passos do roteiro, para o teste que varre o que o tour pode acionar. */
export const allSteps = (): TourStep[] => PARTS.flatMap((p) => p.steps)
export const stepIdPart = (id: string): PartId | null => {
  const n = Number(id.split('.')[0])
  return n === 1 || n === 2 || n === 3 ? n : null
}
