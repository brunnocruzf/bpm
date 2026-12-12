import type { SearchResult } from '@/api/types'

/** Busca global (M11): o servidor exige pelo menos 3 caracteres depois do trim. */
export const SEARCH_MIN = 3
export const SEARCH_MIN_TEXT = 'Digite pelo menos 3 caracteres para buscar.'

/** Coluna "Encontrado em": o rótulo do que casou com o termo. */
export function matchLabel(r: SearchResult) {
  if (!r.match) return '—'
  if (r.match.kind === 'number') return 'Protocolo'
  if (r.match.kind === 'requester') return 'Solicitante'
  return `${r.match.label ?? 'Campo'}: ${r.match.value}`
}

/** Linha do resultado no topo: "Protocolo · aberta por Fábio — Fiscal". */
export const resultCaption = (r: SearchResult) => `${matchLabel(r)} · aberta por ${r.requesterName}`

export const flowCaption = (name: string, running: number) =>
  `${name} · ${running === 0 ? 'nenhuma solicitação em andamento' : running === 1 ? '1 solicitação em andamento' : `${running} solicitações em andamento`}`

export const resultCount = (total: number, capped = false) => (capped ? `mais de ${total} resultados` : total === 1 ? '1 resultado' : `${total} resultados`)
