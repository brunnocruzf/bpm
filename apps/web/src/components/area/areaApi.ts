/**
 * Áreas do catálogo (N31): excluir com destino e renomear. A área é só um rótulo de texto no fluxo, sem vínculo com acesso.
 * O servidor decide tudo (permissão `settingsManage`, última área, Todas/Outros, conflito); a tela só pede e mostra.
 */
import { api, ApiError } from '@/api/http'

export const OTHER_AREA = 'Outros'
export const ALL_AREAS = 'Todas'

export interface AreaCounts { total: number; published: number; building: number; archived: number; withDraft: number }
export interface AreaSummary { name: string; counts: AreaCounts; snapshot: string }
export interface AreaFlow {
  key: string
  name: string
  published: { version: number } | null
  draft: { version: number } | null
  /** nunca publicado */
  building: boolean
  archived: boolean
  /** só no 409: o fluxo que entrou na área enquanto a janela estava aberta */
  isNew?: boolean
}
export interface AreaDeleteResult { moved: number; destination: string | null }
export interface AreaRenameResult { moved: number; name: string }

const path = (area: string) => `/admin/catalog/areas/${encodeURIComponent(area)}`

export const areaApi = {
  list: () => api<{ data: AreaSummary[]; other: { counts: AreaCounts; snapshot: string } }>('/admin/catalog/areas'),
  flows: (area: string) => api<{ data: AreaFlow[]; counts: AreaCounts; snapshot: string }>(`${path(area)}/flows`),
  remove: (area: string, destination: string | null, snapshot: string) => api<AreaDeleteResult>(path(area), { method: 'DELETE', body: { destination, snapshot } }),
  rename: (area: string, name: string, snapshot: string) => api<AreaRenameResult>(path(area), { method: 'PATCH', body: { name, snapshot } }),
  /** a lista de áreas guarda só as áreas do menu (sem Outros); criar continua como antes */
  create: (current: string[], name: string) => api('/admin/settings/categories', { method: 'PUT', body: { items: [...current, name] } }),
}

/** "4 fluxos", "1 fluxo", "sem fluxos" */
export function flowsLabel(n: number): string {
  if (!n) return 'sem fluxos'
  return n === 1 ? '1 fluxo' : `${n} fluxos`
}

/** "Outros (fluxos sem área)" no seletor; o valor enviado é só "Outros" */
export const OTHER_OPTION_LABEL = 'Outros (fluxos sem área)'

export type AreaFailure =
  | { kind: 'conflict'; counts: AreaCounts | null; flows: AreaFlow[]; snapshot: string; message: string }
  | { kind: 'rejected'; code: string; message: string; errors: Record<string, string[]> }
  | { kind: 'failed'; message: string; correlationId?: string }

/** Classifica o erro da exclusão para a janela: 409 (contagem mudou), 422 (regra) ou falha (nada mudou). */
export function classifyAreaError(e: unknown): AreaFailure {
  if (e instanceof ApiError) {
    const p = e.problem
    if (e.status === 409 && p.code === 'area_changed') {
      return { kind: 'conflict', counts: (p.counts as AreaCounts | undefined) ?? null, flows: Array.isArray(p.flows) ? (p.flows as AreaFlow[]) : [], snapshot: p.snapshot ?? '', message: e.message }
    }
    if (e.status === 422 || e.status === 409) return { kind: 'rejected', code: p.code ?? '', message: e.message, errors: e.errors }
    return { kind: 'failed', message: e.message, correlationId: p.correlationId }
  }
  return { kind: 'failed', message: e instanceof Error ? e.message : String(e) }
}

/** Pílulas do estado do fluxo na janela: "Publicado v1", "rascunho v2 aberto", "Em construção · nunca publicado", "Arquivado". */
export function flowStates(f: Pick<AreaFlow, 'published' | 'draft' | 'building' | 'archived'>): { label: string; tone: 'green' | 'neutral' | 'amber'; note?: string }[] {
  if (f.archived) return [{ label: 'Arquivado', tone: 'neutral' }]
  const out: { label: string; tone: 'green' | 'neutral' | 'amber'; note?: string }[] = []
  if (f.published) out.push({ label: `● Publicado v${f.published.version}`, tone: 'green' })
  else out.push({ label: 'Em construção', tone: 'amber', note: 'nunca publicado' })
  if (f.published && f.draft) out.push({ label: `rascunho v${f.draft.version} aberto`, tone: 'neutral' })
  return out
}
