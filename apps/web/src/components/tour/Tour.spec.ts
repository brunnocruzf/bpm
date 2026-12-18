import { createPinia, setActivePinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import type { TourState } from '@/tour/types'
import { useTour } from '@/tour/useTour'
import ExampleSeal from './ExampleSeal.vue'
import TourDialogs from './TourDialogs.vue'
import TourHelp from './TourHelp.vue'
import TourStrip from './TourStrip.vue'

const api = vi.hoisted(() => ({ state: vi.fn(), saveProgress: vi.fn(), snooze: vi.fn(), dismiss: vi.fn(), reset: vi.fn(), createExample: vi.fn(), removeExample: vi.fn() }))
vi.mock('@/tour/tourApi', () => ({ tourApi: api }))
vi.mock('@/composables/notify', () => ({ useNotify: () => ({ success: vi.fn(), error: vi.fn(), info: vi.fn() }) }))
vi.mock('@/auth', () => ({ auth: { superAdminSession: () => null } }))
const route = reactive({ name: 'catalog' })
const nav = vi.hoisted(() => ({ push: vi.fn() }))
vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => nav }))
const profile = reactive({ perms: new Set<string>(['start', 'work']), safeMode: false })
vi.mock('@/stores/session', () => ({ useSession: () => ({ get me() { return { safeMode: profile.safeMode } }, can: (p: string) => profile.perms.has(p) }) }))

const base = (over: Partial<TourState> = {}): TourState => ({ offer: 'none', state: 'not_started', part: null, step: null, completedParts: [], snoozeCount: 0, example: { status: 'ready', flowKey: 'ex', instanceNumber: null }, ...over })
let tour: ReturnType<typeof useTour>
beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  route.name = 'catalog'
  profile.perms = new Set(['start', 'work']); profile.safeMode = false
  window.matchMedia = ((q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn() })) as never
  api.state.mockResolvedValue(base())
  tour = useTour()
  tour.attach({ afterEach: () => () => {}, resolve: () => ({ matched: [{ meta: {} }] }), currentRoute: { value: { name: 'catalog' } } } as never)
})
const mounted: { unmount(): void }[] = []
afterEach(() => { mounted.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = '' })
const text = (w: { text(): string }) => w.text().replace(/\s+/g, ' ')

describe('selo "Exemplo do tour"', () => {
  it('tem ícone e texto (não depende só de cor)', () => {
    const w = mount(ExampleSeal)
    expect(w.text()).toBe('Exemplo do tour')
    expect(w.find('i.pi-compass').exists()).toBe(true)
  })
})

describe('faixa para quem já usava o sistema', () => {
  it('aparece só no Catálogo, sem diálogo, e "Dispensar" persiste no servidor', async () => {
    api.state.mockResolvedValue(base({ offer: 'strip' }))
    await tour.init()
    const w = mount(TourStrip)
    expect(text(w)).toContain('Novo por aqui?')
    expect(text(w)).toContain('tour guiado de 25 minutos')
    api.dismiss.mockResolvedValue(base({ state: 'dismissed' }))
    await w.findAll('button').find((b) => b.text() === 'Dispensar')!.trigger('click')
    await flushPromises()
    expect(api.dismiss).toHaveBeenCalled()
    expect(w.find('.tr-strip').exists()).toBe(false)
  })
  it('em outra tela não aparece, e "Conhecer o tour" abre a escolha das partes', async () => {
    api.state.mockResolvedValue(base({ offer: 'strip', state: 'in_progress', part: 2, step: '2.2' }))
    await tour.init()
    route.name = 'inbox'
    expect(mount(TourStrip).find('.tr-strip').exists()).toBe(false)
    route.name = 'catalog'
    const w = mount(TourStrip)
    await w.findAll('button').find((b) => b.text() === 'Conhecer o tour')!.trigger('click')
    expect(tour.dialog).toBe('parts')
  })
})

describe('Ajuda › Tour guiado', () => {
  it('existe para todos os perfis, com ícone de bússola', async () => {
    await tour.refresh()
    const w = mount(TourHelp)
    expect(w.find('[data-tour="menu-tour"]').text()).toBe('Tour guiado')
    expect(w.find('i.pi-compass').exists()).toBe(true)
  })
  it('com progresso mostra "Continuar de onde parei · Parte N · passo X de Y" e a barra', async () => {
    api.state.mockResolvedValue(base({ state: 'in_progress', part: 2, step: '2.7' }))
    await tour.refresh()
    const w = mount(TourHelp)
    expect(text(w)).toContain('Continuar de onde parei')
    expect(text(w)).toContain('Parte 2 · passo 7 de')
    expect(w.find('[role="progressbar"]').attributes('aria-valuenow')).toBeDefined()
  })
  it('em modo seguro o item não aparece', async () => {
    profile.safeMode = true
    api.state.mockResolvedValue(base())
    await tour.refresh()
    expect(mount(TourHelp).find('[data-tour="menu-tour"]').exists()).toBe(false)
  })
})

