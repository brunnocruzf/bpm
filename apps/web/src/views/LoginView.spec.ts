import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError } from '@/api/http'
import { auth, authState } from '@/auth'
import { renderGoogleButton } from '@/auth/google'
import LoginView from './LoginView.vue'

vi.mock('@/auth/google', () => ({ renderGoogleButton: vi.fn().mockResolvedValue(undefined), disableGoogleAutoSelect: vi.fn() }))

/** Tela de acesso (ADR-0022): /login só com Microsoft e conta local; visitante em /demo e SuperAdmin em /superadmin. */
const replace = vi.hoisted(() => vi.fn())
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace }) }))
vi.mock('@/api/http', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/api/http')>(),
  api: vi.fn(),
}))
vi.mock('@/auth', async () => {
  const { reactive } = await import('vue')
  const authState = reactive({
    methods: { entra: true, google: false, demo: false, demoUrl: null as string | null, superadmin: false, local: true },
    provider: 'entra' as 'entra' | 'google' | 'none',
    google: null as { clientId: string; hostedDomain: string | null } | null,
    demoInstance: false, entraReady: true, entraError: null as string | null, configLoaded: true,
  })
  return {
    authState,
    auth: {
      isAuthenticated: vi.fn(() => false), loginEntra: vi.fn(), loginDemo: vi.fn(), reset: vi.fn(), startSuperAdmin: vi.fn(), startLocal: vi.fn(), startGoogle: vi.fn(),
      openDemo: vi.fn(() => !!authState.methods.demoUrl),
    },
  }
})

const RouterLink = { props: ['to'], template: '<a :data-route="to.name"><slot /></a>' }

async function render(mode: 'entra' | 'demo' | 'superadmin', methods: Partial<typeof authState.methods> = {}, provider: 'entra' | 'google' | 'none' = 'entra') {
  authState.provider = provider
  authState.google = provider === 'google' ? { clientId: 'cid.apps.googleusercontent.com', hostedDomain: 'tmsa.example' } : null
  authState.methods = { entra: provider === 'entra', google: provider === 'google', demo: false, demoUrl: null, superadmin: false, local: true, ...methods }
  const wrapper = mount(LoginView, { props: { mode }, global: { stubs: { RouterLink } } })
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}
// authState é compartilhado: telas de testes anteriores seguem observando o estado e disparariam o botão do Google de novo
const mounted: { unmount: () => void }[] = []
afterEach(() => { mounted.splice(0).forEach((w) => w.unmount()) })

const routes = (w: Awaited<ReturnType<typeof render>>) => w.findAll('a[data-route]').map((a) => a.attributes('data-route'))

