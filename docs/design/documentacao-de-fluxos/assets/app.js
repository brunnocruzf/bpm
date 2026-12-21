/* =====================================================================
   app.js — Roteador, renderização reativa por hash e interações delegadas.
   ===================================================================== */
(function () {
  const { S, Q, parse, hashFor, shell, catalog, role, esc, ic } = UI;
  let zoom = 1;
  let lastBand = band();

  function band() {
    const w = window.innerWidth;
    return w < 760 ? 's' : w < 1100 ? 'm' : 'l';
  }

  function showToast(msg) {
    if (!msg) return;
    const wrap = document.getElementById('toast');
    if (!wrap) return;
    const el = document.createElement('div');
    el.className = 'p-toast-message';
    el.setAttribute('role', 'status');
    el.innerHTML = `${ic('pi-check-circle')}<span>${esc(msg)}</span>`;
    wrap.appendChild(el);
    setTimeout(() => el.remove(), 3400);
  }

  function render() {
    S.q = parse();
    const q = Q();
    if (q.toast) {
      const msg = q.toast;
      delete q.toast;
      history.replaceState(null, '', hashFor(q));
      setTimeout(() => showToast(msg), 30);
    }

    const root = document.getElementById('app');
    if (!root) return;

    if (q._s === 'paleta') root.innerHTML = DOC2.paletteSheet();
    else if (q._s === 'decisoes') root.innerHTML = DOC2.decisions();
    else if (q._s === 'papeis') root.innerHTML = DOC2.rolesPage();
    else if (q._s === 'documento') {
      const c = DOCUI.ctx();
      // Leitor comum não vê Histórico do rascunho
      if (!c.R.history && c.tab === 'historico') c.tab = 'diagrama';
      const body = c.tab === 'historico' ? DOC2.historyTab(c)
        : c.tab === 'revisoes' ? DOC2.revisionsTab(c)
        : c.tab === 'acesso' ? DOC2.accessTab(c)
        : DOCUI.diagramTab(c);
      const dlg = q.dialog === 'ficha' ? DOC2.fichaDialog(c)
        : q.dialog === 'fechar' ? DOC2.fecharDialog(c)
        : q.dialog === 'devolver' ? DOC2.devolverDialog(c)
        : q.dialog === 'arquivar' ? DOC2.arquivarDialog(c) : '';
      root.innerHTML = shell(DOCUI.header(c) + DOCUI.tabbar(c) + body + dlg);
      applyZoom();
      if (q.foco) {
        const fld = document.getElementById('fld-' + q.foco)?.querySelector('textarea,input,select');
        if (fld) fld.focus({ preventScroll: false });
      }
    } else {
      root.innerHTML = shell(catalog());
    }

    if (window.parent && window.parent !== window) {
      window.parent.postMessage({ type: 'docflow-hash', hash: location.hash || '#/catalogo?aba=doc' }, '*');
    }
  }

  function applyZoom() {
    const svg = document.querySelector('.dg-canvas .dx-svg');
    const lbl = document.getElementById('zoom-lbl');
    if (lbl) lbl.textContent = Math.round(zoom * 100) + '%';
    if (!svg) return;
    const W = Number(svg.dataset.w) + 40;
    const H = Number(svg.dataset.h) + 40;
    const vw = W / zoom;
    const vh = H / zoom;
    const ox = -20 + (W - vw) / 2;
    const oy = -20 + (H - vh) / 2;
    svg.setAttribute('viewBox', `${ox.toFixed(1)} ${oy.toFixed(1)} ${vw.toFixed(1)} ${vh.toFixed(1)}`);
  }

  function navigate(patch) {
    const next = Object.assign({}, parse(), patch);
    location.hash = hashFor(next);
  }

  // Dica dos marcadores D#: posicionada em coordenadas da janela, para nenhum contêiner com overflow cortá-la.
  function placeTip(flag) {
    const tip = flag.querySelector('.dtip');
    if (!tip || window.innerWidth < 760) return; // em telas estreitas a dica é uma folha fixa embaixo (docs.css)
    const r = flag.getBoundingClientRect();
    tip.style.top = (r.bottom + 6) + 'px';
    tip.style.left = '0px';
    const w = tip.offsetWidth;
    let left = Math.min(Math.max(8, r.left), window.innerWidth - w - 8);
    tip.style.left = left + 'px';
    if (r.bottom + 6 + tip.offsetHeight > window.innerHeight - 8) tip.style.top = Math.max(8, r.top - 6 - tip.offsetHeight) + 'px';
  }
  const flagOf = (ev) => ev.target.closest && ev.target.closest('[data-dflag]');
  document.addEventListener('mouseover', (ev) => { const f = flagOf(ev); if (f) placeTip(f); });
  document.addEventListener('focusin', (ev) => { const f = flagOf(ev); if (f) placeTip(f); });
  window.addEventListener('scroll', () => document.querySelectorAll('.dflag.open').forEach((x) => placeTip(x)), true);

  document.addEventListener('click', (ev) => {
    const flag = ev.target.closest('[data-dflag]');
    if (flag && !ev.target.closest('.dtip a')) {
      ev.preventDefault();
      ev.stopPropagation();
      const was = flag.classList.contains('open');
      document.querySelectorAll('.dflag.open').forEach((x) => x.classList.remove('open'));
      if (!was) { flag.classList.add('open'); placeTip(flag); }
      return;
    }
    document.querySelectorAll('.dflag.open').forEach((x) => x.classList.remove('open'));

    const toastBtn = ev.target.closest('[data-toast]');
    if (toastBtn) {
      ev.preventDefault();
      if (toastBtn.getAttribute('aria-disabled') === 'true' || toastBtn.disabled) return;
      showToast(toastBtn.dataset.toast);
      return;
    }

    const zBtn = ev.target.closest('[data-zoom]');
    if (zBtn) {
      ev.preventDefault();
      const dir = zBtn.dataset.zoom;
      zoom = dir === 'in' ? Math.min(1.8, +(zoom + 0.15).toFixed(2))
        : dir === 'out' ? Math.max(0.6, +(zoom - 0.15).toFixed(2)) : 1;
      applyZoom();
      return;
    }

    const goEl = ev.target.closest('[data-go]');
    if (goEl) {
      if (goEl.tagName !== 'INPUT') ev.preventDefault();
      if (goEl.getAttribute('aria-disabled') === 'true' || goEl.disabled) return;
      try { navigate(JSON.parse(goEl.dataset.go)); } catch (_) {}
      return;
    }

    const elNode = ev.target.closest('.dg-canvas [data-el]');
    if (elNode) {
      ev.preventDefault();
      navigate({ sel: elNode.dataset.el, dock: '1' });
    }
  });

  document.addEventListener('keydown', (ev) => {
    if (ev.key === 'Escape') {
      const openFlags = document.querySelectorAll('.dflag.open');
      if (openFlags.length) { openFlags.forEach((x) => x.classList.remove('open')); return; }
      const q = parse();
      if (q.dialog || q.menu || q.pal) {
        ev.preventDefault();
        navigate({ dialog: null, menu: null, pal: null });
      }
      return;
    }
    if (ev.key === 'Enter' || ev.key === ' ') {
      const elNode = ev.target.closest && ev.target.closest('.dg-canvas [data-el]');
      if (elNode) {
        ev.preventDefault();
        navigate({ sel: elNode.dataset.el, dock: '1' });
      }
    }
  });

  window.addEventListener('hashchange', render);
  window.addEventListener('resize', () => {
    const b = band();
    if (b !== lastBand) { lastBand = b; render(); }
  });

  if (!location.hash) history.replaceState(null, '', '#/catalogo?aba=doc');
  render();
})();
