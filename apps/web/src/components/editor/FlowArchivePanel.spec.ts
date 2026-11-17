import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import PrimeVue from 'primevue/config'
import { api, ApiError } from '@/api/http'
import type { CatalogItem } from '@/api/types'
import FlowArchivePanel from './FlowArchivePanel.vue'

const permission = vi.hoisted(() => ({ admin: true }))
const notify = vi.hoisted(() => ({ success: vi.fn() }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ can: () => permission.admin }) }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/api/http', async (original) => ({ ...await original<typeof import('@/api/http')>(), api: vi.fn() }))

const flow: CatalogItem = {
  id: '1', key: 'teste', name: 'Fluxo de teste', category: 'Qualidade', description: null, status: 'active', instancePrefix: 'TST',
  publishedVersion: null, latestVersion: { version: 1, status: 'draft' }, hasDraft: true, draftVersion: 1, instances: 3, openInstances: 3,
  updatedAt: null, archived: null, pinned: false,
}
const archived = { ...flow, status: 'archived', archived: { at: '2026-11-17T12:00:00Z', by: { id: 'ana', name: 'Ana Administradora' } } }
const mounted: { unmount(): void }[] = []
function render(over: Partial<CatalogItem> = {}) {
  const w = mount(FlowArchivePanel, { attachTo: document.body, props: { flow: { ...flow, ...over } }, global: { plugins: [PrimeVue], stubs: { teleport: true } } })
  mounted.push(w)
  return w
}
beforeEach(() => { vi.clearAllMocks(); permission.admin = true })
afterEach(() => { mounted.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = '' })

describe('arquivamento do fluxo', () => {
  it('esconde todo o bloco para quem não é administrador', () => {
    permission.admin = false
    expect(render().find('.flow-archive').exists()).toBe(false)
  })

  it.each([
    [0, 'Nenhuma solicitação está em andamento.'],
    [1, 'A 1 solicitação em andamento continua normalmente'],
    [3, 'As 3 solicitações em andamento continuam normalmente'],
  ])('confirma com a contagem real: %s', async (n, text) => {
    const w = render({ openInstances: n as number })
    await w.find('.tm-panel-body button').trigger('click')
    await flushPromises()
    expect(w.find('[role="dialog"]').text()).toContain(text)
    expect(api).not.toHaveBeenCalled()
    expect(document.activeElement?.textContent).toBe('Voltar')
    const back = w.find('.p-dialog-footer button')
    await back.trigger('click')
    await flushPromises()
    expect(w.find('[role="dialog"]').exists()).toBe(false)
  })

  it('confirma uma vez, bloqueia botões durante envio e emite o fluxo devolvido pela API', async () => {
    const w = render()
    let resolve!: (value: unknown) => void
    vi.mocked(api).mockReturnValueOnce(new Promise((r) => { resolve = r }))
    await w.find('.tm-panel-body button').trigger('click')
    await flushPromises()
    await w.find('.p-dialog-footer .primary').trigger('click')
    expect(w.findAll('.p-dialog-footer button').every((b) => b.attributes('disabled') !== undefined)).toBe(true)
    expect(w.find('.p-dialog-footer').text()).toContain('Arquivando…')
    expect(api).toHaveBeenCalledExactlyOnceWith('/flows/teste/archive', { method: 'POST' })
    resolve({ flow: archived })
    await flushPromises()
    expect(w.emitted('changed')).toEqual([[archived]])
    expect(notify.success).toHaveBeenCalledWith('Fluxo arquivado.')
    expect(w.find('[role="dialog"]').exists()).toBe(false)
  })

  it('erro mantém diálogo aberto e permite tentar novamente', async () => {
    const w = render()
    vi.mocked(api).mockRejectedValueOnce(new ApiError({ status: 403, title: 'Sem permissão', detail: 'Somente administradores podem arquivar.' }))
    await w.find('.tm-panel-body button').trigger('click')
    await flushPromises()
    await w.find('.p-dialog-footer .primary').trigger('click')
    await flushPromises()
    expect(w.find('[role="dialog"] [role="alert"]').text()).toContain('Somente administradores podem arquivar.')
    expect(w.find('.p-dialog-footer .primary').attributes('disabled')).toBeUndefined()
    expect(w.emitted('changed')).toBeUndefined()
  })

  it('mostra data e autor e desarquiva sem confirmação', async () => {
    const w = render(archived)
    expect(w.text()).toContain('17/11/2026 por Ana Administradora')
    vi.mocked(api).mockResolvedValueOnce({ flow })
    await w.find('.tm-panel-body button').trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledExactlyOnceWith('/flows/teste/unarchive', { method: 'POST' })
    expect(w.emitted('changed')).toEqual([[flow]])
    expect(notify.success).toHaveBeenCalledWith('Fluxo desarquivado.')
    expect(w.find('[role="dialog"]').exists()).toBe(false)
  })
})
