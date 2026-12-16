import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import type { TourState } from './types'
import { useTour } from './useTour'
import { editorGesture } from './bus'

const api = vi.hoisted(() => ({ state: vi.fn(), saveProgress: vi.fn(), snooze: vi.fn(), dismiss: vi.fn(), reset: vi.fn(), createExample: vi.fn(), removeExample: vi.fn() }))
vi.mock('./tourApi', () => ({ tourApi: api }))
const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
const agent = vi.hoisted(() => ({ availabilityGlobal: vi.fn() }))
vi.mock('@/composables/aiAgent', () => ({ agentApi: agent }))
const auth = vi.hoisted(() => ({ superAdmin: null as null | object }))
vi.mock('@/auth', () => ({ auth: { superAdminSession: () => auth.superAdmin } }))

// perfil: quais permissões a pessoa tem; a mesma regra do menu decide as telas (permission no meta da rota)
const profile = reactive({ perms: new Set<string>(['start', 'work']), safeMode: false })
vi.mock('@/stores/session', () => ({ useSession: () => ({ get me() { return { safeMode: profile.safeMode } }, can: (p: string) => profile.perms.has(p) }) }))
const ROUTE_PERMISSION: Record<string, string | undefined> = { 'admin-groups': 'admin', 'admin-integrations': 'admin', 'admin-decision-tables': 'admin', settings: 'settings', reports: 'reports', audit: 'audit' }

function fakeRouter() {
  const hooks = new Set<(to: { name: string; query: Record<string, string> }) => void>()
  return {
    afterEach: (fn: (to: { name: string; query: Record<string, string> }) => void) => { hooks.add(fn); return () => { hooks.delete(fn) } },
    resolve: (loc: { name: string }) => ({ matched: [{ meta: { permission: ROUTE_PERMISSION[loc.name] } }] }),
    currentRoute: { value: { name: 'catalog' as string, params: {} as Record<string, string> } },
    go(to: { name: string; query?: Record<string, string>; params?: Record<string, string> }) { this.currentRoute.value = { name: to.name, params: to.params ?? {} }; hooks.forEach((h) => h({ ...to, query: to.query ?? {} })) },
  }
}

const base = (over: Partial<TourState> = {}): TourState => ({ offer: 'none', state: 'not_started', part: null, step: null, completedParts: [], snoozeCount: 0, example: { status: 'ready', flowKey: 'ex', instanceNumber: null }, ...over })
const flush = async () => { for (let i = 0; i < 6; i++) await Promise.resolve() }
const mountTarget = (name: string) => { const el = document.createElement('button'); el.dataset.tour = name; document.body.appendChild(el); return el }

let tour: ReturnType<typeof useTour>
let router: ReturnType<typeof fakeRouter>
beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  HTMLElement.prototype.getClientRects = (() => [{}]) as never
  HTMLElement.prototype.scrollIntoView = vi.fn()
  window.matchMedia = ((q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn() })) as never
  sessionStorage.clear()
  document.body.innerHTML = ''
  profile.perms = new Set(['start', 'work']); profile.safeMode = false; auth.superAdmin = null
  api.state.mockResolvedValue(base())
  api.saveProgress.mockImplementation(async (b) => ({ ...base(), ...b, state: 'in_progress' }))
  tour = useTour()
  router = fakeRouter()
  tour.attach(router as never)
})
afterEach(() => { tour.exit(); vi.useRealTimers() })

