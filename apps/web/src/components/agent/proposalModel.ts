/**
 * Pré-visualização da proposta do agente: monta, só na tela, o grafo "rascunho + proposta" e as marcas
 * (nova, alterada, removida). Nunca escreve no rascunho nem no schema: parte de uma cópia de leitura.
 */
import type { AiChange, AiFieldPreview, AiProposalItem, Stage, Version } from '@/api/types'
import type { DiagramLayoutInput } from '../diagram/layout'

export type StageMarks = Record<string, AiChange>
/** propriedades editáveis na proposta, na ordem em que aparecem */
export const PROP_LABEL: Record<string, string> = { label: 'Rótulo', description: 'Descrição', placeholder: 'Dica do campo', required: 'Obrigatório', name: 'Nome', sla: 'Prazo', options: 'Opções', validate: 'Validação', visible: 'Regra de exibição', calculation: 'Fórmula' }
export interface PropDiff { prop: string; title: string; before: string; after: string }
export function validationText(value: AiFieldPreview['validate'] | null): string {
  if (!value || !Object.keys(value).length) return 'Sem validação'
  const labels: Record<string, string> = { minLength: 'mínimo de caracteres', maxLength: 'máximo de caracteres', min: 'mínimo', max: 'máximo' }
  return Object.entries(value).map(([key, n]) => `${labels[key] ?? key}: ${n}`).join('; ')
}
const show = (prop: string, v: unknown): string => {
  if (prop === 'options') return Array.isArray(v) ? v.map(o => o.label).join(', ') : 'Sem opções'
  if (prop === 'validate') return validationText(v as AiFieldPreview['validate'])
  if (['visible', 'calculation'].includes(prop) && v == null) return 'Sem regra'
  return prop === 'sla' ? (v && typeof v === 'object' && 'text' in v ? String(v.text) : 'Sem prazo') : prop === 'required' ? (v ? 'sim' : 'não') : typeof v === 'string' && v === '' ? '(vazio)' : String(v ?? '(vazio)')
}
/** antes e depois de um item "changed" (campo ou etapa), pronto para mostrar em texto */
export function propDiffs(item: AiProposalItem): PropDiff[] {
  const p = item.preview
  const before = (p.before && !Array.isArray(p.before) ? p.before : {}) as Record<string, unknown>
  const after = (p.after && !Array.isArray(p.after) ? p.after : {}) as Record<string, unknown>
  return (p.changes ?? []).filter((c) => c in before || c in after).map((c) => ({ prop: c, title: PROP_LABEL[c] ?? c, before: show(c, before[c]), after: show(c, after[c]) }))
}

/** B07: o texto de uma referência já aparece em "O que depende disto"; não o repita em "Falta decidir" (revisão de 11/12). */
export function distinctPending(item: Pick<AiProposalItem, 'pending' | 'preview'>): string[] {
  const refs = new Set((item.preview.references ?? []).map((r) => r.text.trim()))
  return (item.pending ?? []).filter((t) => !refs.has(t.trim()))
}
export interface ProposalGraph {
  input: DiagramLayoutInput
  stageMarks: StageMarks
  /** chave do caminho no layout: `${origem}>${destino}` */
  flowMarks: Record<string, AiChange>
  /** etapas e caminhos de itens que a pessoa desmarcou: aparecem esmaecidos */
  dimmed: Set<string>
  /** etapa (ou caminho) do item em foco */
  focus: string | null
  /** etapas existentes renomeadas pela proposta: nome de antes (o desenho mostra o novo) */
  renamed: Record<string, string>
  /** etapas de integração novas: nome da operação escolhida, ou null quando a proposta não escolheu */
  integrations: Record<string, string | null>
  /**
   * B14: etapas de subprocesso (símbolo de "chamar fluxo"). As da proposta trazem o fluxo chamado (null = não escolhido) e se a etapa
   * espera; as que já existem no rascunho só ganham o símbolo (null).
   */
  calls: Record<string, { flowName: string | null; wait: boolean } | null>
  /** B14: etapas de aprovação por várias pessoas (marca de várias instâncias); proposed = a proposta cria ou muda a aprovação */
  approvals: Record<string, { mode: 'parallel' | 'sequential'; proposed: boolean }>
}

const flowKey = (src: string, tgt: string, label?: string | null) => `${src}>${tgt}${label ? `|${label}` : ''}`

export function layoutTypeOf(kind: string | undefined): string {
  const k = (kind ?? '').toLowerCase()
  if (k.includes('gateway') || k.includes('decision') || k.includes('decisao')) return 'exclusive_gateway'
  if (k.includes('service') || k.includes('integra')) return 'service_task'
  if (k.includes('timer')) return 'timer'
  if (k === 'end' || k.includes('fim')) return 'end'
  return 'user_task'
}

