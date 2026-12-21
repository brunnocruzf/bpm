/* =====================================================================
   Glifos BPMN e catálogo da paleta completa (bpmn-js 18.31.0).
   Mesmo vocabulário no protótipo do canvas, na paleta e na página "Paleta".
   NÃO existem aqui (limite técnico do bpmn-js, não prometer): coreografia, conversação,
   evento múltiplo / múltiplo paralelo, DataInput/DataOutput isolados.
   ===================================================================== */
(function () {
  const S = (inner, cls = '') => `<svg class="dg-glyph ${cls}" viewBox="0 0 24 18" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true">${inner}</svg>`;

  // marcadores centrados em (0,0), cabem em ~ raio 5,5
  const MK = {
    message: '<rect x="-5" y="-3.5" width="10" height="7" rx=".6"/><path d="M-5 -3.5L0 .9L5 -3.5"/>',
    timer: '<circle r="5.2"/><path d="M0 -3.2V0L2.4 1.5"/>',
    conditional: '<rect x="-4" y="-5" width="8" height="10" rx=".5"/><path d="M-2.2 -2.8h4.4M-2.2 -.8h4.4M-2.2 1.2h4.4M-2.2 3h4.4" stroke-width=".9"/>',
    link: '<path d="M-5 -1.7H.4V-4.5L5 0L.4 4.5V1.7H-5Z"/>',
    signal: '<path d="M0 -5.2L5.2 4.2H-5.2Z"/>',
    error: '<path d="M-4.6 4.4L-2 -2.6L.8 1.2L4.6 -4.6L2.2 3L-.6 -.8Z"/>',
    escalation: '<path d="M0 -5.4L4.6 4.6L0 1.8L-4.6 4.6Z"/>',
    compensation: '<path d="M-5.2 0L0 -4V4ZM0 0L5.2 -4V4Z"/>',
    cancel: '<path d="M-3.8 -3.8L3.8 3.8M3.8 -3.8L-3.8 3.8" stroke-width="2"/>',
    terminate: '<circle r="4.4" fill="currentColor"/>',
  };
  const FILLABLE = new Set(['message', 'link', 'signal', 'error', 'escalation', 'compensation']);
  const marker = (m, filled, s = 1) => !m ? '' : `<g transform="scale(${s})" ${filled && FILLABLE.has(m) ? 'fill="currentColor" stroke="none"' : ''}${filled && FILLABLE.has(m) && m === 'message' ? '' : ''}>${MK[m]}${filled && m === 'message' ? '<path d="M-5 -3.5L0 .9L5 -3.5" stroke="#fff" stroke-width="1"/>' : ''}</g>`;

  // eventos: pos = start | int | end | boundary
  function eventShape(r, spec, o = {}) {
    const w = o.sw || 1.6;
    const ni = !!spec.ni;
    let s = '';
    if (spec.pos === 'start') s += `<circle r="${r}" stroke-width="${w}" ${ni ? 'stroke-dasharray="3 2"' : ''}/>`;
    else if (spec.pos === 'end') s += `<circle r="${r}" stroke-width="${w * 2.2}"/>`;
    else {
      s += `<circle r="${r}" stroke-width="${w}" ${ni ? 'stroke-dasharray="3 2"' : ''}/><circle r="${r - 2.6 * (r / 8)}" stroke-width="${w * .8}" ${ni ? 'stroke-dasharray="2.4 1.6"' : ''}/>`;
    }
    s += marker(spec.m, spec.filled, (r / 8) * .92);
    return s;
  }
  const evGlyph = (spec) => S(`<g transform="translate(12 9)">${eventShape(7.4, spec, { sw: 1.2 })}</g>`);

  const TM = {
    user: '<circle cx="0" cy="-2.2" r="2"/><path d="M-3.6 4V2a3.6 3.6 0 017.2 0V4Z"/>',
    manual: '<path d="M-4 4V0l.9-3.2h1.1l.5 2.3V-4.6h1.1V-2h.8V-5h1.1V-2h.8V-4h1.1V1.6L3.2 4Z"/>',
    service: '<circle r="1.9"/><circle r="3.8" stroke-dasharray="1.5 1.4" stroke-width="2.2"/>',
    send: '<rect x="-5" y="-3.5" width="10" height="7" rx=".6" fill="currentColor"/><path d="M-5 -3.5L0 .9L5 -3.5" stroke="#fff"/>',
    receive: '<rect x="-5" y="-3.5" width="10" height="7" rx=".6"/><path d="M-5 -3.5L0 .9L5 -3.5"/>',
    rule: '<rect x="-5" y="-4" width="10" height="8"/><path d="M-5 -1.4H5M-5 1.3H5M-1.7 -4V4"/>',
    script: '<path d="M-3 -5H4.2V3.4a1.6 1.6 0 01-1.6 1.6H-4.6A1.6 1.6 0 00-3 3.4Z"/><path d="M-1.4 -2.4h3.6M-1.4 0h3.6" stroke-width="1"/>',
  };
  const taskBox = (x, y, w, h, o = {}) => `<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="${o.rx ?? 3}" ${o.dash ? 'stroke-dasharray="3 2"' : ''} ${o.sw ? `stroke-width="${o.sw}"` : ''}/>${o.double ? `<rect x="${x + 1.8}" y="${y + 1.8}" width="${w - 3.6}" height="${h - 3.6}" rx="${(o.rx ?? 3) - 1}" stroke-width="1"/>` : ''}`;
  const plusBox = (cx, cy, k = 1, tilde) => `<g transform="translate(${cx} ${cy}) scale(${k})"><rect x="-3" y="-3" width="6" height="6" stroke-width="1"/>${tilde ? '<path d="M-1.8 0Q-.9 -1.4 0 0T1.8 0" stroke-width=".9"/>' : '<path d="M-1.6 0h3.2M0 -1.6v3.2" stroke-width="1"/>'}</g>`;
  const adhocTilde = (cx, cy) => `<path transform="translate(${cx} ${cy})" d="M-3 0Q-1.5 -2 0 0T3 0" stroke-width="1.1"/>`;

  const GW = {
    exclusive: '<path d="M-3 -3L3 3M3 -3L-3 3" stroke-width="2.2"/>',
    parallel: '<path d="M-4 0H4M0 -4V4" stroke-width="2.2"/>',
    inclusive: '<circle r="3.8" stroke-width="1.8"/>',
    complex: '<path d="M-4 0H4M0 -4V4M-3 -3L3 3M3 -3L-3 3" stroke-width="1.6"/>',
    event: '<circle r="4.6" stroke-width="1"/><circle r="3.5" stroke-width="1"/><path d="M0 -2.4L2.3 -.7L1.4 2L-1.4 2L-2.3 -.7Z" stroke-width="1"/>',
  };
  const gwShape = (r, kind, sw = 1.6) => `<path d="M0 ${-r}L${r} 0L0 ${r}L${-r} 0Z" stroke-width="${sw}"/><g transform="scale(${(r / 9).toFixed(2)})">${GW[kind]}</g>`;

  // ---- glifo pequeno por especificação ----
  function glyph(sp) {
    switch (sp.t) {
      case 'event': return evGlyph(sp);
      case 'task': return S(`${taskBox(2.5, 2.5, 19, 13)}<g transform="translate(7.2 7) scale(.78)">${TM[sp.m] || ''}</g>`);
      case 'task-plain': return S(taskBox(2.5, 2.5, 19, 13));
      case 'call': return S(`${taskBox(2.5, 2.5, 19, 13, { sw: 2.8 })}${sp.plus ? plusBox(12, 13, .75) : ''}`);
      case 'sub-collapsed': return S(`${taskBox(2.5, 2.5, 19, 13)}${plusBox(12, 13.2, .8)}`);
      case 'sub-expanded': return S(`${taskBox(1.5, 1.5, 21, 15)}<rect x="5" y="5.5" width="5" height="3.5" rx=".8" stroke-width="1"/><rect x="13" y="9.5" width="5" height="3.5" rx=".8" stroke-width="1"/><path d="M10 7.2h2v4h1" stroke-width=".9"/>`);
      case 'sub-adhoc': return S(`${taskBox(2.5, 2.5, 19, 13)}${plusBox(9, 13.2, .72)}${adhocTilde(15, 13.2)}`);
      case 'sub-adhoc-exp': return S(`${taskBox(1.5, 1.5, 21, 15)}${adhocTilde(12, 14.2)}<rect x="5.5" y="5" width="5" height="3.5" rx=".8" stroke-width="1"/><rect x="13" y="6.5" width="5" height="3.5" rx=".8" stroke-width="1"/>`);
      case 'transaction': return S(`${taskBox(2.5, 2.5, 19, 13, { double: true })}${plusBox(12, 13.2, .7)}`);
      case 'sub-event': return S(`${taskBox(2.5, 2.5, 19, 13, { dash: true })}<g transform="translate(7.6 7.3)"><circle r="2.6" stroke-dasharray="1.6 1" stroke-width="1"/></g>${plusBox(12, 13.2, .7)}`);
      case 'gateway': return S(`<g transform="translate(12 9)">${gwShape(7.6, sp.k, 1.3)}</g>`);
      case 'data-object': return S('<path d="M6 1.5H14L18 5.5V16.5H6Z"/><path d="M14 1.5V5.5H18" stroke-width="1"/>');
      case 'data-store': return S('<path d="M5 4.5C5 2 19 2 19 4.5V13.5C19 16 5 16 5 13.5Z"/><path d="M5 4.5C5 7 19 7 19 4.5M5 8C5 10.5 19 10.5 19 8" stroke-width="1"/>');
      case 'data-assoc': return S('<path d="M2.5 14.5L19 4" stroke-dasharray="2 2"/><path d="M14 3.8L19.5 3.6L18.4 9" stroke-dasharray="0"/>');
      case 'pool': return S('<rect x="1.5" y="3" width="21" height="12" rx="1"/><path d="M6 3V15"/>');
      case 'pool-collapsed': return S('<rect x="1.5" y="6" width="21" height="6" rx="1"/><path d="M6 6V12"/>');
      case 'lane': return S('<rect x="1.5" y="2" width="21" height="14" rx="1"/><path d="M6 2V16M6 9H22.5"/>');
      case 'lane-above': return S('<rect x="1.5" y="2" width="21" height="14" rx="1"/><path d="M6 2V16M6 6H22.5"/><path d="M14 9V13M12 11H16" stroke-width="1.2"/>');
      case 'lane-below': return S('<rect x="1.5" y="2" width="21" height="14" rx="1"/><path d="M6 2V16M6 12H22.5"/><path d="M14 4.5V8.5M12 6.5H16" stroke-width="1.2"/>');
      case 'group': return S('<rect x="2" y="2.5" width="20" height="13" rx="3" stroke-dasharray="5 2.6 1.4 2.6"/>');
      case 'annotation': return S('<path d="M8 2.5H4V15.5H8"/><path d="M10 6H20M10 9H20M10 12H17" stroke-width="1"/>');
      case 'flow': return S('<path d="M2.5 9H18"/><path d="M15 5.6L19.5 9L15 12.4Z" fill="currentColor"/>');
      case 'flow-cond': return S('<path d="M7 9H18"/><path d="M2.4 9L4.7 6.6L7 9L4.7 11.4Z"/><path d="M15 5.6L19.5 9L15 12.4Z" fill="currentColor"/>');
      case 'flow-default': return S('<path d="M2.5 9H18"/><path d="M6 12.6L9 5.4" stroke-width="1.2"/><path d="M15 5.6L19.5 9L15 12.4Z" fill="currentColor"/>');
      case 'flow-msg': return S('<circle cx="4" cy="9" r="1.7"/><path d="M5.8 9H17" stroke-dasharray="2.4 2"/><path d="M16 5.6L20.5 9L16 12.4Z"/>');
      case 'assoc': return S('<path d="M2.5 9H21" stroke-dasharray="1.2 2.4" stroke-width="1.6"/>');
      case 'tool-hand': return S('<path d="M6.5 11V6.2a1 1 0 012 0V9M8.5 8V4.8a1 1 0 012 0V8.6M10.5 8V5.6a1 1 0 012 0V9M12.5 8.4V7.2a1 1 0 012 0V12a4 4 0 01-4 4H10a4 4 0 01-3.2-1.6L4.4 11.2a1 1 0 011.6-1.2Z" stroke-width="1.1"/>');
      case 'tool-lasso': return S('<ellipse cx="12" cy="8" rx="8" ry="5" stroke-dasharray="2.4 2"/><circle cx="16" cy="13.5" r="1.4"/>');
      case 'tool-space': return S('<path d="M12 2V16M12 2L9.6 4.6M12 2L14.4 4.6M12 16L9.6 13.4M12 16L14.4 13.4" /><path d="M4 9H8M16 9H20" stroke-dasharray="1.6 1.6" stroke-width="1.2"/>');
      case 'tool-connect': return S('<circle cx="4.5" cy="9" r="2.4"/><circle cx="19.5" cy="9" r="2.4"/><path d="M7 9H17M14.4 6.6L17 9L14.4 11.4" stroke-width="1.2"/>');
      default: return S('<rect x="3" y="3" width="18" height="12" rx="3"/>');
    }
  }

  // ---- catálogo da paleta completa, agrupado em português ----
  const E = (pos, m, o = {}) => Object.assign({ t: 'event', pos, m }, o);
  const PALETTE = [
    { id: 'tools', icon: 'pi-arrows-alt', label: 'Ferramentas', groups: [{ title: null, items: [
      { id: 'hand', label: 'Mover a área', hint: 'Arrastar a tela', sp: { t: 'tool-hand' } },
      { id: 'lasso', label: 'Selecionar vários', hint: 'Laço de seleção', sp: { t: 'tool-lasso' } },
      { id: 'space', label: 'Abrir ou fechar espaço', hint: 'Afasta ou aproxima elementos', sp: { t: 'tool-space' } },
      { id: 'connect', label: 'Ligar elementos', hint: 'Conexão global', sp: { t: 'tool-connect' } },
    ] }] },
    { id: 'part', icon: 'pi-table', label: 'Participantes e artefatos', groups: [{ title: null, items: [
      { id: 'pool', label: 'Pool (expandido)', sp: { t: 'pool' } },
      { id: 'pool-c', label: 'Pool recolhido (caixa-preta)', sp: { t: 'pool-collapsed' } },
      { id: 'lane', label: 'Raia (dividir)', sp: { t: 'lane' } },
      { id: 'lane-a', label: 'Raia: inserir acima', sp: { t: 'lane-above' } },
      { id: 'lane-b', label: 'Raia: inserir abaixo', sp: { t: 'lane-below' } },
      { id: 'group', label: 'Grupo', sp: { t: 'group' } },
      { id: 'annot', label: 'Anotação de texto', sp: { t: 'annotation' } },
    ] }] },
    { id: 'act', icon: 'pi-th-large', label: 'Atividades', groups: [
      { title: 'Tarefas', items: [
        { id: 'task', label: 'Tarefa', sp: { t: 'task-plain' } },
        { id: 'task-user', label: 'Tarefa de usuário', sp: { t: 'task', m: 'user' } },
        { id: 'task-manual', label: 'Tarefa manual', sp: { t: 'task', m: 'manual' } },
        { id: 'task-service', label: 'Tarefa de serviço', sp: { t: 'task', m: 'service' } },
        { id: 'task-send', label: 'Tarefa de envio', sp: { t: 'task', m: 'send' } },
        { id: 'task-receive', label: 'Tarefa de recebimento', sp: { t: 'task', m: 'receive' } },
        { id: 'task-rule', label: 'Tarefa de regra de negócio', sp: { t: 'task', m: 'rule' } },
        { id: 'task-script', label: 'Tarefa de script', sp: { t: 'task', m: 'script' } },
        { id: 'call', label: 'Atividade chamada', hint: 'Chama um processo reutilizável', sp: { t: 'call' } },
      ] },
      { title: 'Subprocessos', items: [
        { id: 'sub-c', label: 'Subprocesso recolhido', hint: 'Abre o plano interno (drilldown)', sp: { t: 'sub-collapsed' } },
        { id: 'sub-e', label: 'Subprocesso expandido', sp: { t: 'sub-expanded' } },
        { id: 'sub-ah-c', label: 'Subprocesso ad hoc (recolhido)', sp: { t: 'sub-adhoc' } },
        { id: 'sub-ah-e', label: 'Subprocesso ad hoc (expandido)', sp: { t: 'sub-adhoc-exp' } },
        { id: 'trans', label: 'Transação', sp: { t: 'transaction' } },
        { id: 'sub-ev', label: 'Subprocesso de evento', sp: { t: 'sub-event' } },
      ] },
    ], foot: 'Marcadores de laço, multi-instância (paralela ou sequencial) e compensação ficam no menu de contexto do elemento.' },
    { id: 'ev', icon: 'pi-circle', label: 'Eventos', groups: [
      { title: 'Início', items: [
        { id: 'ev-s', label: 'Início simples', sp: E('start') },
        { id: 'ev-sm', label: 'Início por mensagem', sp: E('start', 'message') },
        { id: 'ev-st', label: 'Início por temporizador', sp: E('start', 'timer') },
        { id: 'ev-sc', label: 'Início condicional', sp: E('start', 'conditional') },
        { id: 'ev-ss', label: 'Início por sinal', sp: E('start', 'signal') },
        { id: 'ev-se', label: 'Início por erro', hint: 'Só em subprocesso de evento', sp: E('start', 'error') },
        { id: 'ev-sx', label: 'Início por escalonamento', hint: 'Só em subprocesso de evento', sp: E('start', 'escalation') },
        { id: 'ev-sk', label: 'Início por compensação', hint: 'Só em subprocesso de evento', sp: E('start', 'compensation') },
        { id: 'ev-ni', label: 'Variantes não interruptivas', hint: 'Mensagem, temporizador, condicional, sinal, escalonamento', sp: E('start', 'message', { ni: true }) },
      ] },
      { title: 'Intermediário · captura', items: [
        { id: 'ev-cm', label: 'Captura de mensagem', sp: E('int', 'message') },
        { id: 'ev-ct', label: 'Captura de temporizador', sp: E('int', 'timer') },
        { id: 'ev-cc', label: 'Captura condicional', sp: E('int', 'conditional') },
        { id: 'ev-cl', label: 'Captura de link', sp: E('int', 'link') },
        { id: 'ev-cs', label: 'Captura de sinal', sp: E('int', 'signal') },
      ] },
      { title: 'Intermediário · disparo', items: [
        { id: 'ev-t', label: 'Disparo simples', sp: E('int') },
        { id: 'ev-tm', label: 'Disparo de mensagem', sp: E('int', 'message', { filled: true }) },
        { id: 'ev-tx', label: 'Disparo de escalonamento', sp: E('int', 'escalation', { filled: true }) },
        { id: 'ev-tl', label: 'Disparo de link', sp: E('int', 'link', { filled: true }) },
        { id: 'ev-tk', label: 'Disparo de compensação', sp: E('int', 'compensation', { filled: true }) },
        { id: 'ev-ts', label: 'Disparo de sinal', sp: E('int', 'signal', { filled: true }) },
      ] },
      { title: 'Borda (anexado a atividade)', items: [
        { id: 'ev-bn', label: 'Borda simples', hint: 'Sem gatilho definido', sp: E('boundary') },
        { id: 'ev-bm', label: 'Borda de mensagem', sp: E('boundary', 'message') },
        { id: 'ev-bt', label: 'Borda de temporizador', sp: E('boundary', 'timer') },
        { id: 'ev-bx', label: 'Borda de escalonamento', sp: E('boundary', 'escalation') },
        { id: 'ev-bc', label: 'Borda condicional', sp: E('boundary', 'conditional') },
        { id: 'ev-be', label: 'Borda de erro', sp: E('boundary', 'error') },
        { id: 'ev-bk', label: 'Borda de cancelamento', hint: 'Só em transação', sp: E('boundary', 'cancel') },
        { id: 'ev-bs', label: 'Borda de sinal', sp: E('boundary', 'signal') },
        { id: 'ev-bp', label: 'Borda de compensação', sp: E('boundary', 'compensation') },
        { id: 'ev-bni', label: 'Variantes não interruptivas', hint: 'Mensagem, temporizador, escalonamento, condicional, sinal', sp: E('boundary', 'timer', { ni: true }) },
      ] },
      { title: 'Fim', items: [
        { id: 'ev-e', label: 'Fim simples', sp: E('end') },
        { id: 'ev-em', label: 'Fim por mensagem', sp: E('end', 'message', { filled: true }) },
        { id: 'ev-ex', label: 'Fim por escalonamento', sp: E('end', 'escalation', { filled: true }) },
        { id: 'ev-ee', label: 'Fim por erro', sp: E('end', 'error', { filled: true }) },
        { id: 'ev-ek', label: 'Fim por cancelamento', sp: E('end', 'cancel', { filled: true }) },
        { id: 'ev-ec', label: 'Fim por compensação', sp: E('end', 'compensation', { filled: true }) },
        { id: 'ev-es', label: 'Fim por sinal', sp: E('end', 'signal', { filled: true }) },
        { id: 'ev-et', label: 'Término', hint: 'Encerra todo o processo', sp: E('end', 'terminate') },
      ] },
    ] },
    { id: 'gw', icon: 'pi-stop', label: 'Gateways', groups: [{ title: null, items: [
      { id: 'gw-x', label: 'Gateway exclusivo', sp: { t: 'gateway', k: 'exclusive' } },
      { id: 'gw-p', label: 'Gateway paralelo', sp: { t: 'gateway', k: 'parallel' } },
      { id: 'gw-i', label: 'Gateway inclusivo', sp: { t: 'gateway', k: 'inclusive' } },
      { id: 'gw-c', label: 'Gateway complexo', sp: { t: 'gateway', k: 'complex' } },
      { id: 'gw-e', label: 'Gateway baseado em eventos', sp: { t: 'gateway', k: 'event' } },
    ] }] },
    { id: 'data', icon: 'pi-database', label: 'Dados e ligações', groups: [
      { title: 'Dados', items: [
        { id: 'do', label: 'Objeto de dados', sp: { t: 'data-object' } },
        { id: 'ds', label: 'Depósito de dados', sp: { t: 'data-store' } },
        { id: 'da', label: 'Associação de dados', sp: { t: 'data-assoc' } },
      ] },
      { title: 'Ligações', items: [
        { id: 'sf', label: 'Fluxo de sequência', sp: { t: 'flow' } },
        { id: 'sf-c', label: 'Fluxo condicional', sp: { t: 'flow-cond' } },
        { id: 'sf-d', label: 'Fluxo padrão', sp: { t: 'flow-default' } },
        { id: 'mf', label: 'Fluxo de mensagem', sp: { t: 'flow-msg' } },
        { id: 'as', label: 'Associação', sp: { t: 'assoc' } },
      ] },
    ] },
  ];
  const NOT_SUPPORTED = ['Coreografia', 'Conversação', 'Evento múltiplo e múltiplo paralelo', 'DataInput e DataOutput isolados'];

  // ---- Ícones Lucide (stroke-width="2", 24x24, fiéis ao FlowIcon.vue) e PinIcon.vue ----
  const LU_PATHS = {
    'workflow': '<rect width="8" height="8" x="3" y="3" rx="2"/><path d="M7 11v4a2 2 0 0 0 2 2h4"/><rect width="8" height="8" x="13" y="13" rx="2"/>',
    'send': '<path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z"/><path d="m21.854 2.147-10.94 10.939"/>',
    'shopping-cart': '<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/>',
    'clipboard-check': '<rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
    'briefcase': '<path d="M16 20V4a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/><rect width="20" height="14" x="2" y="6" rx="2"/>',
    'wallet': '<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/>',
    'calculator': '<rect width="16" height="20" x="4" y="2" rx="2"/><line x1="8" x2="16" y1="6" y2="6"/><line x1="16" x2="16" y1="14" y2="18"/><path d="M16 10h.01M12 10h.01M8 10h.01M12 14h.01M8 14h.01M12 18h.01M8 18h.01"/>',
    'user-plus': '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" x2="19" y1="8" y2="14"/><line x1="22" x2="16" y1="11" y2="11"/>',
    'calendar': '<path d="M8 2v4M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
    'key-round': '<path d="M2.586 17.414A2 2 0 0 0 2 18.828V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.172a2 2 0 0 0 1.414-.586l.814-.814a6.5 6.5 0 1 0-4-4z"/><circle cx="16.5" cy="7.5" r=".5" fill="currentColor"/>',
    'file-text': '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4M10 9H8M16 13H8M16 17H8"/>',
    'truck': '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.624l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>',
  };
  const flowIcon = (id, size = 18) => `<svg class="lu" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${LU_PATHS[id] || LU_PATHS['workflow']}</svg>`;
  const pinIcon = () => `<svg class="pin-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><g transform="rotate(45 12 12)"><path d="M8.9 3.5h6.2a.9.9 0 0 1 .9.9v1.2l-1.2 1v3.6l1.5 1.5c.4.4.8.6 1.2.6a1.2 1.2 0 0 1 0 2.4H6.5a1.2 1.2 0 0 1 0-2.4c.4 0 .8-.2 1.2-.6l1.5-1.5V6.6l-1.2-1V4.4a.9.9 0 0 1 .9-.9z"/><path d="M10.8 15.1h2.4L12 21.6z" fill="currentColor"/></g></svg>`;

  window.G = { glyph, MK, TM, GW, marker, eventShape, gwShape, PALETTE, NOT_SUPPORTED, taskBox, flowIcon, pinIcon, LU_PATHS };
})();
