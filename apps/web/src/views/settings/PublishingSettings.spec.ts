import { flushPromises, mount } from '@vue/test-utils'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import PublishingSettings from './PublishingSettings.vue'

vi.mock('@/auth', () => ({ auth: { getToken: async () => 'dev:admin' } }))

const setting = (requireDistinctPublisher: boolean) => ({
  key: 'flows.publishing', label: 'Publicação de fluxos', status: 'ok', statusDetail: null, version: 1, requiresActivation: false, activatedAt: null,
  updatedAt: null, updatedBy: null, lastValidation: null, lastValidatedAt: null, value: { requireDistinctPublisher },
})

describe('Configurações → Publicação de fluxos (M24)', () => {
  let calls: { method: string; url: string; body: any }[]

  beforeEach(() => {
    calls = []
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
    vi.stubGlobal('fetch', vi.fn(async (url: string | URL, init?: RequestInit) => {
      const body = init?.body ? JSON.parse(String(init.body)) : null
      calls.push({ method: init?.method ?? 'GET', url: String(url), body })
      return new Response(JSON.stringify(setting(body ? body.requireDistinctPublisher : false)), { status: 200 })
    }))
  })
  afterEach(() => vi.unstubAllGlobals())

  async function render() {
    setActivePinia(createPinia())
    const w = mount(PublishingSettings, { global: { plugins: [PrimeVue, ToastService], stubs: { RouterLink: true } } })
    await flushPromises()
    return w
  }

  it('mostra a regra como está gravada e liga com Salvar', async () => {
    const w = await render()
    const box = w.find('input[type="checkbox"]')
    expect((box.element as HTMLInputElement).checked).toBe(false)
    expect(w.text()).toContain('Exigir que outra pessoa publique')

    await box.setValue(true)
    await w.findAll('button').find((b) => b.text() === 'Salvar')!.trigger('click')
    await flushPromises()

    const put = calls.find((c) => c.method === 'PUT')!
    expect(put.url).toContain('/admin/settings/publishing')
    expect(put.body).toEqual({ requireDistinctPublisher: true })
    expect(w.emitted('changed')).toHaveLength(1)
  })
})
