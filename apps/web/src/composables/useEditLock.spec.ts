import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import type { EditState } from '@/api/types'

const api = vi.fn()
const setEditSession = vi.fn()
const apiKeepalive = vi.fn()
vi.mock('@/api/http', async () => {
  const actual = await vi.importActual<typeof import('@/api/http')>('@/api/http')
  return { ...actual, api: (...a: unknown[]) => api(...a), setEditSession: (...a: unknown[]) => setEditSession(...a), apiKeepalive: (...a: unknown[]) => apiKeepalive(...a) }
})

import { ApiError } from '@/api/http'
import { heldEdits, IDLE_LIMIT_MS, IDLE_WARN_MS, releaseDraftEdit, resetTabIdForTests, tabSessionId, useEditLock } from './useEditLock'

const BASE = '/definitions/x/versions/4'
const state = (over: Partial<EditState> = {}): EditState => ({
  holder: { id: 'u1', name: 'Eu' }, since: '2026-11-11T14:32:00Z', lastActivityAt: null, expiresAt: null, mine: true, sameUserOtherSession: false, canTakeOver: false, ...over,
})
const other = (over: Partial<EditState> = {}) => state({ mine: false, holder: { id: 'u2', name: 'Maria Souza' }, ...over })
const locked = (edit: EditState, code = 'draft_locked') => new ApiError({ title: 'Locked', status: 423, code, edit })

function useEditLockFor(path: string) {
  let lock!: ReturnType<typeof useEditLock>
  mount(defineComponent({ setup() { lock = useEditLock(computed(() => path)); return () => h('div') } }))
  return lock
}

function setup(onFreed = vi.fn()) {
  let lock!: ReturnType<typeof useEditLock>
  const wrapper = mount(defineComponent({ setup() { lock = useEditLock(computed(() => BASE), { onFreed }); return () => h('div') } }))
  return { lock, wrapper, onFreed }
}

beforeEach(() => {
  vi.useFakeTimers()
  api.mockReset()
  setEditSession.mockReset()
  apiKeepalive.mockReset()
})
afterEach(() => vi.useRealTimers())

describe('id da aba: recarregar, duplicar e fechar', () => {
  beforeEach(() => { sessionStorage.clear(); resetTabIdForTests() })
  afterEach(() => resetTabIdForTests())

  it('F5: o pagehide entrega o id à página recarregada, que retoma a edição com ele', async () => {
    api.mockResolvedValue({ edit: state() })
    const { lock } = setup()
    await lock.attach(BASE, true)
    const old = lock.sessionId
    window.dispatchEvent(new Event('pagehide'))
    expect(apiKeepalive).toHaveBeenCalledWith(`${BASE}/edit-lock/release`, { sessionId: old, deferred: true })

    resetTabIdForTests() // página nova
    const again = setup().lock
    expect(again.sessionId).toBe(old)
    await again.attach(BASE, true)
    expect(api).toHaveBeenLastCalledWith(`${BASE}/edit-lock`, { method: 'POST', body: { sessionId: old } })
    expect(again.mode.value).toBe('mine')
  })

  it('Duplicar aba: a cópia herda o sessionStorage de uma aba viva, sem id guardado, e ganha um id novo', async () => {
    api.mockResolvedValue({ edit: state() })
    const original = setup().lock
    await original.attach(BASE, true)
    // a cópia nasce com o sessionStorage copiado agora (sem pagehide na original)
    resetTabIdForTests()
    api.mockRejectedValue(locked(other({ holder: { id: 'u1', name: 'Eu' }, sameUserOtherSession: true })))
    const copy = setup().lock
    expect(copy.sessionId).not.toBe(original.sessionId)
    await copy.attach(BASE, true)
    expect(copy.mode.value).toBe('other-tab')
  })

  it('o id guardado é consumido uma vez: a próxima página sem pagehide ganha outro', () => {
    const first = tabSessionId()
    window.dispatchEvent(new Event('pagehide'))
    resetTabIdForTests()
    expect(tabSessionId()).toBe(first)
    resetTabIdForTests()
    expect(tabSessionId()).not.toBe(first)
  })
})

