import type { Migration, MigrationItemStatus, MigrationStatus } from '@/api/types'

export const ACTIVE_STATUSES: MigrationStatus[] = ['pending', 'running', 'undoing']

export function requesterName(m: Pick<Migration, 'requestedBy'>): string {
  const r = m.requestedBy
  return typeof r === 'string' ? r : r?.name ?? '—'
}

/** Situação da migração como o relatório a mostra (com o aviso de falhas depois de concluída). */
export function migrationState(m: Pick<Migration, 'status' | 'counts'>): { label: string; tone: 'amber' | 'blue' | 'green' | 'neutral' } {
  switch (m.status) {
    case 'pending': return { label: 'Aguardando', tone: 'amber' }
    case 'running': return { label: 'Em andamento', tone: 'blue' }
    case 'undoing': return { label: 'Desfazendo', tone: 'blue' }
    case 'undone': return { label: 'Desfeita', tone: 'neutral' }
    default:
      return m.counts.failed > 0
        ? { label: `Concluída com ${m.counts.failed} ${m.counts.failed === 1 ? 'falha' : 'falhas'}`, tone: 'amber' }
        : { label: 'Concluída', tone: 'green' }
  }
}

export const ITEM_STATE: Record<MigrationItemStatus, { label: string; tone: 'green' | 'blue' | 'red' | 'neutral' }> = {
  pending: { label: 'Aguardando', tone: 'neutral' },
  migrated: { label: 'Migrada', tone: 'green' },
  migrated_draft: { label: 'Migrada, rascunho mantido', tone: 'blue' },
  failed: { label: 'Não migrada', tone: 'red' },
  undone: { label: 'Desfeita', tone: 'neutral' },
  undo_failed: { label: 'Não desfeita', tone: 'red' },
}
