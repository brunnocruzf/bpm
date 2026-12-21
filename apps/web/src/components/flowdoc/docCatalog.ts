import type { DocItem, DocState } from './types'

/** Filtro próprio de situação da aba "Documentação de processo" (quem lê só o vigente não o vê). */
export type DocSituation = 'all' | 'current' | 'drafting' | 'in_review'

export const SITUATIONS: { id: DocSituation; label: string }[] = [
  { id: 'all', label: 'Todos' },
  { id: 'current', label: 'Vigentes' },
  { id: 'drafting', label: 'Em elaboração' },
  { id: 'in_review', label: 'Em revisão' },
]

export function parseSituation(value: unknown): DocSituation {
  return SITUATIONS.some((s) => s.id === value) ? (value as DocSituation) : 'all'
}

export const has = (d: Pick<DocItem, 'states'>, s: DocState) => d.states.includes(s)

/** "Em elaboração" é o estado `drafting`; um vigente com pedido aberto entra em Vigentes e em Em revisão */
export function filterBySituation<T extends Pick<DocItem, 'states'>>(list: T[], s: DocSituation): T[] {
  return s === 'all' ? list : list.filter((d) => has(d, s))
}

/** "Rev. 4 · aprovada em 12/12/2026" ou "Sem revisão vigente" */
export function revisionText(d: Pick<DocItem, 'current'>): string {
  if (!d.current) return 'Sem revisão vigente'
  return `Rev. ${d.current.number} · aprovada em ${new Date(d.current.approvedAt).toLocaleDateString('pt-BR')}`
}

export interface DocPill { tone: 'green' | 'blue' | 'amber' | 'red' | 'neutral'; text: string; icon?: string }

/** Pílula principal + chips extras (só para quem lê o rascunho). Nunca mostra contagem de solicitações. */
export function situationPills(d: DocItem): { main: DocPill; extras: DocPill[] } {
  const extras: DocPill[] = []
  let main: DocPill
  if (has(d, 'archived')) return { main: { tone: 'neutral', text: 'Arquivado', icon: 'pi-inbox' }, extras }
  if (d.current) main = { tone: 'green', text: 'Vigente' }
  else if (d.pending) main = { tone: 'blue', text: 'Em revisão' }
  else main = { tone: 'amber', text: 'Em elaboração' }
  if (d.permissions.canSeeDraft) {
    if (d.current && d.pending) extras.push({ tone: 'blue', text: `Rev. ${d.pending.number} em revisão`, icon: 'pi-send' })
    if (d.returned) extras.push({ tone: 'red', text: `Devolvida · Rev. ${d.returned.number}`, icon: 'pi-reply' })
    if (d.current && d.draftChanged && !d.pending && !d.returned) extras.push({ tone: 'neutral', text: 'rascunho em edição', icon: 'pi-pencil' })
  }
  return { main, extras }
}

export type DocAction = 'open' | 'continue' | 'review'

/** Ação principal: Revisar (revisor com pedido aberto) · Continuar editando (a trava é minha) · Abrir. Nunca Iniciar/Acompanhar/Respostas. */
export function primaryAction(d: DocItem): { id: DocAction; label: string; icon: string } {
  if (d.permissions.canApprove && d.pending) return { id: 'review', label: 'Revisar', icon: 'pi-check-square' }
  if (d.permissions.canEdit && d.editing?.mine) return { id: 'continue', label: 'Continuar editando', icon: 'pi-pencil' }
  return { id: 'open', label: 'Abrir', icon: 'pi-book' }
}

/** fixados primeiro; a ordem do servidor se mantém dentro de cada bloco */
export function pinnedFirst<T extends { pinned: boolean }>(list: T[]): T[] {
  return [...list.filter((d) => d.pinned), ...list.filter((d) => !d.pinned)]
}
