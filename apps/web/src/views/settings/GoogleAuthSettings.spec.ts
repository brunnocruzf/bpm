import { flushPromises, mount } from '@vue/test-utils'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { renderGoogleButton } from '@/auth/google'
import GoogleAuthSettings from './GoogleAuthSettings.vue'

vi.mock('@/auth', () => ({ auth: { getToken: async () => 'dev:admin' } }))
vi.mock('@/auth/google', () => ({ renderGoogleButton: vi.fn().mockResolvedValue(undefined), disableGoogleAutoSelect: vi.fn() }))

const CLIENT = '123456789012-abc.apps.googleusercontent.com'

const google = (over: Record<string, unknown> = {}, value: Record<string, unknown> = {}) => ({
  key: 'google.auth', label: 'Google Workspace — login da aplicação', status: 'test_pending', statusDetail: 'Execute a validação.', version: 2, requiresActivation: true, activatedAt: null,
  updatedAt: null, updatedBy: null, lastValidation: null, lastValidatedAt: null,
  value: { clientId: CLIENT, allowedDomains: ['tmsa.example'], autoProvision: false, checklist: {}, ...value }, ...over,
})
const provider = (chosen: boolean, effective = 'entra') => ({ value: { provider: chosen ? effective : '', effective, chosen, environment: 'entra', ready: { entra: true, google: true, none: true } } })

describe('Configurações → Autenticação → Google Workspace', () => {
  let calls: { method: string; url: string; body: any }[]
  let current: ReturnType<typeof google>
  let inUse: boolean

  beforeEach(() => {
    calls = []
    current = google()
    inUse = false
    vi.clearAllMocks()
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
    vi.stubGlobal('fetch', vi.fn(async (url: string | URL, init?: RequestInit) => {
      const u = String(url)
      const body = init?.body ? JSON.parse(String(init.body)) : null
      calls.push({ method: init?.method ?? 'GET', url: u, body })
      if (u.endsWith('/identity/provider')) return new Response(JSON.stringify(provider(inUse, inUse ? 'google' : 'entra')), { status: 200 })
      if (u.endsWith('/google/auth/token-test')) current = google({ status: 'configured', lastValidation: { ok: true, code: 'token_ok', version: 2 } })
      if (u.endsWith('/google/auth/activate')) current = google({ status: 'configured', activatedAt: '2026-12-12T10:00:00Z', lastValidation: { ok: true, code: 'token_ok', version: 2 } })
      if (init?.method === 'PUT') current = google({}, { clientId: body.clientId, allowedDomains: body.allowedDomains, autoProvision: body.autoProvision })
      return new Response(JSON.stringify(current), { status: 200 })
    }))
  })
  afterEach(() => vi.unstubAllGlobals())

  async function render() {
    setActivePinia(createPinia())
    const w = mount(GoogleAuthSettings, { global: { plugins: [PrimeVue, ToastService], stubs: { RouterLink: true } } })
    await flushPromises()
    return w
  }
  const btn = (w: Awaited<ReturnType<typeof render>>, text: string) => w.findAll('button').find((b) => b.text().includes(text))!

  it('mostra os parâmetros gravados, a origem a autorizar e não pede nenhum segredo', async () => {
    const w = await render()
    expect((w.find('#g-client').element as HTMLInputElement).value).toBe(CLIENT)
    expect((w.find('#g-domains').element as HTMLTextAreaElement).value).toBe('tmsa.example')
    expect(w.text()).toContain(window.location.origin)
    expect(w.text()).toContain('não há client secret')
    expect(w.find('input[type="password"]').exists()).toBe(false)
  })

  it('salva ID do cliente, domínios (um por linha ou vírgula) e a criação automática de conta', async () => {
    const w = await render()
    await w.find('#g-domains').setValue('tmsa.example, filial.example\nmatriz.example')
    await w.find('input[type="checkbox"][class=""], label.check input').setValue(true)
    await btn(w, 'Salvar').trigger('click')
    await flushPromises()
    const put = calls.find((c) => c.method === 'PUT')!
    expect(put.url).toContain('/admin/settings/google/auth')
    expect(put.body.clientId).toBe(CLIENT)
    expect(put.body.allowedDomains).toEqual(['tmsa.example', 'filial.example', 'matriz.example'])
    expect(put.body.autoProvision).toBe(true)
  })

  it('só ativa depois do teste de login: o botão do Google entrega o ID token ao servidor', async () => {
    const w = await render()
    expect(btn(w, 'Ativar configuração').attributes('disabled')).toBeDefined()
    expect(renderGoogleButton).toHaveBeenCalled()
    const onCredential = vi.mocked(renderGoogleButton).mock.calls.at(-1)![2]
    onCredential('id-token-de-teste')
    await flushPromises()
    const test = calls.find((c) => c.url.endsWith('/google/auth/token-test'))!
    expect(test.method).toBe('POST')
    expect(test.body).toEqual({ credential: 'id-token-de-teste' })
    expect(btn(w, 'Ativar configuração').attributes('disabled')).toBeUndefined()
    await btn(w, 'Ativar configuração').trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.url.endsWith('/google/auth/activate') && c.method === 'POST')).toBe(true)
  })

  it('com o Google em uso, a configuração fica travada para não derrubar o login', async () => {
    inUse = true
    const w = await render()
    expect(w.text()).toContain('é o provedor em uso')
    expect(btn(w, 'Salvar').attributes('disabled')).toBeDefined()
    expect((w.find('#g-client').element as HTMLInputElement).disabled).toBe(true)
  })
})
