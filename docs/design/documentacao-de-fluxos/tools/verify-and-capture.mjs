import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import net from 'node:net';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(__dirname, '..');
const OUT = path.join(ROOT, 'screenshots');
fs.mkdirSync(OUT, { recursive: true });

const MIME = {
  '.html': 'text/html; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.js': 'application/javascript; charset=utf-8',
  '.woff2': 'font/woff2',
  '.woff': 'font/woff',
  '.ttf': 'font/ttf',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.ico': 'image/x-icon',
};

const SCENES = [
  // 1440 px
  { file: '01-catalogo-doc-1440.png', w: 1440, h: 920, hash: '#/catalogo?aba=doc&role=editor' },
  { file: '02-catalogo-lista-leitor-1440.png', w: 1440, h: 900, hash: '#/catalogo?aba=doc&vis=lista&role=leitor' },
  { file: '03-dialogo-nova-doc-1440.png', w: 1440, h: 940, hash: '#/catalogo?aba=doc&dialog=nova&tipo=doc&role=editor', hasDialog: true },
  { file: '04-doc-diagrama-foco-1440.png', w: 1440, h: 980, hash: '#/documento?tab=diagrama&role=editor', checkWm: true, isDoc: true },
  { file: '05-doc-paleta-atividades-1440.png', w: 1440, h: 980, hash: '#/documento?tab=diagrama&pal=act&zona=1&role=editor', checkWm: true, isDoc: true },
  { file: '06-doc-elemento-atividade-1440.png', w: 1440, h: 980, hash: '#/documento?tab=diagrama&sel=t5&role=editor', checkWm: true, isDoc: true },
  { file: '07-doc-elemento-gateway-1440.png', w: 1440, h: 980, hash: '#/documento?tab=diagrama&sel=gw&role=editor', checkWm: true, isDoc: true },
  { file: '08-doc-novo-vazio-1440.png', w: 1440, h: 960, hash: '#/documento?tab=diagrama&estado=novo&role=editor', checkWm: true, isDoc: true },
  { file: '09-doc-historico-1440.png', w: 1440, h: 940, hash: '#/documento?tab=historico&role=editor', isDoc: true },
  { file: '10-doc-revisoes-revisor-1440.png', w: 1440, h: 960, hash: '#/documento?tab=revisoes&estado=revisao&role=revisor', isDoc: true },
  { file: '11-doc-comparacao-1440.png', w: 1440, h: 1020, hash: '#/documento?tab=revisoes&comparar=r5&role=revisor', isDoc: true },
  { file: '12-doc-acesso-1440.png', w: 1440, h: 980, hash: '#/documento?tab=acesso&fase=f3&role=admin', isDoc: true },
  { file: '13-doc-ficha-1440.png', w: 1440, h: 960, hash: '#/documento?tab=diagrama&dialog=ficha&role=leitor', hasDialog: true, isDoc: true },
  { file: '14-decisoes-1440.png', w: 1440, h: 1040, hash: '#/decisoes' },
  // 820 px
  { file: '15-catalogo-doc-820.png', w: 820, h: 1024, hash: '#/catalogo?aba=doc&role=editor' },
  { file: '16-doc-diagrama-820.png', w: 820, h: 1060, hash: '#/documento?tab=diagrama&sel=t5&pal=ev&zona=1&role=editor', checkWm: true, isDoc: true },
  { file: '17-doc-revisoes-820.png', w: 820, h: 1024, hash: '#/documento?tab=revisoes&estado=revisao&role=revisor', isDoc: true },
  // 390 px
  { file: '18-catalogo-doc-390.png', w: 390, h: 880, hash: '#/catalogo?aba=doc&role=editor' },
  { file: '19-doc-diagrama-lista-390.png', w: 390, h: 980, hash: '#/documento?tab=diagrama&zona=1&role=editor', checkWm: true, isDoc: true, checkMobileList: true },
  { file: '20-doc-elemento-390.png', w: 390, h: 980, hash: '#/documento?tab=diagrama&sel=t5&zona=1&role=editor', checkWm: true, isDoc: true, checkMobileElem: true },
];

function freePort() {
  return new Promise((resolve, reject) => {
    const srv = net.createServer();
    srv.listen(0, '127.0.0.1', () => {
      const { port } = srv.address();
      srv.close(() => resolve(port));
    });
    srv.on('error', reject);
  });
}

