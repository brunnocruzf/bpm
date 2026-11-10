// @ts-nocheck
export type DiagramLayoutInput = {
  pool: string
  lanes: { key: string; name: string }[]
  stages: { key: string; name: string; type: string; lane: string; result?: string; terminate?: boolean; sla?: number }[]
  flows: { id: string; src: string; tgt: string; label?: string | null; default?: boolean }[]
  trials?: number
}

export function calculateDiagramLayout(input: DiagramLayoutInput) {
  const LANES = input.lanes
  const POOL = input.pool
  const STAGES = input.stages
  const FLOWS = input.flows
// ---------- medidas ----------
const SIZE = { task: [140, 72], gw: [50, 50], ev: [36, 36] }
const kindOf = (t) => (t === 'user_task' || t === 'service_task' ? 'task' : t.endsWith('gateway') ? 'gw' : 'ev')
const GAP = 92
const ROW = 124
const ROW_CY = 52
const PAD_TOP = 14
const PAD_BOTTOM = 46
const POOL_HEAD = 30
const LANE_HEAD = 30
const LEFT_PAD = 44
const MARGIN = 12
const TRACK = 24

// ---------- texto (Inter) ----------
function charW(c) {
  if (c === ' ') return 0.28
  if ('il.,:;|!\'’'.includes(c)) return 0.26
  if ('jfrt()[]'.includes(c)) return 0.36
  if ('mw'.includes(c)) return 0.84
  if ('MW'.includes(c)) return 0.92
  if (c === '—') return 0.98
  if ((c >= 'A' && c <= 'Z') || 'ÁÉÍÓÚÂÊÔÃÕÇ'.includes(c)) return 0.68
  if (c >= '0' && c <= '9') return 0.6
  if (c === '?') return 0.5
  return 0.55
}

const textW = (s, size, weight = 500) => [...s].reduce((a, c) => a + charW(c), 0) * size * (weight >= 600 ? 1.04 : 1)
function wrap(text, maxW, size, weight) {
  const lines = []
  let cur = ''
  const words = text.split(' ')
  for (const w of words) {
    const t = cur ? cur + ' ' + w : w
    if (!cur || textW(t, size, weight) <= maxW) cur = t
    else { lines.push(cur); cur = w }
  }
  if (cur) lines.push(cur)
  if (lines.length !== 2) return lines
  // duas linhas equilibradas (evita "Prazo do gestor (2" / "dias)")
  let best = lines
  let bestW = Math.max(...lines.map((l) => textW(l, size, weight)))
  for (let i = 1; i < words.length; i++) {
    const cand = [words.slice(0, i).join(' '), words.slice(i).join(' ')]
    const wMax = Math.max(...cand.map((l) => textW(l, size, weight))) - (cand[1].startsWith('(') ? 16 : 0)
    const breaksGroup = /\($/.test(cand[0]) || /^\S*\)$/.test(cand[1]) && !cand[1].includes('(')
    if (wMax <= maxW && !breaksGroup && wMax < bestW) { best = cand; bestW = wMax }
  }
  return best
}

// ---------- grafo ----------
const S = Object.fromEntries(STAGES.map((s, i) => [s.key, { ...s, pos: i, kind: kindOf(s.type) }]))
const E = FLOWS.map((flow, i) => ({ id: flow.id ?? ('f' + i), src: flow.src, tgt: flow.tgt, label: flow.label ?? null, def: !!flow.default, ret: false }))
const out = {}
const inn = {}
for (const k in S) { out[k] = []; inn[k] = [] }
for (const e of E) { out[e.src].push(e); inn[e.tgt].push(e) }

// 1. retornos: DFS a partir do início visitando sucessores na ordem da lista
{
  const state = {}
  const roots = [STAGES.find((s) => s.type === 'start').key, ...STAGES.map((s) => s.key)]
  for (const r of roots) {
    if (state[r]) continue
    const stack = [[r, 0]]
    state[r] = 1
    while (stack.length) {
      const top = stack[stack.length - 1]
      const succ = [...out[top[0]]].sort((a, b) => S[a.tgt].pos - S[b.tgt].pos)
      if (top[1] < succ.length) {
        const e = succ[top[1]++]
        if (state[e.tgt] === 1) e.ret = true
        else if (!state[e.tgt]) { state[e.tgt] = 1; stack.push([e.tgt, 0]) }
      } else { state[top[0]] = 2; stack.pop() }
    }
  }
}

// 2. colunas: maior caminho de ida
const col = {}
{
  const indeg = {}
  for (const k in S) { indeg[k] = 0; col[k] = 0 }
  for (const e of E) if (!e.ret) indeg[e.tgt]++
  const q = STAGES.filter((s) => indeg[s.key] === 0).map((s) => s.key)
  while (q.length) {
    const n = q.shift()
    for (const e of out[n]) {
      if (e.ret) continue
      col[e.tgt] = Math.max(col[e.tgt], col[n] + 1)
      if (--indeg[e.tgt] === 0) q.push(e.tgt)
    }
  }
}

// 3. linhas dentro da raia: herda a linha do antecessor de ida na mesma raia
const row = {}
const laneRows = Object.fromEntries(LANES.map((l) => [l.key, 1]))
{
  const used = {}
  const byCol = {}
  for (const s of STAGES) (byCol[col[s.key]] ??= []).push(s.key)
  for (const c of Object.keys(byCol).map(Number).sort((a, b) => a - b)) {
    for (const k of byCol[c].sort((a, b) => S[a].pos - S[b].pos)) {
      const preds = inn[k].filter((e) => !e.ret && S[e.src].lane === S[k].lane).sort((a, b) => S[a.src].pos - S[b.src].pos)
      const pref = preds.length ? row[preds[0].src] : 0
      const set = (used[S[k].lane + '|' + c] ??= new Set())
      let r = pref
      while (set.has(r)) r++
      set.add(r)
      row[k] = r
      laneRows[S[k].lane] = Math.max(laneRows[S[k].lane], r + 1)
    }
  }
}

// 4. coordenadas
const nCols = Math.max(...Object.values(col)) + 1
const colW = Array(nCols).fill(0)
for (const k in S) colW[col[k]] = Math.max(colW[col[k]], SIZE[S[k].kind][0])
const colX = []
let cursor = POOL_HEAD + LANE_HEAD + LEFT_PAD
for (let c = 0; c < nCols; c++) { colX[c] = cursor; cursor += colW[c] + GAP }
const W = cursor - GAP + LEFT_PAD
const laneTop = {}
const laneH = {}
let H = 0
for (const l of LANES) { laneTop[l.key] = H; laneH[l.key] = PAD_TOP + laneRows[l.key] * ROW + PAD_BOTTOM - 20; H += laneH[l.key] }
for (const k in S) {
  const s = S[k]
  const [w, h] = SIZE[s.kind]
  s.col = col[k]; s.row = row[k]
  s.cx = colX[s.col] + colW[s.col] / 2
  s.cy = laneTop[s.lane] + PAD_TOP + s.row * ROW + ROW_CY
  s.w = w; s.h = h; s.x = s.cx - w / 2; s.y = s.cy - h / 2
}

// rótulos externos (decisões e eventos): caixa estimada, posição escolhida depois do roteamento
for (const k in S) {
  const s = S[k]
  if (s.kind === 'task') { s.lines = wrap(s.name, 124, 12, 600); continue }
  s.lblLines = wrap(s.name, s.kind === 'gw' ? 100 : 120, 11, 500)
  s.lblW = Math.max(...s.lblLines.map((t) => textW(t, 11, 500))) + 4
  s.lblH = s.lblLines.length * 14
}

// ---------- roteamento ----------
const obstacles = Object.values(S).map((s) => ({ key: s.key, x1: s.x - MARGIN, y1: s.y - MARGIN, x2: s.x + s.w + MARGIN, y2: s.y + s.h + MARGIN }))
const obstacleRows = new Map()
const obstacleColumns = new Map()
function addBucket(map, bucket, value) { const items = map.get(bucket) ?? []; items.push(value); map.set(bucket, items) }
for (const obstacle of obstacles) {
  for (let bucket = Math.floor(obstacle.y1 / TRACK); bucket <= Math.floor(obstacle.y2 / TRACK); bucket++) addBucket(obstacleRows, bucket, obstacle)
  for (let bucket = Math.floor(obstacle.x1 / TRACK); bucket <= Math.floor(obstacle.x2 / TRACK); bucket++) addBucket(obstacleColumns, bucket, obstacle)
}
// zonas dos rótulos padrão (abaixo da forma): evitar passar por cima delas
const soft = Object.values(S).filter((s) => s.kind !== 'task').map((s) => ({ key: s.key, x1: s.cx - s.lblW / 2 - 4, y1: s.y + s.h + 2, x2: s.cx + s.lblW / 2 + 4, y2: s.y + s.h + 6 + s.lblH }))

const xs = new Set()
const ys = new Set()
for (const s of Object.values(S)) { xs.add(s.cx); xs.add(s.x); xs.add(s.x + s.w); ys.add(s.cy); ys.add(s.y); ys.add(s.y + s.h) }
for (let c = 0; c < nCols; c++) {
  const right = colX[c] + colW[c]
  for (let t = TRACK + 2; t < GAP - 6; t += TRACK) xs.add(right + t)
}
for (let t = 1; t <= 3; t++) xs.add(colX[0] - TRACK * t - 4)
for (const l of LANES) {
  const top = laneTop[l.key]
  const bottom = top + laneH[l.key]
  for (let y = top + 10; y < bottom - 6; y += TRACK) ys.add(y)
}
const X = [...xs].sort((a, b) => a - b)
const Y = [...ys].sort((a, b) => a - b)
const DX = [1, 0, -1, 0]
const DY = [0, 1, 0, -1]
const opp = (d) => (d + 2) % 4
const SIDE_DIR = { right: 0, bottom: 1, left: 2, top: 3 }
const portXY = (s, side) => ({ right: [s.x + s.w, s.cy], left: [s.x, s.cy], top: [s.cx, s.y], bottom: [s.cx, s.y + s.h] })[side]

function blocked(ax, ay, bx, by, ignore) {
  const candidates = ay === by ? obstacleRows.get(Math.floor(ay / TRACK)) : obstacleColumns.get(Math.floor(ax / TRACK))
  for (const o of candidates ?? []) {
    if (ignore && ignore.includes(o.key)) continue
    if (ay === by) {
      if (ay <= o.y1 || ay >= o.y2) continue
      if (Math.max(ax, bx) <= o.x1 || Math.min(ax, bx) >= o.x2) continue
      return true
    }
    if (ax <= o.x1 || ax >= o.x2) continue
    if (Math.max(ay, by) <= o.y1 || Math.min(ay, by) >= o.y2) continue
    return true
  }
  return false
}

const routed = new Map() // edge id -> {pts, segs}
const horizontalSegments = new Map()
const verticalSegments = new Map()
function indexRoute(id, route) {
  for (const seg of route.segs) {
    const horizontal = seg[1] === seg[3]
    addBucket(horizontal ? horizontalSegments : verticalSegments, Math.floor((horizontal ? seg[1] : seg[0]) / 6), { id, seg })
  }
}
function unindexRoute(id, route) {
  for (const seg of route.segs) {
    const horizontal = seg[1] === seg[3]
    const map = horizontal ? horizontalSegments : verticalSegments
    const bucket = Math.floor((horizontal ? seg[1] : seg[0]) / 6)
    const items = map.get(bucket)
    const index = items?.findIndex((item) => item.id === id && item.seg === seg) ?? -1
    if (index >= 0) items.splice(index, 1)
    if (!items?.length) map.delete(bucket)
  }
}
const BEND = 34
const CROSS = 70
const OVERLAP = 3000
const SOFT = 220

const EDGE = Object.fromEntries(E.map((e) => [e.id, e]))
function segPenalty(ax, ay, bx, by, selfId) {
  let p = 0
  const horiz = ay === by
  // índice espacial: só consulta segmentos que podem interagir com este trecho
  const relevant = []
  if (horiz) {
    const row = Math.floor(ay / 6)
    for (let bucket = row - 1; bucket <= row + 1; bucket++) relevant.push(...(horizontalSegments.get(bucket) ?? []))
    const first = Math.floor(Math.min(ax, bx) / TRACK) * 4
    const last = Math.floor(Math.max(ax, bx) / TRACK) * 4 + 3
    for (let bucket = first; bucket <= last; bucket++) relevant.push(...(verticalSegments.get(bucket) ?? []))
  } else {
    const column = Math.floor(ax / 6)
    for (let bucket = column - 1; bucket <= column + 1; bucket++) relevant.push(...(verticalSegments.get(bucket) ?? []))
    const first = Math.floor(Math.min(ay, by) / TRACK) * 4
    const last = Math.floor(Math.max(ay, by) / TRACK) * 4 + 3
    for (let bucket = first; bucket <= last; bucket++) relevant.push(...(horizontalSegments.get(bucket) ?? []))
  }
  for (const { id, seg: [sx, sy, tx, ty] } of relevant) {
    if (id === selfId) continue
    // caminhos que chegam ao mesmo destino podem se juntar perto dele
    const merge = EDGE[id].tgt === EDGE[selfId].tgt && EDGE[id].ret === EDGE[selfId].ret
    // saídas que compartilham o vértice da decisão: podem correr juntas por pouco tempo
    const fan = !merge && EDGE[id].src === EDGE[selfId].src && out[EDGE[id].src].filter((edge) => !edge.ret).length >= 4
    const h2 = sy === ty
    if (horiz && h2) {
      if (Math.abs(ay - sy) < 6) {
        const ov = Math.min(Math.max(ax, bx), Math.max(sx, tx)) - Math.max(Math.min(ax, bx), Math.min(sx, tx))
        if (ov > 0) p += merge ? ov * 0.5 : fan ? 300 + ov * 6 : OVERLAP + ov * 40
      }
    } else if (!horiz && !h2) {
      if (Math.abs(ax - sx) < 6) {
        const ov = Math.min(Math.max(ay, by), Math.max(sy, ty)) - Math.max(Math.min(ay, by), Math.min(sy, ty))
        if (ov > 0) p += merge ? ov * 0.5 : fan ? 300 + ov * 6 : OVERLAP + ov * 40
      }
    } else if (horiz) {
      // vertical existente cruza este horizontal?
      if (sx > Math.min(ax, bx) && sx < Math.max(ax, bx) && ay > Math.min(sy, ty) && ay < Math.max(sy, ty)) p += CROSS
    } else if (sy > Math.min(ay, by) && sy < Math.max(ay, by) && ax > Math.min(sx, tx) && ax < Math.max(sx, tx)) p += CROSS
  }
  for (const z of soft) {
    if (horiz) {
      if (ay > z.y1 && ay < z.y2 && Math.max(ax, bx) > z.x1 && Math.min(ax, bx) < z.x2) p += SOFT
    } else if (ax > z.x1 && ax < z.x2 && Math.max(ay, by) > z.y1 && Math.min(ay, by) < z.y2) p += SOFT
  }
  return p
}

const portUse = {} // key|side -> {in, out}
const use = (k, side) => (portUse[k + '|' + side] ??= { in: 0, out: 0 })
function sideFree(s, side, role) {
  const u = use(s.key, side)
  // decisão com 4+ saídas: as do meio compartilham o vértice direito e se abrem logo depois dele
  if (s.kind === 'gw') return role === 'in' ? u.out === 0 : side === 'right' ? u.in === 0 : u.in + u.out === 0
  return role === 'out' ? u.in === 0 : u.out === 0
}

// decisões: cada saída de ida ganha um vértice conforme a posição vertical do destino
// (3 saídas: a mais alta sai pelo topo, a do meio pela direita, a mais baixa pela base;
// 2 saídas: a mais alinhada sai pela direita e a outra pelo topo ou pela base)
const gwSide = {}
for (const s of Object.values(S).filter((s) => s.kind === 'gw')) {
  const fwd = out[s.key].filter((e) => !e.ret).sort((a, b) => S[a.tgt].cy - S[b.tgt].cy || S[a.tgt].col - S[b.tgt].col)
  if (fwd.length === 1) gwSide[fwd[0].id] = 'right'
  else if (fwd.length === 2) {
    const dy = fwd.map((e) => S[e.tgt].cy - s.cy)
    const iRight = Math.abs(dy[0]) <= Math.abs(dy[1]) ? 0 : 1
    const other = 1 - iRight
    gwSide[fwd[iRight].id] = 'right'
    gwSide[fwd[other].id] = dy[other] < 0 ? 'top' : 'bottom'
  } else if (fwd.length >= 3) {
    gwSide[fwd[0].id] = 'top'
    gwSide[fwd[fwd.length - 1].id] = 'bottom'
    for (const e of fwd.slice(1, -1)) gwSide[e.id] = 'right'
  }
}

function portsFor(e) {
  const s = S[e.src]
  const t = S[e.tgt]
  const outPref = gwSide[e.id] ? { [gwSide[e.id]]: 0 } : e.ret ? { bottom: 0, top: 24, right: 70 } : s.kind === 'gw' ? { right: 0, top: 8, bottom: 8 } : { right: 0, bottom: 60, top: 60 }
  const inPref = e.ret ? { bottom: 0, top: 24, left: 90 } : t.kind === 'task' ? { left: 0, top: 34, bottom: 34 } : { left: 0, top: 16, bottom: 16 }
  const starts = Object.entries(outPref).filter(([side]) => sideFree(s, side, 'out')).map(([side, cost]) => ({ side, cost, dir: SIDE_DIR[side], xy: portXY(s, side) }))
  const reserved = new Set(out[t.key].filter((o) => gwSide[o.id]).map((o) => gwSide[o.id]))
  const goals = Object.entries(inPref).filter(([side]) => !reserved.has(side) && sideFree(t, side, 'in')).map(([side, cost]) => ({ side, cost, dir: opp(SIDE_DIR[side]), xy: portXY(t, side) }))
  return { starts, goals }
}

class Heap {
  constructor() { this.a = [] }
  push(n) { const a = this.a; a.push(n); let i = a.length - 1; while (i > 0) { const p = (i - 1) >> 1; if (a[p].f <= a[i].f) break; [a[p], a[i]] = [a[i], a[p]]; i = p } }
  pop() {
    const a = this.a; const top = a[0]; const last = a.pop()
    if (a.length) { a[0] = last; let i = 0; for (;;) { const l = 2 * i + 1; const r = l + 1; let m = i; if (l < a.length && a[l].f < a[m].f) m = l; if (r < a.length && a[r].f < a[m].f) m = r; if (m === i) break; [a[m], a[i]] = [a[i], a[m]]; i = m } }
    return top
  }
  get size() { return this.a.length }
}

function nextCoord(arr, v, d) {
  // primeira coordenada estritamente depois de v na direção d (+1 / -1)
  if (d > 0) { for (const c of arr) if (c > v) return c; return null }
  for (let i = arr.length - 1; i >= 0; i--) if (arr[i] < v) return arr[i]
  return null
}
function firstBeyond(arr, v, d) {
  if (d > 0) { for (const c of arr) if (c >= v) return c; return null }
  for (let i = arr.length - 1; i >= 0; i--) if (arr[i] <= v) return arr[i]
  return null
}

function astar(e) {
  const s = S[e.src]
  const t = S[e.tgt]
  const { starts, goals } = portsFor(e)
  const heap = new Heap()
  const best = new Map()
  const h = (x, y) => Math.min(...goals.map((g) => Math.abs(g.xy[0] - x) + Math.abs(g.xy[1] - y)))
  for (const st of starts) {
    // primeiro trecho: sai da forma até o primeiro trilho fora da folga
    const [px, py] = st.xy
    let nx = px
    let ny = py
    if (st.dir === 0) nx = firstBeyond(X, s.x + s.w + MARGIN, 1)
    if (st.dir === 2) nx = firstBeyond(X, s.x - MARGIN, -1)
    if (st.dir === 1) ny = firstBeyond(Y, s.y + s.h + MARGIN, 1)
    if (st.dir === 3) ny = firstBeyond(Y, s.y - MARGIN, -1)
    if (nx == null || ny == null) continue
    if (blocked(px, py, nx, ny, [s.key])) continue
    const g = st.cost + Math.abs(nx - px) + Math.abs(ny - py) + segPenalty(px, py, nx, ny, e.id)
    heap.push({ x: nx, y: ny, d: st.dir, g, f: g + h(nx, ny), prev: { x: px, y: py, prev: null, port: st.side }, startSide: st.side })
  }
  while (heap.size) {
    const n = heap.pop()
    if (n.goal) return n
    const key = n.x + ',' + n.y + ',' + n.d
    if (best.has(key) && best.get(key) <= n.g) continue
    best.set(key, n.g)
    // chegada direta a uma porta de destino alinhada
    for (const gl of goals) {
      const [gx, gy] = gl.xy
      const aligned = (gl.dir === 0 && n.y === gy && n.x < gx) || (gl.dir === 2 && n.y === gy && n.x > gx) || (gl.dir === 1 && n.x === gx && n.y < gy) || (gl.dir === 3 && n.x === gx && n.y > gy)
      if (!aligned || gl.dir === opp(n.d)) continue
      if (blocked(n.x, n.y, gx, gy, [t.key])) continue
      const g = n.g + Math.abs(gx - n.x) + Math.abs(gy - n.y) + (gl.dir !== n.d ? BEND : 0) + gl.cost + segPenalty(n.x, n.y, gx, gy, e.id)
      heap.push({ x: gx, y: gy, d: gl.dir, g, f: g, prev: n, goal: true, endSide: gl.side, startSide: n.startSide })
    }
    for (let d = 0; d < 4; d++) {
      if (d === opp(n.d)) continue
      const nx = d === 0 || d === 2 ? nextCoord(X, n.x, DX[d]) : n.x
      const ny = d === 1 || d === 3 ? nextCoord(Y, n.y, DY[d]) : n.y
      if (nx == null || ny == null) continue
      if (blocked(n.x, n.y, nx, ny, null)) continue
      if (nx < 0 || nx > W || ny < 0 || ny > H) continue
      const g = n.g + Math.abs(nx - n.x) + Math.abs(ny - n.y) + (d !== n.d ? BEND : 0) + segPenalty(n.x, n.y, nx, ny, e.id)
      heap.push({ x: nx, y: ny, d, g, f: g + h(nx, ny), prev: n, startSide: n.startSide })
    }
  }
  return null
}

function toPoints(n) {
  const pts = []
  for (let p = n; p; p = p.prev) pts.unshift([p.x, p.y])
  // remove pontos colineares
  const out = [pts[0]]
  for (let i = 1; i < pts.length - 1; i++) {
    const [a, b, c] = [out[out.length - 1], pts[i], pts[i + 1]]
    if ((a[0] === b[0] && b[0] === c[0]) || (a[1] === b[1] && b[1] === c[1])) continue
    out.push(b)
  }
  out.push(pts[pts.length - 1])
  return out
}

function doRoute(e) {
  const n = astar(e)
  if (!n) throw new Error('sem rota para ' + e.src + ' → ' + e.tgt)
  const pts = toPoints(n)
  const segs = []
  for (let i = 0; i < pts.length - 1; i++) segs.push([pts[i][0], pts[i][1], pts[i + 1][0], pts[i + 1][1]])
  routed.set(e.id, { pts, segs, startSide: n.startSide, endSide: n.endSide, cost: n.g })
  indexRoute(e.id, routed.get(e.id))
  use(e.src, n.startSide).out++
  use(e.tgt, n.endSide).in++
}
function unRoute(e) {
  const r = routed.get(e.id)
  if (!r) return
  unindexRoute(e.id, r)
  use(e.src, r.startSide).out--
  use(e.tgt, r.endSide).in--
  routed.delete(e.id)
}

const straight = (e) => {
  const s = S[e.src]
  const t = S[e.tgt]
  if (e.ret || s.lane !== t.lane || s.row !== t.row) return false
  return !Object.values(S).some((o) => o !== s && o !== t && o.lane === s.lane && o.row === s.row && o.col > s.col && o.col < t.col)
}
const baseOrder = [...E].sort((a, b) =>
  Number(a.ret) - Number(b.ret) || Number(!straight(a)) - Number(!straight(b)) ||
  Math.abs(S[a.tgt].col - S[a.src].col) - Math.abs(S[b.tgt].col - S[b.src].col) || S[a.src].pos - S[b.src].pos || S[a.tgt].pos - S[b.tgt].pos)

// qualidade global: cruzamentos pesam mais que comprimento e dobras
function quality() {
  let crossings = 0
  let length = 0
  let bends = 0
  const all = [...routed.entries()]
  for (const [, r] of all) { bends += r.pts.length - 2; for (const [ax, ay, bx, by] of r.segs) length += Math.abs(bx - ax) + Math.abs(by - ay) }
  for (let i = 0; i < all.length; i++) for (let j = i + 1; j < all.length; j++) {
    for (const [ax, ay, bx, by] of all[i][1].segs) for (const [cx2, cy2, dx2, dy2] of all[j][1].segs) {
      const h1 = ay === by
      const h2 = cy2 === dy2
      if (h1 && !h2 && cx2 > Math.min(ax, bx) && cx2 < Math.max(ax, bx) && ay > Math.min(cy2, dy2) && ay < Math.max(cy2, dy2)) crossings++
      if (!h1 && h2 && ax > Math.min(cx2, dx2) && ax < Math.max(cx2, dx2) && cy2 > Math.min(ay, by) && cy2 < Math.max(ay, by)) crossings++
    }
  }
  return { crossings, length, bends, score: crossings * 120 + length * 0.15 + bends * 12 }
}
function routeAll(order) {
  routed.clear()
  horizontalSegments.clear()
  verticalSegments.clear()
  for (const k in portUse) delete portUse[k]
  for (const e of order) doRoute(e)
  for (let it = 0; it < 1; it++) for (const e of order) { unRoute(e); doRoute(e) }
  return quality()
}
// várias ordens de roteamento (sorteio determinístico dentro de cada grupo); fica a de melhor qualidade
let seed = 7
const rand = () => ((seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648)
let bestTrial = null
const TRIALS = input.trials ?? (STAGES.length > 35 ? 1 : STAGES.length > 10 ? 4 : 2)
for (let trial = 0; trial < TRIALS; trial++) {
  const order = [...baseOrder].map((e) => ({ e, k: Number(e.ret) * 10 + (straight(e) ? 0 : 1) + rand() * 0.9 })).sort((a, b) => a.k - b.k).map((x) => x.e)
  const q = routeAll(order)
  if (!bestTrial || q.score < bestTrial.q.score) bestTrial = { q, order, routes: new Map([...routed].map(([id, r]) => [id, { ...r, pts: r.pts.map((p) => [...p]), segs: r.segs.map((seg) => [...seg]) }])) }
}
routed.clear(); for (const [id, r] of bestTrial.routes) routed.set(id, r); const finalQ = bestTrial.q


// ---------- rótulos ----------
const placedLabels = [] // {x1,y1,x2,y2}
const overlapArea = (a, b) => Math.max(0, Math.min(a.x2, b.x2) - Math.max(a.x1, b.x1)) * Math.max(0, Math.min(a.y2, b.y2) - Math.max(a.y1, b.y1))
// decisão: colisão com o losango (não com a caixa), para o nome poder ocupar os cantos vazios
function hitsShape(b, s) {
  if (s.kind !== 'gw') return overlapArea(b, { x1: s.x - 3, y1: s.y - 3, x2: s.x + s.w + 3, y2: s.y + s.h + 3 }) > 0
  const r = s.w / 2 + 3
  const inDiamond = (x, y) => Math.abs(x - s.cx) + Math.abs(y - s.cy) < r
  const corners = [[b.x1, b.y1], [b.x2, b.y1], [b.x1, b.y2], [b.x2, b.y2]]
  if (corners.some(([x, y]) => inDiamond(x, y))) return true
  const verts = [[s.cx, s.cy - r], [s.cx + r, s.cy], [s.cx, s.cy + r], [s.cx - r, s.cy], [s.cx, s.cy]]
  if (verts.some(([x, y]) => x > b.x1 && x < b.x2 && y > b.y1 && y < b.y2)) return true
  // arestas do losango atravessando a caixa: amostragem
  for (let i = 0; i < 4; i++) {
    const [ax, ay] = verts[i]
    const [bx, by] = verts[(i + 1) % 4]
    for (let t = 0.1; t < 1; t += 0.1) {
      const x = ax + (bx - ax) * t
      const y = ay + (by - ay) * t
      if (x > b.x1 && x < b.x2 && y > b.y1 && y < b.y2) return true
    }
  }
  return false
}
function boxScore(b, selfEdge) {
  let sc = 0
  for (const s of Object.values(S)) if (hitsShape(b, s)) sc += 5000
  for (const l of placedLabels) if (overlapArea(b, l) > 0) sc += 4000
  for (const [id, r] of routed) {
    for (const [ax, ay, bx, by] of r.segs) {
      const seg = { x1: Math.min(ax, bx) - 2, y1: Math.min(ay, by) - 2, x2: Math.max(ax, bx) + 2, y2: Math.max(ay, by) + 2 }
      if (overlapArea(b, seg) > 0) sc += id === selfEdge ? 400 : 900
    }
  }
  for (const l of LANES) {
    const top = laneTop[l.key]
    if (b.y1 < top + 2 && b.y2 > top - 2 && top > 0) sc += 600
  }
  if (b.y1 < 2 || b.y2 > H - 2 || b.x2 > W - 4) sc += 3000
  return sc
}

// decisões e eventos primeiro
for (const s of Object.values(S).filter((s) => s.kind !== 'task').sort((a, b) => a.pos - b.pos)) {
  const w = s.lblW
  const h = s.lblH
  // abaixo, acima e os quatro cantos (encostados no losango ou no círculo)
  const k = s.kind === 'gw' ? 12 : 14
  const v = s.kind === 'gw' ? 6 : 4
  const cands = [
    { x1: s.cx - w / 2, y1: s.y + s.h + 4, pen: 0 },
    { x1: s.cx - w / 2, y1: s.y - h - 4, pen: 30 },
    { x1: s.cx - k - w, y1: s.y + v - h, pen: 50 },
    { x1: s.cx + k, y1: s.y + v - h, pen: 60 },
    { x1: s.cx - k - w, y1: s.y + s.h - v, pen: 80 },
    { x1: s.cx + k, y1: s.y + s.h - v, pen: 90 },
  ].map((c) => ({ ...c, x2: c.x1 + w, y2: c.y1 + h }))
  let best = null
  for (const c of cands) { const sc = boxScore(c, null) + c.pen; if (!best || sc < best.sc) best = { ...c, sc } }
  s.lbl = best
  placedLabels.push(best)
}
// rótulos dos caminhos
for (const e of E.filter((e) => e.label)) {
  const r = routed.get(e.id)
  const lines = wrap(e.label, 128, 11, 600)
  const w = Math.max(...lines.map((t) => textW(t, 11, 600))) + 6
  const h = lines.length * 14 + 2
  let best = null
  r.segs.forEach(([ax, ay, bx, by], i) => {
    const len = Math.abs(bx - ax) + Math.abs(by - ay)
    const segPen = i * 60
    if (ay === by) {
      const lo = Math.min(ax, bx)
      const hi = Math.max(ax, bx)
      const from = ax <= bx ? lo : hi
      const opts = [from + (ax <= bx ? 8 : -8 - w), lo + (len - w) / 2]
      for (const x1 of opts) for (const [y1, p] of [[ay - h - 3, 0], [ay + 4, 25]]) {
        const c = { x1, y1, x2: x1 + w, y2: y1 + h }
        const sc = boxScore(c, e.id) + segPen + p + (len < w * 0.6 ? 120 : 0)
        if (!best || sc < best.sc) best = { ...c, sc }
      }
    } else {
      const lo = Math.min(ay, by)
      const from = ay <= by ? lo : Math.max(ay, by)
      const opts = [ay <= by ? from + 8 : from - 8 - h, lo + (len - h) / 2]
      for (const y1 of opts) for (const [x1, p] of [[ax + 6, 10], [ax - 6 - w, 30]]) {
        const c = { x1, y1, x2: x1 + w, y2: y1 + h }
        const sc = boxScore(c, e.id) + segPen + p
        if (!best || sc < best.sc) best = { ...c, sc }
      }
    }
  })
  e.lbl = { ...best, lines }
  placedLabels.push(best)
}

  const numbers = new Map()
  let number = 0
  for (const stage of STAGES) numbers.set(stage.key, stage.type === 'start' || stage.type === 'end' ? null : ++number)
  return {
    pool: POOL, width: W, height: H,
    lanes: LANES.map((lane) => ({ ...lane, y: laneTop[lane.key], height: laneH[lane.key] })),
    shapes: Object.values(S).map((shape) => ({ key: shape.key, name: shape.name, type: shape.type, lane: shape.lane, result: shape.result, terminate: shape.terminate, sla: shape.sla, number: numbers.get(shape.key), x: shape.x, y: shape.y, w: shape.w, h: shape.h, cx: shape.cx, cy: shape.cy, label: shape.lbl ? { x: shape.lbl.x1, y: shape.lbl.y1, width: shape.lbl.x2 - shape.lbl.x1, height: shape.lbl.y2 - shape.lbl.y1, lines: shape.lblLines } : null })),
    flows: E.map((edge) => { const route = routed.get(edge.id); return { id: edge.id, src: edge.src, tgt: edge.tgt, label: edge.label, default: edge.def, ret: edge.ret, points: route.pts, labelBox: edge.lbl ? { x: edge.lbl.x1, y: edge.lbl.y1, width: edge.lbl.x2 - edge.lbl.x1, height: edge.lbl.y2 - edge.lbl.y1, lines: edge.lbl.lines } : null } }),
  }
}

export type DiagramLayoutResult = ReturnType<typeof calculateDiagramLayout>
