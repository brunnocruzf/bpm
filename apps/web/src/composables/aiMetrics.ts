/**
 * Medição do agente (F01, B01): períodos, formatação dos números e leitura do preço digitado.
 * Funções puras, sem rede: a tela só mostra o que o servidor devolve.
 */
import type { AiAgentCost, AiAgentMetrics, AiCurrency } from '@/api/types'

export const MAX_RANGE_DAYS = 400
export const PRESETS = [7, 30, 90] as const

const pad = (n: number) => String(n).padStart(2, '0')
/** "2026-12-09" no fuso local (a data do período não pode virar o dia anterior) */
export const isoDay = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
const parseDay = (iso: string) => { const [y, m, d] = iso.split('-').map(Number); return new Date(y, m - 1, d) }
/** "09/12/2026" */
export const dayBr = (iso: string) => iso.slice(0, 10).split('-').reverse().join('/')
/** "09/12" */
export const dayShort = (iso: string) => dayBr(iso).slice(0, 5)

/** últimos N dias contando hoje (30 dias: de hoje-29 até hoje) */
export function presetRange(days: number, today = new Date()): { from: string; to: string } {
  const from = new Date(today.getFullYear(), today.getMonth(), today.getDate() - (days - 1))
  return { from: isoDay(from), to: isoDay(today) }
}
/** dias do intervalo, contando as duas pontas */
export function daysInRange(from: string, to: string): number {
  return Math.round((parseDay(to).getTime() - parseDay(from).getTime()) / 86_400_000) + 1
}
/** erro do período personalizado, ou '' quando vale (o servidor também recusa mais de 400 dias) */
export function rangeError(from: string, to: string): string {
  if (!from || !to) return 'Informe as duas datas.'
  const n = daysInRange(from, to)
  if (n < 1) return 'A data final não pode ser anterior à inicial.'
  if (n > MAX_RANGE_DAYS) return `O período pode ter no máximo ${MAX_RANGE_DAYS} dias. Este tem ${n}.`
  return ''
}

export interface DayBar { date: string; requests: number; applied: number }
/** todos os dias do período, com zero onde não houve pedido (a API devolve só os dias com pedidos) */
export function fillDays(m: Pick<AiAgentMetrics, 'period' | 'byDay'>): DayBar[] {
  const byDate = new Map(m.byDay.map((d) => [d.date.slice(0, 10), d]))
  const out: DayBar[] = []
  const end = parseDay(m.period.to.slice(0, 10))
  for (let d = parseDay(m.period.from.slice(0, 10)); d <= end; d = new Date(d.getFullYear(), d.getMonth(), d.getDate() + 1)) {
    const iso = isoDay(d)
    const hit = byDate.get(iso)
    out.push({ date: iso, requests: hit?.requests ?? 0, applied: hit?.applied ?? 0 })
  }
  return out
}

const num = new Intl.NumberFormat('pt-BR')
const dec = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 2 })
export const fmtInt = (n: number) => num.format(n)
/** "63%"; sem divisor (null) mostra "—" */
export const fmtPct = (r: number | null | undefined) => (r == null ? '—' : `${Math.round(r * 100)}%`)
/** "3,9 mi", "710 mil", "850" */
export function fmtTokens(n: number): string {
  if (n >= 1_000_000) return `${dec.format(n / 1_000_000)} mi`
  if (n >= 10_000) return `${num.format(Math.round(n / 1000))} mil`
  return num.format(n)
}
/** "6 s", "8,4 s", "2 min"; sem dado mostra "—" */
export function fmtDuration(ms: number | null | undefined): string {
  if (ms == null) return '—'
  const s = ms / 1000
  if (s >= 120) return `${Math.round(s / 60)} min`
  return `${Number.isInteger(s) ? s : s.toFixed(1).replace('.', ',')} s`
}
/** "R$ 111,75"; custo nulo (falta preço) mostra "—" */
export function fmtMoney(cost: AiAgentCost | undefined): string {
  if (!cost) return '—'
  return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: cost.currency }).format(cost.amount)
}
export const CURRENCY_LABEL: Record<AiCurrency, string> = { BRL: 'BRL (R$)', USD: 'USD (US$)' }

/** "Anthropic · claude-sonnet-5-5": o provedor vem como id; o modelo pode ser nulo em conversas antigas */
export function modelLabel(provider: string, model: string | null, labels: Record<string, string>): string {
  const p = labels[provider] ?? provider
  return model ? `${p} · ${model}` : p
}

