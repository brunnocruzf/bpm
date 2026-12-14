import { flushPromises, mount } from '@vue/test-utils'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import PlatformTenantsView from './PlatformTenantsView.vue'

vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('@/auth', () => ({ auth: { getToken: async () => 'bpmsa_teste' } }))

const meta = { multiTenantEnabled: false, baseDomain: 'tmsa.ind.br', reservedSlugs: ['www', 'api', 'admin'],
  readiness: { dataFoundation: false, dataFoundationProblems: ['app_setting: tenant_id tem DEFAULT'], rlsEnforced: false, strategy: 'shared+rls', trustedProxiesRestricted: false, baseDomainSet: true } }
const legacy = { id: 't0', slug: 'demo', name: 'Demonstração', status: 'active', strategy: 'shared', isLegacy: true, users: 12, createdAt: '2026-12-12T20:00:00Z',
  domains: [{ id: 'd0', hostname: 'bpm.btech.net.br', isPrimary: true, status: 'active', verifiedAt: '2026-12-12T20:01:00Z', releasedAt: null }] }
const fresh = { id: 't1', slug: 'acme', name: 'Acme', status: 'provisioning', strategy: 'shared', isLegacy: false, users: 0, createdAt: '2026-12-13T10:00:00Z',
  domains: [{ id: 'd1', hostname: 'acme.tmsa.ind.br', isPrimary: true, status: 'pending', verifiedAt: null, releasedAt: null }] }

