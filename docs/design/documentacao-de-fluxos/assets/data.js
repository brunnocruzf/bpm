/* =====================================================================
   Dados fictícios do protótipo (nenhum dado real; nomes e códigos inventados).
   Cenário: documento "Solicitação de compra de materiais" (POP-COM-001), área Compras.
   ===================================================================== */
(function () {
  const PEOPLE = {
    marina: { name: 'Marina Souza', tone: 'c1', role: 'Analista de processos' },
    rafael: { name: 'Rafael Nunes', tone: 'c2', role: 'Gerente financeiro' },
    helena: { name: 'Helena Prado', tone: 'c3', role: 'Administradora' },
    carlos: { name: 'Carlos Lima', tone: 'c4', role: 'Analista de compras' },
    paulo: { name: 'Paulo Ribeiro', tone: '', role: 'Comprador' },
    bruno: { name: 'Bruno Tavares', tone: 'c2', role: 'Auditor interno' },
    patricia: { name: 'Patrícia Alves', tone: 'c3', role: 'Contadora' },
    juliana: { name: 'Juliana Costa', tone: 'c4', role: 'Analista de RH' },
  };

  // Perfis (matriz de permissões do briefing, seção 7). O servidor decide; a tela reflete.
  const ROLES = {
    leitor:  { label: 'Leitor comum', who: 'paulo',  groups: 'Compras', seeAll: false, design: false, history: false, review: false, access: 'resumo', admin: false, audit: false },
    editor:  { label: 'Editor (designer / dono)', who: 'marina', groups: 'BPM · Designers', seeAll: true, design: true, history: true, review: false, access: 'dono', admin: false, audit: false },
    revisor: { label: 'Revisor / publicador', who: 'rafael', groups: 'Financeiro · Publicadores', seeAll: true, design: false, history: true, review: true, access: 'leitura', admin: false, audit: false },
    auditor: { label: 'Auditor', who: 'bruno', groups: 'Auditoria interna', seeAll: true, design: false, history: true, review: false, access: 'leitura', admin: false, audit: true },
    admin:   { label: 'Administrador', who: 'helena', groups: 'TI · Administradores', seeAll: true, design: true, history: true, review: true, access: 'admin', admin: true, audit: true },
  };

  const AREAS = ['Qualidade', 'Compras', 'Operações', 'Financeiro', 'Recursos Humanos', 'TI'];

  // Documentos do catálogo. rev = revisão vigente; pending = pedido de aprovação aberto; returned = última devolvida
  const DOCS = [
    { key: 'solicitacao_compra_materiais', name: 'Solicitação de compra de materiais', code: 'POP-COM-001', area: 'Compras', icon: 'shopping-cart', owner: 'marina', pinned: true,
      summary: 'Da identificação da necessidade à conferência da nota fiscal, com alçada de aprovação por valor.',
      rev: { n: 4, at: '12/12/2026' }, pending: { n: 5, by: 'marina', reviewer: 'rafael', at: '17/12/2026' }, draft: true, editing: { who: 'marina', mine: true, since: '10:32' }, updated: '18/12/2026 11:42', as: 'as-is' },
    { key: 'item_reprovado_recebimento', name: 'Item Reprovado no Recebimento (PO 159)', code: 'PO-159', area: 'Qualidade', icon: 'workflow', owner: 'marina', pinned: true,
      summary: 'PO 159 — tratativa oficial de itens não conformes detectados no recebimento: análise, RACF, plano de ação e disposição.',
      rev: { n: 2, at: '14/12/2026' }, updated: '14/12/2026 10:49', as: 'as-is' },
    { key: 'homologacao_fornecedores', name: 'Homologação de fornecedor', code: 'POP-COM-002', area: 'Compras', icon: 'briefcase', owner: 'carlos',
      summary: 'Avaliação documental, fiscal e de qualidade para aprovação e manutenção de fornecedor homologado.',
      rev: { n: 2, at: '30/11/2026' }, draft: true, editing: { who: 'carlos', mine: false, since: '09:10' }, updated: '18/12/2026 09:48', as: 'to-be' },
    { key: 'adiantamento_fornecedores', name: 'FOR-1264 · Adiantamento e pagamento de fornecedores', code: 'POP-FIN-004', area: 'Financeiro', icon: 'send', owner: 'rafael',
      summary: 'Solicitação de adiantamento, programação, alçadas de aprovação e conciliação bancária.',
      rev: { n: 3, at: '17/12/2026' }, updated: '17/12/2026 16:54', as: 'as-is' },
    { key: 'fechamento_contabil', name: 'Fechamento contábil mensal', code: 'POP-FIN-007', area: 'Financeiro', icon: 'calculator', owner: 'patricia',
      summary: 'Calendário, conciliações e aprovações do fechamento contábil de cada mês.',
      rev: null, draft: true, editing: { who: 'marina', mine: true, since: '08:55' }, updated: '18/12/2026 08:55', as: 'as-is' },
    { key: 'banco_horas_ponto', name: 'FOR-023 · Banco de Horas e Ocorrência de Ponto', code: 'POP-RH-001', area: 'Recursos Humanos', icon: 'calendar', owner: 'juliana',
      summary: 'Regras de horas extras, banco de horas e ajustes de ponto com aprovação do gestor imediato e do RH.',
      rev: { n: 5, at: '12/11/2026' }, updated: '12/11/2026 18:53', as: 'to-be' },
    { key: 'recebimento_expedicao', name: 'Recebimento físico e conferência de materiais', code: '', area: 'Operações', icon: 'truck', owner: 'carlos',
      summary: 'Descarga, conferência cega no almoxarifado e encaminhamento para inspeção da Qualidade.',
      rev: null, pending: { n: 1, by: 'carlos', reviewer: 'helena', at: '16/12/2026' }, draft: true, updated: '16/12/2026 17:30', as: 'to-be' },
    { key: 'concessao_acesso_sistemas', name: 'Concessão de acesso a sistemas', code: 'POP-TI-003', area: 'TI', icon: 'key-round', owner: 'helena',
      summary: 'Pedido, aprovação do gestor e liberação de perfis nos sistemas corporativos.',
      rev: { n: 1, at: '19/11/2026' }, returned: { n: 2 }, draft: true, updated: '15/12/2026 10:12', as: 'as-is' },
    { key: 'controle_contratos', name: 'Controle de contratos de fornecimento', code: 'POP-COM-009', area: 'Compras', icon: 'file-text', owner: 'helena', archived: true,
      summary: 'Registro, vigência e renovação dos contratos com fornecedores.',
      rev: { n: 3, at: '07/08/2026' }, updated: '30/11/2026 09:00', as: 'as-is' },
  ];

  // ---------------- Diagrama: geometria (o desenho é do BPMN; os textos vêm de EL) ----------------
  const LX = 60; // largura das duas colunas de cabeçalho (pool + raia)
  // k (forma no canvas): start | int | boundary | end (com m = marcador do evento, ni = não interruptivo)
  //   user | manual | service | send | receive | rule | script | task | call | sub | adhoc | transaction | event-sub
  //   gw (com gk = exclusive | parallel | inclusive | complex | event) | store | dobj | annot | group
  // O desenhador (doc.js → drawShape) cobre todo o vocabulário do bpmn-js 18.31; este exemplo usa uma parte dele.
  const DG = {
    W: 1010, H: 510,
    pool: { id: 'pool', x: 0, y: 0, w: 1010, h: 420 },
    lanes: [{ id: 'lane1', y: 0, h: 140 }, { id: 'lane2', y: 140, h: 140 }, { id: 'lane3', y: 280, h: 140 }],
    // Participante externo como pool recolhido (caixa-preta), ligado por fluxos de mensagem
    pools2: [{ id: 'forn', y: 460, h: 50 }],
    shapes: [
      { id: 'start', k: 'start', cx: 130, cy: 70, r: 17, lane: 'lane1' },
      { id: 't1', k: 'user', cx: 232, cy: 70, w: 100, h: 66, lane: 'lane1' },
      { id: 't2', k: 'user', cx: 352, cy: 210, w: 100, h: 66, lane: 'lane2' },
      { id: 'gw', k: 'gw', gk: 'exclusive', cx: 465, cy: 210, r: 27, lane: 'lane2' },
      { id: 't3', k: 'user', cx: 575, cy: 350, w: 100, h: 66, lane: 'lane3' },
      { id: 't4', k: 'service', cx: 690, cy: 210, w: 100, h: 66, lane: 'lane2' },
      { id: 'catch', k: 'int', m: 'message', cx: 782, cy: 210, r: 17, lane: 'lane2', lp: 'above' },
      { id: 't5', k: 'user', cx: 885, cy: 210, w: 100, h: 66, lane: 'lane2' },
      { id: 'end', k: 'end', cx: 975, cy: 210, r: 17, lane: 'lane2' },
      { id: 'ds', k: 'store', cx: 900, cy: 350, w: 52, h: 46, lane: 'lane3' },
      { id: 'nf', k: 'dobj', cx: 885, cy: 72, w: 36, h: 46, lane: 'lane2', lp: 'right' },
      { id: 'annot', k: 'annot', cx: 420, cy: 66, w: 150, h: 50, lane: 'lane1' },
      { id: 'escEnd', k: 'end', m: 'escalation', cx: 440, cy: 404, r: 15, lane: 'lane3', lp: 'left' },
      // evento de borda por último: desenhado por cima da borda da tarefa “Aprovar compra”
      { id: 'bt', k: 'boundary', m: 'timer', ni: true, cx: 545, cy: 383, r: 14, lane: 'lane3', attachedTo: 't3', lp: 'below-right' },
    ],
    flows: [
      { id: 'f1', pts: [[147, 70], [182, 70]] },
      { id: 'f2', pts: [[282, 70], [352, 70], [352, 177]] },
      { id: 'f3', pts: [[402, 210], [438, 210]] },
      { id: 'f4', pts: [[492, 210], [640, 210]], label: 'Não', lx: 560, ly: 200 },
      { id: 'f5', pts: [[465, 237], [465, 350], [525, 350]], label: 'Sim', lx: 479, ly: 300 },
      { id: 'f6', pts: [[625, 350], [690, 350], [690, 243]] },
      { id: 'f7', pts: [[740, 210], [765, 210]] },
      { id: 'f8', pts: [[799, 210], [835, 210]] },
      { id: 'f9', pts: [[935, 210], [958, 210]] },
      { id: 'fb', pts: [[545, 397], [545, 404], [455, 404]] },
      { id: 'm1', pts: [[715, 243], [715, 460]], kind: 'msg', label: 'Pedido de compra', lx: 709, ly: 446, la: 'end' },
      { id: 'm2', pts: [[782, 460], [782, 227]], kind: 'msg', label: 'Material e nota fiscal', lx: 789, ly: 446 },
      { id: 'a1', pts: [[420, 91], [465, 183]], kind: 'assoc' },
      { id: 'a2', pts: [[900, 243], [900, 325]], kind: 'dassoc' },
      { id: 'a3', pts: [[885, 98], [885, 177]], kind: 'dassoc' },
    ],
  };
  // Ordem de leitura do processo (botões Anterior / Próximo do painel do elemento)
  const READ_ORDER = ['start', 't1', 't2', 'gw', 't3', 'bt', 'escEnd', 't4', 'catch', 't5', 'end', 'nf', 'ds', 'annot'];

  // ---------------- Documentação por elemento ----------------
  // kind: tipo para escolher os campos (activity | event | gateway | flow | data | pool | lane | group | annot)
  const EL = {
    pool:  { kind: 'pool', type: 'Pool', name: 'TMSA · Suprimentos', desc: 'Área de Suprimentos da TMSA, que centraliza as compras de materiais.', obs: '' },
    lane1: { kind: 'lane', type: 'Raia', name: 'Solicitante', desc: 'Qualquer área requisitante de material (solicitante e chefia imediata).', obs: '' },
    lane2: { kind: 'lane', type: 'Raia', name: 'Compras', desc: 'Time de compras da área de Suprimentos.', obs: '' },
    lane3: { kind: 'lane', type: 'Raia', name: 'Financeiro', desc: 'Gerência financeira (alçada de aprovação).', obs: '' },
    start: { kind: 'event', type: 'Evento de início', name: 'Necessidade identificada', lane: 'lane1', desc: 'A área requisitante identifica a necessidade de material e decide abrir uma solicitação.', rules: '', docs: [], obs: '' },
    t1: { kind: 'activity', type: 'Tarefa de usuário', name: 'Registrar solicitação de compra', lane: 'lane1',
      desc: 'O solicitante registra o pedido no ERP, informando item, quantidade, centro de custo e justificativa.', resp: '', inputs: 'Necessidade validada pela chefia', outputs: 'Solicitação de compra registrada',
      systems: ['ERP TMSA'], rules: 'Toda solicitação exige centro de custo e justificativa.', risks: '', controls: '', evidence: '', term: 'Até 1 dia útil após a necessidade', docs: [], detail: '', obs: '' },
    t2: { kind: 'activity', type: 'Tarefa de usuário', name: 'Cotar com fornecedores', lane: 'lane2',
      desc: '', resp: '', inputs: 'Solicitação registrada', outputs: 'Mapa de cotação', systems: ['ERP TMSA'], rules: '', risks: '', controls: '', evidence: '', term: '', docs: [], detail: '', obs: '' },
    gw: { kind: 'gateway', type: 'Gateway exclusivo', name: 'Valor acima de R$ 10 mil?', lane: 'lane2',
      desc: 'Define se a compra precisa de aprovação do Financeiro antes de virar pedido.', criterion: '', outs: [{ label: 'Sim', to: 'Aprovar compra' }, { label: 'Não', to: 'Emitir pedido de compra' }], rules: '', obs: '' },
    t3: { kind: 'activity', type: 'Tarefa de usuário', name: 'Aprovar compra', lane: 'lane3',
      desc: 'O gerente financeiro avalia o mapa de cotação e aprova ou rejeita a compra.', resp: 'Gerente financeiro', inputs: 'Mapa de cotação', outputs: 'Compra aprovada', systems: ['ERP TMSA'],
      rules: 'Alçada: compras acima de R$ 10 mil exigem a aprovação do gerente financeiro.', risks: 'Compra sem aprovação na alçada correta', controls: 'Bloqueio do pedido no ERP sem aprovação', evidence: 'Trilha de aprovação no ERP', term: 'Até 2 dias úteis', docs: [], detail: '', obs: '' },
    t4: { kind: 'activity', type: 'Tarefa de serviço', name: 'Emitir pedido de compra', lane: 'lane2',
      desc: '', resp: '', inputs: '', outputs: '', systems: [], rules: '', risks: '', controls: '', evidence: '', term: '', docs: [], detail: '', obs: '' },
    catch: { kind: 'event', type: 'Evento intermediário de captura de mensagem', name: 'Material entregue', lane: 'lane2', desc: 'O fornecedor entrega o material e a nota fiscal chega à área de Compras.', rules: '', docs: [], obs: '' },
    t5: { kind: 'activity', type: 'Tarefa de usuário', name: 'Conferir nota fiscal', lane: 'lane2',
      desc: 'Conferir se itens, quantidades e valores da nota fiscal coincidem com o pedido de compra e registrar o recebimento no ERP.', resp: '', inputs: 'Nota fiscal; pedido de compra', outputs: 'Recebimento registrado no ERP',
      systems: ['ERP TMSA'], rules: 'Divergência acima de 2% bloqueia o recebimento até a correção pelo fornecedor (NORMA-COM-07).', risks: 'Pagamento de item não recebido', controls: 'Conferência dupla por amostragem', evidence: 'Relatório de conferência (ERP)',
      term: 'Até 2 dias úteis após a entrega', docs: [{ t: 'Instrução de trabalho IT-COM-12', k: 'Base de conhecimento' }, { t: 'POP-FIN-004 · Pagamento de fornecedores', k: 'Documento' }], detail: '', obs: 'Notas de serviço seguem o fluxo do Financeiro.' },
    end: { kind: 'event', type: 'Evento de fim', name: '', lane: 'lane2', desc: '', rules: '', docs: [], obs: '' },
    ds: { kind: 'data', type: 'Depósito de dados', name: 'ERP TMSA', lane: 'lane3', desc: 'Sistema de gestão onde ficam solicitações, cotações e pedidos.', where: 'ERP TMSA (módulo Suprimentos)', personal: false, obs: '' },
    annot: { kind: 'annot', type: 'Anotação de texto', name: '', text: 'Alçada: ver POP-COM-001, seção 4.', lane: 'lane1' },
    nf: { kind: 'data', type: 'Objeto de dados', name: 'Nota fiscal', lane: 'lane2', desc: 'Nota fiscal eletrônica do fornecedor, conferida contra o pedido.', where: 'Portal do fornecedor e ERP TMSA', personal: false, obs: '' },
    bt: { kind: 'event', type: 'Evento de borda · temporizador (não interruptivo)', name: '2 dias úteis sem decisão', lane: 'lane3', desc: 'Se o gerente financeiro não decidir em 2 dias úteis, a diretoria é avisada. A aprovação continua aberta.', rules: 'Prazo de referência da Política de compras 2026.', docs: [], obs: '' },
    escEnd: { kind: 'event', type: 'Evento de fim · escalonamento', name: 'Escalar à diretoria', lane: 'lane3', desc: 'Aviso à diretoria de Suprimentos sobre a aprovação atrasada.', rules: '', docs: [], obs: '' },
    forn: { kind: 'pool', type: 'Pool recolhido (participante externo)', name: 'Fornecedor', desc: 'Fornecedor homologado que recebe o pedido e entrega material e nota fiscal. O processo interno dele não é desenhado.', obs: '' },
    m1: { kind: 'flow', type: 'Fluxo de mensagem', name: 'Pedido de compra', desc: 'Pedido emitido no ERP e enviado ao fornecedor pelo portal.', rules: '', obs: '' },
    m2: { kind: 'flow', type: 'Fluxo de mensagem', name: 'Material e nota fiscal', desc: 'Entrega física do material com a nota fiscal eletrônica.', rules: '', obs: '' },
    f4: { kind: 'flow', type: 'Fluxo de sequência', name: 'Não', desc: 'Compras até R$ 10 mil seguem direto para o pedido.', rules: 'Valor total da solicitação até R$ 10.000,00.', obs: '' },
    f5: { kind: 'flow', type: 'Fluxo de sequência', name: 'Sim', desc: '', rules: '', obs: '' },
  };
  const ACTIVITIES = ['t1', 't2', 't3', 't4', 't5'];
  const ORPHANS = [{ name: 'Revisar pedido', type: 'Tarefa de usuário', since: 'removida em 17/12/2026' }];

  const FLOW_DOC = {
    name: 'Solicitação de compra de materiais', area: 'Compras', code: 'POP-COM-001', as: 'as-is', nextReview: '12/06/2027',
    objective: 'Garantir que toda compra de materiais seja solicitada, cotada, aprovada na alçada correta e recebida com conferência fiscal.',
    scope: 'Começa quando a área requisitante identifica a necessidade e termina com o recebimento conferido no ERP. Não cobre compras de serviços nem importações.',
    owner: 'marina', involved: ['Financeiro', 'Almoxarifado'], summaryCard: 'Da identificação da necessidade à conferência da nota fiscal, com alçada de aprovação por valor.',
    trigger: 'Necessidade de material identificada pela área requisitante.', outputs: 'Material recebido e conferido; pedido registrado no ERP.',
    systems: ['ERP TMSA', 'Portal do fornecedor'], rules: 'NORMA-COM-07 · Alçada de compras; Política de compras 2026.', kpis: 'Prazo médio de compra: 7 dias · Compras emergenciais: até 3%.',
    risks: [{ r: 'Compra sem aprovação na alçada', c: 'Bloqueio automático do pedido no ERP' }, { r: 'Fornecedor fora da base homologada', c: 'Cotação só com fornecedores homologados' }],
    glossary: [{ t: 'Alçada', d: 'Limite de valor que cada cargo pode aprovar.' }, { t: 'Mapa de cotação', d: 'Quadro comparativo das propostas recebidas.' }],
    related: [{ t: 'POP-COM-002 · Homologação de fornecedores', k: 'Documento' }, { t: 'Política de compras 2026', k: 'Base de conhecimento' }],
    executable: '', tags: ['compras', 'suprimentos', 'alçada'],
  };

  // ---------------- Histórico (rascunho de POP-COM-001) ----------------
  // area: diagram | doc | elems | edit
  const HISTORY = [
    { id: 'h1', day: 'Hoje · 18/12/2026', who: 'marina', time: '11:42', area: 'elems', sum: 'Documentou a atividade “Conferir nota fiscal”', before: 'Conferir a nota fiscal.', after: 'Conferir se itens, quantidades e valores da nota fiscal coincidem com o pedido de compra e registrar o recebimento no ERP.', field: 'Descrição · Conferir nota fiscal', canUndo: true },
    { id: 'h2', day: 'Hoje · 18/12/2026', who: 'marina', time: '11:31', area: 'diagram', sum: 'Desenhou no diagrama: adicionou a tarefa de serviço “Emitir pedido de compra” e 2 ligações', diagram: ['+ Tarefa de serviço “Emitir pedido de compra”', '+ Fluxo de sequência “Não” (gateway → pedido)', '+ Fluxo de sequência (pedido → Material entregue)', '5 elementos mudaram de posição'], canUndo: true },
    { id: 'h3', day: 'Hoje · 18/12/2026', who: 'marina', time: '10:58', area: 'doc', sum: 'Alterou o objetivo do processo', before: 'Garantir a compra de materiais com aprovação.', after: 'Garantir que toda compra de materiais seja solicitada, cotada, aprovada na alçada correta e recebida com conferência fiscal.', field: 'Objetivo do processo', canUndo: true },
    { id: 'h4', day: 'Hoje · 18/12/2026', who: 'marina', time: '10:32', area: 'edit', sum: 'Assumiu a edição do rascunho', note: 'Edição exclusiva: só uma pessoa edita por vez.', canUndo: false },
    { id: 'h5', day: 'Ontem · 17/12/2026', who: 'carlos', time: '17:15', area: 'doc', sum: 'Alterou “Gatilho e entradas”', before: '—', after: 'Necessidade de material identificada pela área requisitante.', field: 'Gatilho e entradas', canUndo: true },
    { id: 'h6', day: 'Ontem · 17/12/2026', who: 'marina', time: '16:40', area: 'diagram', sum: 'Renomeou a raia “Compras” para “Suprimentos”', undone: 'Carlos Lima às 16:52', canUndo: false },
    { id: 'h7', day: 'Ontem · 17/12/2026', who: 'carlos', time: '16:52', area: 'diagram', sum: 'Desfez uma alteração: renomeação da raia', reverts: true, canUndo: false },
    { id: 'h8', day: 'Ontem · 17/12/2026', who: 'carlos', time: '16:05', area: 'elems', sum: 'Removeu a tarefa “Revisar pedido”; a documentação dela ficou guardada', note: 'Documentação de elementos removidos fica guardada até a próxima revisão.', canUndo: true },
    { id: 'h9', day: 'Quarta-feira · 16/12/2026', who: 'marina', time: '09:20', area: 'edit', sum: 'Criou o rascunho a partir da Rev. 4', note: 'Cópia da revisão vigente (Rev. 4).', canUndo: false },
  ];
  const AREA_LABEL = { diagram: ['Diagrama', 'blue'], doc: ['Documentação do fluxo', 'violet'], elems: ['Elementos', 'brand'], edit: ['Edição', 'neutral'] };

  // ---------------- Revisões ----------------
  const REVISIONS = [
    { n: 5, status: 'pending', title: 'Alçada de aprovação por valor e conferência dupla', author: 'marina', reviewer: 'rafael', at: '17/12/2026 15:20', area: 'Compras' },
    { n: 4, status: 'current', title: 'Inclui a conferência da nota fiscal', author: 'marina', reviewer: 'rafael', at: '12/12/2026 10:05', decided: 'Aprovada por Rafael Nunes em 12/12/2026 às 10:05', comment: 'Texto claro. Aprovado.', area: 'Compras' },
    { n: 3, status: 'returned', title: 'Revisão geral do processo', author: 'carlos', reviewer: 'rafael', at: '04/12/2026 14:40', decided: 'Devolvida por Rafael Nunes em 05/12/2026', comment: 'Faltam descrição e responsável nas atividades de cotação e de pedido. Complete e envie de novo.', area: 'Compras' },
    { n: 2, status: 'withdrawn', title: 'Ajuste do objetivo', author: 'marina', reviewer: 'helena', at: '20/11/2026 09:10', decided: 'Retirada por Marina Souza em 20/11/2026', comment: '', area: 'Compras' },
    { n: 1, status: 'superseded', title: 'Primeira revisão aprovada', author: 'marina', reviewer: 'rafael', at: '03/10/2026 16:00', decided: 'Aprovada por Rafael Nunes em 03/10/2026; substituída pela Rev. 4', comment: '', area: 'Compras' },
  ];
  const REV_PILL = { pending: ['Em revisão', 'blue'], current: ['Vigente', 'green'], returned: ['Devolvida', 'red'], withdrawn: ['Retirada', 'neutral'], superseded: ['Substituída', 'neutral'] };

  // ---------------- Comparação (Rev. 4 → Rev. 5) ----------------
  const DIFF_ELEMS = [
    { k: 'added', label: 'Adicionado', name: 'Emitir pedido de compra', type: 'Tarefa de serviço' },
    { k: 'added', label: 'Adicionado', name: 'Material entregue', type: 'Evento intermediário de mensagem' },
    { k: 'added', label: 'Adicionado', name: 'ERP TMSA', type: 'Depósito de dados' },
    { k: 'removed', label: 'Removido', name: 'Revisar pedido', type: 'Tarefa de usuário' },
    { k: 'renamed', label: 'Renomeado', name: 'Cotar com fornecedores', type: 'Tarefa de usuário', was: 'Solicitar cotações' },
    { k: 'retyped', label: 'Tipo trocado', name: 'Aprovar compra', type: 'Tarefa de usuário', was: 'Tarefa simples' },
    { k: 'linked', label: 'Ligação nova', name: 'Valor acima de R$ 10 mil? → Aprovar compra', type: 'Fluxo de sequência “Sim”' },
    { k: 'linked', label: 'Ligação nova', name: 'Emitir pedido de compra → Material entregue', type: 'Fluxo de sequência' },
  ];
  const DIFF_DOCS = [
    { where: 'Documentação do fluxo · Objetivo do processo', before: 'Garantir a compra de materiais com aprovação.', after: 'Garantir que toda compra de materiais seja solicitada, cotada, aprovada na alçada correta e recebida com conferência fiscal.' },
    { where: 'Documentação do fluxo · Gatilho e entradas', before: '—', after: 'Necessidade de material identificada pela área requisitante.' },
    { where: 'Elemento · Conferir nota fiscal · Regras de negócio', before: 'Divergência bloqueia o recebimento.', after: 'Divergência acima de 2% bloqueia o recebimento até a correção pelo fornecedor (NORMA-COM-07).' },
    { where: 'Elemento · Aprovar compra · Responsável', before: 'Herdado da raia: Financeiro', after: 'Gerente financeiro' },
  ];
  const DIFF_COLORS = { t4: 'added', catch: 'added', ds: 'added', t2: 'renamed', t3: 'retyped', gw: 'linked' };

  const DECISIONS = {
    D2: { title: 'Nome e vocabulário', rec: 'Aba “Documentação de processo” (rótulo longo) e “Documentação” onde o contexto já diz; “Revisões” só para versões aprovadas; sem lockVersion no editor de documentação.',
      alts: ['“Documentação” (curto; colide com a Base de conhecimento)', '“Mapa de processo”'] },
    D4: { title: 'Controle de acesso', rec: 'Opção B: papéis globais + dono, revisores e leitura por grupos. A edição segue com designer/admin; o dono só estreita a lista de editores.',
      alts: ['A: só papéis globais (aba informativa)', 'C: ACL completa por documento (reabre o M20)'] },
    D5: { title: 'Revisões e aprovação', rec: 'Um revisor com aprovação, autor ≠ revisor. Fechar bloqueia só objetivo, escopo, dono e descrição/responsável das atividades; o resto é aviso.',
      alts: ['Vários revisores com quórum', 'Só marcar a versão, sem aprovação'] },
    D7: { title: 'Navegação', rec: 'Terceira aba “Documentação” no catálogo, com filtro de área e busca compartilhados. Aparece para todos (a leitura do vigente é aberta).',
      alts: ['Item de menu próprio com lista própria', 'Filtro “Tipo” na lista atual'] },
  };

  window.D = { PEOPLE, ROLES, AREAS, DOCS, DG, LX, EL, READ_ORDER, ACTIVITIES, ORPHANS, FLOW_DOC, HISTORY, AREA_LABEL, REVISIONS, REV_PILL, DIFF_ELEMS, DIFF_DOCS, DIFF_COLORS, DECISIONS };
})();
