import { flushPromises, mount } from '@vue/test-utils'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import FormPackagesSettings from './FormPackagesSettings.vue'

vi.mock('@/auth', () => ({ auth: { getToken: async () => 'dev:admin' } }))
const confirmRequire = vi.hoisted(() => vi.fn())
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => ({ require: confirmRequire }) }))

const pkg = (key: string, title: string, active: boolean, forms: number, flows: number) => ({ key, title, description: `${title} descrição`, active, usage: { forms, flows } })
const setting = (packages: unknown[]) => ({
  key: 'form-packages', label: 'Pacotes de formulário', status: 'ok', statusDetail: null, version: 1, requiresActivation: false, activatedAt: null,
  updatedAt: null, updatedBy: null, lastValidation: null, lastValidatedAt: null, value: { packages },
})

describe('Configurações → Pacotes de formulário (M05)', () => {
  let calls: { method: string; url: string; body: any }[]
  let current: unknown[]

  beforeEach(() => {
    calls = []
    confirmRequire.mockReset()
    current = [pkg('ax2012', 'AX 2012', true, 14, 3), pkg('action-plan', 'Plano de ação', false, 0, 0)]
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
    vi.stubGlobal('fetch', vi.fn(async (url: string | URL, init?: RequestInit) => {
      const body = init?.body ? JSON.parse(String(init.body)) : null
      calls.push({ method: init?.method ?? 'GET', url: String(url), body })
      if (body?.active) current = (current as any[]).map((p) => ({ ...p, active: body.active.includes(p.key) }))
      return new Response(JSON.stringify(url.toString().includes('/meta') ? { formPackages: [] } : setting(current)), { status: 200 })
    }))
  })
  afterEach(() => vi.unstubAllGlobals())

  async function render() {
    setActivePinia(createPinia())
    const w = mount(FormPackagesSettings, { global: { plugins: [PrimeVue, ToastService], stubs: { RouterLink: true } } })
    await flushPromises()
    return w
  }

  it('lista os pacotes com o uso e o estado de cada um', async () => {
    const w = await render()
    expect(w.text()).toContain('Usado em 14 formulários de 3 fluxos')
    expect(w.text()).toContain('Nenhum formulário usa este pacote')
    expect(w.findAll('.tm-pill').map((p) => p.text())).toEqual(expect.arrayContaining(['Ativo', 'Desativado']))
  })

  it('ativar envia a lista completa dos pacotes ativos e avisa que mudou', async () => {
    const w = await render()
    await w.find('button[aria-label="Ativar Plano de ação"]').trigger('click')
    await flushPromises()
    const put = calls.find((c) => c.method === 'PUT')!
    expect(put.url).toContain('/admin/settings/form-packages')
    expect(put.body).toEqual({ active: ['ax2012', 'action-plan'] })
    expect(w.emitted('changed')).toHaveLength(1)
  })

  it('desativar pede confirmação com o uso, e só então grava sem o pacote', async () => {
    const w = await render()
    await w.find('button[aria-label="Desativar AX 2012"]').trigger('click')
    expect(calls.some((c) => c.method === 'PUT')).toBe(false)
    const opts = confirmRequire.mock.calls[0][0]
    expect(opts.header).toBe('Desativar o pacote AX 2012?')
    expect(opts.message).toContain('14 formulários de 3 fluxos')
    expect(opts.message).toContain('Integrações da API já configuradas não são alteradas.')

    await opts.accept()
    await flushPromises()
    expect(calls.find((c) => c.method === 'PUT')!.body).toEqual({ active: [] })
  })
})