describe('oferta do tour', () => {
  it('usuário novo vê o diálogo uma vez por sessão', async () => {
    api.state.mockResolvedValue(base({ offer: 'dialog' }))
    await tour.init()
    expect(tour.dialog).toBe('offer')
    tour.closeDialog()
    setActivePinia(createPinia())
    const again = useTour()
    again.attach(router as never)
    await again.init()
    expect(again.dialog).toBeNull() // a mesma sessão do navegador não vê de novo
  })
  it('quem já usava o sistema vê a faixa, nunca o diálogo', async () => {
    api.state.mockResolvedValue(base({ offer: 'strip' }))
    await tour.init()
    expect(tour.stripOpen).toBe(true)
    expect(tour.dialog).toBeNull()
  })
  it('modo seguro e SuperAdmin: nada é oferecido nem chamado', async () => {
    profile.safeMode = true
    await tour.init()
    expect(api.state).not.toHaveBeenCalled()
    expect(tour.eligible).toBe(false)
  })
  it('"Agora não" e "Não mostrar de novo" vão ao servidor e fecham', async () => {
    api.state.mockResolvedValue(base({ offer: 'dialog' }))
    await tour.init()
    api.snooze.mockResolvedValue(base({ snoozeCount: 1 }))
    await tour.snooze()
    expect(api.snooze).toHaveBeenCalled()
    expect(tour.dialog).toBeNull()
    api.dismiss.mockResolvedValue(base({ state: 'dismissed' }))
    await tour.dismiss()
    expect(api.dismiss).toHaveBeenCalled()
  })
})

describe('roteiro por perfil (D6)', () => {
  it('sem administração: a Parte 3 começa em "Existe uma área só para administradores" e só visita o que o menu mostra', () => {
    expect(tour.stepsFor(3).map((s) => s.id)).toEqual(['3.0', '3.9', '3.10'])
  })
  it('administrador: os dez passos, sem o aviso de quem não administra', () => {
    profile.perms = new Set(['admin', 'settings'])
    expect(tour.stepsFor(3).map((s) => s.id)).toEqual(['3.1', '3.2', '3.3', '3.4', '3.5', '3.6', '3.7', '3.8', '3.9', '3.10'])
  })
  it('2.17 só aparece para quem abre Relatórios ou Auditoria', () => {
    expect(tour.stepsFor(2).map((s) => s.id)).not.toContain('2.17')
    profile.perms = new Set(['reports'])
    expect(tour.stepsFor(2).map((s) => s.id)).toContain('2.17')
  })
  it('Parte 1: sem perfil de desenho é bloqueada com o motivo; com perfil, pode iniciar', () => {
    expect(tour.partStatus(1)).toBe('locked')
    profile.perms = new Set(['design'])
    expect(tour.partStatus(1)).toBe('not_started')
  })
})

