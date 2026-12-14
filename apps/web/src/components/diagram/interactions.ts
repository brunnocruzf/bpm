import type { AssignmentMode, Stage, Transition, UserFieldInfo } from '@/api/types'
import { NEGATIVE_RESULTS } from './theme'

export type GlyphKind = 'human' | 'service' | 'decision' | 'parallel' | 'timer' | 'start' | 'positive' | 'negative' | 'neutral'
export type PathTone = '' | 'neg' | 'pos' | 'ret'

/** O que o painel precisa do layout calculado: tipo, resultado e número de cada elemento, e quais caminhos são retornos. */
export interface LayoutLike {
  shapes: { key: string; type: string; result?: string; terminate?: boolean; number?: number }[]
  flows: { id: string; ret?: boolean }[]
}

// ---------- destaque de caminhos (item 3 do ticket) ----------

const isGateway = (el: any) => el?.businessObject?.$type === 'bpmn:ExclusiveGateway' || el?.businessObject?.$type === 'bpmn:ParallelGateway'

/**
 * Elementos em destaque ao redor de um elemento: ele mesmo, os caminhos que chegam e as origens, os caminhos
 * que saem e os destinos; se o destino é uma decisão ou caminhos paralelos, também as saídas dela e os destinos.
 * Os rótulos externos (`el.label`) entram junto com o elemento.
 */
export function relatedIds(element: any): Set<string> {
  const ids = new Set<string>()
  const add = (el: any) => {
    if (!el) return
    ids.add(el.id)
    if (el.label) ids.add(el.label.id)
  }
  add(element)
  for (const c of element?.incoming ?? []) { add(c); add(c.source) }
  for (const c of element?.outgoing ?? []) {
    add(c); add(c.target)
    if (isGateway(c.target)) for (const c2 of c.target.outgoing ?? []) { add(c2); add(c2.target) }
  }
  return ids
}

/** Raias, pool e processo nunca entram no destaque nem o disparam. */
export const isStructure = (el: any) => ['bpmn:Lane', 'bpmn:Participant', 'bpmn:Collaboration', 'bpmn:Process'].includes(el?.businessObject?.$type)

