import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

/** Métodos de login do SPA (ADR-0015): o servidor decide; o SPA guarda só a sessão do método escolhido. */
type AuthModule = typeof import('./index')

function mockConfig(methods: Record<string, unknown>, entra: unknown = null) {
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ driver: 'dev', source: 'environment', entra, methods }), { status: 200 })))
}

async function load(demoBuild: boolean): Promise<AuthModule> {
  vi.resetModules()
  vi.stubEnv('VITE_AUTH_MODE', demoBuild ? 'dev' : 'entra')
  vi.stubEnv('VITE_ENTRA_CLIENT_ID', '')
  vi.stubEnv('VITE_ENTRA_TENANT_ID', '')
  return import('./index')
}

describe('auth (métodos simultâneos)', () => {
  beforeEach(() => sessionStorage.clear())
  afterEach(() => {
    vi.unstubAllEnvs()
    vi.unstubAllGlobals()
  })

  it('reflete os métodos do servidor; visitante só existe em build de demonstração', async () => {
    mockConfig({ entra: false, demo: true, demoUrl: 'javascript:alert(1)', superadmin: true })
    let m = await load(false)
    await m.auth.init()
    expect(m.authState.methods).toEqual({ entra: false, google: false, demo: false, demoUrl: null, superadmin: true, local: false })
    expect(m.authState.entraReady).toBe(false)
    expect(m.authState.entraError).toMatch(/não configurado/)
    await expect(m.auth.loginDemo('admin')).rejects.toThrow()

    mockConfig({ entra: false, demo: true, demoUrl: 'https://demo.tmsa.example', superadmin: false })
    m = await load(true)
    await m.auth.init()
    expect(m.authState.methods.demo).toBe(true)
    expect(m.authState.methods.demoUrl).toBe('https://demo.tmsa.example')

    mockConfig({ entra: false, demo: false, superadmin: false, local: true })
    m = await load(false)
    await m.auth.init()
    expect(m.authState.methods.local).toBe(true)
  })

  it('com o provedor Google (ADR-0042), não carrega o MSAL e guarda só a marca de sessão — nunca o ID token', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string) => (String(url).includes('/auth/google/logout')
      ? new Response(null, { status: 204 })
      : new Response(JSON.stringify({ provider: 'google', entra: null, google: { clientId: 'cid.apps.googleusercontent.com', hostedDomain: 'tmsa.example' }, methods: { entra: false, google: true, local: true } }), { status: 200 }))))
    const m = await load(false)
    await m.auth.init()
    expect(m.authState.provider).toBe('google')
    expect(m.authState.google).toEqual({ clientId: 'cid.apps.googleusercontent.com', hostedDomain: 'tmsa.example' })
    expect(m.authState.methods).toMatchObject({ google: true, entra: false, local: true })
    expect(m.authState.entraReady).toBe(false)
    expect(m.authState.entraError).toBeNull()
    expect(m.auth.isAuthenticated()).toBe(false)

    await m.auth.startGoogle()
    expect(m.auth.method()).toBe('google')
    expect(m.auth.isAuthenticated()).toBe(true)
    expect(await m.auth.getToken()).toBeNull() // a sessão é um cookie HttpOnly: não há bearer no JS
    expect(m.auth.loginRoute()).toBe('login')
    const stored = Object.keys(sessionStorage).map((k) => sessionStorage.getItem(k)).join('|')
    expect(stored).not.toMatch(/eyJ|credential|token/i)

    // trocar de método revoga a sessão do Google no servidor
    await m.auth.startLocal()
    expect(vi.mocked(fetch).mock.calls.some(([u]) => String(u).endsWith('/auth/google/logout'))).toBe(true)
    expect(m.auth.method()).toBe('local')
  })

  it('provedor Google sem client ID informa que não está configurado', async () => {
    mockConfig({ entra: false, google: false, local: true })
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ provider: 'google', entra: null, google: null, methods: { google: false, local: true } }), { status: 200 })))
    const m = await load(false)
    await m.auth.init()
    expect(m.authState.google).toBeNull()
    expect(m.authState.methods.google).toBe(false)
    expect(m.authState.entraError).toMatch(/Google ainda não configurado/)
  })

  it('visitante usa token dev:<usuário> e sai sem resíduos', async () => {
    mockConfig({ demo: true })
    const { auth } = await load(true)
    await auth.init()
    expect(auth.isAuthenticated()).toBe(false)
    await auth.loginDemo('cq')
    expect(auth.method()).toBe('demo')
    expect(await auth.getToken()).toBe('dev:cq')
    await auth.logout()
    expect(auth.isAuthenticated()).toBe(false)
    expect(sessionStorage.length).toBe(0)
  })

  it('SuperAdmin guarda somente o token opaco (nunca a senha) e expira', async () => {
    mockConfig({ superadmin: true })
    const { auth } = await load(false)
    await auth.init()
    const expiresAt = new Date(Date.now() + 60_000).toISOString()
    await auth.startSuperAdmin({ token: 'bpmsa_abc', expiresAt, user: { name: 'SuperAdmin' } })
    expect(auth.method()).toBe('superadmin')
    expect(auth.isAuthenticated()).toBe(true)
    expect(await auth.getToken()).toBe('bpmsa_abc')
    expect(auth.superAdminSession()).toEqual({ expiresAt, name: 'SuperAdmin' })
    const stored = Object.keys(sessionStorage).map((k) => sessionStorage.getItem(k)).join('|')
    expect(stored).not.toMatch(/password|senha/i)

    // 401 da API: a sessão local deixa de valer
    auth.expireLocal()
    expect(auth.isAuthenticated()).toBe(false)

    // expiração absoluta também é respeitada no cliente
    await auth.startSuperAdmin({ token: 'bpmsa_old', expiresAt: new Date(Date.now() - 1000).toISOString(), user: { name: 'SuperAdmin' } })
    expect(auth.isAuthenticated()).toBe(false)
    expect(await auth.getToken()).toBeNull()
  })

  it('cada método volta à própria tela de entrada; só a instância de demonstração abre em /demo', async () => {
    mockConfig({ demo: true, superadmin: true, local: true }, null)
    let m = await load(true)
    await m.auth.init()
    expect(m.authState.demoInstance).toBe(false)
    expect(m.auth.loginRoute()).toBe('login') // desenvolvimento com visitante: /login continua sendo a entrada

    await m.auth.startSuperAdmin({ token: 'bpmsa_x', expiresAt: new Date(Date.now() + 60_000).toISOString(), user: { name: 'SA' } })
    expect(m.auth.loginRoute()).toBe('superadmin')
    await m.auth.loginDemo('cq')
    expect(m.auth.loginRoute()).toBe('demo')
    await m.auth.logout()

    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ demoInstance: true, entra: null, methods: { demo: true, local: true } }), { status: 200 })))
    m = await load(true)
    await m.auth.init()
    expect(m.authState.demoInstance).toBe(true)
    expect(m.auth.loginRoute()).toBe('demo')

    // build sem visitante nunca trata a instância como demonstração
    m = await load(false)
    await m.auth.init()
    expect(m.authState.demoInstance).toBe(false)
    expect(m.auth.loginRoute()).toBe('login')
  })

  it('/demo numa base oficial leva só ao endereço http(s) informado pelo servidor', async () => {
    const replace = vi.fn()
    vi.stubGlobal('location', { ...window.location, replace })
    mockConfig({ demo: false, demoUrl: 'https://bpm.tmsa.example:8088/demo' })
    let m = await load(true)
    await m.auth.init()
    expect(m.auth.openDemo()).toBe(true)
    expect(replace).toHaveBeenCalledWith('https://bpm.tmsa.example:8088/demo')

    replace.mockClear()
    mockConfig({ demo: false, demoUrl: 'javascript:alert(1)' })
    m = await load(true)
    await m.auth.init()
    expect(m.auth.openDemo()).toBe(false)
    expect(replace).not.toHaveBeenCalled()
  })

  it('trocar de método descarta a sessão anterior', async () => {
    mockConfig({ demo: true, superadmin: true })
    const { auth } = await load(true)
    await auth.init()
    await auth.loginDemo('admin')
    await auth.startSuperAdmin({ token: 'bpmsa_x', expiresAt: new Date(Date.now() + 60_000).toISOString(), user: { name: 'SA' } })
    expect(sessionStorage.getItem('bpm.devUser')).toBeNull()
    expect(await auth.getToken()).toBe('bpmsa_x')
  })
})