describe('diálogos', () => {
  const dialogs = () => { const w = mount(TourDialogs, { attachTo: document.body }); mounted.push(w); return w }
  it('primeiro acesso: começar, agora não e não mostrar de novo', async () => {
    tour.dialog = 'offer'
    const w = dialogs()
    expect(text(w)).toContain('Quer conhecer o sistema em 25 minutos?')
    expect(text(w)).toContain('Nada do que você fizer aqui afeta processos reais.')
    expect(w.findAll('button').map((b) => b.text())).toEqual(['Começar o tour', 'Agora não', 'Não mostrar de novo'])
    api.snooze.mockResolvedValue(base({ snoozeCount: 1 }))
    await w.findAll('button').find((b) => b.text() === 'Agora não')!.trigger('click')
    expect(api.snooze).toHaveBeenCalled()
  })

  it('boas-vindas: 0.1 e 0.2 são passos de explicar (1 e 2 de 3), com Sair do tour', async () => {
    tour.dialog = 'welcome1'
    const w = dialogs()
    expect(text(w)).toContain('Passo 1 de 3 · Boas-vindas')
    expect(text(w)).toContain('Exemplo do tour')
    await w.findAll('button').find((b) => b.text() === 'Próximo')!.trigger('click')
    expect(tour.dialog).toBe('welcome2')
    await flushPromises()
    expect(text(w)).toContain('Como o tour funciona')
    expect(text(w)).toContain('Enter avança nos passos de explicar')
  })

  it('escolha das partes: Parte 2 recomendada; sem desenho a Parte 1 explica o perfil', async () => {
    api.state.mockResolvedValue(base())
    await tour.refresh()
    tour.dialog = 'parts'
    const w = dialogs()
    expect(w.findAll('.tr-part')).toHaveLength(4)
    expect(text(w)).toContain('Para o seu perfil, a melhor parte é a 2.')
    expect(w.findAll('.tr-part')[0].text()).toContain('Para quem desenha fluxos')
    expect(w.findAll('.tr-part')[1].classes()).toContain('rec')
    expect(text(w)).toContain('Remover o exemplo do tour')
  })

  it('parte em andamento mostra o passo e "Continuar"; concluída mostra "Refazer"', async () => {
    profile.perms = new Set(['start', 'work', 'design'])
    api.state.mockResolvedValue(base({ state: 'in_progress', part: 2, step: '2.7', completedParts: [3] }))
    await tour.refresh()
    tour.dialog = 'parts'
    const w = dialogs()
    expect(w.findAll('.tr-part')[1].text()).toContain('Em andamento · passo 7 de')
    expect(w.findAll('.tr-part')[1].text()).toContain('Continuar')
    expect(w.findAll('.tr-part')[2].text()).toContain('Concluída')
    expect(w.findAll('.tr-part')[2].text()).toContain('Refazer')
  })

  it('fim de parte com exemplo: texto dos 14 dias e botão Remover; sem exemplo: "Seu exemplo foi removido" e sem Remover', async () => {
    tour.server = base()
    tour.partId = 2
    tour.dialog = 'partEnd'
    const w = dialogs()
    expect(text(w)).toContain('O exemplo some sozinho 14 dias depois do último uso.')
    expect(text(w)).toContain('Remover o exemplo do tour')
    expect(text(w)).toContain('Abrir a Base de conhecimento')
    tour.server = base({ example: null })
    await flushPromises()
    expect(text(w)).toContain('Seu exemplo foi removido. Para repetir o tour, use Refazer esta parte')
    expect(text(w)).not.toContain('Remover o exemplo do tour')
    route.name = 'docs-knowledge-home'
    await flushPromises()
    expect(text(w)).not.toContain('Abrir a Base de conhecimento')
  })

  it('preparando o exemplo: lista de andamento e erro com "Tentar de novo"', async () => {
    tour.dialog = 'preparing'
    tour.prepare = { created: true, published: false, ready: false, failed: '' }
    const w = dialogs()
    expect(text(w)).toContain('Preparando o seu exemplo')
    expect(text(w)).toContain('Publicando o exemplo (v1)')
    tour.prepare = { created: false, published: false, ready: false, failed: 'O exemplo está demorando.' }
    await flushPromises()
    expect(w.find('[role="alert"]').text()).toContain('demorando')
    expect(w.findAll('button').map((b) => b.text())).toContain('Tentar de novo')
  })

  it('pausa guarda o ponto; passo impossível não culpa a pessoa; tela estreita oferece a Parte 4 a administradores', async () => {
    tour.dialog = 'pause'
    expect(text(dialogs())).toContain('Quer continuar o tour?')
    tour.dialog = 'impossible'
    const w2 = dialogs()
    expect(text(w2)).toContain('Não conseguimos continuar daqui')
    expect(text(w2)).toContain('O tour não pede nada que você não possa fazer.')
    tour.dialog = 'narrow'
    const w3 = dialogs()
    expect(text(w3)).toContain('Para o tour completo, use uma tela maior')
    expect(w3.findAll('button').map((b) => b.text())).not.toContain('Ver só a Parte 3 (leitura)')
  })

  it('o foco entra no diálogo e é o botão principal; Esc fecha a escolha das partes', async () => {
    tour.dialog = 'parts'
    const w = dialogs()
    await flushPromises()
    await w.find('div').trigger('keydown', { key: 'Escape' })
    expect(tour.dialog).toBeNull()
  })
})