const KEY_OF_NEW = /^new:/
/** Itens que a pessoa vê na pré-visualização do diagrama (tudo que não é só campo de formulário ou texto). */
export const touchesDiagram = (item: AiProposalItem) => item.type !== 'text'

export function buildProposalGraph(
  version: Version,
  items: AiProposalItem[],
  selected: string[],
  focusId: string | null,
  laneName: (key: string) => string = (k) => k,
): ProposalGraph {
  const sorted = [...version.stages].sort((a, b) => a.position - b.position)
  const lanes: { key: string; name: string }[] = []
  for (const s of sorted) {
    const key = s.lane ?? ''
    if (key && !lanes.some((l) => l.key === key)) lanes.push({ key, name: laneName(key) })
  }
  if (!lanes.length) lanes.push({ key: '__processo', name: 'Processo' })
  const firstLane = lanes[0].key
  const laneOf = (s: Stage) => s.lane || firstLane

  const stages: DiagramLayoutInput['stages'] = sorted.map((s) => ({ key: s.key, name: s.name, type: s.type, lane: laneOf(s) }))
  const stageIndex = new Map(stages.map((s) => [s.key, s]))
  const byName = new Map(stages.map((s) => [s.name, s.key]))
  const flows = new Map<string, DiagramLayoutInput['flows'][number]>()
  for (const s of sorted) {
    for (const t of s.outgoing) {
      if (!stageIndex.has(t.target)) continue
      const label = t.label || t.conditionText || null
      flows.set(flowKey(s.key, t.target, label), { id: `f:${flowKey(s.key, t.target, label)}`, src: s.key, tgt: t.target, label, default: t.isDefault })
    }
  }

  const stageMarks: StageMarks = {}
  const renamed: Record<string, string> = {}
  const integrations: Record<string, string | null> = {}
  const calls: ProposalGraph['calls'] = {}
  const approvals: ProposalGraph['approvals'] = {}
  const modeOf = (mode: string | undefined) => (mode === 'sequential' ? 'sequential' : 'parallel') as 'parallel' | 'sequential'
  // o rascunho já pode ter subprocessos e aprovações por várias pessoas: o desenho usa o mesmo símbolo do editor
  for (const s of sorted) {
    if (s.type === 'service_task' && s.config?.callFlow) calls[s.key] = null
    if (s.type === 'user_task' && s.config?.multiApproval) approvals[s.key] = { mode: modeOf(s.config.multiApproval.mode), proposed: false }
  }
  const flowMarks: Record<string, AiChange> = {}
  const dimmed = new Set<string>()
  const onItem = (item: AiProposalItem, id: string) => { if (!selected.includes(item.id)) dimmed.add(id) }
  let focus: string | null = null
  const focused = (item: AiProposalItem, id: string) => { if (item.id === focusId) focus = id }

  const addStage = (key: string, name: string, kind: string | undefined, lane: string) => {
    if (stageIndex.has(key)) return
    const s = { key, name, type: layoutTypeOf(kind), lane }
    stages.push(s)
    stageIndex.set(key, s)
    byName.set(name, key)
  }
  const resolve = (key?: string | null, name?: string | null) => (key && stageIndex.has(key) ? key : name ? byName.get(name) ?? null : null)
  const addFlow = (src: string | null, tgt: string | null, label: string | null, change: AiChange, item: AiProposalItem) => {
    if (!src || !tgt || !stageIndex.has(src) || !stageIndex.has(tgt)) return
    const k = flowKey(src, tgt, label)
    const existing = flows.get(k) ?? [...flows.values()].find((f) => f.src === src && f.tgt === tgt && (change !== 'new' || (f.label ?? null) === (label ?? null)))
    const id = existing?.id ?? `f:${k}`
    if (!existing) flows.set(k, { id, src, tgt, label, default: false })
    flowMarks[id] = change
    onItem(item, id)
    focused(item, id)
  }

  // 1) etapas novas primeiro: as rotas e as decisões podem apontar para elas
  for (const item of items) {
    const p = item.preview
    if (item.type !== 'stage' || item.change !== 'new' || !p.stageKey) continue
    const after = p.afterStageKey ? stageIndex.get(p.afterStageKey) : null
    addStage(p.stageKey, p.name ?? item.label, p.kind, after?.lane ?? firstLane)
    stageMarks[p.stageKey] = 'new'
    // B14: subprocesso continua service_task, mas chama outro fluxo em vez de uma integração
    if (p.config?.callFlow) calls[p.stageKey] = { flowName: p.config.callFlow.flowName ?? null, wait: p.config.callFlow.wait !== false }
    else if (layoutTypeOf(p.kind) === 'service_task') integrations[p.stageKey] = p.config && 'operation' in p.config ? (p.config.operation?.label ?? null) : null
    if (p.config?.multiApproval) approvals[p.stageKey] = { mode: modeOf(p.config.multiApproval.mode), proposed: true }
    onItem(item, p.stageKey)
    if (p.afterStageKey && stageIndex.has(p.afterStageKey)) addFlow(p.afterStageKey, p.stageKey, null, 'new', item)
    focused(item, p.stageKey)
  }
  // 2) o resto: alterações, remoções, rotas e decisões
  for (const item of items) {
    const p = item.preview
    if (item.type === 'stage' && item.change !== 'new') {
      const key = resolve(p.stageKey, p.name)
      if (!key) continue
      // etapa existente renomeada: continua a mesma etapa (chave real), só com o nome novo
      const current = stageIndex.get(key)
      if (item.change === 'changed' && current && p.name && p.name !== current.name) { renamed[key] = current.name; current.name = p.name; byName.set(p.name, key) }
      // B14: a tarefa passa a ser (ou continua) aprovação por várias pessoas: o desenho ganha a marca no modo de depois
      const approval = item.change === 'changed' && p.after && !Array.isArray(p.after) && 'multiApproval' in p.after ? p.after.multiApproval : null
      if (approval) approvals[key] = { mode: modeOf(approval.mode), proposed: true }
      stageMarks[key] = item.change
      onItem(item, key)
      focused(item, key)
      if (item.change === 'removed') {
        for (const f of flows.values()) if (f.src === key || f.tgt === key) { flowMarks[f.id] = 'removed'; onItem(item, f.id) }
        for (const route of p.reconnect ?? []) addFlow(resolve(null, route.fromName), resolve(null, route.toName), null, 'new', item)
      }
    } else if (item.type === 'route') {
      addFlow(resolve(p.fromKey, p.fromName), resolve(p.toKey, p.toName), null, item.change, item)
    } else if (item.type === 'condition') {
      const src = resolve(p.stageKey)
      if (!src) continue
      const after = Array.isArray(p.after) ? p.after : []
      const before = Array.isArray(p.before) ? p.before : []
      const same = (a: { label: string; toName: string }, b: { label: string; toName: string }) => a.label === b.label && a.toName === b.toName
      for (const leg of after) {
        if (!before.some((b) => same(b, leg))) addFlow(src, resolve(null, leg.toName), leg.label, before.length ? 'changed' : 'new', item)
      }
      for (const leg of before) {
        if (after.some((a) => same(a, leg))) continue
        const tgt = resolve(null, leg.toName)
        const old = [...flows.values()].find((f) => f.src === src && f.tgt === tgt)
        if (old) { flowMarks[old.id] = 'removed'; onItem(item, old.id) }
      }
      if (!stageMarks[src]) stageMarks[src] = 'changed'
    } else if (item.type === 'form_field' || item.type === 'assignee') {
      const key = resolve(p.stageKey, p.stageName)
      if (key && !stageMarks[key]) { stageMarks[key] = 'changed'; onItem(item, key) }
      if (key) focused(item, key)
    }
  }
  for (const [key, change] of Object.entries(stageMarks)) if (KEY_OF_NEW.test(key) && change !== 'new') delete stageMarks[key]

  return {
    input: { pool: version.catalog.name, lanes, stages, flows: [...flows.values()] },
    stageMarks, flowMarks, dimmed, focus, renamed, integrations, calls, approvals,
  }
}