/** Preço digitado ("15,00", "15.5", "1.234,50") → número; vazio = null; inválido ou fora de 0 a 1.000.000 = NaN. */
export function parsePrice(text: string): number | null {
  const t = text.trim().replace(/\s/g, '')
  if (!t) return null
  const normalized = t.includes(',') ? t.replace(/\./g, '').replace(',', '.') : t
  if (!/^\d+(\.\d+)?$/.test(normalized)) return Number.NaN
  const n = Number(normalized)
  return n >= 0 && n <= 1_000_000 ? n : Number.NaN
}
/** 15 → "15,00"; null → "" */
export const fmtPrice = (n: number | null | undefined) => (n == null ? '' : n.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 6 }))

// ---------- medição ampliada (F07: ferramentas B10, autocorreção B11, cache e contexto B13, aplicação automática B17) ----------

/** A API anterior ao B10–B17 não manda os blocos novos: nesse caso a tela mostra só a medição do F01. */
export const hasExtendedMetrics = (m: AiAgentMetrics) =>
  m.tools !== undefined || m.context !== undefined || m.cacheHitRate !== undefined || m.selfCorrected !== undefined || m.totals.autoApplied !== undefined

export interface ExtendedMetrics {
  cacheHitRate: number | null
  cacheRead: number
  cacheWrite: number
  contextAvg: number | null
  contextMax: number | null
  compacted: number
  toolCalls: number
  topTools: { name: string; count: number }[]
  selfCorrected: number
  correctionRate: number | null
  autoApplied: number
  autoUndone: number
  autoUndoRate: number | null
  manualApplied: number
  manualUndone: number
  manualUndoRate: number | null
  /** período sem cache, ferramenta, autocorreção nem compactação: os dois primeiros blocos dão lugar ao aviso "Sem chamadas de ferramenta nem correções" */
  quiet: boolean
}

/** Normaliza os campos novos (opcionais no tipo) para a tela; as contagens das manuais saem dos totais, que incluem as automáticas. */
export function extendedMetrics(m: AiAgentMetrics): ExtendedMetrics {
  const cacheRead = m.tokens.cacheRead ?? 0
  const cacheWrite = m.tokens.cacheWrite ?? 0
  const toolCalls = m.tools?.calls ?? 0
  const selfCorrected = m.selfCorrected ?? 0
  const correctionRate = m.correctionSuccessRate ?? null
  const compacted = m.context?.compactedRequests ?? 0
  const autoApplied = m.totals.autoApplied ?? 0
  const autoUndone = m.totals.autoUndone ?? 0
  return {
    cacheHitRate: m.cacheHitRate ?? null, cacheRead, cacheWrite,
    contextAvg: m.context?.avgTokens ?? null, contextMax: m.context?.maxTokens ?? null, compacted,
    toolCalls, topTools: m.tools?.byName ?? [],
    selfCorrected, correctionRate,
    autoApplied, autoUndone, autoUndoRate: m.rates.autoUndoRate ?? null,
    manualApplied: Math.max(0, m.totals.applied - autoApplied), manualUndone: Math.max(0, m.totals.undone - autoUndone), manualUndoRate: m.rates.manualUndoRate ?? null,
    quiet: cacheRead === 0 && cacheWrite === 0 && toolCalls === 0 && selfCorrected === 0 && correctionRate == null && compacted === 0,
  }
}

/**
 * Sem preço de cache o custo estimado não conta os tokens de cache (o servidor soma só o que tem preço):
 * avisa quando houve leitura ou gravação de cache sem o preço correspondente.
 */
export function cachePriceMissing(ext: Pick<ExtendedMetrics, 'cacheRead' | 'cacheWrite'>, prices: { read?: number | null; write?: number | null }): boolean {
  return (ext.cacheRead > 0 && prices.read == null) || (ext.cacheWrite > 0 && prices.write == null)
}

/** Nomes das ferramentas de leitura do B10 em português; um nome desconhecido aparece como veio. */
const TOOL_LABEL: Record<string, string> = {
  get_stage: 'Ler etapa',
  get_validation: 'Ler a validação',
  list_flows: 'Listar fluxos',
  list_form_packages: 'Listar pacotes de formulário',
  list_groups: 'Listar grupos',
  list_operations: 'Listar operações de integração',
  list_decision_tables: 'Listar regras de decisão',
  search_docs: 'Buscar na base de conhecimento',
}
export const toolLabel = (name: string) => TOOL_LABEL[name] ?? name
