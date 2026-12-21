/* =====================================================================
   ui.js — helpers, shell (topbar + sidebar), pontos em validação (D2/D4/D5/D7), diálogos e Catálogo.
   Estado inteiro na URL (#/tela?chave=valor) para que cada cena seja reproduzível e capturável.
   ===================================================================== */
(function () {
  const { PEOPLE, ROLES, AREAS, DOCS } = D;

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ic = (n, cls = '') => `<i class="pi ${n} ${cls}" aria-hidden="true"></i>`;
  const initials = (n) => n.split(' ').map((p) => p[0]).slice(0, 2).join('');
  const av = (key, size = 30) => { const p = PEOPLE[key]; return `<span class="ua ${p.tone}" style="width:${size}px;height:${size}px;font-size:${Math.round(size * 0.38)}px" title="${esc(p.name)}" aria-hidden="true">${initials(p.name)}</span>`; };
  const pill = (tone, txt, icon, extra = '') => `<span class="tm-pill ${tone} ${extra}">${icon ? ic(icon) + ' ' : ''}${txt}</span>`;
  const go = (patch) => `data-go='${esc(JSON.stringify(patch))}'`;
  const first = (n) => PEOPLE[n].name;

  // ---------- estado da URL ----------
  function parse() {
    const h = location.hash.replace(/^#\/?/, '');
    const [path, qs] = h.split('?');
    const q = Object.fromEntries(new URLSearchParams(qs || ''));
    q._s = path || 'catalogo';
    return q;
  }
  function hashFor(q) {
    const c = { ...q }; const s = c._s; delete c._s;
    Object.keys(c).forEach((k) => { if (c[k] === null || c[k] === undefined || c[k] === '') delete c[k]; });
    const qs = new URLSearchParams(c).toString();
    return '#/' + s + (qs ? '?' + qs : '');
  }
  const S = { q: parse() };
  const Q = () => S.q;
  const role = () => ROLES[Q().role] || ROLES.editor;
  const roleKey = () => (ROLES[Q().role] ? Q().role : 'editor');

  // ---------- nomes do tipo (D2) ----------
  const NAMES = {
    processo: { tab: 'Documentação de processo', short: 'Documentação', btn: 'Nova documentação', type: 'Documentação de processo', plural: 'documentos de processo' },
    curto: { tab: 'Documentação', short: 'Documentação', btn: 'Nova documentação', type: 'Documentação', plural: 'documentações' },
    mapa: { tab: 'Mapa de processo', short: 'Mapa', btn: 'Novo mapa de processo', type: 'Mapa de processo', plural: 'mapas de processo' },
  };
  const NM = () => NAMES[Q().nome] || NAMES.processo;

  // ---------- pontos em validação ----------
  const dflag = (id, label) => Q().flags === '0' ? '' : `<span class="dflag" role="button" tabindex="0" data-dflag="${id}" aria-label="${id}: ponto em validação — ${esc(D.DECISIONS[id].title)}">${ic('pi-flag-fill')}${id}${label ? ` <span class="dflag-l">${label}</span>` : ''}<span class="dtip" role="tooltip"><b>${id} · ${esc(D.DECISIONS[id].title)}</b><em>Aguarda validação do usuário</em><span>Proposta: ${esc(D.DECISIONS[id].rec)}</span><a href="#/decisoes#${id}">Ver alternativas</a></span></span>`;

  // ---------- casca (fiel ao AppShell.vue em http://localhost:8080/) ----------
  function shell(content) {
    const R = role(); const me = R.who; const q = Q();
    const side = (label, icon, active, patch, count) => `<a class="tm-side-item ${active ? 'active' : ''}" href="#" ${go(patch)}>${ic(icon)}${label}${count ? `<span class="tm-side-count">${count}</span>` : ''}</a>`;
    const area = (c) => `<a class="tm-side-item tm-side-sub ${q.area === c && q._s === 'catalogo' ? 'active' : ''}" href="#" ${go({ _s: 'catalogo', area: c, aba: q.aba || 'doc', dialog: null, menu: null })}>${ic('pi-folder')}<span class="ar-name">${c}</span></a>`;
    const areaActions = (R.admin || R.design) ? `<span class="ar-label-actions"><button type="button" class="tm-side-label-action" title="Gerenciar áreas" aria-label="Gerenciar áreas">${ic('pi-cog')}</button><button type="button" class="tm-side-label-action" title="Nova área" aria-label="Adicionar área">${ic('pi-plus-circle')}</button></span>` : '';
    return `
    <header class="tm-topbar">
      <div style="display:flex;align-items:center;gap:10px;min-width:0">
        <button class="tm-btn icon tm-menu-btn" aria-label="Abrir menu" ${go({ menu: q.menu === 'lado' ? null : 'lado' })}>${ic('pi-bars')}</button>
        <a href="#" class="tm-brand" ${go({ _s: 'catalogo', aba: 'publicados' })} aria-label="BPM TMSA — início"><img src="./assets/tmsa-logo.png" alt="TMSA" class="tm-brand-logo" /></a>
      </div>
      <form class="tm-search" role="search" onsubmit="return false">${ic('pi-search')}<input type="text" placeholder="Buscar solicitação por número (ex.: IRR-000001/26)..." aria-label="Buscar solicitação" /></form>
      <div class="tm-top-actions">
        <div class="o4-bellwrap"><button type="button" class="tm-btn icon o4-bell" aria-label="Notificações">${ic('pi-bell')}${R.review ? '<span class="o4-badge" aria-hidden="true">1</span>' : ''}</button></div>
        <div class="tm-user-name"><strong>${esc(first(me))}</strong>${esc(R.groups)}</div>
        <button class="tm-avatar" aria-label="Menu de ${esc(first(me))}">${initials(first(me))}</button>
      </div>
    </header>
    <div class="tm-layout">
      <aside class="tm-sidebar ${q.menu === 'lado' ? 'open' : ''}" aria-label="Menu principal">
        <nav><div class="tm-side-label">Espaço de trabalho</div>
          ${side('Catálogo de fluxos', 'pi-th-large', q._s === 'catalogo' || q._s === 'documento', { _s: 'catalogo', aba: 'publicados', area: null, menu: null })}
          ${side('Minhas tarefas', 'pi-inbox', false, {}, 1)}
          ${side('Acompanhar', 'pi-eye', false, {})}
        </nav>
        <nav><div class="tm-side-label">Áreas${areaActions}</div>
          <a class="tm-side-item tm-side-sub ${!q.area && q._s === 'catalogo' ? 'active' : ''}" href="#" ${go({ _s: 'catalogo', area: null, aba: q.aba || 'doc', menu: null })}>${ic('pi-folder')}Todas</a>
          ${AREAS.map(area).join('')}
        </nav>
        ${(R.audit || R.admin || R.design) ? `<nav><div class="tm-side-label">Análise</div>${side('Relatórios', 'pi-chart-bar', false, {})}${side('Auditoria', 'pi-shield', false, {})}</nav>` : ''}
        ${(R.admin || R.design) ? `<nav><div class="tm-side-label">Administração</div>${side('Usuários e grupos', 'pi-users', false, {})}${side('Integrações e entregas', 'pi-sitemap', false, {})}${side('Regras de decisão', 'pi-table', false, {})}</nav><nav aria-label="Configurações"><div class="tm-side-label">Configurações</div>${side('Configurações', 'pi-cog', false, {})}</nav>` : ''}
        <nav aria-label="Ajuda"><div class="tm-side-label">Ajuda</div>
          <button class="tm-side-item" type="button">${ic('pi-compass')}Tour guiado</button>
          <div class="tr-help-sub"><b>Continuar de onde parei</b><span>Parte 1 · passo 1 de 22</span><span class="tr-pbar" role="progressbar" aria-valuenow="5" aria-valuemin="0" aria-valuemax="100"><i style="width:5%"></i></span></div>
          ${side('Base de conhecimento', 'pi-book', false, {})}
        </nav>
        <div class="tm-side-footer">TMSA · Desenvolvimento local<br/><strong style="color:#627384;font-weight:650">${esc(ROLES[roleKey()].label)}</strong></div>
      </aside>
      <main class="tm-main"><div class="tm-page">${content}</div>
        <footer class="tm-footer"><img src="./assets/tmsa-logo.png" alt="" class="tm-footer-logo" /><p>Projeto desenvolvido pela equipe de Desenvolvimento da TMSA.</p><p class="tm-footer-copy">© 2026 TMSA. Todos os direitos reservados.</p></footer>
      </main>
    </div>`;
  }

  // ---------- diálogo ----------
  const dialog = (title, body, footer, cls = '') => `<div class="p-mask" role="presentation"><div class="p-dialog ${cls}" role="dialog" aria-modal="true" aria-label="${esc(title)}"><div class="p-dialog-header"><span class="p-dialog-title">${title}</span><button class="p-dialog-close" aria-label="Fechar" ${go({ dialog: null, menu: null })}>${ic('pi-times')}</button></div><div class="p-dialog-content">${body}</div>${footer ? `<div class="p-dialog-footer">${footer}</div>` : ''}</div></div>`;

  // ---------- Catálogo ----------
  function situation(d) { return d.archived ? 'arquivado' : d.rev ? 'vigente' : d.pending ? 'revisao' : 'elaboracao'; }
  function visibleDocs(R) {
    const q = Q();
    return DOCS.filter((d) => {
      if (d.archived && !(R.admin && q.arq === '1')) return false;
      if (!R.seeAll && !d.rev) return false;
      if (q.area && d.area !== q.area) return false;
      if (q.q && !(`${d.name} ${d.code} ${d.summary} ${PEOPLE[d.owner].name}`.toLowerCase().includes(q.q.toLowerCase()))) return false;
      return true;
    });
  }
  const bySit = {
    todos: () => true, vigentes: (d) => !!d.rev && !d.archived, elaboracao: (d) => !!d.draft && !d.pending && !d.archived, revisao: (d) => !!d.pending && !d.archived,
  };

  function docPills(d, R) {
    const out = [];
    if (d.archived) return pill('neutral', 'Arquivado', 'pi-inbox');
    if (d.rev) out.push(`<span class="tm-pill green">● Vigente</span><span>Rev. ${d.rev.n}</span><span aria-hidden="true">·</span><span>${esc(d.area)}</span>`);
    else if (d.pending) out.push(`<span class="tm-pill blue">● Em revisão</span><span aria-hidden="true">·</span><span>${esc(d.area)}</span>`);
    else if (d.draft) out.push(`<span class="tm-pill amber">● Em elaboração</span><span aria-hidden="true">·</span><span>${esc(d.area)}</span>`);
    if (R.seeAll) {
      if (d.rev && d.pending) out.push(`<span class="x-chip blue">${ic('pi-send')} Rev. ${d.pending.n} em revisão</span>`);
      if (d.returned) out.push(pill('red', `Devolvida · Rev. ${d.returned.n}`, 'pi-reply'));
      if (d.rev && d.draft && !d.pending && !d.returned) out.push(`<span class="x-chip">${ic('pi-pencil')} rascunho em edição</span>`);
    }
    return out.join(' ');
  }
  const revText = (d) => d.rev ? `Rev. ${d.rev.n} · aprovada em ${d.rev.at}` : 'Sem revisão vigente';
  const editPill = (d) => {
    if (!d.editing) return '';
    const rk = roleKey();
    const mine = d.editing.mine && (rk === 'editor' || rk === 'admin');
    const who = mine ? 'você' : first(d.editing.who);
    return `<span class="tm-pill editor-pill ${mine ? 'brand' : 'amber'}" title="Em edição por ${esc(who)}">${ic('pi-lock')}<span class="ell">Em edição por ${esc(who)}</span></span>${mine ? '<button class="tm-link-btn release" type="button" data-toast="Edição liberada. Outra pessoa já pode editar.">Liberar</button>' : ''}`;
  };
  function docActions(d, R) {
    const open = { _s: 'documento', doc: d.key, tab: 'diagrama', dialog: null, menu: null, sel: null };
    if (d.archived) return `<button class="tm-btn small" type="button" ${R.admin ? '' : 'disabled'} data-toast="Documento desarquivado.">${ic('pi-undo')} Desarquivar</button><a class="tm-btn small" href="#" ${go(open)}>Abrir</a>`;
    const waits = R.review && d.pending && d.pending.reviewer === R.who;
    const mine = d.editing && d.editing.mine && R.design;
    const editIcon = R.design && !mine ? `<a class="tm-btn small icon" href="#" aria-label="Editar documentação" title="Editar documentação" ${go({ ...open, visao: 'rascunho', modo: 'editar' })}>${ic('pi-pencil')}</a>` : '';
    const revsBtn = d.rev ? `<a class="tm-btn small" href="#" ${go({ ...open, tab: 'revisoes' })}>Revisões</a>` : '';
    const fichaBtn = `<a class="tm-btn small" href="#" ${go({ ...open, dialog: 'ficha' })}>Ficha</a>`;
    if (waits) return `<a class="tm-btn small primary" href="#" ${go({ ...open, tab: 'revisoes', estado: 'revisao' })}>${ic('pi-check-square')} Revisar</a><a class="tm-btn small" href="#" ${go(open)}>Abrir</a>${fichaBtn}`;
    if (mine) return `<a class="tm-btn small primary" href="#" ${go(open)}>${ic('pi-pencil')} Continuar editando</a>${fichaBtn}${revsBtn}`;
    return `<a class="tm-btn small primary" href="#" ${go(open)}>${ic('pi-book')} Abrir</a>${fichaBtn}${revsBtn}${editIcon}`;
  }
  const waitsChip = (d, R) => R.review && d.pending && d.pending.reviewer === R.who ? `<span class="tm-pill amber">${ic('pi-clock')} Aguarda sua decisão</span>` : '';

  function docCard(d, R) {
    const pin = !d.archived ? `<button class="flow-pin ${d.pinned ? 'pinned' : ''}" type="button" aria-pressed="${!!d.pinned}" aria-label="${d.pinned ? 'Desafixar' : 'Fixar'} ${esc(d.name)} no topo" data-toast="${d.pinned ? 'Desafixado do topo.' : 'Fixado no topo.'}">${G.pinIcon()}</button>` : '';
    return `<article class="fc ${d.archived ? 'archived' : 'has-pin'}" data-doc="${d.key}">
      ${pin}
      <div class="fc-top"><div class="tm-flow-icon">${G.flowIcon(d.icon)}</div><div class="flow-text">
        <div class="tm-flow-title">${esc(d.name)}</div>
        <div class="tm-flow-sub clamp">${d.code ? `<code>${esc(d.code)}</code> — ` : ''}${esc(d.summary)}</div></div></div>
      <div class="fc-meta">${docPills(d, R)}${waitsChip(d, R)}</div>
      <div class="fc-meta">${av(d.owner, 20)}<span>Dono: <b style="color:#2b3e50">${esc(first(d.owner))}</b></span><span aria-hidden="true">·</span><span>${revText(d)}</span></div>
      ${R.seeAll && d.editing ? `<div class="fc-meta">${editPill(d)}</div>` : ''}
      <div class="fc-meta">Atualizado em ${d.updated.replace(' ', ' às ')}</div>
      <div class="acts fc-acts">${docActions(d, R)}</div>
    </article>`;
  }

  function docTable(list, R) {
    return `<div class="tm-table-wrap dx-list-wrap"><table class="tm-table catalog-table">
      <thead><tr><th>Documento</th><th class="hide-md">Área</th><th>Situação</th><th class="hide-md">Revisão vigente</th><th class="hide-md">Dono</th><th>Atualizado</th><th>Ações</th></tr></thead>
      <tbody>${list.map((d) => `<tr class="${d.archived ? 'flow-archived' : ''}" data-doc="${d.key}">
        <td><div class="tm-flow-cell"><button class="flow-pin ${d.pinned ? 'pinned' : ''}" type="button" style="position:static;opacity:${d.pinned ? 1 : 0}" aria-label="Fixar" data-toast="Fixado no topo.">${G.pinIcon()}</button>
          <div class="tm-flow-icon">${G.flowIcon(d.icon)}</div><div class="flow-text"><div class="tm-flow-title ell">${esc(d.name)}</div><div class="tm-flow-sub ell">${d.code ? `<code>${esc(d.code)}</code> · ` : ''}${esc(d.summary)}</div></div></div></td>
        <td class="hide-md">${esc(d.area)}</td>
        <td><div class="stack">${docPills(d, R)}${waitsChip(d, R)}${R.seeAll && d.editing ? `<div class="line">${editPill(d)}</div>` : ''}</div></td>
        <td class="hide-md">${d.rev ? `<b>Rev. ${d.rev.n}</b><div class="tm-muted" style="font-size:11px">${d.rev.at}</div>` : '<span class="tm-muted">—</span>'}</td>
        <td class="hide-md"><div class="who">${av(d.owner, 26)}<div class="who-text"><b>${esc(first(d.owner))}</b></div></div></td>
        <td><div class="nowrap">${d.updated.split(' ')[0]}</div><div class="tm-muted" style="font-size:11px">${d.updated.split(' ')[1]}</div></td>
        <td><div class="acts" style="flex-wrap:nowrap">${docActions(d, R)}</div></td></tr>`).join('')}</tbody></table></div>`;
  }

  function catalog() {
    const q = Q(); const R = role(); const nm = NM();
    const aba = q.aba || 'doc';
    const view = q.vis || 'cartoes';
    const sit = R.seeAll ? (q.sit || 'todos') : 'todos';
    const base = q.vazio === 'sem-itens' ? [] : visibleDocs(R);
    const counts = { todos: base.length, vigentes: base.filter(bySit.vigentes).length, elaboracao: base.filter(bySit.elaboracao).length, revisao: base.filter(bySit.revisao).length };
    const list = base.filter(bySit[sit] || bySit.todos);
    const tabsCount = q.vazio === 'sem-itens' ? 0 : visibleDocs(R).length;
    const filtered = !!(q.area || q.q || sit !== 'todos');
    const pinnedFirst = [...list].sort((a, b) => (b.pinned ? 1 : 0) - (a.pinned ? 1 : 0));

    const tabs = `<div class="x-tabs" role="tablist" aria-label="Tipo e estado dos fluxos">
      <button class="x-tab" role="tab" aria-selected="${aba === 'publicados'}" ${go({ aba: 'publicados' })}>Publicados <span class="x-count pub">7</span></button>
      ${R.design ? `<button class="x-tab drafts" role="tab" aria-selected="${aba === 'construcao'}" ${go({ aba: 'construcao' })}>Em construção <span class="x-count draft">23</span></button>` : ''}
      <button class="x-tab docs" role="tab" aria-selected="${aba === 'doc'}" ${go({ aba: 'doc' })}>${nm.tab} <span class="x-count doc">${tabsCount}</span></button>
      ${dflag('D7')}${dflag('D2')}
      <span class="x-tabs-hint">${aba === 'doc' ? 'Desenho e documentação oficial do processo. Não recebe solicitações.' : aba === 'publicados' ? 'O que já pode receber solicitações.' : 'Ainda não aceitam solicitações.'}</span></div>`;

    const newMenu = q.menu === 'novo' ? `<div class="p-menu" style="top:40px;right:0" role="menu">
      <a class="mi" role="menuitem" href="#" ${go({ dialog: 'nova', tipo: 'exec', menu: null })}>${ic('pi-sitemap')}<span><b>Fluxo executável</b><small>Etapas, formulários, solicitações e implantação.</small></span></a>
      <a class="mi" role="menuitem" href="#" ${go({ dialog: 'nova', tipo: 'doc', menu: null })}>${ic('pi-file-edit')}<span><b>${nm.type}</b><small>Só desenho e documentação do processo. ${dflag('D2')}</small></span></a>
      <hr/><a class="mi" role="menuitem" href="#" aria-disabled="true">${ic('pi-upload')}<span><b>Importar pacote (.bpmpkg)</b><small>Só para fluxo executável.</small></span></a></div>` : '';
    const actions = R.design ? `<div class="tm-actions" style="position:relative"><div class="new-flow-split"><button class="sb-main" type="button" ${go({ dialog: 'nova', tipo: aba === 'doc' ? 'doc' : 'exec', menu: null })}>${ic('pi-plus')} ${aba === 'doc' ? nm.btn : 'Novo fluxo'}</button><button class="sb-drop" type="button" aria-label="Mais opções para novo fluxo" aria-haspopup="menu" aria-expanded="${q.menu === 'novo'}" ${go({ menu: q.menu === 'novo' ? null : 'novo' })}>${ic('pi-chevron-down')}</button></div>${newMenu}</div>` : '';

    const chips = R.seeAll && aba === 'doc' ? `<div class="dx-chips-row" role="group" aria-label="Situação do documento">
      ${[['todos', 'Todos'], ['vigentes', 'Vigentes'], ['elaboracao', 'Em elaboração'], ['revisao', 'Em revisão']].map(([k, l]) => `<button class="dx-chipf" type="button" aria-pressed="${sit === k}" ${go({ sit: k })}>${l}<span>${counts[k]}</span></button>`).join('')}
      <span class="dx-chip-hint">${ic('pi-info-circle')} Um documento vigente com revisão em andamento aparece em <b>Vigentes</b> e em <b>Em revisão</b>.</span></div>` : '';

    const toolbar = `<div class="tm-toolbar dx-toolbar">
      <div class="tm-toolbar-left">
        <select class="tm-select" aria-label="Filtrar por área" onchange="location.hash=hashFor(Object.assign({},window.__Q(),{area:this.value==='Todas'?null:this.value}))"><option>Todas</option>${AREAS.map((a) => `<option ${q.area === a ? 'selected' : ''}>${a}</option>`).join('')}<option ${q.area === 'Outros' ? 'selected' : ''}>Outros</option></select>
        <span class="tm-muted" style="font-size:12px">${list.length} ${aba === 'doc' ? 'documento(s)' : 'fluxo(s)'}</span>
        ${R.admin ? `<label class="show-archived"><input type="checkbox" ${q.arq === '1' ? 'checked' : ''} ${go({ arq: q.arq === '1' ? null : '1' })}/> Mostrar arquivados</label>` : ''}
      </div>
      <div class="tm-toolbar-left"><input class="tm-input" placeholder="Buscar processo..." aria-label="Buscar processo" value="${esc(q.q || '')}" onchange="location.hash=hashFor(Object.assign({},window.__Q(),{q:this.value||null}))"/>
        <div class="x-view" role="group" aria-label="Visualização"><button class="x-view-btn" type="button" aria-label="Ver em cartões" title="Ver em cartões" aria-pressed="${view === 'cartoes'}" ${go({ vis: 'cartoes' })}>${ic('pi-th-large')}</button><button class="x-view-btn" type="button" aria-label="Ver em lista" title="Ver em lista" aria-pressed="${view === 'lista'}" ${go({ vis: 'lista' })}>${ic('pi-list')}</button></div></div>
      ${chips}</div>`;

    let body;
    if (aba !== 'doc') body = `<div class="tm-empty cards-empty">${`<div class="tm-empty-icon">${ic('pi-th-large')}</div><strong>${aba === 'publicados' ? 'Aba Publicados' : 'Aba Em construção'} (inalterada)</strong>Esta aba continua como está hoje. O protótipo só desenha a nova aba <b>${nm.tab}</b>.<div class="tm-actions"><button class="tm-btn" ${go({ aba: 'doc' })}>Ver ${nm.tab}</button></div>`}</div>`;
    else if (!list.length) body = !filtered
      ? `<div class="tm-empty cards-empty"><div class="tm-empty-icon">${ic('pi-file-edit')}</div><strong>Nenhuma documentação de processo ainda</strong>${R.design ? 'Registre o desenho oficial de um processo, com dono, revisão e aprovação.' : 'Quando houver documentos vigentes, eles aparecem aqui.'}${R.design ? `<div class="tm-actions"><button class="tm-btn primary" ${go({ dialog: 'nova', tipo: 'doc' })}>${ic('pi-plus')} ${nm.btn}</button></div>` : ''}</div>`
      : `<div class="tm-empty cards-empty"><div class="tm-empty-icon">${ic('pi-search')}</div><strong>Nenhum documento encontrado</strong>Ajuste a busca ou os filtros para ver mais resultados.<div class="tm-actions"><button class="tm-btn" ${go({ area: null, sit: null, q: null })}>${ic('pi-filter-slash')} Limpar filtros</button></div></div>`;
    else if (view === 'lista') body = docTable(pinnedFirst, R) + `<div class="cards3 dx-list-fallback">${pinnedFirst.map((d) => docCard(d, R)).join('')}</div>`;
    else body = `<div class="cards3">${pinnedFirst.some((d) => d.pinned) ? `<h2 class="cards-group">${G.pinIcon()} Fixados por você</h2>` : ''}${pinnedFirst.map((d, i) => (i && !d.pinned && pinnedFirst[i - 1].pinned ? `<h2 class="cards-group">${ic('pi-list')} Todos os documentos</h2>` : '') + docCard(d, R)).join('')}</div>`;

    const readerNote = !R.seeAll && aba === 'doc' ? `<div class="tm-note info">${ic('pi-eye')}<span><b>Você vê a revisão vigente de cada documento.</b> Rascunhos e revisões em análise aparecem só para quem edita, revisa ou audita ${dflag('D4')}</span></div>` : '';
    const how = aba === 'doc' ? `<div class="tm-note">${ic('pi-info-circle')}<span><strong>Como funciona:</strong> ${nm.type} é o desenho e a descrição oficial de um processo de trabalho: objetivo, dono, diagrama e detalhamento de cada elemento. Ela <b>não gera solicitações, tarefas nem implantação</b>. Use <b>Abrir</b> para ler a revisão vigente.</span></div>` : '';

    const otherNote = q.area === 'Outros' ? `<p class="tm-note area-other" role="note">${ic('pi-info-circle')}<span><b>Outros</b> reúne fluxos e documentos sem área. Ele não aparece no menu, mas os itens continuam em Todas e dá para escolher uma área no editor.</span></p>` : '';
    const dlg = q.dialog === 'nova' ? newDocDialog() : '';
    return `
      <div class="tm-crumbs"><span>Início</span><span class="sep">›</span><strong style="color:#36495c">Catálogo de fluxos</strong>${q.area ? `<span class="sep">›</span><span>${esc(q.area)}</span>` : ''}</div>
      <div class="tm-heading"><div><h1>Processos de negócio</h1><p class="tm-subtitle">Encontre um fluxo para iniciar uma solicitação ou consulte a documentação oficial dos processos de trabalho.</p></div>${actions}</div>
      ${otherNote}${tabs}
      <div id="catalog-panel" role="tabpanel">${toolbar.replace('tm-toolbar dx-toolbar', 'tm-toolbar dx-toolbar' + (view === 'cartoes' || aba !== 'doc' ? ' solo-cards' : ''))}${readerNote}${body}</div>
      ${how}${dlg}`;
  }

  // ---------- Diálogo: Nova documentação ----------
  const ICONS = ['file-text', 'workflow', 'shopping-cart', 'clipboard-check', 'wallet', 'calculator', 'user-plus', 'briefcase', 'key-round', 'calendar', 'truck', 'send'];
  function newDocDialog() {
    const q = Q(); const nm = NM(); const R = role();
    const tipo = q.tipo === 'exec' ? 'exec' : 'doc';
    const area = q.area || 'Compras';
    const typeCards = `<div class="dx-types" role="radiogroup" aria-label="Tipo de fluxo">
      <button type="button" class="dx-type" role="radio" aria-checked="${tipo === 'exec'}" ${go({ tipo: 'exec' })}>${ic('pi-sitemap')}<span><b>Fluxo executável</b><small>Etapas, formulários e solicitações.</small></span></button>
      <button type="button" class="dx-type" role="radio" aria-checked="${tipo === 'doc'}" ${go({ tipo: 'doc' })}>${ic('pi-file-edit')}<span><b>${nm.type}</b><small>Só desenho e documentação. ${dflag('D2')}</small></span></button></div>`;
    const curIco = tipo === 'doc' ? 'file-text' : 'workflow';
    const icons = `<div class="tm-field"><label>Ícone</label><div class="if-row"><div class="if-tile">${G.flowIcon(curIco, 22)}</div><div class="if-name"><b>${tipo === 'doc' ? 'Documento' : 'Padrão'}</b><span>Aparece no catálogo ao lado do nome.</span></div></div><div class="dx-icons" role="radiogroup" aria-label="Ícone">${ICONS.map((i, n) => `<button type="button" role="radio" aria-checked="${n === (tipo === 'doc' ? 0 : 1)}" aria-label="${i}" class="dx-ico">${G.flowIcon(i, 18)}</button>`).join('')}</div></div>`;
    const catSel = `<div class="tm-field"><label for="nf-cat">Área ${tipo === 'doc' ? '<span class="tm-req">*</span>' : '/ categoria'}</label><select id="nf-cat">${AREAS.map((a) => `<option ${a === area ? 'selected' : ''}>${a}</option>`).join('')}<option>Outros</option></select>${q.area && tipo === 'doc' ? `<div class="tm-hint">Já escolhida porque você veio filtrando por <b>${esc(q.area)}</b>.</div>` : ''}<div class="tm-hint">${tipo === 'doc' ? 'A área organiza e filtra; <b>não concede nem restringe acesso</b>.' : '<b>Outros</b> reúne fluxos sem área.'}</div></div>`;
    const keyF = `<div class="tm-field"><label for="nf-key">Chave técnica</label><input id="nf-key" value="${tipo === 'doc' ? 'controle_estoque_minimo' : 'controle_estoque_minimo'}"/><div class="tm-hint">${tipo === 'doc' ? 'Identificador na URL do documento. Sugerida a partir do nome; editável agora, não muda depois.' : 'Identificador do processo no BPMN. Sugerida a partir do nome; não muda depois de publicada.'}</div></div>`;
    const docFields = `
      <div class="tm-field"><label for="nf-name">Nome do documento <span class="tm-req">*</span></label><input id="nf-name" maxlength="90" value="Controle de estoque mínimo" placeholder="Ex.: Solicitação de compra de materiais"/><div class="tm-hint counter"><span></span><span>27 / 90</span></div></div>
      ${icons}${catSel}
      <div class="tm-field"><label for="nf-owner">Dono do processo ${dflag('D4')}</label><select id="nf-owner"><option>${first('marina')} (você)</option><option>${first('carlos')}</option><option>${first('rafael')}</option><option value="">Definir depois</option></select><div class="tm-hint">Opcional agora; <b>obrigatório para fechar a primeira revisão</b>.</div></div>
      <div class="tm-field"><label for="nf-desc">Resumo curto</label><textarea id="nf-desc" maxlength="240" placeholder="Para que serve este processo? Aparece no cartão do catálogo. (opcional)"></textarea><div class="tm-hint counter"><span>Descreva o processo, não pessoas.</span><span>0 / 240</span></div></div>
      ${keyF}
      <div class="tm-note info" style="margin-top:4px">${ic('pi-info-circle')}<span>Este item é <b>apenas para desenho e documentação</b> do processo. Ele não gera solicitações, tarefas ou implantação no engine.</span></div>`;
    const execFields = `
      <div class="tm-field"><label for="nf-name">Nome do fluxo <span class="tm-req">*</span></label><input id="nf-name" maxlength="90" value="" placeholder="Ex.: Solicitação de compra"/></div>
      ${icons}${catSel}
      <div class="tm-field"><label for="nf-desc">Descrição</label><textarea id="nf-desc" maxlength="240" placeholder="Para que serve este processo? (opcional)"></textarea></div>
      ${keyF}
      <div class="tm-field nf-agent"><label class="nf-agent-check"><input type="checkbox"/> <span><b>Montar o fluxo com o agente de IA</b></span></label><div class="tm-hint">Descreva o processo em texto e revise uma proposta de etapas, rotas e formulários.</div></div>
      <div class="tm-note" style="margin-top:4px">${ic('pi-check')}<span>Ao criar, o rascunho já terá <b>Etapa 1</b> + <b>Formulário da Etapa 1</b> vinculados e um caminho inicial Início → Etapa 1 → Fim.</span></div>`;
    const hide = tipo === 'doc' ? `<div class="dx-removed">${ic('pi-eye-slash')} Neste tipo não aparecem: agente de IA, “Etapa 1 + Formulário”, publicar, testar rascunho nem iniciar solicitação.</div>` : '';
    const body = `<p class="tm-muted" style="margin:0 0 14px;font-size:12px">Escolha o tipo e defina o básico. O resto você preenche no editor.</p>${typeCards}<form onsubmit="return false">${tipo === 'doc' ? docFields : execFields}</form>${hide}`;
    const foot = `<button class="tm-btn" ${go({ dialog: null })}>Cancelar</button><button class="tm-btn primary" ${tipo === 'doc' ? go({ _s: 'documento', doc: 'novo', estado: 'novo', tab: 'diagrama', dialog: null, role: 'editor', sel: null, toast: 'Documento criado. Complete a Documentação do processo para poder fechar a primeira revisão.' }) : 'data-toast="Fluxo criado (protótipo: abre o editor executável existente)."'}>${ic('pi-plus')} ${tipo === 'doc' ? 'Criar documentação' : 'Criar fluxo'}</button>`;
    return dialog(tipo === 'doc' ? `Novo documento de processo` : 'Criar novo fluxo BPMN', body, foot, 'p-dialog-new');
  }

  window.UI = { esc, ic, av, pill, go, dflag, first, initials, S, Q, role, roleKey, parse, hashFor, shell, dialog, catalog, NM, NAMES, ICONS };
  window.__Q = Q;
  window.hashFor = hashFor;
})();
