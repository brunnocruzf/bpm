import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import { auth, authState } from '@/auth'
import LoginView from './LoginView.vue'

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
    methods: { entra: true, demo: false, demoUrl: null as string | null, superadmin: false, local: true },
    demoInstance: false, entraReady: true, entraError: null as string | null, configLoaded: true,
  })
  return {
    authState,
    auth: {
      isAuthenticated: vi.fn(() => false), loginEntra: vi.fn(), loginDemo: vi.fn(), reset: vi.fn(), startSuperAdmin: vi.fn(), startLocal: vi.fn(),
      openDemo: vi.fn(() => !!authState.methods.demoUrl),
    },
  }
})

const RouterLink = { props: ['to'], template: '<a :data-route="to.name"><slot /></a>' }

async function render(mode: 'entra' | 'demo' | 'superadmin', methods: Partial<typeof authState.methods> = {}) {
  authState.methods = { entra: true, demo: false, demoUrl: null, superadmin: false, local: true, ...methods }
  const wrapper = mount(LoginView, { props: { mode }, global: { stubs: { RouterLink } } })
  await flushPromises()
  return wrapper
}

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