function startServer() {
  return new Promise((resolve) => {
    const server = http.createServer((req, res) => {
      const clean = decodeURIComponent((req.url || '/').split('?')[0]);
      const rel = clean === '/' ? '/index.html' : clean;
      const fp = path.join(ROOT, rel);
      if (!fp.startsWith(ROOT) || !fs.existsSync(fp) || fs.statSync(fp).isDirectory()) {
        res.writeHead(404); res.end('Not found'); return;
      }
      res.writeHead(200, { 'Content-Type': MIME[path.extname(fp).toLowerCase()] || 'application/octet-stream' });
      fs.createReadStream(fp).pipe(res);
    });
    server.listen(0, '127.0.0.1', () => resolve({ server, port: server.address().port }));
  });
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function waitForJson(url, tries = 40) {
  for (let i = 0; i < tries; i++) {
    try {
      const r = await fetch(url);
      if (r.ok) return await r.json();
    } catch (_) {}
    await sleep(150);
  }
  throw new Error('CDP timeout: ' + url);
}

class CDP {
  constructor(wsUrl) {
    this.ws = new WebSocket(wsUrl);
    this.id = 0;
    this.pending = new Map();
    this.events = [];
    this.ready = new Promise((resolve, reject) => {
      this.ws.addEventListener('open', resolve);
      this.ws.addEventListener('error', reject);
    });
    this.ws.addEventListener('message', (ev) => {
      const msg = JSON.parse(String(ev.data));
      if (msg.id && this.pending.has(msg.id)) {
        const { resolve, reject } = this.pending.get(msg.id);
        this.pending.delete(msg.id);
        if (msg.error) reject(new Error(msg.error.message));
        else resolve(msg.result);
      } else if (msg.method) {
        this.events.push(msg);
      }
    });
  }
  async send(method, params = {}) {
    await this.ready;
    const id = ++this.id;
    return new Promise((resolve, reject) => {
      this.pending.set(id, { resolve, reject });
      this.ws.send(JSON.stringify({ id, method, params }));
    });
  }
  close() { try { this.ws.close(); } catch (_) {} }
}

function findBrowser() {
  const candidates = [
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
  ];
  const found = candidates.find((p) => fs.existsSync(p));
  if (!found) throw new Error('Nenhum navegador Chromium (Edge/Chrome) encontrado.');
  return found;
}

async function main() {
  const { server, port } = await startServer();
  const cdpPort = await freePort();
  const profileDir = fs.mkdtempSync(path.join(os.tmpdir(), 'docflow-cdp-'));
  const browserBin = findBrowser();

  const proc = spawn(browserBin, [
    '--headless=new',
    '--disable-gpu',
    '--no-first-run',
    '--no-default-browser-check',
    '--disable-extensions',
    `--remote-debugging-port=${cdpPort}`,
    `--user-data-dir=${profileDir}`,
    'about:blank',
  ], { stdio: 'ignore' });

  const failures = [];
  let cdp;
  try {
    const targets = await waitForJson(`http://127.0.0.1:${cdpPort}/json/list`);
    const page = targets.find((t) => t.type === 'page');
    if (!page) throw new Error('Nenhum target page encontrado no CDP.');
    cdp = new CDP(page.webSocketDebuggerUrl);
    await cdp.send('Page.enable');
    await cdp.send('Runtime.enable');
    await cdp.send('Log.enable');

    for (let i = 0; i < SCENES.length; i++) {
      const sc = SCENES[i];
      cdp.events.length = 0;
      await cdp.send('Emulation.setDeviceMetricsOverride', {
        width: sc.w, height: sc.h, deviceScaleFactor: 1, mobile: sc.w < 760,
      });

      const url = `http://127.0.0.1:${port}/app.html?run=${i}${sc.hash}`;
      await cdp.send('Page.navigate', { url });
      await sleep(220);

      const check = await cdp.send('Runtime.evaluate', {
        awaitPromise: true,
        returnByValue: true,
        expression: `(async () => {
          await document.fonts.ready;
          await new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)));
          const issues = [];
          const sw = document.documentElement.scrollWidth;
          const iw = window.innerWidth;
          if (sw > iw + 1) issues.push('horizontal-overflow:' + sw + '>' + iw);

          if (${!!sc.checkWm}) {
            const wm = document.querySelector('.bjs-powered-by');
            const stage = document.querySelector('.dg-stage-wrap');
            if (!wm || !stage) {
              issues.push('watermark-missing');
            } else {
              wm.scrollIntoView({ block: 'center', inline: 'nearest' });
              await new Promise((r) => requestAnimationFrame(r));
              const r = wm.getBoundingClientRect();
              const sr = stage.getBoundingClientRect();
              // logotipo real do bpmn-js (mesmo do editor): 53 × 21 px
              if (r.width < 50 || r.height < 20) issues.push('watermark-too-small:' + r.width + 'x' + r.height);
              if (r.left < sr.left || r.right > sr.right + 1 || r.top < sr.top || r.bottom > sr.bottom + 1) {
                issues.push('watermark-outside-stage');
              }
              const cx = r.left + r.width / 2;
              const cy = r.top + r.height / 2;
              const hit = document.elementFromPoint(cx, cy);
              if (!hit || !wm.contains(hit)) {
                issues.push('watermark-covered-by:' + (hit ? hit.tagName + '.' + hit.className : 'null'));
              }
              window.scrollTo(0, 0);
              await new Promise((r) => requestAnimationFrame(r));
            }
          }

          if (${!!sc.checkMobileList}) {
            if (document.querySelectorAll('.dg-pal').length > 0) issues.push('mobile-palette-visible');
            const tree = document.querySelector('.dx-etree');
            if (!tree || tree.getBoundingClientRect().height < 40) issues.push('mobile-element-tree-missing');
            const note = document.querySelector('.dg-narrow-note');
            if (!note || getComputedStyle(note).display === 'none') issues.push('mobile-narrow-note-hidden');
          }

          if (${!!sc.checkMobileElem}) {
            if (document.querySelectorAll('.dg-pal').length > 0) issues.push('mobile-palette-visible');
            const back = document.querySelector('.dx-back');
            if (!back) issues.push('mobile-element-sheet-missing');
          }

          if (${!!sc.isDoc}) {
            const btnLabels = [...document.querySelectorAll('.tm-main button, .tm-main a')].map((b) => b.textContent.trim());
            const badBtns = ['Publicar', 'Testar rascunho', 'Iniciar', 'Acompanhar', 'Respostas'];
            for (const bad of badBtns) {
              if (btnLabels.some((t) => t === bad || t.startsWith(bad + ' '))) issues.push('forbidden-btn:' + bad);
            }
            const mainTxt = document.querySelector('.tm-main')?.innerText || '';
            if (/lockVersion/i.test(mainTxt)) issues.push('forbidden-text:lockVersion');
          }

          return { sw, iw, sh: Math.max(document.documentElement.scrollHeight, sc_h()), title: document.querySelector('h1,h2')?.textContent?.trim() || '', issues };
          function sc_h() { return document.body ? document.body.scrollHeight : 900; }
        })()`,
      });

      const errs = cdp.events.filter((e) =>
        e.method === 'Runtime.exceptionThrown' ||
        (e.method === 'Runtime.consoleAPICalled' && e.params?.type === 'error') ||
        (e.method === 'Log.entryAdded' && e.params?.entry?.level === 'error')
      );

      const val = check.result?.value || { issues: ['eval-failed'] };
      if (errs.length) val.issues.push('console-or-runtime-error:' + errs.length);

      const clipH = sc.hasDialog ? sc.h : Math.min(2200, Math.max(sc.h, val.sh || sc.h));
      const shot = await cdp.send('Page.captureScreenshot', {
        format: 'png',
        captureBeyondViewport: true,
        clip: { x: 0, y: 0, width: sc.w, height: clipH, scale: 1 },
      });
      fs.writeFileSync(path.join(OUT, sc.file), Buffer.from(shot.data, 'base64'));

      const status = val.issues.length ? 'FAIL' : 'PASS';
      console.log(`[${status}] ${sc.file} (${sc.w}x${sc.h}) sw=${val.sw}/${val.iw} "${val.title}" ${val.issues.join(', ')}`);
      if (val.issues.length) failures.push({ scene: sc.file, issues: val.issues });
    }

    // Também verifica index.html (o estúdio do protótipo) em 1440 px
    cdp.events.length = 0;
    await cdp.send('Emulation.setDeviceMetricsOverride', { width: 1480, height: 940, deviceScaleFactor: 1, mobile: false });
    await cdp.send('Page.navigate', { url: `http://127.0.0.1:${port}/index.html` });
    await sleep(450);
    const studioShot = await cdp.send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(OUT, '00-estudio-visualizador.png'), Buffer.from(studioShot.data, 'base64'));
    const studioErrs = cdp.events.filter((e) => e.method === 'Runtime.exceptionThrown');
    if (studioErrs.length) failures.push({ scene: '00-estudio-visualizador.png', issues: ['runtime-error'] });
    console.log(`[${studioErrs.length ? 'FAIL' : 'PASS'}] 00-estudio-visualizador.png (1480x940)`);
  } finally {
    if (cdp) cdp.close();
    proc.kill();
    server.close();
    await sleep(250);
    try { fs.rmSync(profileDir, { recursive: true, force: true }); } catch (_) {}
  }

  if (failures.length) {
    console.error('\nFalhas encontradas:', JSON.stringify(failures, null, 2));
    process.exit(1);
  }
  console.log(`\nTodas as ${SCENES.length + 1} cenas passaram sem erros, sem overflow e com marca d'água bpmn.io 100% visível!`);
}

main().catch((err) => { console.error(err); process.exit(1); });
