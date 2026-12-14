import type { Version } from '@/api/types'

/** A tarefa nova precisa estar no caminho ensinado, não apenas existir no desenho. */
export function hasTourInsertion(before: Version, after: Version): boolean {
  const opening = after.stages.find((s) => s.key === after.openingStageKey)
  return after.stages.some((s) => s.type === 'user_task' && s.name === 'Validar CNPJ'
    && !before.stages.some((old) => old.elementId === s.elementId)
    && opening?.outgoing.some((t) => t.target === s.key)
    && s.outgoing.some((t) => t.target === 'avaliar'))
}