describe('motor: passos', () => {
  it('retomada em um fluxo real reinicia no catálogo, mesmo com alvos idênticos', async () => {
    profile.perms = new Set(['design'])
    mountTarget('menu-catalogo')
    mountTarget('editor-nova-versao')
    api.state.mockResolvedValue(base({ state: 'in_progress', part: 1, step: '1.4' }))
    await tour.refresh()
    router.go({ name: 'flow-editor', params: { flowKey: 'real' } })
    await tour.resumeTour()
    expect(tour.step?.id).toBe('1.1')
    mountTarget('catalogo-exemplo-abrir')
    await tour.advance()
    router.go({ name: 'flow-editor', params: { flowKey: 'real' } })
    await flush()
    expect(tour.step?.id).toBe('1.2')
    mountTarget('editor-cabecalho')
    router.go({ name: 'flow-editor', params: { flowKey: 'ex' } })
    await flush()
    expect(tour.step?.id).toBe('1.3')
    router.go({ name: 'flow-editor', params: { flowKey: 'real' } })
    await flush()
    expect(tour.step?.id).toBe('1.1')
  })

  it('pular alvo ausente fecha o aviso e libera o próximo balão', async () => {
    vi.useFakeTimers()
    profile.perms = new Set(['design'])
    router.go({ name: 'flow-editor', params: { flowKey: 'ex' } })
    mountTarget('formulario-construtor')
    await tour.refresh()
    const start = tour.startPart(1, true, '1.16')
    await vi.advanceTimersByTimeAsync(6100)
    await start
    expect(tour.dialog).toBe('impossible')
    await tour.skipStep()
    expect(tour.dialog).toBeNull()
    expect(tour.step?.id).toBe('1.17')
    expect(tour.active).toBe(true)
  })

  it('Parte 1 só avança com o evento do exemplo e desarma ao pausar', async () => {
    profile.perms = new Set(['design'])
    router.go({ name: 'flow-editor', params: { flowKey: 'ex' } })
    mountTarget('formulario-construtor')
    mountTarget('campo-propriedades')
    await tour.refresh()
    await tour.startPart(1, true, '1.15')
    editorGesture('outro-fluxo', 'field-opened')
    await flush()
    expect(tour.step?.id).toBe('1.15')
    editorGesture('ex', 'field-opened')
    await flush()
    expect(tour.step?.id).toBe('1.16')
    expect(api.saveProgress).toHaveBeenLastCalledWith({ part: 1, step: '1.16', completedParts: [] })
    tour.pause()
    editorGesture('ex', 'field-saved')
    await flush()
    expect(tour.step?.id).toBe('1.16')
    await tour.continueTour()
    editorGesture('ex', 'field-saved')
    await flush()
    expect(tour.step?.id).toBe('1.17')
  })

  it('Parte 1 mantém Já fiz e Pular passo quando eventos não chegam; não remove o exemplo ao concluir', async () => {
    profile.perms = new Set(['design'])
    router.go({ name: 'flow-editor', params: { flowKey: 'ex' } })
    for (const name of ['formulario-construtor', 'campo-propriedades', 'editor-abas']) mountTarget(name)
    await tour.refresh()
    await tour.startPart(1, true, '1.15')
    await tour.markDone()
    expect(tour.step?.id).toBe('1.16')
    await tour.skipStep()
    expect(tour.skipped).toContain('1.16')
    expect(tour.step?.id).toBe('1.17')
    await tour.startPart(1, true, '1.22')
    expect(tour.dialog).toBeNull()
    await tour.advance()
    expect(tour.dialog).toBe('partEnd')
    expect(api.saveProgress).toHaveBeenLastCalledWith({ part: 1, step: '1.22', completedParts: [1] })
    expect(api.removeExample).not.toHaveBeenCalled()
  })

  it('passo de ação avança quando a pessoa clica no alvo e o progresso é gravado', async () => {
    mountTarget('menu-area-compras')
    await tour.refresh()
    await tour.startPart(2, true)
    expect(tour.step?.id).toBe('2.1')
    expect(tour.phase).toBe('active')
    expect(api.saveProgress).toHaveBeenLastCalledWith(expect.objectContaining({ part: 2, step: '2.1' }))
    mountTarget('catalogo-exemplo-iniciar')
    document.querySelector<HTMLElement>('[data-tour="menu-area-compras"]')!.click()
    await flush()
    expect(tour.step?.id).toBe('2.2')
    expect(api.saveProgress).toHaveBeenLastCalledWith(expect.objectContaining({ step: '2.2' }))
  })

  it('o tour nunca clica pela pessoa: sem gesto o passo não avança', async () => {
    mountTarget('menu-area-compras')
    await tour.startPart(2, true)
    await flush()
    expect(tour.step?.id).toBe('2.1')
  })

  it('o gesto também pode ser a mudança de tela', async () => {
    mountTarget('menu-area-compras')
    mountTarget('catalogo-exemplo-iniciar')
    await tour.startPart(2, true)
    router.go({ name: 'catalog', query: { category: 'Outra' } })
    await flush()
    expect(tour.step?.id).toBe('2.1') // outra área não conta
    router.go({ name: 'catalog', query: { category: 'Compras' } })
    await flush()
    expect(tour.step?.id).toBe('2.2')
  })

  it('"Já fiz" e "Pular passo" sempre funcionam; o pulo fica registrado', async () => {
    mountTarget('menu-area-compras'); mountTarget('catalogo-exemplo-iniciar'); mountTarget('abertura-formulario')
    await tour.startPart(2, true)
    await tour.markDone()
    expect(tour.step?.id).toBe('2.2')
    await tour.skipStep()
    expect(tour.step?.id).toBe('2.3')
    expect(tour.skipped).toEqual(['2.2'])
  })

  it('passo de explicar com alvo ausente é pulado e registrado', async () => {
    vi.useFakeTimers()
    mountTarget('menu-area-compras'); mountTarget('catalogo-exemplo-iniciar')
    await tour.startPart(2, true, '2.2')
    router.go({ name: 'flow-start' }) // 2.2 concluído pelo gesto
    await vi.advanceTimersByTimeAsync(7000) // 2.3 não tem alvo na tela: pulado
    expect(tour.skipped).toContain('2.3')
    expect(tour.step?.id).not.toBe('2.3')
  })

  it('passo de ação sem alvo mostra "Não conseguimos continuar daqui"', async () => {
    vi.useFakeTimers()
    const run = tour.startPart(2, true)
    await vi.advanceTimersByTimeAsync(7000)
    await run
    expect(tour.dialog).toBe('impossible')
  })

  it('Observar: depois do clique em "Abrir solicitação" espera a tela da solicitação e segue', async () => {
    mountTarget('abertura-enviar'); mountTarget('instancia-cabecalho')
    await tour.startPart(2, true, '2.5')
    document.querySelector<HTMLElement>('[data-tour="abertura-enviar"]')!.click()
    await flush()
    expect(tour.phase).toBe('observing')
    expect(tour.step?.id).toBe('2.5')
    router.go({ name: 'instance' })
    await flush()
    expect(tour.step?.id).toBe('2.6')
  })

  it('Observar demorado: depois de 30 s oferece tentar de novo', async () => {
    vi.useFakeTimers()
    mountTarget('abertura-enviar')
    await tour.startPart(2, true, '2.5')
    document.querySelector<HTMLElement>('[data-tour="abertura-enviar"]')!.click()
    await vi.advanceTimersByTimeAsync(31000)
    expect(tour.phase).toBe('slow')
    tour.retryStep()
    expect(tour.phase).toBe('active')
  })
})

