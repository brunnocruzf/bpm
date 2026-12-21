/* =====================================================================
   doc.js — tela do documento (/doc-flows/:flowKey): cabeçalho, 4 abas, diagrama, paleta,
   Documentação do fluxo, painel do elemento, Histórico, Revisões e Controle de acesso.
   ===================================================================== */
(function () {
  const { PEOPLE, ROLES, DG, EL, READ_ORDER, ACTIVITIES, FLOW_DOC, ORPHANS, HISTORY, AREA_LABEL, REVISIONS, REV_PILL, DIFF_ELEMS, DIFF_DOCS, DIFF_COLORS } = D;
  const { esc, ic, av, pill, go, dflag, first, Q, role, dialog, NM } = UI;
  const nl = (s) => esc(s).replace(/\n/g, '<br>');

  // ---------- contexto da tela ----------
  function ctx() {
    const q = Q(); const R = role();
    const estado = q.estado || 'rascunho';
    const novo = estado === 'novo'; const pend = estado === 'revisao';
    const lockOther = q.lock === 'outro' && !novo;
    const visao = !R.seeAll ? 'vigente' : (novo ? 'rascunho' : (q.visao || 'rascunho'));
    const draftView = visao === 'rascunho';
    const canEdit = R.design && draftView && !lockOther;
    const modo = canEdit ? (q.modo || 'editar') : 'visualizar';
    const editing = canEdit && modo === 'editar';
    const wide = window.innerWidth >= 1100;
    const narrow = window.innerWidth < 760;
    const dock = q.dock ? q.dock === '1' : (wide || narrow || !!q.sel);
    return { q, R, estado, novo, pend, lockOther, visao, draftView, canEdit, modo, editing, wide, narrow, dock, tab: q.tab || 'diagrama' };
  }
  const blankFD = { name: 'Controle de estoque mínimo', area: 'Compras', code: '', as: '', nextReview: '', objective: '', scope: '', owner: '', involved: [], summaryCard: '', trigger: '', outputs: '', systems: [], rules: '', kpis: '', risks: [], glossary: [], related: [], executable: '', tags: [] };
  const FD = (c) => (c.novo ? blankFD : FLOW_DOC);

  // ---------- validação ----------
  function elStatus(id, c) {
    const e = EL[id]; const out = { block: [], warn: [] };
    if (!e || c.novo) return out;
    const named = e.name || e.text;
    if (e.kind === 'activity') {
      if (!e.desc) out.block.push('Descrição obrigatória');
      if (!e.resp && !e.lane) out.block.push('Responsável obrigatório');
      if (!named) out.warn.push('Elemento sem nome');
    } else if (e.kind === 'gateway') {
      if (!named) out.warn.push('Gateway sem nome');
      if (!e.criterion) out.warn.push('Critério da decisão não informado');
    } else if (e.kind === 'event' && /início|fim/i.test(e.type) && !named) out.warn.push('Evento sem nome');
    return out;
  }
  const hasDoc = (e) => !!(e.desc || e.text);
  function validation(c) {
    const FDv = FD(c); const blocks = []; const warns = [];
    if (c.q && c.q.pronto === '1') {
      return { blocks: [], warns: [{ text: 'Critério da decisão não informado · “Valor acima de R$ 10 mil?”', go: { sel: 'gw' }, id: 'gw' }], proc: [5, 5], act: [ACTIVITIES.length, ACTIVITIES.length] };
    }
    if (c.novo) {
      [['objective', 'Objetivo do processo'], ['scope', 'Escopo'], ['owner', 'Dono do processo']].forEach(([k, l]) => { if (!FDv[k]) blocks.push({ text: `${l} obrigatório`, go: { painel: 'fluxo', sel: null, foco: k } }); });
      return { blocks, warns, proc: [2, 5], act: [0, 0] };
    }
    DG.shapes.forEach((s) => { const st = elStatus(s.id, c); const n = EL[s.id].name || 'sem nome'; st.block.forEach((b) => blocks.push({ text: `${b} · “${n}”`, go: { sel: s.id, painel: 'fluxo' }, id: s.id })); st.warn.forEach((w) => warns.push({ text: `${w}${EL[s.id].name ? ` · “${n}”` : ' · evento de fim'}`, go: { sel: s.id }, id: s.id })); });
    ORPHANS.forEach((o) => warns.push({ text: `Documentação sem elemento · “${o.name}” (${o.since})`, go: { painel: 'validacao' }, orphan: true }));
    const done = ACTIVITIES.filter((a) => !elStatus(a, c).block.length).length;
    return { blocks, warns, proc: [5, 5], act: [done, ACTIVITIES.length] };
  }

  // ---------- SVG do diagrama ----------
  // Desenhador do canvas no estilo do diagrama do BPM (tarefa de pessoa em azul, de sistema em violeta,
  // início e fim concluído em verde). Cobre o vocabulário do bpmn-js 18.31: 14 tipos de atividade,
  // 5 gateways, eventos de início, intermediários (captura e disparo), de borda e de fim com todos os
  // marcadores (e as variantes não interruptivas), objeto e depósito de dados, grupo, anotação, pool
  // expandido e recolhido, raias, e as ligações (sequência, condicional, padrão, mensagem, associação
  // e associação de dados). Os marcadores de laço, multi-instância, compensação e ad hoc também.
  const wrap = (t, n) => { const w = String(t || '').split(' '); const L = []; let cur = ''; w.forEach((x) => { if ((cur + ' ' + x).trim().length > n && cur) { L.push(cur); cur = x; } else cur = (cur + ' ' + x).trim(); }); if (cur) L.push(cur); return L; };
  const tspans = (lines, x, y0, lh = 14) => lines.map((l, i) => `<tspan x="${x}" y="${y0 + i * lh}">${esc(l)}</tspan>`).join('');
  const LABEL = 'font-size="12" font-weight="600" fill="#33465a"';
  const INK = '#33434f';
  const FAM = { user: ['#f1f6fd', '#2b6cb0'], manual: ['#f1f6fd', '#2b6cb0'], service: ['#f5f2fd', '#6b4bc4'], script: ['#f5f2fd', '#6b4bc4'], rule: ['#f5f2fd', '#6b4bc4'] };
  const NEUTRAL = ['#ffffff', '#586a7c'];
  const TASK_MARK = { user: 'user', manual: 'manual', service: 'service', send: 'send', receive: 'receive', rule: 'rule', script: 'script' };
  const ACT = new Set(['user', 'manual', 'service', 'send', 'receive', 'rule', 'script', 'task', 'call', 'sub', 'adhoc', 'transaction', 'event-sub', 'sub-exp', 'adhoc-exp']);
  const EVT = new Set(['start', 'int', 'catch', 'boundary', 'end']);

  // marcadores no rodapé da atividade: plus (subprocesso recolhido), adhoc (~), loop, mi-par, mi-seq, comp
  const MARK = {
    plus: (c) => `<rect x="-6" y="-6" width="12" height="12" rx="1.5" fill="#fff" stroke="${c}" stroke-width="1.3"/><path d="M-3.5 0H3.5M0 -3.5V3.5" stroke="${c}" stroke-width="1.5"/>`,
    adhoc: (c) => `<path d="M-6.5 1.5Q-3.3 -3.5 0 0T6.5 -1.5" fill="none" stroke="${c}" stroke-width="1.6"/>`,
    loop: (c) => `<path d="M3.9 4A5.4 5.4 0 1 0 -3.9 4" fill="none" stroke="${c}" stroke-width="1.5"/><path d="M-3.9 4L-4.4 .4M-3.9 4L-.4 3.4" fill="none" stroke="${c}" stroke-width="1.5"/>`,
    'mi-par': (c) => `<path d="M-4.5 -5.5V5.5M0 -5.5V5.5M4.5 -5.5V5.5" stroke="${c}" stroke-width="1.8"/>`,
    'mi-seq': (c) => `<path d="M-5.5 -4.5H5.5M-5.5 0H5.5M-5.5 4.5H5.5" stroke="${c}" stroke-width="1.8"/>`,
    comp: (c) => `<g transform="scale(1.15)" fill="none" stroke="${c}" stroke-width="1.2">${G.MK.compensation}</g>`,
  };
  const markRow = (cx, y, list, c) => { if (!list.length) return ''; const w = 16; const x0 = cx - ((list.length - 1) * w) / 2; return list.map((m, i) => `<g transform="translate(${x0 + i * w} ${y})">${MARK[m](c)}</g>`).join(''); };

  const GWM = {
    exclusive: `<path d="M-8 -8L8 8M8 -8L-8 8" stroke-width="3" stroke-linecap="round"/>`,
    parallel: `<path d="M-10 0H10M0 -10V10" stroke-width="3" stroke-linecap="round"/>`,
    inclusive: `<circle r="10" fill="none" stroke-width="2.6"/>`,
    complex: `<path d="M-9.5 0H9.5M0 -9.5V9.5M-6.7 -6.7L6.7 6.7M6.7 -6.7L-6.7 6.7" stroke-width="2.4" stroke-linecap="round"/>`,
    event: `<circle r="12.5" fill="none" stroke-width="1.3"/><circle r="9.8" fill="none" stroke-width="1.3"/><path d="M0 -5.6L5.3 -1.7L3.3 4.5H-3.3L-5.3 -1.7Z" fill="none" stroke-width="1.4"/>`,
  };

  // Uma forma BPMN no canvas. s = geometria + tipo (k), e = documentação (nome/texto). Sem o <g data-el>.
  function drawShape(s, e, o = {}) {
    const lbl = o.label !== false; const name = (e && (e.name || e.text)) || '';
    if (ACT.has(s.k)) {
      const x = s.cx - s.w / 2; const y = s.cy - s.h / 2; const fam = FAM[s.k] || NEUTRAL;
      const sw = s.k === 'call' ? 3.6 : 1.7; const dash = s.k === 'event-sub' ? 'stroke-dasharray="5 3"' : '';
      const exp = s.k === 'sub-exp' || s.k === 'adhoc-exp';
      let r = `<rect class="sh" x="${x}" y="${y}" width="${s.w}" height="${s.h}" rx="10" fill="${exp ? '#fbfcfd' : fam[0]}" stroke="${fam[1]}" stroke-width="${sw}" ${dash}/>`;
      if (s.k === 'transaction') r += `<rect x="${x + 4}" y="${y + 4}" width="${s.w - 8}" height="${s.h - 8}" rx="7" fill="none" stroke="${fam[1]}" stroke-width="1.2"/>`;
      if (TASK_MARK[s.k]) r += `<g transform="translate(${x + 15} ${y + 15}) scale(1.25)" style="color:${fam[1]}" fill="none" stroke="currentColor" stroke-width="1.2">${G.TM[TASK_MARK[s.k]]}</g>`;
      if (s.k === 'event-sub') r += `<g transform="translate(${x + 14} ${y + 14})"><circle r="7" fill="#fff" stroke="${fam[1]}" stroke-width="1.1" stroke-dasharray="2.4 1.6"/></g>`;
      const marks = [...(['sub', 'transaction', 'event-sub'].includes(s.k) ? ['plus'] : []), ...(s.k === 'adhoc' ? ['plus', 'adhoc'] : []), ...(s.k === 'adhoc-exp' ? ['adhoc'] : []), ...(s.mk || [])];
      r += markRow(s.cx, y + s.h - 11, marks, INK);
      if (exp) {
        // subprocesso expandido: o plano interno aparece dentro da caixa
        r += `<g opacity=".9"><circle cx="${x + 22}" cy="${s.cy + 6}" r="8" fill="#e8f6ee" stroke="#23885b" stroke-width="1.4"/><rect x="${x + 40}" y="${s.cy - 6}" width="34" height="24" rx="5" fill="#f1f6fd" stroke="#2b6cb0" stroke-width="1.2"/><path d="M${x + 30} ${s.cy + 6}H${x + 38}M${x + 74} ${s.cy + 6}H${x + 82}" stroke="#7d8d9c" stroke-width="1.2"/><circle cx="${x + 90}" cy="${s.cy + 6}" r="8" fill="#e8f6ee" stroke="#23885b" stroke-width="3"/></g>`;
        if (lbl) r += `<text ${LABEL} x="${x + 10}" y="${y + 17}">${esc(name)}</text>`;
        return r;
      }
      if (lbl && name) { const lines = wrap(name, 15); const shift = marks.length ? -5 : 0; r += `<text ${LABEL} text-anchor="middle">${tspans(lines, s.cx, s.cy + 6 + shift - (lines.length - 1) * 6.5 + (lines.length > 2 ? 2 : 0), 14)}</text>`; }
      return r;
    }
    if (EVT.has(s.k)) {
      const pos = s.k === 'catch' ? 'int' : s.k; const R = s.r;
      let body;
      if (pos === 'end' && !s.m) body = `<circle class="sh" r="${R}" fill="#e8f6ee" stroke="#23885b" stroke-width="4"/><circle r="${Math.round(R * 0.41)}" fill="#23885b"/>`;
      else {
        const col = pos === 'start' ? ['#e8f6ee', '#23885b'] : ['#ffffff', pos === 'end' ? INK : '#586a7c'];
        const dash = s.ni ? 'stroke-dasharray="5 3"' : '';
        body = `<circle class="sh" r="${R}" fill="${col[0]}" stroke="${col[1]}" stroke-width="${pos === 'end' ? 3.8 : 1.8}" ${dash}/>`;
        if (pos === 'int' || pos === 'boundary') body += `<circle r="${R - 3.6}" fill="none" stroke="${col[1]}" stroke-width="1.3" ${s.ni ? 'stroke-dasharray="4 3"' : ''}/>`;
        if (s.m) { const k = Math.max(0.9, (R - 5.5) / 6); const filled = pos === 'end' || !!s.throw; body += `<g style="color:${INK}" fill="#fff" stroke="currentColor" stroke-width="${(1.3 / k).toFixed(2)}">${G.marker(s.m, filled, k)}</g>`; }
      }
      let t = '';
      if (lbl && name) {
        const lines = wrap(name, 16);
        if (s.lp === 'right') t = `<text ${LABEL} text-anchor="start">${tspans(lines, s.cx + R + 6, s.cy + 4 - (lines.length - 1) * 7, 14)}</text>`;
        else if (s.lp === 'above') t = `<text ${LABEL} text-anchor="middle">${tspans(lines, s.cx, s.cy - R - 8 - (lines.length - 1) * 14, 14)}</text>`;
        else if (s.lp === 'below-right') t = `<text ${LABEL} text-anchor="start">${tspans(wrap(name, 13), s.cx + R + 4, s.cy + R + 4, 14)}</text>`;
        else if (s.lp === 'left') t = `<text ${LABEL} text-anchor="end">${tspans(lines, s.cx - R - 6, s.cy + 4 - (lines.length - 1) * 7, 14)}</text>`;
        else t = `<text ${LABEL} text-anchor="middle">${tspans(lines, s.cx, s.cy + R + 16, 14)}</text>`;
      }
      return `<g transform="translate(${s.cx} ${s.cy})">${body}</g>${t}`;
    }
    if (s.k === 'gw') {
      const lines = wrap(name, 20);
      return `<path class="sh" d="M${s.cx} ${s.cy - s.r}L${s.cx + s.r} ${s.cy}L${s.cx} ${s.cy + s.r}L${s.cx - s.r} ${s.cy}Z" fill="#fff" stroke="#586a7c" stroke-width="1.7"/><g transform="translate(${s.cx} ${s.cy}) scale(${(s.r / 27).toFixed(2)})" fill="none" stroke="${INK}">${GWM[s.gk || 'exclusive']}</g>${lbl && name ? `<text ${LABEL} text-anchor="end">${tspans(lines, s.cx - 12, s.cy + s.r + 16, 14)}</text>` : ''}`;
    }
    if (s.k === 'store') {
      const x = s.cx - s.w / 2; const y = s.cy - s.h / 2;
      return `<g class="sh" fill="#fff" stroke="#586a7c" stroke-width="1.6"><path d="M${x} ${y + 8}C${x} ${y - 3} ${x + s.w} ${y - 3} ${x + s.w} ${y + 8}V${y + s.h - 8}C${x + s.w} ${y + s.h + 3} ${x} ${y + s.h + 3} ${x} ${y + s.h - 8}Z"/><path d="M${x} ${y + 8}C${x} ${y + 19} ${x + s.w} ${y + 19} ${x + s.w} ${y + 8}M${x} ${y + 17}C${x} ${y + 28} ${x + s.w} ${y + 28} ${x + s.w} ${y + 17}" fill="none"/></g>${lbl && name ? `<text ${LABEL} text-anchor="middle">${tspans(wrap(name, 14), s.cx, y + s.h + 18, 14)}</text>` : ''}`;
    }
    if (s.k === 'dobj') {
      const x = s.cx - s.w / 2; const y = s.cy - s.h / 2; const f = 10;
      const shape = `<path class="sh" d="M${x} ${y}H${x + s.w - f}L${x + s.w} ${y + f}V${y + s.h}H${x}Z" fill="#fff" stroke="#586a7c" stroke-width="1.6"/><path d="M${x + s.w - f} ${y}V${y + f}H${x + s.w}" fill="none" stroke="#586a7c" stroke-width="1.2"/>${s.coll ? `<path d="M${s.cx - 4} ${y + s.h - 4}V${y + s.h - 12}M${s.cx} ${y + s.h - 4}V${y + s.h - 12}M${s.cx + 4} ${y + s.h - 4}V${y + s.h - 12}" stroke="${INK}" stroke-width="1.4"/>` : ''}`;
      if (!lbl || !name) return shape;
      return shape + (s.lp === 'right' ? `<text ${LABEL} text-anchor="start">${tspans(wrap(name, 14), x + s.w + 6, s.cy + 4, 14)}</text>` : `<text ${LABEL} text-anchor="middle">${tspans(wrap(name, 14), s.cx, y + s.h + 16, 14)}</text>`);
    }
    if (s.k === 'group') {
      const x = s.cx - s.w / 2; const y = s.cy - s.h / 2;
      return `<rect class="sh" x="${x}" y="${y}" width="${s.w}" height="${s.h}" rx="12" fill="none" stroke="#7d8d9c" stroke-width="1.5" stroke-dasharray="9 4 2 4"/>${lbl && name ? `<text ${LABEL} x="${x + 10}" y="${y + 17}">${esc(name)}</text>` : ''}`;
    }
    // anotação
    const x = s.cx - s.w / 2; const y = s.cy - s.h / 2;
    return `<rect class="sh" x="${x}" y="${y}" width="${s.w}" height="${s.h}" fill="transparent" stroke="none"/><path d="M${x + 12} ${y}H${x}V${y + s.h}H${x + 12}" fill="none" stroke="#7d8d9c" stroke-width="1.5"/>${lbl ? `<text font-size="11" fill="#44566a">${tspans(wrap(name, 24), x + 10, y + 18, 14)}</text>` : ''}`;
  }

  // Ligação. kind: seq (padrão) | cond | def | msg | assoc | dassoc
  function drawFlow(f, P) {
    const d = 'M' + f.pts.map((p) => p.join(' ')).join(' L');
    const k = f.kind || (f.cond ? 'cond' : f.def ? 'def' : 'seq');
    let attrs;
    if (k === 'assoc') attrs = 'stroke-dasharray="2 4" stroke-width="1.4"';
    else if (k === 'dassoc') attrs = `stroke-dasharray="2 3" stroke-width="1.3" marker-end="url(#${P}open)"`;
    else if (k === 'msg') attrs = `stroke-dasharray="7 4" stroke-width="1.5" marker-start="url(#${P}msgs)" marker-end="url(#${P}msge)"`;
    else attrs = `stroke-width="1.7" marker-end="url(#${P}arrow)"${k === 'cond' ? ` marker-start="url(#${P}cond)"` : ''}`;
    let slash = '';
    if (k === 'def') { const [a, b] = f.pts; const L = Math.hypot(b[0] - a[0], b[1] - a[1]) || 1; const ux = (b[0] - a[0]) / L; const uy = (b[1] - a[1]) / L; const cx = a[0] + ux * 12; const cy = a[1] + uy * 12; slash = `<path d="M${cx - 5 * ux + 5 * uy} ${cy - 5 * uy - 5 * ux}L${cx + 5 * ux - 5 * uy} ${cy + 5 * uy + 5 * ux}" stroke="#7d8d9c" stroke-width="1.6"/>`; }
    return { d, attrs, slash };
  }
  const defs = (P) => `<defs><marker id="${P}arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="9" markerHeight="9" orient="auto"><path d="M0 1L10 5L0 9Z" fill="#7d8d9c"/></marker><marker id="${P}open" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="8" markerHeight="8" orient="auto"><path d="M1 1L9 5L1 9" fill="none" stroke="#7d8d9c"/></marker><marker id="${P}msge" viewBox="0 0 12 12" refX="11" refY="6" markerWidth="10" markerHeight="10" orient="auto"><path d="M1 1.5L11 6L1 10.5Z" fill="#fff" stroke="#7d8d9c" stroke-width="1.2"/></marker><marker id="${P}msgs" viewBox="0 0 10 10" refX="5" refY="5" markerWidth="8" markerHeight="8" orient="auto"><circle cx="5" cy="5" r="3.6" fill="#fff" stroke="#7d8d9c" stroke-width="1.3"/></marker><marker id="${P}cond" viewBox="0 0 14 10" refX="1" refY="5" markerWidth="13" markerHeight="9" orient="auto"><path d="M1 5L7 1L13 5L7 9Z" fill="#fff" stroke="#7d8d9c" stroke-width="1.2"/></marker></defs>`;

  function diagramSVG(o) {
    const c = o.c; const sel = o.sel; const mini = !!o.mini; const b = o.badges !== false && !mini; const diff = o.diff; const P = mini ? 'mm-' : 'dx-';
    const hit = (id, label) => (mini ? '' : `data-el="${id}" role="button" tabindex="0" aria-label="${label}"`);
    const lanes = DG.lanes.map((l, i) => `<g class="dx-el dx-lane ${sel === l.id ? 'sel' : ''}" ${hit(l.id, `Raia ${esc(EL[l.id].name)}`)}>
      <rect x="30" y="${l.y}" width="${DG.W - 30}" height="${l.h}" fill="${i % 2 ? '#f6f9fb' : '#fff'}" stroke="#d6e0e8"/><rect class="sh" x="30" y="${l.y}" width="30" height="${l.h}" fill="#edf2f6" stroke="#d6e0e8"/>
      ${mini ? '' : `<text transform="translate(46 ${l.y + l.h / 2}) rotate(-90)" text-anchor="middle" font-size="12" font-weight="650" fill="#344659">${esc(EL[l.id].name)}</text>`}</g>`).join('');
    const pool = `<g class="dx-el dx-pool ${sel === 'pool' ? 'sel' : ''}" ${hit('pool', `Pool ${esc(EL.pool.name)}`)}><rect x="0" y="0" width="${DG.W}" height="${DG.pool.h}" fill="none" stroke="#c4d1dc" stroke-width="1.4"/><rect class="sh" x="0" y="0" width="30" height="${DG.pool.h}" fill="#e3eaf0" stroke="#c4d1dc"/>
      ${mini ? '' : `<text transform="translate(15 ${DG.pool.h / 2}) rotate(-90)" text-anchor="middle" font-size="12" font-weight="700" fill="#344659">${esc(EL.pool.name)}</text>`}</g>`;
    const pools2 = (DG.pools2 || []).map((p) => `<g class="dx-el dx-pool ${sel === p.id ? 'sel' : ''}" ${hit(p.id, `Pool recolhido ${esc(EL[p.id].name)}`)}><rect class="sh" x="0" y="${p.y}" width="${DG.W}" height="${p.h}" fill="#fff" stroke="#c4d1dc" stroke-width="1.4"/>${mini ? '' : `<text x="${DG.W / 2}" y="${p.y + p.h / 2 + 4}" text-anchor="middle" font-size="12" font-weight="700" fill="#344659">${esc(EL[p.id].name)}</text>`}</g>`).join('');
    const flows = DG.flows.map((f) => {
      const { d, attrs, slash } = drawFlow(f, P);
      const fh = EL[f.id] ? hit(f.id, `${esc(EL[f.id].type)} ${esc(EL[f.id].name)}`) : '';
      return `<g class="dx-el dx-flow ${sel === f.id ? 'sel' : ''}" ${fh}><path class="hit" d="${d}" fill="none" stroke="transparent" stroke-width="14"/><path class="sh" d="${d}" fill="none" stroke="#7d8d9c" ${attrs}/>${slash}${f.label && !mini ? `<text class="halo" x="${f.lx}" y="${f.ly}" ${f.la ? `text-anchor="${f.la}"` : ''} font-size="11" font-weight="600" fill="#586a7c">${esc(f.label)}</text>` : ''}</g>`;
    }).join('');
    const badge = (x, y, st) => !b ? '' : st.block.length ? `<g class="dx-badge" transform="translate(${x} ${y})"><circle r="9" fill="#b54545" stroke="#fff" stroke-width="1.5"/><text y="4" text-anchor="middle" font-size="11" font-weight="800" fill="#fff">!</text><title>${esc(st.block.join('; '))}</title></g>` : st.warn.length ? `<g class="dx-badge" transform="translate(${x} ${y})"><circle r="9" fill="#a86513" stroke="#fff" stroke-width="1.5"/><text y="4" text-anchor="middle" font-size="11" font-weight="800" fill="#fff">!</text><title>${esc(st.warn.join('; '))}</title></g>` : '';
    const shapes = DG.shapes.map((s) => {
      const e = EL[s.id]; const st = elStatus(s.id, c); const cls = `dx-el ${sel === s.id ? 'sel' : ''} ${diff && DIFF_COLORS[s.id] ? 'diff-' + DIFF_COLORS[s.id] : ''}`;
      const g = `<g class="${cls}" ${hit(s.id, `${esc(e.type)}: ${esc(e.name || e.text || 'sem nome')}`)}>`;
      const inner = drawShape(s, e, { label: !mini });
      const bx = s.r ? s.cx + s.r * 0.7 : s.cx + s.w / 2 - 4; const by = s.r ? s.cy - s.r * 0.75 : s.cy - s.h / 2 + 4;
      return `${g}${inner}${s.k === 'annot' ? '' : badge(bx, by, st)}</g>`;
    }).join('');
    const ghost = diff && !mini ? `<g class="dx-ghost"><rect x="110" y="317" width="100" height="66" rx="10" fill="#fff0ef" stroke="#b54545" stroke-width="2" stroke-dasharray="5 4"/><text ${LABEL} text-anchor="middle" text-decoration="line-through" fill="#87413a">${tspans(['Revisar', 'pedido'], 160, 346, 14)}</text><text x="160" y="397" font-size="10" font-weight="700" text-anchor="middle" fill="#b54545">REMOVIDO</text></g>` : '';
    return `<svg class="dx-svg" data-w="${DG.W}" data-h="${DG.H}" xmlns="http://www.w3.org/2000/svg" ${mini ? 'aria-hidden="true" focusable="false"' : `role="group" aria-label="Diagrama do processo: ${esc(FLOW_DOC.name)}"`} viewBox="-20 -20 ${DG.W + 40} ${DG.H + 40}" preserveAspectRatio="xMinYMin meet" style="font-family:Inter,sans-serif">
      ${defs(P)}${pool}${lanes}${pools2}${flows}${ghost}${shapes}</svg>`;
  }
  // Minimapa: o próprio desenho em miniatura (como o diagram-js-minimap do editor), com o retângulo da área visível
  const minimap = (c) => `<div class="djs-minimap" aria-hidden="true"><div class="map">${diagramSVG({ c, sel: null, badges: false, mini: true })}<span class="mm-view"></span></div><div class="mm-cap"><span>Visão geral</span><span>arraste para navegar</span></div></div>`;
  // Marca d'água do bpmn-js, igual à do editor (DiagramStage): logotipo bpmn.io com link, cor #404040
  const watermark = () => `<a class="bjs-powered-by" href="https://bpmn.io" target="_blank" rel="noopener" title="Powered by bpmn.io" aria-label="Powered by bpmn.io (marca d'água da licença do bpmn-js)"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 14.02 5.57" width="53" height="21" aria-hidden="true" style="vertical-align: middle;"><path fill="currentColor" d="M1.88.92v.14c0 .41-.13.68-.4.8.33.14.46.44.46.86v.33c0 .61-.33.95-.95.95H0V0h.95c.65 0 .93.3.93.92zM.63.57v1.06h.24c.24 0 .38-.1.38-.43V.98c0-.28-.1-.4-.32-.4zm0 1.63v1.22h.36c.2 0 .32-.1.32-.39v-.35c0-.37-.12-.48-.4-.48H.63zM4.18.99v.52c0 .64-.31.98-.94.98h-.3V4h-.62V0h.92c.63 0 .94.35.94.99zM2.94.57v1.35h.3c.2 0 .3-.09.3-.37v-.6c0-.29-.1-.38-.3-.38h-.3zm2.89 2.27L6.25 0h.88v4h-.6V1.12L6.1 3.99h-.6l-.46-2.82v2.82h-.55V0h.87zM8.14 1.1V4h-.56V0h.79L9 2.4V0h.56v4h-.64zm2.49 2.29v.6h-.6v-.6zM12.12 1c0-.63.33-1 .95-1 .61 0 .95.37.95 1v2.04c0 .64-.34 1-.95 1-.62 0-.95-.37-.95-1zm.62 2.08c0 .28.13.39.33.39s.32-.1.32-.4V.98c0-.29-.12-.4-.32-.4s-.33.11-.33.4z"></path><path fill="currentColor" d="M0 4.53h14.02v1.04H0zM11.08 0h.63v.62h-.63zm.63 4V1h-.63v2.98z"></path></svg></a>`;

  // Amostra de um item da paleta como ele aparece no desenho (página Paleta). sp = especificação do glyphs.js
  function sampleSVG(sp) {
    const box = (k, extra = {}) => drawShape(Object.assign({ k, cx: 70, cy: 38, w: 92, h: 56 }, extra), { name: '' }, { label: false });
    const P = 'sm-';
    let inner = '';
    const lineFlow = (kind) => { const { d, attrs, slash } = drawFlow({ pts: [[14, 38], [124, 38]], kind }, P); return `<path d="${d}" fill="none" stroke="#7d8d9c" ${attrs}/>${slash}`; };
    switch (sp.t) {
      case 'task': inner = box(sp.m); break;
      case 'task-plain': inner = box('task'); break;
      case 'call': inner = box('call'); break;
      case 'sub-collapsed': inner = box('sub'); break;
      case 'sub-expanded': inner = drawShape({ k: 'sub-exp', cx: 70, cy: 38, w: 122, h: 64 }, { name: 'Subprocesso' }, {}); break;
      case 'sub-adhoc': inner = box('adhoc'); break;
      case 'sub-adhoc-exp': inner = drawShape({ k: 'adhoc-exp', cx: 70, cy: 38, w: 122, h: 64 }, { name: 'Ad hoc' }, {}); break;
      case 'transaction': inner = box('transaction'); break;
      case 'sub-event': inner = box('event-sub'); break;
      case 'event': {
        const pos = sp.pos === 'int' ? 'int' : sp.pos;
        if (pos === 'boundary') inner = box('task', { cx: 64, cy: 32, w: 80, h: 48 }) + drawShape({ k: 'boundary', m: sp.m, ni: sp.ni, cx: 92, cy: 56, r: 13 }, { name: '' }, { label: false });
        else inner = drawShape({ k: pos, m: sp.m, ni: sp.ni, throw: pos === 'int' && sp.filled, cx: 70, cy: 38, r: 19 }, { name: '' }, { label: false });
        break;
      }
      case 'gateway': inner = drawShape({ k: 'gw', gk: sp.k, cx: 70, cy: 38, r: 27 }, { name: '' }, { label: false }); break;
      case 'data-object': inner = drawShape({ k: 'dobj', cx: 70, cy: 38, w: 38, h: 50 }, { name: '' }, { label: false }); break;
      case 'data-store': inner = drawShape({ k: 'store', cx: 70, cy: 36, w: 52, h: 46 }, { name: '' }, { label: false }); break;
      case 'data-assoc': inner = drawShape({ k: 'dobj', cx: 26, cy: 38, w: 30, h: 40 }, { name: '' }, { label: false }) + box('task', { cx: 104, cy: 38, w: 56, h: 44 }) + `<path d="M42 38H74" fill="none" stroke="#7d8d9c" stroke-dasharray="2 3" stroke-width="1.3" marker-end="url(#${P}open)"/>`; break;
      case 'pool': inner = `<rect x="6" y="6" width="128" height="64" fill="#fff" stroke="#c4d1dc" stroke-width="1.4"/><rect x="6" y="6" width="16" height="64" fill="#e3eaf0" stroke="#c4d1dc"/><rect x="22" y="6" width="112" height="32" fill="#fff" stroke="#d6e0e8"/><rect x="22" y="38" width="112" height="32" fill="#f6f9fb" stroke="#d6e0e8"/>`; break;
      case 'pool-collapsed': inner = `<rect x="6" y="24" width="128" height="30" fill="#fff" stroke="#c4d1dc" stroke-width="1.4"/><text x="70" y="43" text-anchor="middle" font-size="10" font-weight="700" fill="#344659">Fornecedor</text>`; break;
      case 'lane': case 'lane-above': case 'lane-below': {
        const hl = sp.t === 'lane-above' ? 6 : sp.t === 'lane-below' ? 46 : 26;
        inner = `<rect x="6" y="6" width="128" height="64" fill="#fff" stroke="#c4d1dc" stroke-width="1.4"/><rect x="6" y="6" width="16" height="64" fill="#e3eaf0" stroke="#c4d1dc"/><rect x="22" y="${hl}" width="112" height="${sp.t === 'lane' ? 44 : 24}" fill="var(--brand-soft, #fde9e1)" stroke="var(--brand, #f77c50)" stroke-width="1.4"/>`; break;
      }
      case 'group': inner = drawShape({ k: 'group', cx: 70, cy: 38, w: 118, h: 60 }, { name: '' }, { label: false }); break;
      case 'annotation': inner = drawShape({ k: 'annot', cx: 70, cy: 38, w: 96, h: 46 }, { text: 'Anotação' }, {}); break;
      case 'flow': inner = lineFlow('seq'); break;
      case 'flow-cond': inner = lineFlow('cond'); break;
      case 'flow-default': inner = lineFlow('def'); break;
      case 'flow-msg': inner = lineFlow('msg'); break;
      case 'assoc': inner = lineFlow('assoc'); break;
      default: return '';
    }
    return `<svg class="dx-sample" viewBox="0 0 140 76" aria-hidden="true" focusable="false" style="font-family:Inter,sans-serif">${defs(P)}${inner}</svg>`;
  }

  // ---------- campos ----------
  const lgpd = '<div class="tm-hint dx-lgpd">' + ic('pi-shield') + ' Descreva papéis e sistemas, não dados pessoais (nomes, CPF, e-mails).</div>';
  function field(o) {
    const { label, value, req, ro, hint, rows = 3, max, kind = 'text', ph = '', id } = o;
    const empty = value === '' || value === undefined || (Array.isArray(value) && !value.length);
    if (ro) {
      if (empty && !req && !o.showEmpty) return '';
      return `<div class="dx-ro"><dt>${label}${req ? ' <span class="tm-req">*</span>' : ''}</dt><dd>${empty ? `<span class="dx-none ${req ? 'req' : ''}">${req ? 'Não informado (obrigatório para fechar revisão)' : 'Não informado'}</span>` : kind === 'chips' ? `<span class="dx-chips">${value.map((v) => `<span class="dx-chip">${esc(v)}</span>`).join('')}</span>` : nl(value)}</dd></div>`;
    }
    const bad = req && empty;
    let ctl;
    if (kind === 'chips') ctl = `<div class="dx-chipbox"><span class="dx-chips">${value.map((v) => `<span class="dx-chip">${esc(v)}<button type="button" aria-label="Remover ${esc(v)}">${ic('pi-times')}</button></span>`).join('')}</span><input placeholder="${ph || 'Adicionar…'}" aria-label="${label}"/></div>`;
    else if (kind === 'area') ctl = `<textarea rows="${rows}" ${max ? `maxlength="${max}"` : ''} ${bad ? 'aria-invalid="true"' : ''} placeholder="${esc(ph)}">${esc(value)}</textarea>`;
    else if (kind === 'person') ctl = `<div class="dx-person ${bad ? 'invalid' : ''}">${value ? av(value, 24) : ic('pi-user')}<select aria-label="${label}"><option value="">${value ? '' : 'Escolher pessoa…'}</option>${Object.keys(PEOPLE).map((k) => `<option ${k === value ? 'selected' : ''}>${PEOPLE[k].name}</option>`).join('')}</select></div>`;
    else if (kind === 'select') ctl = `<select aria-label="${label}">${o.options.map((x) => `<option ${x === value ? 'selected' : ''}>${x}</option>`).join('')}</select>`;
    else ctl = `<input ${max ? `maxlength="${max}"` : ''} value="${esc(value)}" placeholder="${esc(ph)}" ${bad ? 'aria-invalid="true"' : ''}/>`;
    const counter = max && kind === 'area' ? `<span>${(value || '').length} / ${max}</span>` : '';
    return `<div class="tm-field ${bad ? 'invalid' : ''}" ${id ? `id="fld-${id}"` : ''}><label>${label}${req ? ' <span class="tm-req">*</span>' : ''}${req ? '<span class="dx-reqtag">obrigatório para fechar revisão</span>' : ''}</label>${ctl}${bad ? `<div class="dx-err">${ic('pi-exclamation-circle')} ${o.err || 'Preencha para poder fechar a revisão.'}</div>` : ''}${(hint || counter) ? `<div class="tm-hint counter"><span>${hint || ''}</span>${counter}</div>` : ''}</div>`;
  }
  const pairList = (o) => o.ro
    ? (o.items.length ? `<div class="dx-ro"><dt>${o.label}</dt><dd><ul class="dx-pairs">${o.items.map((p) => `<li><b>${esc(p.a)}</b><span>${esc(p.b)}</span></li>`).join('')}</ul></dd></div>` : '')
    : `<div class="tm-field"><label>${o.label}</label><div class="dx-pairs-ed">${o.items.map((p) => `<div class="pr"><input value="${esc(p.a)}" aria-label="${o.la}"/><i class="pi pi-arrow-right" aria-hidden="true"></i><input value="${esc(p.b)}" aria-label="${o.lb}"/><button type="button" aria-label="Remover">${ic('pi-trash')}</button></div>`).join('')}<button class="tm-btn small" type="button">${ic('pi-plus')} Adicionar</button></div></div>`;
  const linkList = (items, ro) => ro
    ? (items.length ? `<div class="dx-ro"><dt>Documentos e links</dt><dd><ul class="dx-links">${items.map((l) => `<li>${ic(l.k === 'Documento' ? 'pi-file' : 'pi-book')}<a href="#">${esc(l.t)}</a><small>${l.k}</small></li>`).join('')}</ul></dd></div>` : '')
    : `<div class="tm-field"><label>Documentos e links</label><ul class="dx-links">${items.map((l) => `<li>${ic(l.k === 'Documento' ? 'pi-file' : 'pi-book')}<a href="#">${esc(l.t)}</a><small>${l.k}</small><button type="button" aria-label="Remover">${ic('pi-times')}</button></li>`).join('')}</ul><div class="acts"><button class="tm-btn small" type="button">${ic('pi-link')} Link</button><button class="tm-btn small" type="button">${ic('pi-book')} Base de conhecimento</button><button class="tm-btn small" type="button">${ic('pi-file')} Outro documento</button></div></div>`;

  // ---------- Documentação do fluxo (painel direito, sem seleção) ----------
  function flowDocPanel(c) {
    const f = FD(c); const ro = !c.editing; const v = validation(c); const missing = [['objective', 'Objetivo'], ['scope', 'Escopo'], ['owner', 'Dono']].filter(([k]) => !f[k]).map((x) => x[1]);
    const mark = (ok) => ok ? `<span class="dx-ok">${ic('pi-check-circle')}</span>` : `<span class="dx-ko">${ic('pi-exclamation-circle')}</span>`;
    const sec = (title, done, body, open) => `<details class="dx-sec" ${open ? 'open' : ''}><summary>${done === null ? '' : mark(done)}<span>${title}</span>${ic('pi-chevron-down', 'chev')}</summary><div class="dx-sec-body">${body}</div></details>`;
    const callout = c.novo ? `<div class="dx-callout">${ic('pi-flag')}<div><b>Para fechar a Rev. 1 faltam: ${missing.join(' · ')}.</b><span>Preencha os três campos destacados; o diagrama pode vir depois.</span></div></div>` : '';
    return `
      <div class="dx-sidehead">
        <div class="ins-kind"><span class="ins-chip doc">${ic('pi-file-edit')} Documentação do fluxo</span><button class="tm-btn small" type="button" ${go({ dialog: 'ficha' })}>${ic('pi-id-card')}<span class="lbl"> Ficha</span></button></div>
        <h3 class="ins-title">${esc(f.name)}</h3>
        <div class="dx-prog" role="group" aria-label="Preparo para fechar revisão"><div class="dx-prog-top"><span>Para fechar revisão</span><b class="${v.blocks.length ? 'bad' : 'good'}">${v.blocks.length ? `${v.blocks.length} bloqueio${v.blocks.length > 1 ? 's' : ''}` : 'Pronto'}</b></div>
          <div class="dx-bar"><i style="width:${Math.round(((v.proc[0] + v.act[0]) / Math.max(1, v.proc[1] + v.act[1])) * 100)}%"></i></div>
          <div class="dx-prog-nums"><span>Processo <b>${v.proc[0]}/${v.proc[1]}</b></span><span>Atividades <b>${v.act[0]}/${v.act[1]}</b></span><span>Avisos <b>${v.warns.length}</b></span></div></div>
        ${c.canEdit ? '' : `<div class="dx-roflag">${ic('pi-lock')} ${c.visao === 'vigente' ? 'Revisão vigente · somente leitura' : 'Somente leitura'}</div>`}
      </div>
      <div class="ins-body dx-sections">
        ${callout}
        ${sec('Identificação', c.novo ? false : true, `
          ${field({ label: 'Nome', value: f.name, req: true, ro, kind: 'text', showEmpty: true, hint: ro ? '' : 'Nome e área mudam no catálogo na hora, como no fluxo executável. Não entram no rascunho nem no Histórico.' })}
          ${field({ label: 'Área', value: f.area, req: true, ro, kind: 'select', options: D.AREAS, hint: 'A área organiza e filtra; não concede acesso.' })}
          ${field({ label: 'Código do documento', value: f.code, ro, ph: 'Ex.: POP-COM-001' })}
          ${field({ label: 'Situação do mapeamento', value: f.as ? (f.as === 'as-is' ? 'Como é hoje (as-is)' : 'Como deve ser (to-be)') : '', ro, kind: 'select', options: ['Como é hoje (as-is)', 'Como deve ser (to-be)'] })}
          ${field({ label: 'Próxima revisão em', value: f.nextReview, ro, ph: 'dd/mm/aaaa', hint: 'Sem lembrete automático nesta versão.' })}
          ${field({ label: 'Etiquetas', value: f.tags, ro, kind: 'chips', ph: 'Adicionar etiqueta…' })}`, !c.novo)}
        ${sec('Objetivo e escopo', !!(f.objective && f.scope), `
          ${field({ label: 'Objetivo do processo', value: f.objective, req: true, ro, kind: 'area', rows: 3, max: 600, hint: 'Em 1 a 3 frases.', id: 'objective' })}
          ${field({ label: 'Escopo', value: f.scope, req: true, ro, kind: 'area', rows: 4, max: 1000, hint: 'Onde começa, onde termina e o que fica de fora.', id: 'scope' })}
          ${ro ? '' : lgpd}`, true)}
        ${sec('Responsáveis', !!f.owner, `
          ${field({ label: 'Dono do processo', value: ro ? (f.owner ? first(f.owner) : '') : f.owner, req: true, ro, kind: 'person', id: 'owner' })}
          ${field({ label: 'Áreas envolvidas', value: f.involved, ro, kind: 'chips', ph: 'Adicionar área…' })}`, !f.owner)}
        ${sec('Entradas, saídas e sistemas', null, `
          ${field({ label: 'Gatilho e entradas', value: f.trigger, ro, kind: 'area', rows: 2 })}
          ${field({ label: 'Saídas e resultados', value: f.outputs, ro, kind: 'area', rows: 2 })}
          ${field({ label: 'Sistemas utilizados', value: f.systems, ro, kind: 'chips', ph: 'Adicionar sistema…' })}`, false)}
        ${sec('Regras, indicadores e riscos', null, `
          ${field({ label: 'Regras de negócio e normas', value: f.rules, ro, kind: 'area', rows: 2, hint: 'Políticas, POPs, leis aplicáveis.' })}
          ${field({ label: 'Indicadores e metas', value: f.kpis, ro, kind: 'area', rows: 2 })}
          ${pairList({ label: 'Riscos e controles gerais', items: f.risks.map((x) => ({ a: x.r, b: x.c })), ro, la: 'Risco', lb: 'Controle' })}
          ${pairList({ label: 'Glossário', items: f.glossary.map((x) => ({ a: x.t, b: x.d })), ro, la: 'Termo', lb: 'Definição' })}`, false)}
        ${sec('Relacionados e cartão', null, `
          ${linkList(f.related, ro)}
          ${field({ label: 'Fluxo executável correspondente', value: f.executable || (ro ? '' : 'Nenhum'), ro, kind: 'select', options: ['Nenhum', 'Solicitação de compra (publicado)'], hint: 'Só vínculo informativo; não executa nada.' })}
          ${field({ label: 'Resumo do cartão', value: f.summaryCard, ro, kind: 'area', rows: 2, max: 240, hint: 'Aparece no catálogo.' })}`, false)}
      </div>
      <div class="ins-foot dx-foot"><button class="tm-btn" type="button" ${go({ painel: 'elementos' })}>${ic('pi-list')} Lista de elementos (${Object.keys(EL).filter((k) => DG.shapes.some((s) => s.id === k) || /lane|pool/.test(k)).length})</button></div>`;
  }

  // ---------- painel do elemento ----------
  const TASKS = ['user', 'manual', 'service', 'send', 'receive', 'rule', 'script'];
  const spec = (s) => TASKS.includes(s.k) ? { t: 'task', m: s.k } : ({ task: { t: 'task-plain' }, call: { t: 'call' }, sub: { t: 'sub-collapsed' }, adhoc: { t: 'sub-adhoc' }, transaction: { t: 'transaction' }, 'event-sub': { t: 'sub-event' }, 'sub-exp': { t: 'sub-expanded' }, gw: { t: 'gateway', k: s.gk || 'exclusive' }, store: { t: 'data-store' }, dobj: { t: 'data-object' }, annot: { t: 'annotation' }, group: { t: 'group' } }[s.k] || { t: 'event', pos: s.k === 'catch' ? 'int' : s.k, m: s.m, ni: s.ni, filled: s.k === 'end' || !!s.throw });
  const specOf = (id) => { const s = DG.shapes.find((x) => x.id === id); const e = EL[id]; if (s) return spec(s); if ((DG.pools2 || []).some((p) => p.id === id)) return { t: 'pool-collapsed' }; return e.kind === 'lane' ? { t: 'lane' } : e.kind === 'pool' ? { t: 'pool' } : e.type === 'Fluxo de mensagem' ? { t: 'flow-msg' } : { t: 'flow' }; };
  const laneOf = (id) => EL[id].lane && EL[EL[id].lane];

  const shortName = (id) => { const n = EL[id].name || EL[id].text || EL[id].type; return n.length > 24 ? n.slice(0, 23) + '…' : n; };
  function elNav(id) {
    const i = READ_ORDER.indexOf(id); if (i < 0) return '';
    const p = READ_ORDER[i - 1]; const n = READ_ORDER[i + 1];
    return `<nav class="dx-elnav" aria-label="Percorrer os elementos">${p ? `<button class="tm-btn small" type="button" title="Anterior: ${esc(EL[p].name || EL[p].text || '')}" ${go({ sel: p })}>${ic('pi-angle-left')}<span>${esc(shortName(p))}</span></button>` : '<span></span>'}${n ? `<button class="tm-btn small" type="button" title="Próximo: ${esc(EL[n].name || EL[n].text || '')}" ${go({ sel: n })}><span>${esc(shortName(n))}</span>${ic('pi-angle-right')}</button>` : '<span></span>'}</nav>`;
  }
  function elementPanel(id, c) {
    const e = EL[id]; const ro = !c.editing; const st = elStatus(id, c); const lane = laneOf(id);
    const nm = e.name || e.text || '';
    const ext = (DG.pools2 || []).some((p) => p.id === id);
    const where = ext ? 'Participante externo · pool recolhido (caixa-preta)' : `Pool <strong>${esc(EL.pool.name)}</strong>${lane ? ` · Raia <strong>${esc(lane.name)}</strong>` : ''}`;
    const need = st.block.length; const documented = !need && (hasDoc(e) || e.kind === 'pool' || e.kind === 'lane');
    const status = need ? `<div class="dx-estatus bad">${ic('pi-exclamation-circle')} Falta preencher ${need} campo${need > 1 ? 's' : ''} obrigatório${need > 1 ? 's' : ''} para fechar a revisão</div>`
      : st.warn.length ? `<div class="dx-estatus warn">${ic('pi-exclamation-triangle')} ${st.warn.join(' · ')}</div>`
      : documented ? `<div class="dx-estatus ok">${ic('pi-check-circle')} Documentado</div>` : '';
    let body = '';
    const resp = () => {
      if (ro) return field({ label: 'Responsável', value: e.resp || (lane ? `Herdado da raia: ${lane.name}` : ''), req: true, ro: true });
      if (lane && !e.resp) return `<div class="tm-field"><label>Responsável <span class="tm-req">*</span></label><div class="dx-inherit">${ic('pi-link')}<span>Herdado da raia: <b>${esc(lane.name)}</b></span><button class="tm-link-btn" type="button">Sobrescrever</button></div><div class="tm-hint">A raia vale como responsável. Sobrescreva se for um cargo ou grupo específico.</div></div>`;
      return `<div class="tm-field"><label>Responsável <span class="tm-req">*</span></label><input value="${esc(e.resp)}"/>${lane ? `<div class="tm-hint"><button class="tm-link-btn" type="button">Voltar a herdar da raia ${esc(lane.name)}</button></div>` : ''}</div>`;
    };
    if (e.kind === 'activity') {
      body = `${field({ label: 'Nome', value: e.name, ro })}
        ${field({ label: 'Descrição', value: e.desc, req: true, ro, kind: 'area', rows: 4, max: 1200, ph: 'O que acontece nesta atividade, em linguagem de negócio.', err: 'Descreva a atividade para poder fechar a revisão.' })}${ro ? '' : lgpd}
        ${resp()}
        <div class="dx-two">${field({ label: 'Entradas', value: e.inputs, ro, kind: 'area', rows: 2 })}${field({ label: 'Saídas', value: e.outputs, ro, kind: 'area', rows: 2 })}</div>
        ${field({ label: 'Sistemas', value: e.systems, ro, kind: 'chips', ph: 'Adicionar sistema…' })}
        ${field({ label: 'Regras de negócio', value: e.rules, ro, kind: 'area', rows: 2 })}
        ${field({ label: 'Riscos', value: e.risks, ro, kind: 'area', rows: 2 })}
        ${field({ label: 'Controles', value: e.controls, ro, kind: 'area', rows: 2 })}
        ${(e.evidence || !ro) ? field({ label: 'Evidência do controle', value: e.evidence, ro, ph: 'Ex.: relatório, log, assinatura' }) : ''}
        ${field({ label: 'Prazo ou frequência de referência', value: e.term, ro, ph: 'Ex.: até 2 dias úteis', hint: 'Só referência; não é prazo de execução nem SLA.' })}
        ${linkList(e.docs, ro)}
        ${field({ label: 'Documento detalhado (subprocesso / atividade chamada)', value: e.detail || (ro ? '' : 'Nenhum'), ro, kind: 'select', options: ['Nenhum', 'POP-COM-002 · Homologação de fornecedores', 'POP-FIN-004 · Pagamento de fornecedores'], hint: 'Vincula outro documento de processo quando a atividade detalha um subprocesso.' })}
        ${field({ label: 'Observações', value: e.obs, ro, kind: 'area', rows: 2 })}`;
    } else if (e.kind === 'event') {
      body = `${field({ label: 'Nome', value: e.name, ro, hint: /início|fim/i.test(e.type) && !e.name ? 'Dê um nome ao evento para o diagrama ficar claro.' : '' })}${st.warn.length && !e.name ? '' : ''}
        ${field({ label: 'Descrição', value: e.desc, ro, kind: 'area', rows: 3, ph: 'O que dispara este evento ou o que ele significa.' })}
        ${field({ label: 'Regras de negócio', value: e.rules, ro, kind: 'area', rows: 2 })}${linkList(e.docs, ro)}${field({ label: 'Observações', value: e.obs, ro, kind: 'area', rows: 2 })}`;
    } else if (e.kind === 'gateway') {
      body = `${field({ label: 'Nome', value: e.name, ro })}${field({ label: 'Descrição', value: e.desc, ro, kind: 'area', rows: 3 })}
        ${ro ? field({ label: 'Critério da decisão', value: e.criterion, ro, showEmpty: true }) : `<div class="tm-field ${e.criterion ? '' : 'warnf'}"><label>Critério da decisão<span class="dx-warntag">recomendado</span></label><textarea rows="3" placeholder="Qual regra decide o caminho? Ex.: valor total da solicitação.">${esc(e.criterion)}</textarea>${e.criterion ? '' : `<div class="dx-warn">${ic('pi-exclamation-triangle')} Gateway de decisão sem critério. Não bloqueia a revisão, mas deixa o processo ambíguo.</div>`}</div>`}
        <div class="tm-field"><div class="lbl">Saídas</div><ul class="dx-outs">${e.outs.map((o) => `<li><span class="dx-out">${esc(o.label)}</span>${ic('pi-arrow-right')}<span>${esc(o.to)}</span></li>`).join('')}</ul><div class="tm-hint">Rótulos das saídas vêm do diagrama.</div></div>
        ${field({ label: 'Regras de negócio', value: e.rules, ro, kind: 'area', rows: 2 })}${field({ label: 'Observações', value: e.obs, ro, kind: 'area', rows: 2 })}`;
    } else if (e.kind === 'flow') {
      body = `${field({ label: 'Rótulo', value: e.name, ro, showEmpty: true })}${field({ label: 'Descrição', value: e.desc, ro, kind: 'area', rows: 2, ph: 'Em fluxo de mensagem: o que é enviado.' })}${field({ label: 'Regra ou condição (descritiva)', value: e.rules, ro, kind: 'area', rows: 2 })}${field({ label: 'Observações', value: e.obs, ro, kind: 'area', rows: 2 })}`;
    } else if (e.kind === 'data') {
      body = `${field({ label: 'Nome', value: e.name, ro })}${field({ label: 'Descrição', value: e.desc, ro, kind: 'area', rows: 3 })}${field({ label: 'Sistema ou local de guarda', value: e.where, ro })}
        ${ro ? field({ label: 'Contém dado pessoal (LGPD)', value: e.personal ? 'Sim' : 'Não', ro }) : `<div class="tm-field"><label class="o4-chk"><input type="checkbox" ${e.personal ? 'checked' : ''}/> <span><b>Contém dado pessoal (LGPD)</b><small>Marque se este repositório guarda dados de pessoas.</small></span></label></div>`}${field({ label: 'Observações', value: e.obs, ro, kind: 'area', rows: 2 })}`;
    } else if (e.kind === 'annot') {
      body = field({ label: 'Texto da anotação', value: e.text, ro, kind: 'area', rows: 4 });
    } else {
      body = `${field({ label: 'Nome', value: e.name, ro })}${field({ label: e.kind === 'pool' ? 'Descrição (organização ou sistema)' : 'Descrição (papel ou área)', value: e.desc, ro, kind: 'area', rows: 3 })}${field({ label: 'Observações', value: e.obs, ro, kind: 'area', rows: 2 })}`;
    }
    return `
      <div class="ins-head">
        <div class="ins-kind"><span class="ins-chip">${G.glyph(specOf(id))} ${esc(e.type)}</span><button class="ins-close" type="button" aria-label="Fechar e voltar à Documentação do fluxo" title="Fechar" ${go({ sel: null })}>${ic('pi-times')}</button></div>
        ${ro ? `<h3 class="ins-title">${esc(nm) || '<span class="tm-muted">(sem nome)</span>'}</h3>` : `<input class="ins-title-input" value="${esc(nm)}" placeholder="Dê um nome ao elemento" aria-label="Nome do elemento"/>`}
        <div class="ins-sub">${where}</div>
        <button class="dx-back" type="button" ${go({ sel: null })}>${ic('pi-arrow-left')} Documentação do fluxo</button>
        ${status}
      </div>
      <div class="ins-body dx-sections">${body}</div>
      <div class="ins-foot dx-foot has-nav">${elNav(id)}${ro ? `<span class="tm-hint">${ic('pi-lock')} Somente leitura</span>` : `<span class="tm-hint">${ic('pi-check-circle')} Salvo no rascunho automaticamente.</span>`}</div>`;
  }

  // ---------- lista de elementos e validação ----------
  const stateIcon = (id, c) => { const st = elStatus(id, c); return st.block.length ? `<span class="dx-st bad" title="Falta documentação obrigatória">${ic('pi-exclamation-circle')}</span>` : st.warn.length ? `<span class="dx-st warn" title="${esc(st.warn.join('; '))}">${ic('pi-exclamation-triangle')}</span>` : hasDoc(EL[id]) ? `<span class="dx-st ok" title="Documentado">${ic('pi-check-circle')}</span>` : `<span class="dx-st none" title="Sem documentação (opcional)">${ic('pi-minus-circle')}</span>`; };
  function elementsPanel(c) {
    const q = c.q; const f = q.fl || 'todos'; const term = (q.eq || '').toLowerCase();
    const row = (id) => { const e = EL[id]; const st = elStatus(id, c); const nm = e.name || e.text || '(sem nome)';
      if (f === 'sem' && hasDoc(e)) return ''; if (f === 'avisos' && !st.warn.length && !st.block.length) return ''; if (term && !nm.toLowerCase().includes(term) && !e.type.toLowerCase().includes(term)) return '';
      return `<li><button type="button" class="dx-erow ${q.sel === id ? 'sel' : ''}" ${go({ sel: id })}><span class="g">${G.glyph(specOf(id))}</span><span class="t"><b class="${e.name || e.text ? '' : 'noname'}">${esc(nm)}</b><small>${esc(e.type)}</small></span>${stateIcon(id, c)}</button></li>`; };
    const groupHtml = (title, ids, id) => { const rows = ids.map(row).join(''); return rows ? `<li class="dx-egroup" role="presentation"><button class="dx-erow head ${q.sel === id ? 'sel' : ''}" type="button" ${go({ sel: id })}><span class="g">${G.glyph(specOf(id))}</span><span class="t"><b>${esc(title)}</b><small>${esc(EL[id].type)}</small></span>${stateIcon(id, c)}</button><ul role="group">${rows}</ul></li>` : ''; };
    const total = DG.shapes.length + 4;
    const list = `<ul class="dx-etree" role="tree" aria-label="Elementos do diagrama">${DG.lanes.map((l) => groupHtml(EL[l.id].name, DG.shapes.filter((s) => s.lane === l.id).map((s) => s.id), l.id)).join('')}</ul>`;
    return `<div class="dx-sidehead"><div class="ins-kind"><span class="ins-chip doc">${ic('pi-list')} Lista de elementos</span><span class="tm-muted" style="font-size:11px">${total} no diagrama</span></div>
      <div class="dg-search dx-esearch">${ic('pi-search')}<input placeholder="Buscar por nome ou tipo" aria-label="Buscar elemento" value="${esc(q.eq || '')}" onchange="location.hash=hashFor(Object.assign({},window.__Q(),{eq:this.value||null}))"/></div>
      <div class="dx-chips-row sm" role="group" aria-label="Filtrar elementos">${[['todos', 'Todos'], ['sem', 'Sem documentação'], ['avisos', 'Com avisos']].map(([k, l]) => `<button class="dx-chipf" type="button" aria-pressed="${f === k}" ${go({ fl: k })}>${l}</button>`).join('')}</div>
      <div class="dx-legend">${stateIcon('t1', c)} documentado ${stateIcon('t2', c)} obrigatório ${stateIcon('gw', c)} aviso ${stateIcon('annot', { novo: true })} sem documentação</div></div>
      <div class="ins-body dx-eltree"><div class="dx-epool"><span class="g">${G.glyph({ t: 'pool' })}</span><b>${esc(EL.pool.name)}</b></div>${list}
        ${(DG.pools2 || []).map((p) => `<div class="dx-epool ext"><button type="button" class="dx-erow head ${q.sel === p.id ? 'sel' : ''}" ${go({ sel: p.id })}><span class="g">${G.glyph({ t: 'pool-collapsed' })}</span><span class="t"><b>${esc(EL[p.id].name)}</b><small>${esc(EL[p.id].type)}</small></span>${stateIcon(p.id, c)}</button></div>`).join('')}
        <details class="dx-flows"><summary>${ic('pi-arrow-right')} Ligações com rótulo (4)</summary><ul>${['f4', 'f5', 'm1', 'm2'].map((id) => `<li><button type="button" class="dx-erow ${q.sel === id ? 'sel' : ''}" ${go({ sel: id })}><span class="g">${G.glyph(specOf(id))}</span><span class="t"><b>${esc(EL[id].name)}</b><small>${esc(EL[id].type)}</small></span>${stateIcon(id, c)}</button></li>`).join('')}</ul></details>
        <div class="dx-orphan">${ic('pi-trash')}<div><b>Documentação de elementos removidos (${ORPHANS.length})</b><span>Fica guardada até fechar a próxima revisão.</span></div></div></div>`;
  }
  function validationPanel(c) {
    const v = validation(c);
    const li = (x, t) => `<li><span class="dx-vi ${t}">${ic(t === 'bad' ? 'pi-times-circle' : 'pi-exclamation-triangle')}</span><span>${esc(x.text)}</span>${x.orphan ? '' : `<button class="tm-link-btn" type="button" ${go(x.go)}>Corrigir</button>`}</li>`;
    return `<div class="dx-sidehead"><div class="ins-kind"><span class="ins-chip doc">${ic('pi-check-square')} Validação</span><span class="tm-muted" style="font-size:11px">FlowDocValidator</span></div>
      <p class="tm-hint" style="margin:8px 0 0">Você pode salvar e continuar editando. Só <b>fechar a revisão</b> é bloqueado pelos itens abaixo.</p></div>
      <div class="ins-body dx-vbody">
        <section><h4 class="dx-vh bad">${ic('pi-ban')} Bloqueios para fechar revisão <span class="tm-tab-count red">${v.blocks.length}</span></h4>${v.blocks.length ? `<ul class="dx-vlist">${v.blocks.map((x) => li(x, 'bad')).join('')}</ul>` : `<p class="dx-vok">${ic('pi-check-circle')} Nenhum bloqueio.</p>`}</section>
        <section><h4 class="dx-vh warn">${ic('pi-exclamation-triangle')} Avisos <span class="tm-tab-count">${v.warns.length}</span></h4>${v.warns.length ? `<ul class="dx-vlist">${v.warns.map((x) => li(x, 'warn')).join('')}</ul>` : `<p class="dx-vok">Nenhum aviso.</p>`}</section>
        ${c.novo ? '' : `<section><h4 class="dx-vh">${ic('pi-trash')} Documentação de elementos removidos</h4>${ORPHANS.map((o) => `<div class="dx-orph"><div><b>${esc(o.name)}</b><small>${esc(o.type)} · ${esc(o.since)}</small></div>${c.canEdit ? `<div class="acts"><button class="tm-btn small" type="button" data-toast="Documentação copiada.">${ic('pi-copy')} Copiar</button><button class="tm-btn small danger" type="button" data-toast="Descartada. Apagada em definitivo ao fechar a revisão.">${ic('pi-trash')} Descartar</button></div>` : ''}</div>`).join('')}<p class="tm-hint">Apagada em definitivo só ao fechar a revisão.</p></section>`}
      </div>`;
  }

  function sidePanel(c) {
    const q = c.q; const v = validation(c);
    const tab = q.painel || (c.narrow ? 'elementos' : 'fluxo');
    let inner;
    if (q.sel && EL[q.sel]) inner = elementPanel(q.sel, c);
    else {
      const tabs = `<div class="dx-ptabs" role="tablist" aria-label="Painel do documento">
        <button role="tab" aria-selected="${tab === 'fluxo'}" ${go({ painel: 'fluxo' })}>${ic('pi-file-edit')} Fluxo</button>
        <button role="tab" aria-selected="${tab === 'elementos'}" ${go({ painel: 'elementos' })}>${ic('pi-list')} Elementos</button>
        <button role="tab" aria-selected="${tab === 'validacao'}" ${go({ painel: 'validacao' })}>${ic('pi-check-square')} Validação ${v.blocks.length ? `<span class="tm-tab-count red">${v.blocks.length}</span>` : v.warns.length ? `<span class="tm-tab-count">${v.warns.length}</span>` : ''}</button></div>`;
      inner = tabs + (tab === 'elementos' ? elementsPanel(c) : tab === 'validacao' ? validationPanel(c) : flowDocPanel(c));
    }
    return `<aside class="dg-inspector dx-side ${c.dock ? 'open' : ''}" aria-label="Painel de documentação" ${c.dock ? '' : 'hidden'}>${inner}</aside>`;
  }

  // ---------- paleta completa ----------
  function palette(c) {
    const q = c.q; const open = q.pal;
    const cats = G.PALETTE;
    const rail = `<div class="dg-pal" role="toolbar" aria-label="Paleta do diagrama" aria-orientation="vertical">
      ${cats.map((g) => `<button class="pal-cat" type="button" aria-pressed="${open === g.id}" aria-expanded="${open === g.id}" title="${esc(g.label)}" ${go({ pal: open === g.id ? null : g.id })}>${ic(g.icon)}<span>${esc({ tools: 'Ferramentas', part: 'Pools', act: 'Atividades', ev: 'Eventos', gw: 'Gateways', data: 'Dados' }[g.id])}</span></button>`).join('')}
      <span class="pal-sep"></span>
      <button class="pal-cat" type="button" aria-pressed="${open === 'busca'}" title="Buscar elemento" ${go({ pal: open === 'busca' ? null : 'busca' })}>${ic('pi-search')}<span>Buscar</span></button>
      <button class="pal-cat" type="button" aria-pressed="${open === 'limites'}" title="O que não está na paleta" ${go({ pal: open === 'limites' ? null : 'limites' })}>${ic('pi-info-circle')}<span>Limites</span></button></div>`;
    let fly = '';
    const item = (it) => `<button class="pal-item" type="button" draggable="true" data-toast="Arraste para o canvas (protótipo estático)." title="${esc(it.hint || it.label)}"><span class="g">${G.glyph(it.sp)}</span><span class="t"><b>${esc(it.label)}</b>${it.hint ? `<small>${esc(it.hint)}</small>` : ''}</span></button>`;
    const head = (title, extra = '') => `<div class="pal-head"><b>${title}</b>${extra}<button class="ins-close" type="button" aria-label="Fechar paleta" ${go({ pal: null })}>${ic('pi-times')}</button></div>`;
    if (open && open !== 'busca' && open !== 'limites') {
      const g = cats.find((x) => x.id === open);
      const n = g.groups.reduce((a, x) => a + x.items.length, 0);
      fly = `<div class="pal-fly" role="group" aria-label="${esc(g.label)}">${head(esc(g.label), `<span class="tm-muted pal-n">${n}</span>`)}<div class="pal-scroll">${g.groups.map((x) => `${x.title ? `<h5>${esc(x.title)}</h5>` : ''}<div class="pal-grid">${x.items.map(item).join('')}</div>`).join('')}${g.foot ? `<p class="pal-foot">${ic('pi-info-circle')} ${esc(g.foot)}</p>` : ''}</div></div>`;
    } else if (open === 'busca') {
      const term = (q.ps || '').toLowerCase(); const all = cats.flatMap((g) => g.groups.flatMap((x) => x.items.map((i) => ({ ...i, g: g.label })))); const res = term ? all.filter((i) => i.label.toLowerCase().includes(term)) : all.slice(0, 8);
      fly = `<div class="pal-fly" role="group" aria-label="Buscar elemento">${head('Buscar elemento')}<div class="pal-scroll"><div class="dg-search" style="width:100%;max-width:none">${ic('pi-search')}<input placeholder="Ex.: temporizador, gateway, raia" value="${esc(q.ps || '')}" aria-label="Buscar elemento" onchange="location.hash=hashFor(Object.assign({},window.__Q(),{ps:this.value||null}))"/></div><h5>${term ? `${res.length} resultado(s)` : 'Sugestões'}</h5><div class="pal-grid">${res.map(item).join('') || '<p class="tm-hint">Nada encontrado.</p>'}</div></div></div>`;
    } else if (open === 'limites') {
      fly = `<div class="pal-fly" role="group" aria-label="Limites da paleta">${head('O que não está na paleta')}<div class="pal-scroll"><p class="tm-hint" style="margin-top:0">Limite técnico do <b>bpmn-js 18.31.0</b>. Não prometemos estes itens:</p><ul class="pal-lim">${G.NOT_SUPPORTED.map((x) => `<li>${ic('pi-ban')} ${x}</li>`).join('')}</ul><p class="pal-foot">${ic('pi-info-circle')} Arquivos .bpmn que os tenham não são aceitos na importação (F4).</p></div></div>`;
    }
    return rail + fly;
  }

  // ---------- faixa de resumo ----------
  function strip(c) {
    const f = FD(c); const v = validation(c); const open = c.q.faixa !== '0';
    const facts = `<div class="dx-facts">
      <div class="dx-fact wide"><span>Objetivo</span><p>${f.objective ? esc(f.objective) : `<em class="miss">Falta preencher</em>`}</p></div>
      <div class="dx-fact wide"><span>Escopo</span><p>${f.scope ? esc(f.scope) : `<em class="miss">Falta preencher</em>`}</p></div>
      <div class="dx-fact"><span>Dono</span><p>${f.owner ? `${av(f.owner, 22)} ${esc(first(f.owner))}` : '<em class="miss">Falta definir</em>'}</p></div>
      <div class="dx-fact"><span>Código · mapeamento</span><p>${f.code ? `<code>${esc(f.code)}</code>` : '<em class="none">sem código</em>'} · ${f.as === 'as-is' ? 'Como é hoje' : f.as === 'to-be' ? 'Como deve ser' : '<em class="none">não definido</em>'}</p></div></div>`;
    return `<section class="tm-panel dx-strip ${open ? '' : 'closed'}" aria-label="Resumo da Documentação do fluxo">
      <div class="dx-strip-head">
        <div class="dx-strip-t">${ic('pi-file-edit')}<div><b>Documentação do fluxo</b><span>${c.novo ? 'Comece por aqui: o diagrama pode vir depois.' : 'Ficha do processo: objetivo, escopo, dono e detalhamento.'}</span></div></div>
        <div class="dx-strip-prog"><span class="dx-mini ${v.blocks.length ? 'bad' : 'good'}">${v.blocks.length ? `${ic('pi-exclamation-circle')} ${v.blocks.length} bloqueio${v.blocks.length > 1 ? 's' : ''}` : `${ic('pi-check-circle')} Pronto para revisão`}</span>${c.novo ? '' : `<span class="dx-mini">Atividades ${v.act[0]}/${v.act[1]}</span>`}</div>
        <div class="acts"><button class="tm-btn small primary" type="button" ${go({ dialog: 'ficha' })}>${ic('pi-id-card')} Ficha do processo</button><button class="tm-btn small icon" type="button" aria-expanded="${open}" aria-label="${open ? 'Recolher' : 'Expandir'} resumo" ${go({ faixa: open ? '0' : null })}>${ic(open ? 'pi-chevron-up' : 'pi-chevron-down')}</button></div></div>
      ${open ? facts : ''}</section>`;
  }

  // ---------- cabeçalho ----------
  function header(c) {
    const f = FD(c); const q = c.q; const R = c.R; const rev = c.novo ? null : { n: 4, at: '12/12/2026' };
    const pills = [];
    if (c.draftView) pills.push(c.novo ? pill('amber', '● Em elaboração') : pill('amber', '● Rascunho sobre Rev. 4'));
    if (rev) pills.push(c.draftView ? pill('green', 'Vigente: Rev. 4') : pill('green', '● Revisão vigente · Rev. 4'));
    if (c.pend && !c.novo) pills.push(pill('blue', 'Em revisão · Rev. 5', 'pi-send'));
    if (!c.draftView) pills.push(pill('neutral', 'Somente leitura', 'pi-lock'));
    let lock = '';
    if (R.design && c.draftView) {
      lock = c.lockOther
        ? pill('amber', 'Em edição por Carlos Lima', 'pi-lock')
        : `${pill('brand', 'Em edição por você', 'pi-lock')} <button class="tm-btn small editor-release" type="button" data-toast="Edição liberada. Outra pessoa passa a poder editar.">${ic('pi-lock-open')} Liberar edição</button><span class="editor-lock-note">Você está com a edição desde 10:32 · libera após 15 min sem atividade · <button class="tm-link-btn" type="button" ${go({ tab: 'historico' })}>histórico</button></span>`;
    }
    else if (R.seeAll && c.draftView) pills.push(pill('neutral', 'Rascunho: leitura', 'pi-eye'));
    const modeSwitch = R.seeAll && !c.novo ? `<div class="dg-modes" role="group" aria-label="O que ver"><button type="button" aria-pressed="${c.visao === 'vigente'}" ${go({ visao: 'vigente', modo: null, sel: null })}>${ic('pi-check-circle')} Vigente · Rev. 4</button><button type="button" aria-pressed="${c.visao === 'rascunho'}" ${go({ visao: 'rascunho', sel: null })}>${ic('pi-pencil')} Rascunho</button></div>` : '';
    const expMenu = q.menu === 'exportar' ? `<div class="p-menu" style="top:40px;right:0" role="menu"><a class="mi" role="menuitem" href="#" data-toast="Baixando .bpmn…">${ic('pi-file')}<span><b>Arquivo .bpmn</b><small>Abre em qualquer ferramenta BPMN.</small></span></a><a class="mi" role="menuitem" href="#" data-toast="Gerando SVG…">${ic('pi-image')}<span><b>Imagem SVG</b></span></a><a class="mi" role="menuitem" href="#" data-toast="Gerando PNG…">${ic('pi-image')}<span><b>Imagem PNG</b></span></a><a class="mi" role="menuitem" href="#" aria-disabled="true">${ic('pi-file-pdf')}<span><b>PDF (só texto)</b><small>Sem o diagrama. Chega na fatia F3.</small></span></a></div>` : '';
    const closeDisabled = c.pend || c.lockOther;
    const closeBtn = c.canEdit ? `<button class="tm-btn primary" type="button" ${closeDisabled ? 'aria-disabled="true"' : go({ dialog: 'fechar' })} aria-describedby="close-hint">${ic('pi-send')} Fechar revisão e pedir aprovação ${dflag('D5')}</button>` : '';
    const bar = c.canEdit ? `<div class="editor-bar-wrap"><div class="editor-bar">
        <div class="tm-btn-group" role="group" aria-label="Desfazer e refazer"><button class="tm-btn" type="button" aria-label="Desfazer">${ic('pi-undo')}<span class="bar-text">Desfazer</span></button><button class="tm-btn" type="button" aria-label="Refazer" disabled>${ic('pi-undo mirrored')}<span class="bar-text">Refazer</span></button></div>
        <div class="tm-btn-group" role="group" aria-label="Ações do rascunho"><button class="tm-btn" type="button" aria-label="Salvar rascunho" disabled>${ic('pi-save')}<span class="bar-text">Salvar rascunho</span></button><button class="tm-btn" type="button" aria-label="Validar" ${go({ painel: 'validacao', dock: '1', sel: null, tab: 'diagrama' })}>${ic('pi-check-square')}<span class="bar-text">Validar</span>${validation(c).blocks.length ? `<span class="tm-tab-count red">${validation(c).blocks.length}</span>` : ''}</button>
        <button class="tm-btn" type="button" aria-haspopup="menu" aria-expanded="${q.menu === 'exportar'}" aria-label="Exportar" ${go({ menu: q.menu === 'exportar' ? null : 'exportar' })}>${ic('pi-download')}<span class="bar-text">Exportar</span>${ic('pi-chevron-down')}</button></div>
        <span class="bar-fill"></span><span class="autosave" role="status"><span class="tm-pill green">${ic('pi-check')} Salvo automaticamente às 11:42</span></span>
        <button class="tm-btn ghost danger" type="button" data-toast="Rascunho descartado (protótipo).">${ic('pi-trash')}<span class="bar-text">Descartar rascunho</span></button></div>
        <p id="close-hint" class="test-hint">${c.pend ? `Há um pedido em análise (Rev. 5). Para pedir outra aprovação, retire-o ou aguarde a decisão.` : c.novo ? 'Faltam 3 campos do processo para poder fechar a Rev. 1.' : validation(c).blocks.length ? `Corrija ${validation(c).blocks.length} bloqueio(s) antes de pedir aprovação · <button class="tm-link-btn" ${go({ painel: 'validacao', dock: '1', sel: null, tab: 'diagrama' })}>ver bloqueios</button>` : 'Pronto para pedir aprovação.'}</p></div>` : '';
    const lockBanner = c.lockOther ? `<div class="tm-note warn dx-lock" role="status">${ic('pi-lock')}<span><b>Carlos Lima está editando este documento desde 09:10.</b> Você vê o rascunho em leitura. Só uma pessoa edita por vez; a edição libera após 15 min sem atividade.</span><span class="tm-actions"><button class="tm-btn small" type="button" data-toast="Você será avisado quando a edição for liberada.">${ic('pi-bell')} Avisar quando liberar</button>${R.admin ? `<button class="tm-btn small warn" type="button" data-toast="Edição assumida. Carlos Lima foi avisado.">${ic('pi-lock-open')} Assumir edição</button>` : ''}</span></div>` : '';
    const pendNote = c.pend && c.draftView && !c.novo ? `<div class="tm-note info" role="status">${ic('pi-send')}<span><b>A Rev. 5 aguarda decisão de ${first('rafael')} desde 17/12.</b> O rascunho continua editável: a revisão é um retrato fechado e não muda. ${dflag('D5')}</span></div>` : '';
    const vigNote = !c.draftView ? `<div class="tm-note" role="status">${ic('pi-check-circle')}<span><b>Revisão vigente · Rev. 4,</b> aprovada em 12/12/2026 por ${first('rafael')}. Revisões aprovadas não mudam; para alterar, cria-se um rascunho.</span>${R.design ? `<span class="tm-actions"><button class="tm-btn small" type="button" ${go({ visao: 'rascunho' })}>Ir ao rascunho</button></span>` : ''}</div>` : '';
    const areaTab = NM().tab;
    return `
      <div class="tm-crumbs"><a href="#" ${go({ _s: 'catalogo', aba: 'doc', area: null, dialog: null })}>Catálogo (${areaTab})</a><span class="sep">›</span><a href="#" ${go({ _s: 'catalogo', aba: 'doc', area: f.area })}>${esc(f.area)}</a><span class="sep">›</span><span>${esc(f.name)}</span></div>
      <div class="editor-top">
        <div class="editor-title"><button class="tm-btn icon" aria-label="Voltar ao catálogo" ${go({ _s: 'catalogo', aba: 'doc', dialog: null })}>${ic('pi-angle-left')}</button>
          <div class="editor-title-row"><h1>${esc(f.name)}</h1>${f.code ? `<code class="dx-code">${esc(f.code)}</code>` : ''}${pills.join(' ')}${lock}</div></div>
        <p class="tm-subtitle editor-subtitle">${esc(f.area)} · Dono: ${f.owner ? esc(first(f.owner)) : '<span class="tm-muted">não definido</span>'}${f.as ? ` · ${f.as === 'as-is' ? 'Como é hoje (as-is)' : 'Como deve ser (to-be)'}` : ''} · <span class="dx-nonexec">${ic('pi-info-circle')} Só desenho e documentação: não gera solicitações nem tarefas.</span></p>
        <div class="editor-head-actions" style="position:relative">${modeSwitch}<button class="tm-btn" type="button" ${go({ dialog: 'ficha' })}>${ic('pi-id-card')} Ficha do processo</button>${!c.canEdit ? `<button class="tm-btn" type="button" aria-haspopup="menu" ${go({ menu: q.menu === 'exportar' ? null : 'exportar' })}>${ic('pi-download')} Exportar ${ic('pi-chevron-down')}</button>` : ''}${closeBtn}${expMenu}</div>
        ${bar}
      </div>${lockBanner}${pendNote}${vigNote}`;
  }

  function tabbar(c) {
    const R = c.R; const t = c.tab; const tabBtn = (id, label, icon, extra = '') => `<button class="tm-tab ${t === id ? 'active' : ''}" type="button" role="tab" aria-selected="${t === id}" ${go({ tab: id, dialog: null, menu: null })}>${icon ? ic(icon) : ''}${label}${extra}</button>`;
    return `<div class="tm-tabbar" role="tablist" aria-label="Seções do documento">
      ${tabBtn('diagrama', 'Diagrama BPMN', '', c.editing ? '<span class="dirty-dot" role="img" aria-label="Rascunho com alterações recentes" title="Alterações recentes"></span>' : '')}
      ${R.history ? tabBtn('historico', 'Histórico', 'pi-history') : ''}
      ${tabBtn('revisoes', 'Revisões', 'pi-bookmark', c.pend ? '<span class="tm-tab-count blue">1</span>' : '')}${UI.dflag('D2')}
      ${tabBtn('acesso', 'Controle de acesso', 'pi-lock')}${UI.dflag('D4')}</div>`;
  }

  // ---------- aba Diagrama ----------
  function diagramTab(c) {
    const q = c.q; const sel = q.sel && EL[q.sel] ? q.sel : null; const empty = c.novo;
    const palOn = c.editing && !c.narrow;
    const modes = c.canEdit ? `<div class="dg-modes edit-only" role="group" aria-label="Modo do diagrama"><button type="button" aria-pressed="${!c.editing}" ${go({ modo: 'visualizar', pal: null })}>${ic('pi-eye')} Visualizar</button><button type="button" aria-pressed="${c.editing}" ${go({ modo: 'editar' })}>${ic('pi-pencil')} Editar</button></div>` : '';
    const caption = c.narrow
      ? 'Modo visualização (< 760 px): consulte o desenho acima e use a Lista de elementos abaixo para ler ou editar a documentação.'
      : c.editing ? 'Arraste elementos da paleta, ligue os caminhos e documente cada um à direita. O rascunho salva sozinho.'
      : c.draftView ? 'Clique num elemento para ver a documentação dele. Para desenhar, use o modo Editar (a partir de 760 px).'
      : 'Revisão aprovada: clique num elemento para ler a documentação dele.';
    return `
      ${strip(c)}
      <section class="tm-panel dg-root" data-tour="diagrama-area">
        <div class="tm-panel-head"><div><div class="tm-panel-title">Diagrama BPMN 2.0 · ${c.draftView ? (c.novo ? 'rascunho' : 'rascunho sobre Rev. 4') : 'Rev. 4 (vigente)'} ${c.draftView ? pill('amber', 'Rascunho') : pill('green', 'Vigente')}</div><div class="tm-panel-caption">${caption}</div></div><div class="tm-actions">${modes}</div></div>
        ${c.editing ? `<div class="dg-editbar edit-only" role="status">${ic('pi-pencil')}<span><strong>Editando o rascunho.</strong> As alterações salvam sozinhas e entram no Histórico. Nada vira revisão até você fechar uma.</span></div>` : ''}
        <div class="dg-toolbar">
          <div class="dg-search">${ic('pi-search')}<input placeholder="Buscar elemento no diagrama" aria-label="Buscar elemento no diagrama"/></div><span class="dg-sep"></span>
          <div class="dg-zoom" role="group" aria-label="Zoom"><button type="button" aria-label="Diminuir" data-zoom="out">${ic('pi-minus')}</button><span id="zoom-lbl">100%</span><button type="button" aria-label="Aumentar" data-zoom="in">${ic('pi-plus')}</button><button type="button" aria-label="Ajustar à tela" title="Ajustar à tela" data-zoom="fit">${ic('pi-arrows-alt')}</button></div>
          <button class="dg-toggle" type="button" aria-pressed="${q.mm !== '0'}" ${go({ mm: q.mm === '0' ? null : '0' })}>${ic('pi-map')}<span class="lbl">Minimapa</span></button>
          <button class="dg-toggle" type="button" aria-pressed="${q.ind !== '0'}" ${go({ ind: q.ind === '0' ? null : '0' })}>${ic('pi-flag')}<span class="lbl">Indicadores</span></button>
          <button class="dg-toggle toggle-dock" type="button" aria-pressed="${c.dock}" aria-label="Painel do documento" ${go({ dock: c.dock ? '0' : '1', sel: c.dock ? null : q.sel })}>${ic('pi-file-edit')}<span class="lbl">Painel do documento</span></button>
          <button class="dg-toggle" type="button" aria-pressed="${q.painel === 'elementos' && c.dock}" ${go({ painel: 'elementos', dock: '1', sel: null })}>${ic('pi-list')}<span class="lbl">Lista de elementos</span></button>
        </div>
        <div class="dg-frame ${c.dock ? 'dock-open' : ''}">
          <div class="dg-stage-wrap ${palOn ? 'has-pal' : ''}" data-zone="${q.zona === '1' ? '1' : '0'}">
            ${palOn ? palette(c) : ''}
            <div class="dg-canvas bpmn-canvas" tabindex="0" aria-label="Diagrama do processo" data-sel="${sel || ''}">
              ${empty ? `<div class="dx-canvas-empty"><div class="tm-empty-icon">${ic('pi-sitemap')}</div><strong>Canvas vazio</strong><span>Arraste elementos da paleta ou comece pela <b>Documentação do processo</b> ao lado.</span>${c.editing ? '' : ''}</div>` : diagramSVG({ c, sel, badges: q.ind !== '0', diff: q.diff === '1' })}
            </div>
            ${q.mm !== '0' && !empty ? minimap(c) : ''}
            ${watermark()}
          </div>
          ${sidePanel(c)}
        </div>
        <div class="tm-note dg-narrow-note" style="margin:0 14px 14px">${ic('pi-info-circle')}<span>Em telas estreitas o diagrama é só para consulta. A edição do desenho aparece a partir de 760 px. Use a <b>Lista de elementos</b> para navegar e ler a documentação.</span></div>
      </section>`;
  }

  window.DOCUI = { ctx, header, tabbar, diagramTab, validation, elStatus, FD, nl, field, pairList, linkList, specOf, flowDocPanel, diagramSVG, watermark, drawShape, sampleSVG };
})();
