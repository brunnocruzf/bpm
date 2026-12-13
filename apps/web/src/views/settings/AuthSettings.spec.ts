import { flushPromises, mount } from '@vue/test-utils'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { configuringProvider } from '@/composables/authProvider'
import AuthDirectorySettings from './AuthDirectorySettings.vue'
import AuthLoginSettings from './AuthLoginSettings.vue'

/** Configurações → Autenticação (ADR-0034): a página não nasce com o nome de um provedor; a pessoa escolhe. */
vi.mock('@/auth', () => ({ auth: { getToken: async () => 'dev:admin', testLogin: vi.fn() } }))
vi.mock('@/auth/google', () => ({ renderGoogleButton: vi.fn().mockResolvedValue(undefined), disableGoogleAutoSelect: vi.fn() }))
// os formulários de cada provedor têm testes próprios; aqui só interessa qual deles a página mostra
vi.mock('./EntraAuthSettings.vue', () => ({ default: { template: '<div data-testid="entra-form">Formulário Entra</div>' } }))
vi.mock('./DirectorySettings.vue', () => ({ default: { template: '<div data-testid="entra-directory">Importação Entra</div>' } }))
vi.mock('./GoogleDirectorySettings.vue', () => ({ default: { template: '<div data-testid="google-directory">Importação Google</div>' } }))
vi.mock('./GoogleAuthSettings.vue', () => ({ default: { template: '<div data-testid="google-form">Formulário Google</div>' } }))

interface Provider { provider: string; effective: string; chosen: boolean; environment: string; ready: Record<string, boolean> }

const view = (v: Partial<Provider> = {}) => ({
  key: 'identity.provider', label: 'Autenticação — provedor de identidade', status: v.chosen ? 'configured' : 'incomplete', statusDetail: null, version: 1,
  requiresActivation: false, activatedAt: null, updatedAt: null, updatedBy: null, lastValidation: null, lastValidatedAt: null,
  value: { provider: '', effective: 'entra', chosen: false, environment: 'entra', ready: { entra: false, google: false, none: true }, ...v },
})

