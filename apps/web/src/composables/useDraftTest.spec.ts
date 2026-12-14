import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { ApiError } from '@/api/http'
import type { DraftTest } from '@/api/types'

const api = vi.fn()
vi.mock('@/api/http', async () => ({ ...(await vi.importActual<typeof import('@/api/http')>('@/api/http')), api: (...a: unknown[]) => api(...a) }))
import { useDraftTest } from './useDraftTest'

const BASE = '/definitions/x/versions/4'
const test = (over: Partial<DraftTest> = {}): DraftTest => ({
  id: 't1', number: null, displayNumber: null, status: 'ready', createdBy: { id: 'u1', name: 'Eu' }, createdAt: '2026-11-12T15:00:00Z', startedAt: null, endedAt: null,
  draftVersion: 4, draftHash: 'abc', draftChangedSince: false, reusedDeployment: false, expiresAt: '2026-11-26T15:00:00Z',
  flow: { key: 'x', name: 'X' }, result: null, endStageKey: null, startForm: null, currentTasks: [], completedStages: [], timeline: [], history: [], error: null, ...over,
})

function setup(saveAll = vi.fn(async () => true)) {
  let t!: ReturnType<typeof useDraftTest>
  mount(defineComponent({ setup() { t = useDraftTest(() => BASE, saveAll); return () => h('div') } }))
  return { t, saveAll }
}

beforeEach(() => { vi.useFakeTimers(); api.mockReset() })
afterEach(() => vi.useRealTimers())

describe('useDraftTest', () => {
  it('espera salvar antes de chamar a API e passa pelas etapas do diálogo', async () => {
    let release!: () => void
    const saveAll = vi.fn(() => new Promise<boolean>((r) => { release = () => r(true) }))
    const { t } = setup(saveAll)
    api.mockResolvedValue(test({ status: 'ready' }))
    const p = t.start()
    expect(t.phase.value).toBe('saving')
    expect(api).not.toHaveBeenCalled() // ainda salvando
    release()
    const res = await p
    expect(api).toHaveBeenCalledWith(`${BASE}/tests`, { method: 'POST' })
    expect(res?.id).toBe('t1')
    expect(t.done.value).toBe(3)
    expect(t.phase.value).toBe('idle')
    expect(t.dialog.value).toBe(false)
  })

  it('se salvar falhar, não prepara o teste', async () => {
    const { t } = setup(vi.fn(async () => false))
    expect(await t.start()).toBeNull()
    expect(api).not.toHaveBeenCalled()
    expect(t.phase.value).toBe('idle')
  })

  it('implantação assíncrona: consulta draft-tests/{id} com espera crescente até sair de preparing', async () => {
    const { t } = setup()
    api.mockResolvedValueOnce(test({ status: 'preparing' }))
      .mockResolvedValueOnce(test({ status: 'preparing' }))
      .mockResolvedValueOnce(test({ status: 'ready' }))
    const p = t.start()
    await vi.advanceTimersByTimeAsync(1000)
    await vi.advanceTimersByTimeAsync(1500)
    const res = await p
    expect(res?.status).toBe('ready')
    expect(api.mock.calls.map((c) => c[0])).toEqual([`${BASE}/tests`, '/draft-tests/t1', '/draft-tests/t1'])
  })

  it('implantação reaproveitada muda o texto do diálogo', async () => {
    const { t } = setup()
    api.mockResolvedValueOnce(test({ status: 'preparing', reusedDeployment: true })).mockResolvedValueOnce(test({ status: 'ready', reusedDeployment: true }))
    const p = t.start()
    await vi.advanceTimersByTimeAsync(0)
    expect(t.status.value).toBe('reused')
    await vi.advanceTimersByTimeAsync(1000)
    await p
  })

  it('422 com problemas: fecha o diálogo e devolve os problemas para o painel', async () => {
    const { t } = setup()
    const problems = [{ severity: 'error', code: 'x', message: 'Etapa sem responsável', stageKey: 's1' }]
    api.mockRejectedValue(new ApiError({ title: 'Inválido', status: 422, code: 'draft_invalid', problems } as never))
    expect(await t.start()).toBeNull()
    expect(t.problems.value).toEqual(problems)
    expect(t.dialog.value).toBe(false)
  })

  it('engine_unavailable: diálogo em falha com a mensagem do servidor e "tentar de novo" possível', async () => {
    const { t } = setup()
    api.mockRejectedValueOnce(new ApiError({ title: 'Motor', status: 503, code: 'engine_unavailable', detail: 'O motor não respondeu; o rascunho continua salvo.' }))
    expect(await t.start()).toBeNull()
    expect(t.status.value).toBe('failed')
    expect(t.error.value).toBe('O motor não respondeu; o rascunho continua salvo.')
    expect(t.phase.value).toBe('idle')
    api.mockResolvedValueOnce(test({ status: 'ready' }))
    expect((await t.start())?.id).toBe('t1')
  })

  it('cancelar interrompe a espera', async () => {
    const { t } = setup()
    api.mockResolvedValue(test({ status: 'preparing' }))
    const p = t.start()
    await vi.advanceTimersByTimeAsync(0)
    t.cancel()
    await vi.advanceTimersByTimeAsync(5000)
    expect(await p).toBeNull()
    expect(api).toHaveBeenCalledTimes(1)
    expect(t.dialog.value).toBe(false)
  })
})
