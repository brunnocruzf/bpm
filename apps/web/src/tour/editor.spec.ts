import { describe, expect, it } from 'vitest'
import type { Version } from '@/api/types'
import { hasTourInsertion } from './editor'

const version = (where: 'between' | 'after' | 'disconnected', present = true) => ({
  openingStageKey: 'solicitar',
  stages: [
    { key: 'solicitar', elementId: 'solicitar', type: 'user_task', outgoing: [{ target: where === 'between' && present ? 'nova' : 'avaliar' }] },
    { key: 'avaliar', elementId: 'avaliar', type: 'user_task', outgoing: [{ target: where === 'after' ? 'nova' : 'fim' }] },
    ...(present ? [{ key: 'nova', elementId: 'Activity_1', type: 'user_task', name: 'Validar CNPJ', outgoing: where === 'disconnected' ? [] : [{ target: where === 'between' ? 'avaliar' : 'fim' }] }] : []),
  ],
}) as unknown as Version

describe('gesto do desenho do tour', () => {
  it('exige uma tarefa nova entre a abertura e a avaliação', () => {
    const before = version('between', false)
    expect(hasTourInsertion(before, version('between'))).toBe(true)
    expect(hasTourInsertion(before, version('after'))).toBe(false)
    expect(hasTourInsertion(before, version('disconnected'))).toBe(false)
    expect(hasTourInsertion(version('between'), version('between'))).toBe(false)
  })
})
