import type { FormSchema, HistoryItem } from '@/api/types'
import { fmtDayNum, fmtTime } from './format'

const sameDay = (a: Date, b: Date) => a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate()

/** "Hoje, 11/11/2026", "Ontem, 10/11/2026" ou só a data. */
export function dayLabel(iso: string, now = new Date()): string {
  const d = new Date(iso)
  const yesterday = new Date(now)
  yesterday.setDate(now.getDate() - 1)
  if (sameDay(d, now)) return `Hoje, ${fmtDayNum(d)}`
  if (sameDay(d, yesterday)) return `Ontem, ${fmtDayNum(d)}`
  return fmtDayNum(d)
}

/** "hoje, 14:51", "ontem, 17:05" ou "09/11/2026, 10:03": para frases corridas. */
export function whenLabel(iso: string, now = new Date()): string {
  const d = new Date(iso)
  const yesterday = new Date(now)
  yesterday.setDate(now.getDate() - 1)
  const day = sameDay(d, now) ? 'hoje' : sameDay(d, yesterday) ? 'ontem' : fmtDayNum(d)
  return `${day}, ${fmtTime(d)}`
}

/**
 * O servidor manda o resumo sem horário; a hora entra no fuso de quem lê, a partir de `reverts` e `restoredTo`:
 * "Desfez a alteração: ..." vira "Desfez a alteração de 14:40: ..." e "Voltou o rascunho ao estado" vira "... ao estado de 14:51".
 */
export function composeSummary(item: Pick<HistoryItem, 'summary' | 'reverts' | 'restoredTo'>): string {
  const text = item.summary
  if (item.reverts && /^(Desfez|Refez) a alteração(?! de \d)/.test(text)) return text.replace(/^(Desfez|Refez) a alteração/, `$1 a alteração de ${fmtTime(item.reverts.at)}`)
  if (item.restoredTo && /^Voltou o rascunho ao estado(?! de \d)/.test(text)) return text.replace(/^Voltou o rascunho ao estado/, `Voltou o rascunho ao estado de ${fmtTime(item.restoredTo.at)}`)
  return text
}

/** "Agente: aplicou 4 mudanças…": o prefixo vai em negrito na lista (board 24). */
export function splitAgentSummary(text: string): { lead: string; rest: string } | null {
  const m = /^(Agente:)\s*(.*)$/.exec(text)
  return m ? { lead: m[1], rest: m[2] } : null
}

export const AREA_LABEL: Record<string, { label: string; tone: string }> = {
  stage: { label: 'Etapa', tone: 'brand' },
  form: { label: 'Formulário', tone: 'blue' },
  diagram: { label: 'Diagrama', tone: 'violet' },
  edit: { label: 'Edição', tone: 'neutral' },
  agent: { label: 'Agente', tone: 'brand' },
  history: { label: 'Histórico', tone: 'neutral' },
}

// ---------- desfazer ainda não salvo (só no navegador) ----------

type Comp = { key?: string; label?: string; components?: Comp[]; columns?: { components?: Comp[] }[] }

function flatten(list: Comp[] | undefined, out = new Map<string, Comp>()) {
  for (const c of list ?? []) {
    if (c.key) out.set(c.key, c)
    flatten(c.components, out)
    for (const col of c.columns ?? []) flatten(col.components, out)
  }
  return out
}

const nameOf = (c: Comp) => c.label || c.key || 'sem nome'

/** Frase curta do que mudou entre dois schemas, para a dica do Desfazer ("adicionou o campo NF"). */
export function describeSchemaChange(prev: FormSchema | null, next: FormSchema | null): string {
  const before = flatten(prev?.components)
  const after = flatten(next?.components)
  const added = [...after.keys()].filter((k) => !before.has(k))
  const removed = [...before.keys()].filter((k) => !after.has(k))
  if (added.length === 1 && !removed.length) return `adicionou o campo ${nameOf(after.get(added[0])!)}`
  if (added.length > 1 && !removed.length) return `adicionou ${added.length} campos`
  if (removed.length === 1 && !added.length) return `removeu o campo ${nameOf(before.get(removed[0])!)}`
  if (removed.length > 1 && !added.length) return `removeu ${removed.length} campos`
  if (added.length || removed.length) return 'alterou os campos do formulário'
  for (const [k, c] of after) {
    const old = before.get(k)
    if (old && JSON.stringify({ ...old, components: undefined, columns: undefined }) !== JSON.stringify({ ...c, components: undefined, columns: undefined })) {
      return old.label !== c.label ? `renomeou o campo ${nameOf(old)} para ${nameOf(c)}` : `alterou o campo ${nameOf(c)}`
    }
  }
  return 'mudou a ordem dos campos'
}

/**
 * Pilha de snapshots do schema de um formulário, até salvar: guarda o estado salvo como base e cada mudança do construtor.
 * Limite de 50 snapshots; ao passar, descarta o mais antigo.
 */
export class FormUndoStack {
  private snaps: FormSchema[] = []
  private index = -1
  private limit: number
  constructor(base: FormSchema, limit = 50) {
    this.limit = limit
    this.snaps = [JSON.parse(JSON.stringify(base))]
    this.index = 0
  }

  get current(): FormSchema { return this.snaps[this.index] }
  get canUndo() { return this.index > 0 }
  get canRedo() { return this.index < this.snaps.length - 1 }
  /** posição do estado salvo na pilha (-1 se já saiu pelo limite) */
  private baseIndex = 0
  /** o schema atual é o salvo? */
  get atBase() { return this.index === this.baseIndex }

  /** Mudança do construtor. Devolve false se for igual ao estado atual (eco de um desfazer). */
  push(schema: FormSchema): boolean {
    const copy = JSON.parse(JSON.stringify(schema)) as FormSchema
    if (JSON.stringify(copy) === JSON.stringify(this.current)) return false
    this.snaps = [...this.snaps.slice(0, this.index + 1), copy]
    this.index = this.snaps.length - 1
    if (this.snaps.length > this.limit) {
      this.snaps.shift()
      this.index--
      this.baseIndex--
    }
    return true
  }

  undoLabel(): string | null { return this.canUndo ? describeSchemaChange(this.snaps[this.index - 1], this.snaps[this.index]) : null }
  redoLabel(): string | null { return this.canRedo ? describeSchemaChange(this.snaps[this.index], this.snaps[this.index + 1]) : null }

  undo(): FormSchema | null { return this.canUndo ? JSON.parse(JSON.stringify(this.snaps[--this.index])) : null }
  redo(): FormSchema | null { return this.canRedo ? JSON.parse(JSON.stringify(this.snaps[++this.index])) : null }
}