describe('useEditLock', () => {
  it('toma a edição com o sessionId da aba e passa a enviá-lo nas mutações', async () => {
    api.mockResolvedValue({ edit: state() })
    const { lock } = setup()
    await lock.attach(BASE, true)
    expect(api).toHaveBeenCalledWith(`${BASE}/edit-lock`, { method: 'POST', body: { sessionId: lock.sessionId } })
    expect(lock.mode.value).toBe('mine')
    expect(setEditSession).toHaveBeenLastCalledWith(lock.sessionId)
  })

  it('rascunho ocupado: entra em somente leitura com o estado que veio no 423', async () => {
    api.mockRejectedValue(locked(other()))
    const { lock } = setup()
    await lock.attach(BASE, true)
    expect(lock.mine.value).toBe(false)
    expect(lock.mode.value).toBe('other')
    expect(lock.edit.value?.holder?.name).toBe('Maria Souza')
  })

  it('mesma pessoa em outra aba', async () => {
    api.mockRejectedValue(locked(other({ holder: { id: 'u1', name: 'Eu' }, sameUserOtherSession: true })))
    const { lock } = setup()
    await lock.attach(BASE, true)
    expect(lock.mode.value).toBe('other-tab')
  })

  it('renova no máximo uma vez por minuto e só se a pessoa agiu', async () => {
    api.mockResolvedValue({ edit: state() })
    const { lock } = setup()
    await lock.attach(BASE, true)
    api.mockClear()

    await vi.advanceTimersByTimeAsync(2 * 60_000)
    expect(api).not.toHaveBeenCalled() // sem ação, sem renovar

    lock.noteActivity()
    lock.noteActivity()
    await vi.advanceTimersByTimeAsync(61_000)
    expect(api.mock.calls.filter(([p]) => String(p).endsWith('/renew'))).toHaveLength(1)

    api.mockClear()
    await vi.advanceTimersByTimeAsync(2 * 60_000)
    expect(api).not.toHaveBeenCalled() // a ação já foi renovada
  })

  it('avisa aos 13 minutos sem ação e libera aos 15', async () => {
    api.mockResolvedValue({ edit: state() })
    const { lock } = setup()
    await lock.attach(BASE, true)
    await vi.advanceTimersByTimeAsync(IDLE_WARN_MS + 1000)
    expect(lock.idleWarning.value).toBe(true)
    expect(lock.idleLeftMin.value).toBe(2)

    api.mockImplementation(async (_p: string, o?: { method?: string }) => (o?.method === 'DELETE' ? null : { edit: other({ holder: null, sameUserOtherSession: false }) }))
    await vi.advanceTimersByTimeAsync(IDLE_LIMIT_MS - IDLE_WARN_MS)
    expect(api).toHaveBeenCalledWith(`${BASE}/edit-lock`, { method: 'DELETE' })
    expect(lock.mine.value).toBe(false)
    expect(setEditSession).toHaveBeenLastCalledWith(null)
  })

  it('"Continuar editando" renova e some o aviso', async () => {
    api.mockResolvedValue({ edit: state() })
    const { lock } = setup()
    await lock.attach(BASE, true)
    await vi.advanceTimersByTimeAsync(IDLE_WARN_MS + 1000)
    await lock.keepEditing()
    expect(lock.idleWarning.value).toBe(false)
    expect(api).toHaveBeenLastCalledWith(`${BASE}/edit-lock/renew`, { method: 'POST', body: { sessionId: lock.sessionId } })
  })

  it('423 edit_lock_lost vira "perdi a edição" e guarda quem assumiu', async () => {
    api.mockResolvedValue({ edit: state() })
    const { lock } = setup()
    await lock.attach(BASE, true)
    const handled = lock.handleError(locked(other(), 'edit_lock_lost'))
    expect(handled).toBe(true)
    expect(lock.mode.value).toBe('lost')
    expect(lock.lost.value?.by).toBe('Maria Souza')
    expect(lock.mine.value).toBe(false)
  })

  it('erro que não é 423 não é tratado aqui', () => {
    const { lock } = setup()
    expect(lock.handleError(new ApiError({ title: 'x', status: 500 }))).toBe(false)
  })

  it('somente leitura consulta a cada 20 s e, ao liberar, avisa sem tomar a edição sozinho', async () => {
    api.mockResolvedValue({ edit: other() })
    const { lock, onFreed } = setup()
    await lock.attach(BASE, false)
    lock.notifyWhenFree.value = true
    api.mockClear()

    api.mockResolvedValue({ edit: other({ holder: null }) })
    await vi.advanceTimersByTimeAsync(20_000)
    expect(api).toHaveBeenCalledWith(`${BASE}/edit-lock`)
    expect(lock.freed.value).toBe(true)
    expect(lock.mode.value).toBe('free')
    expect(onFreed).toHaveBeenCalledTimes(1)
    expect(api.mock.calls.some(([, o]) => o?.method === 'POST')).toBe(false)
  })

  it('sem "avisar quando liberar" a liberação não dispara o aviso', async () => {
    api.mockResolvedValue({ edit: other() })
    const { lock, onFreed } = setup()
    await lock.attach(BASE, false)
    api.mockResolvedValue({ edit: other({ holder: null }) })
    await vi.advanceTimersByTimeAsync(20_000)
    expect(lock.freed.value).toBe(true)
    expect(onFreed).not.toHaveBeenCalled()
  })

  it('assumir envia takeover: true', async () => {
    api.mockResolvedValueOnce({ edit: other({ canTakeOver: true }) })
    const { lock } = setup()
    await lock.attach(BASE, false)
    api.mockResolvedValueOnce({ edit: state() })
    expect(await lock.acquire(true)).toBe(true)
    expect(api).toHaveBeenLastCalledWith(`${BASE}/edit-lock`, { method: 'POST', body: { sessionId: lock.sessionId, takeover: true } })
    expect(lock.mode.value).toBe('mine')
  })

  it('uma consulta que saiu antes de a edição ser tomada não derruba a edição recém-tomada (o GET não leva a sessão e nunca diz "minha")', async () => {
    api.mockResolvedValueOnce({ edit: other({ canTakeOver: true }) })
    const { lock } = setup()
    await lock.attach(BASE, false)
    // a consulta periódica sai e demora...
    let answer!: (v: unknown) => void
    api.mockImplementationOnce(() => new Promise((resolve) => { answer = resolve }))
    const polling = lock.refresh()
    // ...enquanto a pessoa assume a edição
    api.mockResolvedValueOnce({ edit: state() })
    expect(await lock.acquire(true)).toBe(true)
    expect(lock.mode.value).toBe('mine')
    // a resposta velha chega dizendo "não é minha" (sem sessão, o servidor não tem como saber)
    answer({ edit: other({ holder: { id: 'u1', name: 'Eu' }, sameUserOtherSession: true }) })
    await polling
    expect(lock.mode.value).toBe('mine')
    expect(lock.lost.value).toBeNull()
  })

  it('ao fechar a aba libera por requisição que sobrevive à página', async () => {
    api.mockResolvedValue({ edit: state() })
    const { lock } = setup()
    await lock.attach(BASE, true)
    window.dispatchEvent(new Event('pagehide'))
    expect(apiKeepalive).toHaveBeenCalledWith(`${BASE}/edit-lock/release`, { sessionId: lock.sessionId, deferred: true })
  })

  it('sair do editor NÃO libera: a edição fica no registro da aba e voltar retoma com o mesmo id', async () => {
    resetTabIdForTests()
    api.mockResolvedValue({ edit: state() })
    const { lock, wrapper } = setup()
    await lock.attach(BASE, true)
    api.mockClear()
    wrapper.unmount()
    await vi.advanceTimersByTimeAsync(2 * 60_000)
    expect(api).not.toHaveBeenCalled() // nem DELETE nem renovação fora do editor
    expect(heldEdits()).toEqual([BASE])

    const back = setup().lock
    expect(back.sessionId).toBe(lock.sessionId)
    await back.attach(BASE, true)
    expect(back.mode.value).toBe('mine')
  })

  it('trocar de rascunho não libera o anterior; fechar a página libera todos os do registro', async () => {
    resetTabIdForTests()
    const OTHER = '/definitions/y/versions/2'
    api.mockResolvedValue({ edit: state() })
    const a = setup().lock
    await a.attach(BASE, true)
    const b = useEditLockFor(OTHER)
    await b.attach(OTHER, true)
    expect(api.mock.calls.some(([, o]) => o?.method === 'DELETE')).toBe(false)
    window.dispatchEvent(new Event('pagehide'))
    expect(apiKeepalive).toHaveBeenCalledWith(`${BASE}/edit-lock/release`, { sessionId: a.sessionId, deferred: true })
    expect(apiKeepalive).toHaveBeenCalledWith(`${OTHER}/edit-lock/release`, { sessionId: a.sessionId, deferred: true })
  })

  it('"Liberar" do catálogo chama DELETE e tira do registro', async () => {
    resetTabIdForTests()
    api.mockResolvedValue({ edit: state() })
    const { lock } = setup()
    await lock.attach(BASE, true)
    api.mockResolvedValue(null)
    await releaseDraftEdit(BASE)
    expect(api).toHaveBeenLastCalledWith(`${BASE}/edit-lock`, { method: 'DELETE' })
    expect(heldEdits()).toEqual([])
  })
})