// ---------- textos do painel ----------

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`
export const humanList = (names: string[]) => (names.length > 1 ? `${names.slice(0, -1).join(', ')} e ${names[names.length - 1]}` : names[0] ?? '')

/** "Quem executa", com os mesmos termos do StageSettings. */
export function assigneeText(stage: Pick<Stage, 'lane' | 'config'>, userFields: Pick<UserFieldInfo, 'key' | 'label'>[], groupName: (key: string | null | undefined) => string): string {
  const assignment = stage.config?.assignment ?? {}
  const mode: AssignmentMode = assignment.mode ?? 'group'
  if (mode === 'requester') return 'Solicitante'
  if (mode === 'requester_manager') return 'Gestor do solicitante'
  if (mode === 'field') {
    const labels = ((assignment.fields ?? []) as string[]).map((key) => userFields.find((f) => f.key === key)?.label ?? key)
    if (!labels.length) return 'Campo do formulário'
    return `Campo do formulário: ${labels[0]}${labels[1] ? `; se vazio, ${labels[1]}` : ''}`
  }
  return `Grupo ${groupName(stage.lane)}`
}

export const fallbackText = (stage: Pick<Stage, 'config'>, groupName: (key: string | null | undefined) => string) => {
  const group = stage.config?.assignment?.fallbackGroup
  return group ? `Grupo ${groupName(group)}` : null
}

export function deadlineText(stage: Pick<Stage, 'config'>): string | null {
  const days = Number(stage.config?.slaDays)
  if (!days) return null
  return `${plural(days, 'dia', 'dias')}${stage.config?.notifyAssignee?.enabled ? ' · aviso por e-mail ligado' : ''}`
}

export const formText = (stage: Pick<Stage, 'form'>) => (stage.form ? `${stage.form.title} · ${plural(stage.form.fieldCount, 'campo', 'campos')}` : null)

const ISO_UNITS: Record<string, [string, string]> = { Y: ['ano', 'anos'], M: ['mês', 'meses'], W: ['semana', 'semanas'], D: ['dia', 'dias'], H: ['hora', 'horas'], S: ['segundo', 'segundos'] }
const ISO_TIME_UNITS: Record<string, [string, string]> = { H: ['hora', 'horas'], M: ['minuto', 'minutos'], S: ['segundo', 'segundos'] }

/** Duração ISO 8601 em português ("P2D" → "2 dias"); texto fora do padrão volta como veio. */
export function durationText(iso: string | undefined): string {
  const match = /^P(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/.exec(iso ?? '')
  if (!match || !iso || iso === 'P' || iso.endsWith('T')) return iso ?? '—'
  const parts: string[] = []
  const date = ['Y', 'M', 'W', 'D']
  const time = ['H', 'M', 'S']
  match.slice(1, 5).forEach((value, i) => { if (value) parts.push(plural(Number(value), ...ISO_UNITS[date[i]])) })
  match.slice(5, 8).forEach((value, i) => { if (value) parts.push(plural(Number(value), ...ISO_TIME_UNITS[time[i]])) })
  return humanList(parts)
}

// ---------- cor e ícone por tipo (mesma regra do tema) ----------

export function endKind(shape: { result?: string; terminate?: boolean } | undefined, hasTerminate: boolean): 'positive' | 'negative' | 'neutral' {
  const result = shape?.result ?? 'concluido'
  if (NEGATIVE_RESULTS.has(result)) return 'negative'
  if (result === 'concluido' && (shape?.terminate || !hasTerminate)) return 'positive'
  return 'neutral'
}

export function glyphFor(type: string, shape: { result?: string; terminate?: boolean } | undefined, hasTerminate: boolean): GlyphKind {
  switch (type) {
    case 'user_task': return 'human'
    case 'service_task': return 'service'
    case 'exclusive_gateway': return 'decision'
    case 'parallel_gateway': return 'parallel'
    case 'timer': return 'timer'
    case 'start': return 'start'
    case 'end': return endKind(shape, hasTerminate)
    default: return 'neutral'
  }
}

// ---------- modelo do painel de detalhes ----------

export interface DetailPath { label: string | null; destination: string; condition: string; tone: PathTone }
export interface DetailOrigin { name: string; glyph: GlyphKind; support: string }
export interface StageDetails {
  key: string
  elementId: string
  type: string
  title: string
  number: number | null
  laneName: string
  who: { label: string; value: string }[]
  extra: { heading: string; rows: { label: string; value: string }[] } | null
  origins: DetailOrigin[]
  afterTitle: string
  after: DetailPath[]
  canOpenForm: boolean
}

export interface DetailsContext {
  stages: Stage[]
  userFields: UserFieldInfo[]
  layout: LayoutLike | null
  groupName: (key: string | null | undefined) => string
  serviceOperations?: { key: string; label: string }[]
  endResults?: { key: string; label: string }[]
  fieldLabel?: (key: string) => string
}

const isGatewayType = (type: string) => type === 'exclusive_gateway' || type === 'parallel_gateway'

export function buildStageDetails(stage: Stage, ctx: DetailsContext): StageDetails {
  const byKey = new Map(ctx.stages.map((s) => [s.key, s]))
  const shapeOf = (s: Stage) => ctx.layout?.shapes.find((shape) => shape.key === s.elementId)
  const hasTerminate = !!ctx.layout?.shapes.some((shape) => shape.type === 'end' && shape.terminate)
  const returnIds = new Set((ctx.layout?.flows ?? []).filter((flow) => flow.ret).map((flow) => flow.id))

  const toneOf = (t: Transition): PathTone => {
    if (returnIds.has(t.elementId)) return 'ret'
    const target = byKey.get(t.target)
    if (target?.type !== 'end') return ''
    const kind = endKind({ result: target.config?.result ?? shapeOf(target)?.result, terminate: shapeOf(target)?.terminate }, hasTerminate)
    return kind === 'negative' ? 'neg' : kind === 'positive' ? 'pos' : ''
  }
  const pathOf = (t: Transition): DetailPath => {
    const target = byKey.get(t.target)
    return {
      label: t.label,
      destination: target?.type === 'end' ? `fim ${t.targetName ?? target.name}` : (t.targetName ?? target?.name ?? t.target),
      condition: t.isDefault ? 'Caminho padrão: caso contrário' : t.conditionText,
      tone: toneOf(t),
    }
  }

  const who: StageDetails['who'] = []
  if (stage.type === 'user_task') {
    who.push({ label: 'Quem executa', value: assigneeText(stage, ctx.userFields, ctx.groupName) })
    const fallback = fallbackText(stage, ctx.groupName)
    if (fallback) who.push({ label: 'Contingência', value: fallback })
    const deadline = deadlineText(stage)
    if (deadline) who.push({ label: 'Prazo', value: deadline })
    const form = formText(stage)
    if (form) who.push({ label: 'Formulário', value: form })
  }

  let extra: StageDetails['extra'] = null
  if (stage.type === 'service_task') {
    const operation = ctx.serviceOperations?.find((o) => o.key === stage.config?.operation)
    extra = { heading: 'Integração', rows: [{ label: 'Operação', value: operation?.label ?? 'Não definida' }] }
  } else if (stage.type === 'timer') {
    const byDate = (stage.config?.mode ?? 'duration') === 'date'
    extra = { heading: 'Timer', rows: [byDate
      ? { label: 'Espera', value: `Até a data do campo ${ctx.fieldLabel?.(stage.config?.dateField) ?? stage.config?.dateField ?? '—'}` }
      : { label: 'Duração', value: durationText(stage.config?.duration ?? 'P1D') }] }
  } else if (stage.type === 'end') {
    const result = stage.config?.result ?? shapeOf(stage)?.result ?? 'concluido'
    const rows = [{ label: 'Resultado', value: ctx.endResults?.find((r) => r.key === result)?.label ?? result }]
    if (shapeOf(stage)?.terminate) rows.push({ label: 'Encerramento', value: 'Encerra a solicitação' })
    extra = { heading: 'Resultado', rows }
  }

  const origins: DetailOrigin[] = []
  for (const source of ctx.stages) {
    for (const t of source.outgoing) {
      if (t.target !== stage.key) continue
      let support = ''
      if (returnIds.has(t.elementId)) support = `Retorno “${t.label ?? ''}”`
      else if (source.type === 'parallel_gateway') {
        const others = source.outgoing.filter((o) => o.elementId !== t.elementId).map((o) => o.targetName ?? byKey.get(o.target)?.name ?? '')
        if (others.filter(Boolean).length) support = `Começa junto com ${humanList(others.filter(Boolean))}`
      }
      origins.push({ name: source.name, glyph: glyphFor(source.type, shapeOf(source), hasTerminate), support })
    }
  }

  // Depois: se a única saída vai para uma decisão (ou caminhos paralelos), lista os caminhos dela
  const next = stage.outgoing.length === 1 ? byKey.get(stage.outgoing[0].target) : null
  const viaGateway = !!next && isGatewayType(next.type)
  const after = (viaGateway ? next!.outgoing : stage.outgoing).map(pathOf)

  return {
    key: stage.key,
    elementId: stage.elementId,
    type: stage.type,
    title: stage.name,
    number: shapeOf(stage)?.number ?? null,
    laneName: ctx.groupName(stage.lane),
    who,
    extra,
    origins,
    afterTitle: viaGateway ? `Depois: ${next!.name}` : 'Depois',
    after,
    canOpenForm: stage.type === 'user_task' && !!stage.form,
  }
}

// ---------- posição e zoom ----------

/** Margem à esquerda no modo Editar: paleta de 176 px + 12 de margem + folga. */
export const PALETTE_MARGIN = 200
export const MIN_ZOOM = 0.25
export const MAX_ZOOM = 2
export const STEP_ZOOM = 0.1
export const READABLE_ZOOM = 0.75

export const clampZoom = (value: number) => Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, Math.round(value * 100) / 100))

/** Novo `x`/`y` do viewbox para que o elemento apareça inteiro (com margem), sem mexer no zoom. Null se já aparece. */
export function revealViewbox(
  vb: { x: number; y: number; width: number; height: number; scale: number },
  el: { x: number; y: number; width: number; height: number },
  options: { margin?: number; leftInset?: number } = {},
): { x: number; y: number } | null {
  const m = (options.margin ?? 28) / vb.scale
  const inset = (options.leftInset ?? 0) / vb.scale
  let { x, y } = vb
  if (el.x - m < vb.x + inset || el.x + el.width + m > vb.x + vb.width) x = el.x + el.width / 2 - inset - (vb.width - inset) / 2
  if (el.y - m < vb.y || el.y + el.height + m > vb.y + vb.height) y = el.y + el.height / 2 - vb.height / 2
  return x !== vb.x || y !== vb.y ? { x, y } : null
}

// ---------- espaço livre para um elemento novo (inclusão pelo teclado) ----------

interface Box { x: number; y: number; width: number; height: number }

/**
 * Posição livre mais próxima do centro da área visível, fora da paleta, dentro de uma só raia e sem tocar
 * em outras formas, rótulos ou caminhos. Sem espaço, devolve o centro da área visível.
 */
export function findFreeSpot(input: {
  viewbox: Box & { scale: number }
  leftInset: number
  pool: Box
  lanes: Box[]
  blockers: Box[]
  connections: { x: number; y: number }[][]
  width: number
  height: number
}): { x: number; y: number } {
  const { viewbox: vb, width: w, height: h } = input
  const pad = 24
  const area = {
    x1: Math.max(vb.x + (input.leftInset + 16) / vb.scale, input.pool.x + 70),
    y1: Math.max(vb.y + 16 / vb.scale, input.pool.y + 8),
    x2: Math.min(vb.x + vb.width - 16 / vb.scale, input.pool.x + input.pool.width - 8),
    y2: Math.min(vb.y + vb.height - 16 / vb.scale, input.pool.y + input.pool.height - 8),
  }
  const center = { x: (area.x1 + area.x2) / 2, y: (area.y1 + area.y2) / 2 }
  const hitsBlocker = (r: { x1: number; y1: number; x2: number; y2: number }) => input.blockers.some((b) => r.x1 < b.x + b.width + pad && r.x2 > b.x - pad && r.y1 < b.y + b.height + pad && r.y2 > b.y - pad)
  const hitsConnection = (r: { x1: number; y1: number; x2: number; y2: number }) => input.connections.some((points) => points.some((p, i) => {
    const q = points[i + 1]
    return !!q && r.x1 - 8 < Math.max(p.x, q.x) && r.x2 + 8 > Math.min(p.x, q.x) && r.y1 - 8 < Math.max(p.y, q.y) && r.y2 + 8 > Math.min(p.y, q.y)
  }))
  const inOneLane = (r: { y1: number; y2: number }) => !input.lanes.length || input.lanes.some((l) => r.y1 >= l.y + 8 && r.y2 <= l.y + l.height - 8)
  let best: { x: number; y: number; d: number } | null = null
  for (let y = area.y1 + h / 2; y <= area.y2 - h / 2; y += 20) {
    for (let x = area.x1 + w / 2; x <= area.x2 - w / 2; x += 20) {
      const r = { x1: x - w / 2, y1: y - h / 2, x2: x + w / 2, y2: y + h / 2 }
      if (!inOneLane(r) || hitsBlocker(r) || hitsConnection(r)) continue
      const d = (x - center.x) ** 2 + (y - center.y) ** 2
      if (!best || d < best.d) best = { x, y, d }
    }
  }
  return best ? { x: best.x, y: best.y } : center
}