describe('tela de acesso', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    setActivePinia(createPinia())
  })

  it('o login mostra somente conta Microsoft e usuário local, mesmo com todos os métodos ativos', async () => {
    const wrapper = await render('entra', { demo: true, demoUrl: 'https://demo.tmsa.example/demo', superadmin: true })
    expect(wrapper.text()).toContain('Entrar com Microsoft')
    expect(wrapper.text()).toContain('Entrar com usuário local')
    expect(wrapper.text()).not.toMatch(/visitante|demonstração|SuperAdmin/i)
    expect(routes(wrapper)).toEqual(['login-local'])
    expect(wrapper.find('a[href*="demo"]').exists()).toBe(false) // nenhum link para a instância de demonstração
  })

  it('sem conta local habilitada, sobra só o botão Microsoft', async () => {
    const wrapper = await render('entra', { local: false, superadmin: true })
    expect(wrapper.text()).toContain('Entrar com Microsoft')
    expect(wrapper.text()).not.toContain('usuário local')
    expect(routes(wrapper)).toEqual([])
  })

  describe('provedor corporativo único (ADR-0042)', () => {
    it('com o Google, mostra só o botão do Google (nenhum botão Microsoft) e mantém a conta local', async () => {
      const wrapper = await render('entra', {}, 'google')
      expect(wrapper.find('.lg-google').exists()).toBe(true)
      expect(wrapper.text()).not.toContain('Entrar com Microsoft')
      expect(wrapper.text()).toContain('Entrar com usuário local')
      expect(wrapper.text()).toContain('validada pelo Google')
      expect(renderGoogleButton).toHaveBeenCalledOnce()
    })

    it('troca o ID token por sessão uma única vez e entra', async () => {
      vi.mocked(api).mockResolvedValue({} as never)
      await render('entra', {}, 'google')
      const onCredential = vi.mocked(renderGoogleButton).mock.calls[0][2]
      onCredential('id-token-do-google')
      await flushPromises()
      expect(api).toHaveBeenCalledWith('/auth/google/login', { method: 'POST', body: { credential: 'id-token-do-google' } })
      expect(auth.startGoogle).toHaveBeenCalledOnce()
      expect(replace).toHaveBeenCalledWith('/')
    })

    it('conta recusada pelo servidor mostra o motivo e não deixa sessão', async () => {
      vi.mocked(api).mockRejectedValue(new ApiError({ status: 403, title: 'Conta não cadastrada', detail: 'Sua conta Google foi reconhecida, mas ainda não foi cadastrada.', code: 'google_account_not_provisioned' } as never))
      const wrapper = await render('entra', {}, 'google')
      vi.mocked(renderGoogleButton).mock.calls[0][2]('id-token')
      await flushPromises()
      expect(wrapper.text()).toContain('ainda não foi cadastrada')
      expect(auth.startGoogle).not.toHaveBeenCalled()
      expect(auth.reset).toHaveBeenCalled()
    })

    it('sem provedor corporativo, explica e deixa a conta local', async () => {
      const wrapper = await render('entra', {}, 'none')
      expect(wrapper.text()).toContain('Nenhum provedor corporativo está ativo')
      expect(wrapper.text()).not.toContain('Entrar com Microsoft')
      expect(renderGoogleButton).not.toHaveBeenCalled()
    })

    it('padrão do ambiente (Entra) sem nada configurado: não mostra o nome de nenhum provedor e explica onde configurar', async () => {
      const wrapper = await render('entra', { entra: false, google: false }, 'entra')
      expect(wrapper.text()).not.toContain('Entrar com Microsoft')
      expect(wrapper.text()).not.toContain('validada pela Microsoft')
      expect(wrapper.text()).not.toContain('validada pelo Google')
      expect(wrapper.text()).toContain('login corporativo ainda não foi configurado')
      expect(wrapper.text()).toContain('Configurações → Autenticação')
      expect(wrapper.text()).toContain('Entrar com usuário local')
      expect(renderGoogleButton).not.toHaveBeenCalled()
    })
  })

  it('/demo na instância de demonstração lista os perfis fictícios', async () => {
    vi.mocked(api).mockResolvedValue([{ username: 'cq', name: 'Carla — CQ Recebimento', area: 'Qualidade', roles: ['Bpm.TaskWorker'], groups: ['CQ'] }] as never)
    const wrapper = await render('demo', { demo: true })
    expect(api).toHaveBeenCalledWith('/dev/users')
    expect(wrapper.text()).toContain('Carla — CQ Recebimento')
    expect(wrapper.text()).toContain('Usuários e dados fictícios')
    expect(auth.openDemo).not.toHaveBeenCalled()

    await wrapper.find('button.lg-demo-card').trigger('click')
    expect(auth.loginDemo).toHaveBeenCalledWith('cq')
  })

  it('/demo numa base oficial leva à instância de demonstração separada, sem listar perfis daqui', async () => {
    const wrapper = await render('demo', { demo: false, demoUrl: 'https://bpm.tmsa.example:8088/demo' })
    expect(auth.openDemo).toHaveBeenCalled()
    expect(api).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Abrindo o ambiente de demonstração')
    expect(wrapper.find('a[href="https://bpm.tmsa.example:8088/demo"]').exists()).toBe(true)
  })

  it('/demo sem demonstração configurada explica e volta ao login', async () => {
    const wrapper = await render('demo')
    expect(wrapper.text()).toContain('não está disponível neste endereço')
    expect(routes(wrapper)).toEqual(['login'])
  })

  it('/superadmin mostra o formulário só quando o método está habilitado para esta rede', async () => {
    let wrapper = await render('superadmin', { superadmin: true })
    expect(wrapper.find('form').exists()).toBe(true)
    expect(wrapper.find('#lg-pass').attributes('type')).toBe('password')

    wrapper = await render('superadmin', { superadmin: false })
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.text()).toContain('desabilitado neste ambiente ou não é permitido a partir desta rede')
  })
})