/** Campos do formulário da etapa com a marca de "novo" do campo proposto (board 22). */
export interface FormPreviewField extends AiFieldPreview { change: AiChange | null; dimmed: boolean; diffs?: PropDiff[] }
export function buildFormPreview(
  existing: (Omit<AiFieldPreview, 'required'> & { required?: boolean })[],
  items: AiProposalItem[],
  stageKey: string | null,
  selected: string[],
): FormPreviewField[] {
  const fields: FormPreviewField[] = existing.map((f) => ({ key: f.key, label: f.label, type: f.type, required: !!f.required, change: null, dimmed: false }))
  for (const item of items) {
    const p = item.preview
    if (item.type !== 'form_field' || !p.field || (stageKey && p.stageKey !== stageKey)) continue
    const dimmed = !selected.includes(item.id)
    const at = fields.findIndex((f) => f.key === p.field!.key)
    if (item.change === 'removed') { const removed: FormPreviewField = { ...p.field, change: 'removed', dimmed }; if (at >= 0) fields[at] = removed; else fields.push(removed); continue }
    const next: FormPreviewField = { ...p.field, required: !!p.field.required, change: item.change, dimmed, ...(item.change === 'changed' ? { diffs: propDiffs(item) } : {}) }
    if (at >= 0) fields[at] = next
    else fields.push(next)
  }
  return fields
}