describe('passo lento: a tarefa do exemplo demora a aparecer', () => {
  it('espera como Observar, recarrega a lista e segue quando a linha aparece; o grupo vem da tela', async () => {
    vi.useFakeTimers()
    const refreshes = vi.fn()
    const { tourBus, REFRESH } = await import('./bus')
    tourBus.addEventListener(REFRESH, refreshes)
    const run = tour.startPart(2, true, '2.9')
    await vi.advanceTimersByTimeAsync(10)
    expect(tour.phase).toBe('waiting')
    await vi.advanceTimersByTimeAsync(9000)
    expect(refreshes).toHaveBeenCalled()
    const row = mountTarget('tarefa-abrir')
    row.dataset.tourGroup = 'Compras'
    await vi.advanceTimersByTimeAsync(300)
    expect(tour.phase).toBe('active')
    await run
    expect(tour.textOf(tour.step!)).toContain('o grupo **Compras** vê')
    tourBus.removeEventListener(REFRESH, refreshes)
  })
  it('estourou o tempo: "Ainda não apareceu", com tentar de novo e pular', async () => {
    vi.useFakeTimers()
    const run = tour.startPart(2, true, '2.9')
    await vi.advanceTimersByTimeAsync(31000)
    await run
    expect(tour.phase).toBe('missing')
    expect(tour.dialog).toBeNull()
    mountTarget('tarefa-abrir')
    tour.retryStep()
    await vi.advanceTimersByTimeAsync(300)
    expect(tour.phase).toBe('active')
  })
})