describe('Configurações → Autenticação', () => {
  let calls: { method: string; url: string; body: any }[]
  let server: ReturnType<typeof view>
  let putStatus: { status: number; body: unknown } | null

  beforeEach(() => {
    calls = []
    server = view()
    putStatus = null
    configuringProvider.value = null
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
    vi.stubGlobal('fetch', vi.fn(async (url: string | URL, init?: RequestInit) => {
      const body = init?.body ? JSON.parse(String(init.body)) : null
      calls.push({ method: init?.method ?? 'GET', url: String(url), body })
      if (init?.method === 'PUT' && putStatus) return new Response(JSON.stringify(putStatus.body), { status: putStatus.status, headers: { 'Content-Type': 'application/problem+json' } })
      if (init?.method === 'PUT') server = view({ provider: body.provider, effective: body.provider, chosen: true, ready: server.value.ready })
      return new Response(JSON.stringify(server), { status: 200 })
    }))
  })
  afterEach(() => vi.unstubAllGlobals())

  async function render(component: unknown) {
    setActivePinia(createPinia())
    const w = mount(component as never, { global: { plugins: [PrimeVue, ToastService], stubs: { RouterLink: true } } })
    await flushPromises()
    return w
  }
  const btn = (w: Awaited<ReturnType<typeof render>>, text: string) => w.findAll('button').find((b) => b.text().includes(text))

  it('sem escolha, a página não mostra o nome de nenhum provedor como configuração: pede para escolher', async () => {
    const w = await render(AuthLoginSettings)
    expect(w.text()).toContain('Autenticação — login da aplicação')
    expect(w.text()).toContain('Nenhum provedor foi escolhido')
    expect(w.text()).toContain('Escolha um provedor acima')
    expect(w.find('[data-testid="entra-form"]').exists()).toBe(false)
    expect(w.find('[data-testid="google-form"]').exists()).toBe(false)
    // as três opções existem e nenhuma vem marcada
    const radios = w.findAll('input[type="radio"]')
    expect(radios).toHaveLength(3)
    expect(radios.every((r) => !(r.element as HTMLInputElement).checked)).toBe(true)
  })

  it('escolher o Google mostra o formulário do Google; escolher o Entra, o do Entra', async () => {
    const w = await render(AuthLoginSettings)
    await w.findAll('input[type="radio"]')[1].setValue(true)
    expect(w.find('[data-testid="google-form"]').exists()).toBe(true)
    expect(w.find('[data-testid="entra-form"]').exists()).toBe(false)
    await w.findAll('input[type="radio"]')[0].setValue(true)
    expect(w.find('[data-testid="entra-form"]').exists()).toBe(true)
    expect(w.find('[data-testid="google-form"]').exists()).toBe(false)
  })

  it('escolher para configurar não troca o login: só "Usar" grava, e só quando o provedor está pronto', async () => {
    const w = await render(AuthLoginSettings)
    await w.findAll('input[type="radio"]')[1].setValue(true)
    const use = btn(w, 'Usar Google Workspace')!
    expect(use.attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('Configure, valide e ative')
    expect(calls.some((c) => c.method === 'PUT')).toBe(false)
  })

  it('com o Google pronto, "Usar" grava a escolha no servidor e marca "Em uso"', async () => {
    server = view({ ready: { entra: false, google: true, none: true } })
    const w = await render(AuthLoginSettings)
    await w.findAll('input[type="radio"]')[1].setValue(true)
    const use = btn(w, 'Usar Google Workspace')!
    expect(use.attributes('disabled')).toBeUndefined()
    await use.trigger('click')
    await flushPromises()
    const put = calls.find((c) => c.method === 'PUT')!
    expect(put.url).toContain('/admin/settings/identity/provider')
    expect(put.body).toEqual({ provider: 'google', acknowledgeLockout: false })
    expect(w.text()).toContain('Em uso')
    expect(w.text()).toContain('é o provedor em uso')
  })

  it('abre já no provedor em uso quando a organização escolheu', async () => {
    server = view({ provider: 'google', effective: 'google', chosen: true, ready: { entra: true, google: true, none: true } })
    const w = await render(AuthLoginSettings)
    expect(configuringProvider.value).toBe('google')
    expect(w.find('[data-testid="google-form"]').exists()).toBe(true)
  })

  it('perder a sessão exige confirmação explícita antes de trocar', async () => {
    server = view({ provider: 'google', effective: 'google', chosen: true, ready: { entra: true, google: true, none: true } })
    const w = await render(AuthLoginSettings)
    await w.findAll('input[type="radio"]')[0].setValue(true)
    putStatus = { status: 409, body: { status: 409, title: 'Conflito', detail: 'Você está logado pelo provedor que será desligado.', code: 'lockout_confirmation_required' } }
    await btn(w, 'Usar Microsoft Entra ID')!.trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Você vai perder esta sessão')
    putStatus = null
    await btn(w, 'Entendo, trocar mesmo assim')!.trigger('click')
    await flushPromises()
    const puts = calls.filter((c) => c.method === 'PUT')
    expect(puts.at(-1)!.body).toEqual({ provider: 'entra', acknowledgeLockout: true })
  })

  it('usuários e grupos: cada provedor mostra a própria importação (Entra pelo Graph, Google pelo Admin SDK)', async () => {
    const w = await render(AuthDirectorySettings)
    expect(w.text()).toContain('Autenticação — usuários e grupos')
    expect(w.text()).toContain('Escolha um provedor acima')
    await w.findAll('input[type="radio"]')[0].setValue(true)
    expect(w.find('[data-testid="entra-directory"]').exists()).toBe(true)
    expect(w.find('[data-testid="google-directory"]').exists()).toBe(false)
    await w.findAll('input[type="radio"]')[1].setValue(true)
    expect(w.find('[data-testid="entra-directory"]').exists()).toBe(false)
    expect(w.find('[data-testid="google-directory"]').exists()).toBe(true)
    await w.findAll('input[type="radio"]')[2].setValue(true)
    expect(w.text()).toContain('Sem provedor corporativo não há importação')
  })
})
