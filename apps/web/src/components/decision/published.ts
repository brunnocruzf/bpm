import { api } from '@/api/http'
import type { DecisionTableDetail } from './types'

/**
 * A regra como o fluxo a usa: sempre a versão publicada, nunca o rascunho.
 * Devolve null se a regra ainda não tem versão publicada.
 */
export function publishedView(detail: DecisionTableDetail): DecisionTableDetail | null {
  const p = detail.published
  if (!p) return null
  return { ...detail, inputs: p.inputs, output: p.output, rows: p.rows, defaultRow: p.defaultRow, results: p.results ?? [], publishedVersion: p.version }
}

export async function loadPublishedDecisionTable(id: string): Promise<DecisionTableDetail | null> {
  return publishedView(await api<DecisionTableDetail>(`/admin/decision-tables/${id}`))
}