describe('motor: pausa, saída, retomada e fim', () => {
  it('Esc pausa e guarda o ponto; continuar volta ao mesmo passo', async () => {
    mountTarget('menu-area-compras')
    await tour.startPart(2, true)
    tour.pause()
    expect(tour.dialog).toBe('pause')
    expect(tour.active).toBe(false)
    await tour.continueTour()
    expect(tour.dialog).toBeNull()
    expect(tour.step?.id).toBe('2.1')
  })

  it('"Sair do tour" fecha tudo e não apaga o ponto guardado', async () => {
    mountTarget('menu-area-compras')
    await tour.startPart(2, true)
    tour.exit()
    expect(tour.running).toBe(false)
    expect(api.saveProgress).toHaveBeenCalled()
    expect(api.reset).not.toHaveBeenCalled()
  })

  it('retoma de onde parou, no passo gravado', async () => {
    api.state.mockResolvedValue(base({ state: 'in_progress', part: 2, step: '2.7' }))
    await tour.refresh()
    mountTarget('menu-minhas-tarefas')
    expect(tour.resume).toMatchObject({ part: 2, n: 7 })
    await tour.resumeTour()
    expect(tour.step?.id).toBe('2.7')
  })

  it('retoma num passo cujo alvo não está nesta tela: volta ao passo mais próximo que existe aqui', async () => {
    api.state.mockResolvedValue(base({ state: 'in_progress', part: 2, step: '2.5' }))
    await tour.refresh()
    mountTarget('catalogo-exemplo-iniciar') // a pessoa está no Catálogo; o passo 2.5 vive na tela de abertura
    await tour.resumeTour()
    expect(tour.step?.id).toBe('2.2')
  })

  it('exemplo apagado pela limpeza: pede para recriar em vez de falhar', async () => {
    api.state.mockResolvedValue(base({ state: 'in_progress', part: 2, step: '2.2', example: { status: 'missing', flowKey: null } }))
    await tour.refresh()
    api.createExample.mockResolvedValue({ example: { status: 'ready', flowKey: 'ex' }, progress: [{ key: 'created', done: true }] })
    mountTarget('catalogo-exemplo-iniciar')
    await tour.resumeTour()
    await flush()
    expect(api.createExample).toHaveBeenCalled()
  })

  it('fim da Parte 2: grava a parte como concluída e abre o resumo; a Parte 3 conclui o tour', async () => {
    api.state.mockResolvedValue(base({ state: 'in_progress', part: 2, step: '2.17' }))
    await tour.refresh()
    await tour.startPart(2, true, '2.18')
    await flush()
    expect(tour.dialog).toBe('partEnd')
    expect(api.saveProgress).toHaveBeenLastCalledWith({ part: 2, step: '2.18', completedParts: [2] })
    expect(tour.partStatus(2)).toBe('completed')
    await tour.startPart(3, true, '3.10')
    await flush()
    expect(api.saveProgress).toHaveBeenLastCalledWith(expect.objectContaining({ part: 3, finished: true }))
  })

  it('Parte 4 (IA): com o agente ligado e perfil de desenho, é a última parte e só ela conclui o tour', async () => {
    profile.perms = new Set(['start', 'work', 'design'])
    agent.availabilityGlobal.mockResolvedValue({ available: true, reason: 'available' })
    api.state.mockResolvedValue(base({ state: 'in_progress', part: 3, step: '3.9' }))
    await tour.refresh()
    tour.openParts()
    await flush()
    expect(tour.partStatus(4)).toBe('not_started')
    await tour.startPart(3, true, '3.10')
    await flush()
    expect(api.saveProgress.mock.calls.at(-1)![0]).not.toHaveProperty('finished')
    router.currentRoute.value = { name: 'flow-editor', params: { flowKey: 'ex' } }
    await tour.startPart(4, true, '4.16')
    await flush()
    expect(api.saveProgress).toHaveBeenLastCalledWith(expect.objectContaining({ part: 4, step: '4.16', finished: true }))
  })

  it('Parte 4 (IA): agente desligado na organização aparece como indisponível e a Parte 3 volta a concluir o tour', async () => {
    profile.perms = new Set(['start', 'work', 'design'])
    agent.availabilityGlobal.mockResolvedValue({ available: false, reason: 'organization_disabled' })
    api.state.mockResolvedValue(base({ state: 'in_progress', part: 3, step: '3.9' }))
    await tour.refresh()
    tour.openParts()
    await flush()
    expect(tour.partStatus(4)).toBe('agent_off')
    await tour.startPart(3, true, '3.10')
    await flush()
    expect(api.saveProgress).toHaveBeenLastCalledWith(expect.objectContaining({ part: 3, finished: true }))
  })

  it('Parte 4 (IA): sem o perfil de desenho fica bloqueada', () => {
    expect(tour.partStatus(4)).toBe('locked')
  })

  it('tela estreita: só a Parte 3 em modo leitura, sem destaque nem gesto', async () => {
    window.matchMedia = ((q: string) => ({ matches: q.includes('max-width: 759px'), media: q, addEventListener: vi.fn(), removeEventListener: vi.fn() })) as never
    tour.begin()
    expect(tour.dialog).toBe('narrow')
    await tour.startPart(2, true)
    expect(tour.dialog).toBe('narrow')
    tour.startReading()
    expect(tour.readOnly).toBe(true)
    expect(tour.partId).toBe(3)
    expect(tour.target).toBeNull()
  })

  it('"Remover o exemplo" pede confirmação e chama a API só na segunda vez', async () => {
    api.removeExample.mockResolvedValue(null)
    await tour.removeExample()
    expect(api.removeExample).not.toHaveBeenCalled()
    expect(tour.confirmRemove).toBe(true)
    await tour.removeExample()
    expect(api.removeExample).toHaveBeenCalledTimes(1)
    expect(notify.success).toHaveBeenCalledWith('Exemplo do tour removido.')
  })

  it('primeiro acesso: prepara o exemplo (0.3) e depois abre a escolha das partes', async () => {
    vi.useFakeTimers()
    api.state.mockResolvedValue(base({ example: null }))
    await tour.refresh()
    api.createExample.mockResolvedValue({ example: { status: 'ready', flowKey: 'ex' }, progress: [{ key: 'created', done: true }, { key: 'published', done: true }, { key: 'ready', done: true }] })
    api.state.mockResolvedValue(base())
    const run = tour.prepareExample(null)
    expect(tour.dialog).toBe('preparing')
    await vi.advanceTimersByTimeAsync(1000)
    await run
    expect(tour.prepare.ready).toBe(true)
    expect(tour.dialog).toBe('parts')
  })
})