describe('PlatformTenantsView — console de tenants e domínios', () => {
  let calls: { method: string; url: string; body: unknown }[]
  let list: unknown[]
  let dnsResolves: boolean
  let ingressState: 'none' | 'queued' | 'working' | 'ok' | 'error'

  beforeEach(() => {
    calls = []
    list = [legacy, fresh]
    dnsResolves = false
    ingressState = 'none'
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: true, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
    vi.stubGlobal('fetch', vi.fn(async (url: string | URL, init?: RequestInit) => {
      const u = String(url)
      const method = init?.method ?? 'GET'
      const body = init?.body ? JSON.parse(String(init.body)) : null
      calls.push({ method, url: u, body })
      const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
      if (method === 'GET' && u.endsWith('/platform/tenants')) return json({ data: list, meta })
      if (method === 'POST' && u.endsWith('/platform/tenants')) { list = [...list, { ...fresh, id: 't2', slug: body.slug, name: body.name }]; return json({ data: list[list.length - 1] }, 201) }
      if (method === 'PATCH' && u.includes('/domains/d1') && body.action === 'activate') {
        if (!dnsResolves && !body.force) return new Response(JSON.stringify({ title: 'O endereço ainda não resolve no DNS', status: 422, code: 'dns_not_resolving' }), { status: 422, headers: { 'Content-Type': 'application/problem+json' } })
        list = [legacy, { ...fresh, domains: [{ ...fresh.domains[0], status: 'active' }] }]
        return json({ data: list[1] })
      }
      if (method === 'GET' && u.endsWith('/domains/d1/dns')) return json({ data: { hostname: 'acme.tmsa.ind.br', records: ['10.0.0.5'], resolves: true, ingress: { enabled: true, state: ingressState, message: ingressState === 'error' ? 'limite de certificados' : null, certificate: { valid: ingressState === 'ok', expiresAt: ingressState === 'ok' ? '2027-03-14T11:17:51Z' : null, error: null } } } })
      if (method === 'POST' && u.endsWith('/domains/d1/ingress')) { ingressState = 'queued'; return json({ data: { hostname: 'acme.tmsa.ind.br', records: ['10.0.0.5'], resolves: true, ingress: { enabled: true, state: 'queued', message: null, certificate: { valid: false, expiresAt: null, error: null } } } }, 202) }
      if (method === 'GET' && ['/identity-providers', '/exports', '/purge', '/support-access'].some((suffix) => u.endsWith(suffix))) return json({ data: [], meta: { selfApproval: false, maxMinutes: 480 } })
      if (method === 'POST' && u.endsWith('/first-admin')) return json({ data: { activationUrl: 'https://acme.tmsa.ind.br/ativar?token=abc', expiresAt: '2026-12-20T10:00:00Z', user: { name: 'Ana Admin', email: 'ana@acme.com.br' } } }, 201)
      return json({ data: {} })
    }))
  })
  afterEach(() => vi.unstubAllGlobals())

  async function open() {
    const pinia = createPinia()
    setActivePinia(pinia)
    const w = mount(PlatformTenantsView, {
      global: { plugins: [PrimeVue, ToastService, pinia], stubs: { Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" class="dlg"><slot /></div>' } } },
      attachTo: document.body,
    })
    await flushPromises()
    return w
  }

  it('lista os tenants e avisa que a multiempresa está desligada', async () => {
    const w = await open()

    expect(w.find('[data-tenant="demo"]').text()).toContain('tenant original')
    expect(w.find('[data-tenant="acme"]').text()).toContain('acme.tmsa.ind.br')
    expect(w.find('[data-tenant="acme"]').text()).toContain('Em provisionamento')
    expect(w.find('[data-multitenant-off]').exists()).toBe(true)
  })

  it('sugere o identificador e o endereço a partir do nome e cria o tenant', async () => {
    const w = await open()

    await w.find('[data-new-tenant]').trigger('click')
    await w.find('#tn-name').setValue('Indústria São João')

    expect((w.find('#tn-slug').element as HTMLInputElement).value).toBe('industria-sao-joao')
    expect((w.find('#tn-host').element as HTMLInputElement).value).toBe('industria-sao-joao.tmsa.ind.br')

    await w.find('form').trigger('submit')
    await flushPromises()
    const post = calls.find((c) => c.method === 'POST' && c.url.endsWith('/platform/tenants'))
    expect(post?.body).toEqual({ name: 'Indústria São João', slug: 'industria-sao-joao', hostname: 'industria-sao-joao.tmsa.ind.br' })
  })

  it('recusa na tela um identificador reservado ou já usado e desabilita a criação', async () => {
    const w = await open()
    await w.find('[data-new-tenant]').trigger('click')

    await w.find('#tn-name').setValue('Admin')
    expect(w.text()).toContain('reservado')
    expect(w.find('form button[type="submit"]').attributes('disabled')).toBeDefined()

    await w.find('#tn-slug').setValue('acme')
    expect(w.text()).toContain('Já existe um tenant')
    expect(w.find('form button[type="submit"]').attributes('disabled')).toBeDefined()
  })

  it('não deixa ativar o tenant sem um endereço ativo', async () => {
    const w = await open()

    await w.find('[data-manage="acme"]').trigger('click')

    expect(w.find('[data-activate]').attributes('disabled')).toBeDefined()
  })

  it('pede confirmação quando o DNS não resolve e ativa com force depois de confirmar', async () => {
    const w = await open()
    await w.find('[data-manage="acme"]').trigger('click')

    await w.find('[data-activate-domain]').trigger('click')
    await flushPromises()

    expect(w.text()).toContain('não tem registro no DNS')
    expect(calls.filter((c) => c.method === 'PATCH').map((c) => c.body)).toEqual([{ action: 'activate', force: false }])

    await w.find('[data-confirm]').trigger('click')
    await flushPromises()

    expect(calls.filter((c) => c.method === 'PATCH').map((c) => c.body)).toEqual([{ action: 'activate', force: false }, { action: 'activate', force: true }])
  })

  it('ativa direto quando o DNS resolve, sem pedir confirmação', async () => {
    dnsResolves = true
    const w = await open()
    await w.find('[data-manage="acme"]').trigger('click')

    await w.find('[data-activate-domain]').trigger('click')
    await flushPromises()

    expect(calls.filter((c) => c.method === 'PATCH').map((c) => c.body)).toEqual([{ action: 'activate', force: false }])
    expect(w.find('[data-confirm]').exists()).toBe(false)
  })

  it('mostra no console o que falta para ligar a multiempresa', async () => {
    const w = await open()

    expect(w.find('[data-readiness]').exists()).toBe(true)
    expect(w.find('[data-readiness]').text()).toContain('tenant_id')
    expect(w.find('[data-readiness]').text()).toContain('Hoje não vale')
    expect(w.find('[data-readiness]').text()).toContain('1 de 4 atendidos')
  })

  it('cadastra o provedor de identidade e cria o primeiro administrador mostrando o link uma única vez', async () => {
    const w = await open()
    await w.find('[data-manage="acme"]').trigger('click')
    await w.find('[data-tab="identity"]').trigger('click')
    await flushPromises()

    expect(calls.some((c) => c.method === 'GET' && c.url.endsWith('/platform/tenants/t1/identity-providers'))).toBe(true)
    await w.find('#idp-tid').setValue('22222222-2222-2222-2222-222222222222')
    await w.find('[data-panel="identity"] form').trigger('submit')
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST' && c.url.endsWith('/identity-providers'))?.body).toEqual({ externalTenantId: '22222222-2222-2222-2222-222222222222' })

    await w.find('#adm-name').setValue('Ana Admin')
    await w.find('#adm-email').setValue('ana@acme.com.br')
    await w.find('#adm-user').setValue('ana.admin')
    await w.find('[data-create-admin]').trigger('click')
    await w.findAll('[data-panel="identity"] form')[1].trigger('submit')
    await flushPromises()

    expect(w.find('[data-admin-link]').text()).toContain('https://acme.tmsa.ind.br/ativar?token=abc')
    expect(w.find('[data-admin-link]').text()).toContain('Não será mostrado novamente')
  })

  it('só oferece o arquivamento no encerramento e a exclusão definitiva só com o tenant arquivado', async () => {
    list = [legacy, { ...fresh, status: 'decommissioning', domains: [{ ...fresh.domains[0], status: 'active' }] }]
    const w = await open()
    await w.find('[data-manage="acme"]').trigger('click')

    expect(w.find('[data-archive]').exists()).toBe(true)
    expect(w.find('[data-decommission]').exists()).toBe(false)
    await w.find('[data-tab="lifecycle"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-purge-request]').exists()).toBe(false)
    expect(w.find('[data-panel="lifecycle"]').text()).toContain('Disponível quando o tenant estiver arquivado')

    await w.find('[data-export-delivery]').trigger('click')
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST' && c.url.endsWith('/platform/tenants/t1/exports'))?.body).toEqual({ profile: 'delivery' })
  })

  it('ao validar o endereço mostra o estado do HTTPS e oferece criar o vhost e o certificado', async () => {
    ingressState = 'error'
    const w = await open()
    await w.find('[data-manage="acme"]').trigger('click')

    await w.findAll('[data-domains-table] button').find((b) => b.text().includes('Verificar DNS e HTTPS'))!.trigger('click')
    await flushPromises()

    expect(w.find('[data-ingress]').text()).toContain('Falha ao criar o HTTPS')
    expect(w.find('[data-ingress]').text()).toContain('limite de certificados')
    await w.find('[data-provision-ingress]').trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.method === 'POST' && c.url.endsWith('/domains/d1/ingress'))).toBe(true)
    expect(w.find('[data-ingress]').text()).toContain('Pedido na fila do servidor')
  })

  it('mostra o certificado válido e a data de vencimento quando o HTTPS já está pronto', async () => {
    ingressState = 'ok'
    const w = await open()
    await w.find('[data-manage="acme"]').trigger('click')

    await w.findAll('[data-domains-table] button').find((b) => b.text().includes('Verificar DNS e HTTPS'))!.trigger('click')
    await flushPromises()

    expect(w.find('[data-ingress]').text()).toContain('HTTPS válido')
    expect(w.find('[data-ingress]').text()).toContain('vence em')
    expect(w.find('[data-provision-ingress]').exists()).toBe(false)
  })
})