describe('cartão do exemplo no Catálogo (N30, ajuste)', () => {
  const targets = () => { for (const name of ['formulario-construtor', 'campo-propriedades', 'editor-abas']) mountTarget(name) }
  it('só aparece com uma parte em execução: pausar, sair e concluir escondem; continuar mostra de novo', async () => {
    profile.perms = new Set(['design'])
    router.go({ name: 'flow-editor', params: { flowKey: 'ex' } })
    targets()
    await tour.refresh()
    expect(tour.exampleVisible).toBe(false)
    await tour.startPart(1, true, '1.15')
    expect(tour.exampleVisible).toBe(true)
    tour.pause()
    expect(tour.exampleVisible).toBe(false)
    await tour.continueTour()
    expect(tour.exampleVisible).toBe(true)
    tour.exit()
    expect(tour.exampleVisible).toBe(false)
    await tour.startPart(1, true, '1.22')
    expect(tour.exampleVisible).toBe(true)
    await tour.advance()
    expect(tour.dialog).toBe('partEnd')
    expect(tour.exampleVisible).toBe(false)
  })
  it('tour dispensado ou sem exemplo pronto não mostra o cartão', async () => {
    profile.perms = new Set(['design'])
    router.go({ name: 'flow-editor', params: { flowKey: 'ex' } })
    targets()
    await tour.refresh()
    await tour.startPart(1, true, '1.15')
    expect(tour.exampleVisible).toBe(true)
    api.dismiss.mockResolvedValue(base({ state: 'dismissed' }))
    await tour.dismiss()
    expect(tour.exampleVisible).toBe(false)
    tour.server = base({ example: { status: 'preparing', flowKey: null } })
    expect(tour.exampleVisible).toBe(false)
  })
})
