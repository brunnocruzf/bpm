import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { api, ApiError } from '@/api/http'
import { useAreaAdmin } from '@/components/area/useAreaAdmin'
import FlowEditorView from './FlowEditorView.vue'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
const sessionMeta = vi.hoisted(() => ({ categories: [] as string[], groups: [] as string[] }))
const refreshMeta = vi.hoisted(() => vi.fn())
const perm = vi.hoisted(() => ({ design: true }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ me: { id: 'u1' }, can: (c: string) => (c === 'design' ? perm.design : true), meta: sessionMeta, groupName: (k: string) => k, refreshMeta }) }))
const tourState = vi.hoisted(() => ({ running: false, partId: null as number | null, example: null as null | { flowKey: string | null }, index: 0, startPart: vi.fn() }))
vi.mock('@/tour/useTour', () => ({ useTour: () => tourState }))
const local = vi.hoisted(() => ({ saved: [] as unknown[], stored: null as unknown, deleted: [] as string[] }))
vi.mock('@/composables/localDrafts', () => ({
  localDraftKey: (u: string, f: string, v: number) => `${u}:${f}:${v}`,
  saveLocalDraft: async (d: unknown) => { local.saved.push(d) },
  readLocalDraft: async () => local.stored,
  deleteLocalDraft: async (k: string) => { local.deleted.push(k) },
}))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
const confirmDialog = vi.hoisted(() => ({ require: vi.fn() }))
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => confirmDialog }))
const diagramLife = vi.hoisted(() => ({ mounted: 0, unmounted: 0 }))
const diagramApi = vi.hoisted(() => ({ restore: vi.fn(), getXml: vi.fn(async () => '<xml/>'), resized: vi.fn() }))
vi.mock('@/components/editor/DiagramTab.vue', () => ({ default: { name: 'DiagramTab', emits: ['stack', 'update', 'loadForm'], template: '<div class="dg" />', mounted() { diagramLife.mounted++ }, unmounted() { diagramLife.unmounted++ }, methods: { restore(x: string) { return diagramApi.restore(x) }, getXml() { return diagramApi.getXml() }, resized() { diagramApi.resized() } } } }))
vi.mock('@/components/forms/FormBuilderPanel.vue', () => ({ default: { name: 'FormBuilderPanel', props: ['schema', 'formKey', 'readOnly'], emits: ['change'], template: '<div class="builder" />' } }))
vi.mock('@/components/forms/FormRenderer.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/forms/FormJsonDialog.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/api/http', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/api/http')>(),
  api: vi.fn(), setEditSession: vi.fn(), apiKeepalive: vi.fn(),
}))

const edit = (over = {}) => ({ holder: { id: 'u2', name: 'Maria Souza' }, since: '2026-11-11T17:32:00Z', lastActivityAt: '2026-11-11T17:50:00Z', expiresAt: null, mine: false, sameUserOtherSession: false, canTakeOver: true, ...over })
const version = (e: unknown) => ({
  id: 'v', version: 4, status: 'draft', lockVersion: 1, hash: null, publishedAt: null, engineDeployed: false, validation: null,
  catalog: { key: 'irr', name: 'IRR', category: 'Qualidade', description: null, instancePrefix: 'IRR' },
  stages: [{ key: 's1', name: 'Etapa 1', type: 'user_task', lane: 'CQ', form: { formKey: 'f1', title: 'Formulário 1', fieldCount: 1 } }],
  fields: [], userFields: [], openingStageKey: 's1', edit: e,
})
const flow = { id: '1', key: 'irr', name: 'Item Reprovado', category: 'Qualidade', description: null, status: 'active', instancePrefix: 'IRR', publishedVersion: null, latestVersion: { version: 4, status: 'draft' }, hasDraft: true, draftVersion: 4, instances: 0, openInstances: 0, updatedAt: null }

const stubs = { RouterLink: RouterLinkStub, StatusPill: true, StageList: true, StageSettings: true, FormBuilderPanel: true, FormRenderer: true, FormJsonDialog: true, DeleteFlowDialog: true, MultiSelect: true, Dialog: true,
  // o menu Mais (PrimeVue Menu, em popup) vira lista simples: o teste vê e aciona os itens
  Menu: { name: 'Menu', props: ['model'], methods: { toggle() {} }, template: '<ul class="more-menu"><li v-for="(i, n) in model" :key="n" :class="{ danger: i.danger, sep: i.separator }" @click="i.command && i.command()">{{ i.label }}</li></ul>' } }

// a tela escuta o teclado da janela: cada teste desmonta a sua para os atalhos não vazarem
const mounted: { unmount: () => void }[] = []
afterEach(() => mounted.splice(0).forEach((w) => w.unmount()))
beforeEach(() => { setActivePinia(createPinia()); sessionMeta.categories = []; perm.design = true; refreshMeta.mockClear() })

/** `lockResult`: o que o servidor responde ao tentar tomar a edição ao abrir o rascunho; `formPut`: resposta ao salvar formulário. */
async function render(lockResult: () => unknown, formPut: () => unknown = () => ({ schema: { components: [{ key: 'nf', label: 'NF' }] }, lockVersion: 2 }), over: { flow?: Record<string, unknown>; status?: string; version?: Record<string, unknown>; versions?: Record<string, unknown>[] } = {}) {
  vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string }) => {
    if (path.includes('/forms/') && opts?.method === 'PUT') return formPut()
    if (path.endsWith('/edit-lock') && opts?.method === 'POST') return lockResult()
    if (path.endsWith('/edit-lock')) return { edit: edit() }
    if (path === '/flows/irr') return { flow: { ...flow, ...over.flow }, versions: over.versions ?? [{ version: 4, status: over.status ?? 'draft' }] }
    if (path.includes('/forms/')) return { schema: { components: [] } }
    if (path.includes('/versions/4')) return { ...version(edit()), status: over.status ?? 'draft', ...over.version }
    return null
  })
  const w = mount(FlowEditorView, { props: { flowKey: 'irr' }, global: { stubs, directives: { tooltip: {} } } })
  mounted.push(w)
  await flushPromises()
  return w
}
const topButtons = (w: Awaited<ReturnType<typeof render>>) => w.find('.editor-top').findAll('button').map((b) => b.text())

describe('editor de fluxos: edição exclusiva', () => {
  beforeEach(() => vi.clearAllMocks())

  it('com a edição: Salvar, Validar, Testar e Excluir na barra; Liberar e o aviso da edição junto da etiqueta; versão e Publicar à direita', async () => {
    const w = await render(() => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) }))
    const bar = w.find('.editor-bar').findAll('button').map((b) => b.text()).join('|')
    for (const t of ['Salvar rascunho', 'Validar', 'Testar rascunho', 'Excluir fluxo']) expect(bar).toContain(t)
    for (const t of ['Publicar', 'Liberar edição']) expect(bar).not.toContain(t)
    const title = w.find('.editor-title-row')
    expect(title.text()).toContain('Você está com a edição desde')
    expect(title.findAll('button').map((b) => b.text())).toContain('Liberar edição')
    // o aviso subiu: a faixa de baixo não repete
    expect(w.findAll('.tm-note.compact').filter((n) => n.text().includes('Você está com a edição')).length).toBe(0)
    expect(w.find('[role="group"][aria-label="Ações do rascunho"]').exists()).toBe(true)
    const head = w.find('.editor-head-actions')
    expect(head.find('select[aria-label="Versão"]').exists()).toBe(true)
    expect(head.text()).toContain('Publicar')
    expect(w.find('.editor-top').text()).toContain('Em edição por você')
  })

  it('cabendo, Excluir/Descartar fica na ponta direita, sem "Mais"; sem espaço, vai para "Mais"', async () => {
    const observers: (() => void)[] = []
    vi.stubGlobal('ResizeObserver', class { constructor(cb: () => void) { observers.push(cb) } observe() {} unobserve() {} disconnect() {} })
    try {
      const w = await render(() => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) }))
      const bar = w.find('.editor-bar').element as HTMLElement
      // a barra precisa de 800 px com tudo à vista
      let space = 1000
      const collapsed = () => w.find('[aria-haspopup="menu"]').exists()
      Object.defineProperty(bar, 'clientWidth', { configurable: true, get: () => space })
      Object.defineProperty(bar, 'scrollWidth', { configurable: true, get: () => Math.max(space, collapsed() ? 600 : 800) })
      const resize = async () => { observers.forEach((cb) => cb()); await flushPromises() }
      const labels = () => w.find('.editor-bar').findAll('button').map((b) => b.text())

      await resize()
      expect(collapsed()).toBe(false)
      const at = (t: string) => labels().findIndex((l) => l.includes(t))
      expect(at('Excluir fluxo')).toBe(labels().length - 1)

      space = 700
      await resize()
      expect(collapsed()).toBe(true)
      expect(labels().join('|')).not.toContain('Excluir fluxo')
      const items = w.find('.more-menu').findAll('li')
      expect(items.map((i) => i.text())).toEqual(['Excluir fluxo'])
      expect(items[0]!.classes()).toContain('danger')

      space = 900
      await resize()
      expect(collapsed()).toBe(false)
      expect(labels().join('|')).toContain('Excluir fluxo')
    } finally {
      vi.unstubAllGlobals()
    }
  })

  it('Salvar fica desabilitado sem alterações pendentes', async () => {
    const w = await render(() => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) }))
    const save = w.find('.editor-bar').findAll('button').find((b) => b.text().includes('Salvar rascunho'))!
    expect(save.attributes('disabled')).toBeDefined()
  })

  it('fluxo já publicado: oferece Descartar rascunho, e não Excluir fluxo', async () => {
    const w = await render(() => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) }), undefined, { flow: { publishedVersion: 3 } })
    const bar = w.find('.editor-bar').text()
    expect(bar).toContain('Descartar rascunho')
    expect(bar).not.toContain('Excluir fluxo')
  })

  it('exemplo do tour: esconde Publicar e ignora ?publish=1', async () => {
    window.history.replaceState(null, '', '/flows/irr?publish=1')
    try {
      const w = await render(() => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) }), undefined, { flow: { tourExample: true } })
      expect(w.find('.editor-head-actions').text()).not.toContain('Publicar')
      expect(w.findComponent({ name: 'PublishDialog' }).props('visible')).toBe(false)
      expect(vi.mocked(api).mock.calls.filter(([p]) => String(p).endsWith('/validate') || String(p).endsWith('/publish'))).toHaveLength(0)
    } finally {
      window.history.replaceState(null, '', '/')
    }
  })

  it('versão publicada: Versão e Nova versão ao lado do título, sem a barra do rascunho', async () => {
    const w = await render(() => ({ edit: edit() }), undefined, { status: 'published', flow: { publishedVersion: 4, hasDraft: false, draftVersion: null } })
    expect(w.find('.editor-head-actions').text()).toContain('Nova versão')
    expect(w.find('.editor-bar').exists()).toBe(false)
    const labels = topButtons(w).join('|')
    for (const t of ['Salvar rascunho', 'Validar', 'Testar', 'Publicar', 'Liberar', 'Mais']) expect(labels).not.toContain(t)
  })

  it('outra pessoa com a edição: somente leitura, sem nenhum botão de escrita', async () => {
    const w = await render(() => { throw new ApiError({ title: 'Bloqueado', status: 423, code: 'draft_locked', edit: edit() }) })
    const labels = topButtons(w).join('|')
    for (const t of ['Salvar rascunho', 'Validar', 'Publicar', 'Liberar edição', 'Excluir', 'Descartar']) expect(labels).not.toContain(t)
    expect(labels).toContain('Avisar quando liberar')
    expect(labels).toContain('Assumir edição')
    expect(w.find('.editor-top').text()).toContain('Em edição por Maria Souza')
    expect(w.find('[role="status"]').text()).toContain('Maria Souza está editando este rascunho')
  })

  it('sem canTakeOver não oferece Assumir edição', async () => {
    const w = await render(() => { throw new ApiError({ title: 'Bloqueado', status: 423, code: 'draft_locked', edit: edit({ canTakeOver: false }) }) })
    expect(topButtons(w).join('|')).not.toContain('Assumir edição')
  })

  it('Assumir edição abre o diálogo de confirmação em vez de assumir direto', async () => {
    const w = await render(() => { throw new ApiError({ title: 'Bloqueado', status: 423, code: 'draft_locked', edit: edit() }) })
    const posts = () => vi.mocked(api).mock.calls.filter(([p, o]) => String(p).endsWith('/edit-lock') && (o as { method?: string })?.method === 'POST').length
    const before = posts()
    await w.findAll('.editor-top button').find((b) => b.text().includes('Assumir edição'))!.trigger('click')
    expect(posts()).toBe(before)
    expect(w.findComponent({ name: 'TakeOverDialog' }).props('visible')).toBe(true)
  })
})

describe('editor de fluxos: desfazer ainda não salvo', () => {
  beforeEach(() => vi.clearAllMocks())
  const mine = () => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) })
  const bar = (w: Awaited<ReturnType<typeof render>>) => w.find('.undo-slot').findAll('button')
  const field = (label: string) => ({ display: 'form', components: [{ key: label.toLowerCase(), label, type: 'textfield' }] })

  it('o par Desfazer/Refazer fica na faixa de abas, não no cabeçalho, e vem desabilitado sem nada', async () => {
    const w = await render(mine)
    expect(w.find('.tm-tabbar .undo-slot').exists()).toBe(true)
    expect(w.find('.editor-top').text()).not.toContain('Desfazer')
    expect(bar(w)[0].attributes('disabled')).toBeDefined()
    expect(bar(w)[0].attributes('aria-label')).toBe('Nada para desfazer nesta aba')
  })

  it('com a faixa de abas apertada (≤900 px) o par vira só ícones: o Refazer não sai cortado (11-mobile)', async () => {
    vi.stubGlobal('matchMedia', (q: string) => ({
      matches: q.includes('max-width: 900px'),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    }))
    try {
      const w = await render(mine)
      const buttons = bar(w)
      expect(buttons.map((b) => b.text()).join('|')).not.toContain('Desfazer')
      expect(buttons.map((b) => b.text()).join('|')).not.toContain('Refazer')
      expect(buttons[0].attributes('aria-label')).toBe('Nada para desfazer nesta aba')
      expect(buttons[1].attributes('aria-label')).toBe('Nada para refazer nesta aba')
    } finally {
      vi.unstubAllGlobals()
    }
  })

  it('mudança no construtor habilita o Desfazer com a dica; desfazer volta ao salvo e refazer reaplica', async () => {
    const w = await render(mine)
    const panel = () => w.findComponent({ name: 'FormBuilderPanel' })
    panel().vm.$emit('change', field('NF'))
    await flushPromises()
    expect(bar(w)[0].attributes('aria-label')).toBe('Desfazer: adicionou o campo NF (ainda não salvo)')
    const save = () => w.find('.editor-top').findAll('button').find((b) => b.text().includes('Salvar rascunho'))!
    expect(save().attributes('disabled')).toBeUndefined()

    await bar(w)[0].trigger('click')
    await flushPromises()
    expect(save().attributes('disabled')).toBeDefined() // voltou ao estado salvo
    expect(bar(w)[1].attributes('disabled')).toBeUndefined()

    await bar(w)[1].trigger('click')
    await flushPromises()
    expect(save().attributes('disabled')).toBeUndefined()
  })

  it('Ctrl+Z desfaz fora de campos de texto e é ignorado dentro deles', async () => {
    const w = await render(mine)
    w.findComponent({ name: 'FormBuilderPanel' }).vm.$emit('change', field('NF'))
    await flushPromises()
    const input = document.createElement('input')
    document.body.appendChild(input)
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true, bubbles: true }))
    await flushPromises()
    expect(bar(w)[1].attributes('disabled')).toBeDefined() // nada foi desfeito

    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true, bubbles: true }))
    await flushPromises()
    expect(bar(w)[1].attributes('disabled')).toBeUndefined()
    input.remove()
  })

  it('somente leitura: sem o par e sem capturar o atalho', async () => {
    const w = await render(() => { throw new ApiError({ title: 'Bloqueado', status: 423, code: 'draft_locked', edit: edit() }) })
    expect(w.find('.undo-slot').exists()).toBe(false)
    expect(w.find('.tm-tabbar').text()).toContain('Histórico')
    const ev = new KeyboardEvent('keydown', { key: 'z', ctrlKey: true, bubbles: true, cancelable: true })
    document.body.dispatchEvent(ev)
    expect(ev.defaultPrevented).toBe(false)
  })
})

describe('editor de fluxos: trocar de aba não perde o diagrama', () => {
  beforeEach(() => { vi.clearAllMocks(); diagramLife.mounted = 0; diagramLife.unmounted = 0 })
  const mine = () => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) })
  const tabBtn = (w: Awaited<ReturnType<typeof render>>, label: string) => w.findAll('.tm-tab').find((b) => b.text().startsWith(label))!

  it('o diagrama é montado uma vez e só escondido ao trocar de aba; o ponto âmbar marca o que não foi aplicado', async () => {
    const w = await render(mine)
    expect(diagramLife.mounted).toBe(0) // só monta na primeira visita
    await tabBtn(w, 'Diagrama BPMN').trigger('click')
    await flushPromises()
    expect(diagramLife.mounted).toBe(1)
    w.findComponent({ name: 'DiagramTab' }).vm.$emit('stack', { canUndo: true, canRedo: false })
    await tabBtn(w, 'Etapas').trigger('click')
    await flushPromises()
    expect(diagramLife.unmounted).toBe(0)
    expect((w.find('.dg').element as HTMLElement).style.display).toBe('none')
    expect(tabBtn(w, 'Diagrama BPMN').find('.dirty-dot').exists()).toBe(true)
    await tabBtn(w, 'Diagrama BPMN').trigger('click')
    await flushPromises()
    expect(diagramLife.mounted).toBe(1)
    expect((w.find('.dg').element as HTMLElement).style.display).toBe('')
  })
})

describe('editor de fluxos: seleção da etapa no diagrama', () => {
  beforeEach(() => vi.clearAllMocks())
  const mine = () => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) })
  const tabBtn = (w: Awaited<ReturnType<typeof render>>, label: string) => w.findAll('.tm-tab').find((b) => b.text().startsWith(label))!

  it('atualiza só a chave da etapa clicada e carrega seu formulário', async () => {
    const w = await render(mine)
    await tabBtn(w, 'Diagrama BPMN').trigger('click')
    await flushPromises()
    const diagram = w.findComponent({ name: 'DiagramTab' })
    diagram.vm.$emit('update', 's2', { name: 'Avaliar urgência corrigida' })
    await flushPromises()
    expect(vi.mocked(api).mock.calls.some(([path, opts]) =>
      path === '/definitions/irr/versions/4/stages/s2' &&
      opts?.method === 'PATCH' &&
      JSON.stringify(opts?.body) === JSON.stringify({ name: 'Avaliar urgência corrigida' }),
    )).toBe(true)

    diagram.vm.$emit('loadForm', 'f2')
    await flushPromises()
    expect(vi.mocked(api).mock.calls.some(([path]) =>
      path === '/definitions/irr/versions/4/forms/f2',
    )).toBe(true)
  })
})

describe('editor de fluxos: salvamento automático e recuperação', () => {
  const mine = () => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) })
  const field = (label: string) => ({ display: 'form', components: [{ key: label.toLowerCase(), label, type: 'textfield' }] })
  const puts = () => vi.mocked(api).mock.calls.filter(([p, o]) => String(p).includes('/forms/') && (o as { method?: string })?.method === 'PUT')
  beforeEach(() => { vi.clearAllMocks(); local.saved = []; local.stored = null; local.deleted = [] })
  afterEach(() => vi.useRealTimers())

  it('salva o formulário 5 s depois da última mudança e mostra "Salvo automaticamente às"', async () => {
    const w = await render(mine)
    vi.useFakeTimers()
    w.findComponent({ name: 'FormBuilderPanel' }).vm.$emit('change', field('NF'))
    await vi.advanceTimersByTimeAsync(4_000)
    expect(puts()).toHaveLength(0)
    expect(w.find('.autosave').text()).toBe('1 alteração só neste navegador')
    await vi.advanceTimersByTimeAsync(1_500)
    expect(puts()).toHaveLength(1)
    await flushPromises()
    expect(w.find('.autosave').text()).toMatch(/^Salvo automaticamente às \d\d:\d\d$/)
  })

  it('trocar de aba salva na hora o formulário pendente', async () => {
    const w = await render(mine)
    w.findComponent({ name: 'FormBuilderPanel' }).vm.$emit('change', field('NF'))
    await flushPromises()
    await w.findAll('.tm-tab').find((b) => b.text().startsWith('Configurações'))!.trigger('click')
    await flushPromises()
    expect(puts()).toHaveLength(1)
  })

  it('conflito (409) não sobrescreve: mantém o que está na tela e avisa', async () => {
    const w = await render(mine, () => { throw new ApiError({ title: 'Conflito', status: 409, code: 'conflict' }) })
    vi.useFakeTimers()
    w.findComponent({ name: 'FormBuilderPanel' }).vm.$emit('change', field('NF'))
    await vi.advanceTimersByTimeAsync(5_100)
    await flushPromises()
    expect(w.find('.autosave').text()).toBe('Não salvou: o rascunho foi alterado em outro lugar')
    await vi.advanceTimersByTimeAsync(60_000)
    expect(puts()).toHaveLength(1) // não insiste
    const save = w.find('.editor-top').findAll('button').find((b) => b.text().includes('Salvar rascunho'))!
    expect(save.attributes('disabled')).toBeUndefined() // a alteração continua pendente na tela
  })

  it('guarda cópia local dos formulários pendentes (2 s) com a lockVersion', async () => {
    const w = await render(mine, () => { throw new ApiError({ title: 'Sem conexão', status: 0, code: 'network_error' }) })
    vi.useFakeTimers()
    w.findComponent({ name: 'FormBuilderPanel' }).vm.$emit('change', field('NF'))
    await vi.advanceTimersByTimeAsync(2_100)
    expect(local.saved.at(-1)).toMatchObject({ key: 'u1:irr:4', lockVersion: 1, xml: null, forms: { f1: { title: 'Formulário 1' } } })
  })

  it('ao reabrir com cópia local da mesma lockVersion oferece restaurar; restaurar recoloca formulário e diagrama', async () => {
    local.stored = { key: 'u1:irr:4', lockVersion: 1, at: Date.now(), xml: '<bpmn/>', forms: { f1: { title: 'Formulário 1', schema: field('NF') } } }
    const w = await render(mine)
    const alert = w.find('[role="alert"]')
    expect(alert.text()).toContain('Encontramos alterações que não chegaram ao servidor')
    await alert.findAll('button').find((b) => b.text().includes('Restaurar'))!.trigger('click')
    await flushPromises()
    expect(diagramApi.restore).toHaveBeenCalledWith('<bpmn/>')
    expect(w.findAll('.tm-tab').find((b) => b.text().startsWith('Diagrama'))!.classes()).toContain('active')
  })

  it('se a lockVersion mudou não restaura: só Copiar JSON e Baixar XML', async () => {
    local.stored = { key: 'u1:irr:4', lockVersion: 0, at: Date.now(), xml: '<bpmn/>', forms: { f1: { title: 'Formulário 1', schema: field('NF') } } }
    const w = await render(mine)
    const alert = w.find('[role="alert"]')
    expect(alert.text()).toContain('o rascunho foi alterado depois')
    const labels = alert.findAll('button').map((b) => b.text())
    expect(labels.join('|')).toContain('Copiar JSON')
    expect(labels.join('|')).toContain('Baixar XML')
    expect(labels.join('|')).not.toContain('Restaurar')
  })

  it('sem a edição não oferece restaurar', async () => {
    local.stored = { key: 'u1:irr:4', lockVersion: 1, at: Date.now(), xml: '<bpmn/>', forms: {} }
    const w = await render(() => { throw new ApiError({ title: 'Bloqueado', status: 423, code: 'draft_locked', edit: edit() }) })
    expect(w.text()).not.toContain('Encontramos alterações')
  })
})

describe('editor de fluxos: Testar rascunho', () => {
  beforeEach(() => vi.clearAllMocks())
  const mine = () => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) })
  const testBtn = (w: Awaited<ReturnType<typeof render>>) => w.find('.editor-top').findAll('button').find((b) => b.text().includes('Testar rascunho') || b.text().includes('antes de testar') || b.text().includes('Preparando o teste'))

  it('o botão fica logo depois de Validar no grupo do rascunho, com ícone pi-bolt e o texto visível', async () => {
    const w = await render(mine)
    const labels = w.find('[role="group"]').findAll('button').map((b) => b.text())
    const v = labels.findIndex((t) => t.includes('Validar'))
    const t = labels.findIndex((t) => t.includes('Testar rascunho'))
    expect(v).toBeGreaterThan(-1)
    expect(t).toBe(v + 1)
    expect(testBtn(w)!.find('i').classes()).toContain('pi-bolt')
    expect(testBtn(w)!.attributes('disabled')).toBeUndefined()
  })

  it('também aparece para quem só visualiza (sem a edição exclusiva) e tem permissão', async () => {
    const w = await render(() => { throw new ApiError({ title: 'Bloqueado', status: 423, code: 'draft_locked', edit: edit() }) })
    expect(testBtn(w)).toBeDefined()
  })

  it('clicar abre o diálogo de preparo e pede POST /tests ao servidor', async () => {
    const w = await render(mine)
    const posts = () => vi.mocked(api).mock.calls.filter(([p, o]) => String(p).endsWith('/tests') && (o as { method?: string })?.method === 'POST')
    vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string }) => {
      if (String(path).endsWith('/tests') && opts?.method === 'POST') return { id: 't1', status: 'preparing', reusedDeployment: false, displayNumber: null }
      if (path === '/draft-tests/t1') return { id: 't1', status: 'preparing' }
      if (path.endsWith('/edit-lock')) return { edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) }
      return null
    })
    await testBtn(w)!.trigger('click')
    await flushPromises()
    expect(posts()).toHaveLength(1)
    expect(w.findComponent({ name: 'PrepareTestDialog' }).props('visible')).toBe(true)
    expect(testBtn(w)!.attributes('aria-busy')).toBe('true')
    expect(testBtn(w)!.text()).toContain('Preparando o teste')
  })
})

describe('editor de fluxos: segregação entre autor e publicador (M24)', () => {
  beforeEach(() => vi.clearAllMocks())
  const mine = () => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) })
  const publisherIsAuthor = new ApiError({ title: 'Publicação por outra pessoa', status: 403, code: 'publisher_is_author', detail: 'Você alterou este rascunho, e a regra da organização exige que outra pessoa o publique. Podem publicar: Paula Publicadora.' })

  async function publishWith(publishResult: () => unknown) {
    const w = await render(mine)
    const base = vi.mocked(api).getMockImplementation()!
    vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string }) => {
      if (String(path).endsWith('/validate')) return { valid: true, problems: [] }
      if (String(path).endsWith('/publish')) return publishResult()
      return base(path, opts)
    })
    await w.find('.editor-head-actions').findAll('button').find((b) => b.text().includes('Publicar'))!.trigger('click')
    await flushPromises()
    // M03: o diálogo de publicação confirma pelo botão dele
    expect(w.findComponent({ name: 'PublishDialog' }).props('visible')).toBe(true)
    w.findComponent({ name: 'PublishDialog' }).vm.$emit('confirm')
    await flushPromises()
    return w
  }

  it('recusada porque a pessoa alterou o rascunho: aviso na tela com quem pode publicar, sem toast e sem seguir', async () => {
    const w = await publishWith(() => { throw publisherIsAuthor })
    const note = w.find('[role="alert"]')
    expect(note.text()).toContain('Publicação por outra pessoa.')
    expect(note.text()).toContain('Podem publicar: Paula Publicadora.')
    expect(notify.error).not.toHaveBeenCalled()
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('o aviso fecha pelo botão', async () => {
    const w = await publishWith(() => { throw publisherIsAuthor })
    await w.find('[aria-label="Fechar aviso"]').trigger('click')
    expect(w.text()).not.toContain('Publicação por outra pessoa.')
  })
})

describe('editor de fluxos: área do fluxo (N31)', () => {
  const openSettings = async (w: Awaited<ReturnType<typeof render>>) => {
    await w.findAll('button.tm-tab').find((b) => b.text() === 'Configurações')!.trigger('click')
    await flushPromises()
  }
  const areaField = (w: Awaited<ReturnType<typeof render>>) => w.find<HTMLSelectElement>('#flow-area')

  it('fluxo com área fora da lista aparece como Outros, com a explicação', async () => {
    sessionMeta.categories = ['Compras', 'Operações', 'Outros']
    const w = await render(() => ({ edit: edit({ holder: { id: 'u1', name: 'Eu' }, mine: true }) }), undefined, { flow: { category: 'Geral' } })
    await openSettings(w)
    expect(areaField(w).element.value).toBe('Outros')
    expect(w.text()).toContain('Outros reúne fluxos sem área.')
    expect(w.text()).toContain('Organiza o catálogo; não controla quem vê ou executa o fluxo.')
  })

  it('área excluída com o editor aberto: o campo mostra a área nova e a nota explica, sem salvar nada', async () => {
    sessionMeta.categories = ['Qualidade', 'Compras', 'Outros']
    const w = await render(() => ({ edit: edit({ holder: { id: 'u1', name: 'Eu' }, mine: true }) }))
    await openSettings(w)
    expect(areaField(w).element.value).toBe('Qualidade')
    vi.mocked(api).mockClear()
    sessionMeta.categories = ['Compras', 'Outros']
    await useAreaAdmin().applied({ kind: 'deleted', from: 'Qualidade', to: 'Compras', moved: 4 })
    await flushPromises()
    expect(areaField(w).element.value).toBe('Compras')
    const note = w.find('[data-testid="area-note"]')
    expect(note.attributes('role')).toBe('status')
    expect(note.text()).toBe('A área deste fluxo mudou de Qualidade para Compras porque a área Qualidade foi excluída. Nada mais foi alterado: versões, solicitações e histórico seguem iguais.')
    expect(vi.mocked(api).mock.calls.filter(([, o]) => o && (o as { method?: string }).method === 'PATCH')).toHaveLength(0)
  })

  it('mudança em outra área não toca o campo', async () => {
    sessionMeta.categories = ['Qualidade', 'Compras', 'Outros']
    const w = await render(() => ({ edit: edit({ holder: { id: 'u1', name: 'Eu' }, mine: true }) }))
    await openSettings(w)
    await useAreaAdmin().applied({ kind: 'deleted', from: 'Operações', to: 'Outros', moved: 1 })
    await flushPromises()
    expect(areaField(w).element.value).toBe('Qualidade')
    expect(w.find('[data-testid="area-note"]').exists()).toBe(false)
  })

  it('salvar com área que não existe mais (422): mostra o aviso, recarrega a área atual no campo e relê o menu', async () => {
    sessionMeta.categories = ['Qualidade', 'Compras', 'Outros']
    const w = await render(() => ({ edit: edit({ holder: { id: 'u1', name: 'Eu' }, mine: true }) }))
    await openSettings(w)
    const base = vi.mocked(api).getMockImplementation()!
    vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string }) => {
      if (path === '/flows/irr' && opts?.method === 'PATCH') throw new ApiError({ title: 'Erro', status: 422, errors: { category: ['A área Qualidade não existe.'] }, currentCategory: 'Compras' })
      return base(path, opts as never)
    })
    sessionMeta.categories = ['Compras', 'Outros']
    await w.findAll('button').find((b) => b.text() === 'Salvar configurações')!.trigger('click')
    await flushPromises()
    expect(areaField(w).element.value).toBe('Compras')
    const note = w.find('[data-testid="area-note"]')
    expect(note.attributes('role')).toBe('alert')
    expect(note.text()).toBe('Não foi possível salvar. A área Qualidade não existe mais (foi excluída). A área atual do fluxo é Compras: revise e salve de novo.')
    expect(refreshMeta).toHaveBeenCalled()
    expect(notify.error).not.toHaveBeenCalled()
  })
})

describe('ícone do fluxo nas Configurações', () => {
  beforeEach(() => vi.clearAllMocks())
  const openSettings = async (w: Awaited<ReturnType<typeof render>>) => {
    await w.findAll('button.tm-tab').find((b) => b.text() === 'Configurações')!.trigger('click')
    await flushPromises()
  }
  const mine = () => ({ edit: edit({ holder: { id: 'u1', name: 'Eu' }, mine: true }) })
  const iconRow = (w: Awaited<ReturnType<typeof render>>) => w.find('.if-row')
  const patches = () => vi.mocked(api).mock.calls.filter(([p, o]) => p === '/flows/irr' && (o as { method?: string } | undefined)?.method === 'PATCH')
  const save = async (w: Awaited<ReturnType<typeof render>>) => { await w.findAll('button').find((b) => b.text() === 'Salvar configurações')!.trigger('click'); await flushPromises() }
  const choose = async (w: Awaited<ReturnType<typeof render>>, label: string) => {
    if (!w.find('.ip').exists()) await iconRow(w).find('button').trigger('click')
    await w.find(`[role="radio"][aria-label="${label}"]`).trigger('click')
  }
  /** o servidor devolve o fluxo com o ícone que recebeu */
  const echoPatch = () => {
    const base = vi.mocked(api).getMockImplementation()!
    vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string; body?: unknown }) => {
      if (path === '/flows/irr' && opts?.method === 'PATCH') return { flow: { ...flow, icon: (opts.body as { icon?: string | null }).icon ?? null } }
      if (path.includes('/settings') && opts?.method === 'PATCH') return { settings: { targetDurationDays: null }, lockVersion: 2 }
      return base(path, opts as never)
    })
  }

  it('carrega o ícone do fluxo: nome em português, logo depois do Nome e antes da Área', async () => {
    const w = await render(mine, undefined, { flow: { icon: 'wallet' } })
    await openSettings(w)
    expect(iconRow(w).find('.if-name b').text()).toBe('Carteira')
    expect(iconRow(w).find('button').text()).toBe('Alterar ícone')
    const labels = w.findAll('.settings-grid .tm-field > label').map((l) => l.text())
    expect(labels.indexOf('Ícone')).toBe(labels.indexOf('Nome') + 1)
    expect(labels.indexOf('Ícone')).toBeLessThan(labels.findIndex((t) => t.startsWith('Área')))
  })
  it('sem ícone: Padrão e Escolher ícone; id desconhecido da API também vale como padrão', async () => {
    const w = await render(mine)
    await openSettings(w)
    expect(iconRow(w).find('.if-name b').text()).toBe('Padrão')
    expect(iconRow(w).find('button').text()).toBe('Escolher ícone')
    const w2 = await render(mine, undefined, { flow: { icon: 'icone-novo' } })
    await openSettings(w2)
    expect(iconRow(w2).find('.if-name b').text()).toBe('Padrão')
  })
  it('trocar mostra "Era …" antes de salvar; o PATCH leva o icon; depois de salvar a nota some', async () => {
    const w = await render(mine, undefined, { flow: { icon: 'banknote' } })
    await openSettings(w)
    echoPatch()
    await choose(w, 'Carteira')
    expect(iconRow(w).find('.if-name span').text()).toBe('Era “Cédula”. Falta salvar as configurações.')
    await save(w)
    expect((patches()[0][1] as { body: Record<string, unknown> }).body.icon).toBe('wallet')
    expect(iconRow(w).find('.if-name span').text()).toBe('Aparece no catálogo ao lado do nome do fluxo.')
    expect(notify.success).toHaveBeenCalledWith('Configurações do fluxo salvas.')
  })
  it('voltar ao valor original some com a nota', async () => {
    const w = await render(mine, undefined, { flow: { icon: 'banknote' } })
    await openSettings(w)
    await choose(w, 'Carteira')
    expect(iconRow(w).find('.if-name span').text()).toContain('Era “Cédula”')
    await choose(w, 'Cédula')
    expect(iconRow(w).find('.if-name span').text()).toBe('Aparece no catálogo ao lado do nome do fluxo.')
  })
  it('limpar com "Usar ícone padrão" envia null e a nota diz qual era', async () => {
    const w = await render(mine, undefined, { flow: { icon: 'wallet' } })
    await openSettings(w)
    echoPatch()
    await iconRow(w).find('button').trigger('click')
    await w.findAll('.ip-foot button')[0].trigger('click')
    expect(iconRow(w).find('.if-name span').text()).toBe('Era “Carteira”. Falta salvar as configurações.')
    await save(w)
    expect((patches()[0][1] as { body: Record<string, unknown> }).body.icon).toBeNull()
  })
  it('sem ícone anterior a nota diz "Era o ícone padrão."', async () => {
    const w = await render(mine)
    await openSettings(w)
    await choose(w, 'Caminhão')
    expect(iconRow(w).find('.if-name span').text()).toBe('Era o ícone padrão. Falta salvar as configurações.')
  })
  it('sem permissão de desenhar: botão desabilitado, apoio próprio e o ícone atual visível', async () => {
    perm.design = false
    const w = await render(mine, undefined, { flow: { icon: 'wallet' } })
    await openSettings(w)
    expect(iconRow(w).find('button').attributes('disabled')).toBeDefined()
    expect(iconRow(w).find('.if-name b').text()).toBe('Carteira')
    expect(iconRow(w).find('.if-name span').text()).toBe('Só quem desenha fluxos altera o ícone.')
  })
  it('422 no icon: mostra a mensagem abaixo do campo, sem o aviso genérico', async () => {
    const w = await render(mine, undefined, { flow: { icon: 'wallet' } })
    await openSettings(w)
    const base = vi.mocked(api).getMockImplementation()!
    vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string }) => {
      if (path === '/flows/irr' && opts?.method === 'PATCH') throw new ApiError({ title: 'Erro', status: 422, errors: { icon: ['Escolha um ícone da lista.'] } })
      return base(path, opts as never)
    })
    await choose(w, 'Caminhão')
    await save(w)
    expect(w.find('[data-testid="icon-error"]').text()).toBe('Escolha um ícone da lista.')
    expect(notify.error).not.toHaveBeenCalled()
  })
})

describe('editor de fluxos: "Perguntar ao agente" na validação (F04, boards 17 e 17b)', () => {
  beforeEach(() => vi.clearAllMocks())
  const problem = { severity: 'error', code: 'no_path_to_end', message: 'A etapa “Etapa 1” não tem caminho para o Fim.', stageKey: 's1' }
  const mine = () => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) })
  async function withAgent(availability: Record<string, unknown>) {
    vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string }) => {
      if (path.endsWith('/ai-agent/availability')) return availability
      if (path.endsWith('/edit-lock') && opts?.method === 'POST') return mine()
      if (path.endsWith('/edit-lock')) return mine()
      if (path === '/flows/irr') return { flow, versions: [{ version: 4, status: 'draft' }] }
      if (path.includes('/forms/')) return { schema: { components: [] } }
      if (path.includes('/versions/4')) return { ...version(mine().edit), validation: { problems: [problem], at: '2026-12-10T10:00:00Z' } }
      return null
    })
    const w = mount(FlowEditorView, { props: { flowKey: 'irr' }, global: { stubs: { ...stubs, AgentDrawer: true, AgentButton: true }, directives: { tooltip: {} } } })
    mounted.push(w)
    await flushPromises()
    return w
  }
  const askButton = (w: Awaited<ReturnType<typeof withAgent>>) => w.find('.problems').findAll('button').find((b) => b.text().includes('Perguntar ao agente'))
  const posted = () => vi.mocked(api).mock.calls.some(([p, o]) => String(p).endsWith('/ai-agent/conversations') && (o as { method?: string } | undefined)?.method === 'POST')

  it('agente disponível: abre a gaveta com o pedido escrito, a etapa e o tipo do problema, sem enviar nada', async () => {
    const w = await withAgent({ available: true, reason: 'available', usedToday: 2, dailyLimit: 30, remainingToday: 28 })
    const button = askButton(w)!
    expect(button.attributes('aria-disabled')).toBeUndefined()
    await button.trigger('click')
    await flushPromises()
    const drawer = w.findComponent({ name: 'AgentDrawer' })
    expect(drawer.exists()).toBe(true)
    expect((drawer.props('chat') as { prefill: { value: unknown } }).prefill.value).toEqual({
      text: 'Por que a validação acusa isto? “A etapa “Etapa 1” não tem caminho para o Fim.” Explique o que está errado e diga o que eu preciso corrigir.',
      stageName: 'Etapa 1', severity: 'error',
    })
    expect(posted()).toBe(false)
  })

  it('limite do dia: desabilitado com o motivo para leitor de tela, e o clique não abre a gaveta', async () => {
    const w = await withAgent({ available: false, reason: 'daily_limit_reached', usedToday: 30, dailyLimit: 30, remainingToday: 0 })
    const button = askButton(w)!
    expect(button.attributes('aria-disabled')).toBe('true')
    expect(w.find(`#${button.attributes('aria-describedby')}`).text()).toBe('Você usou os 30 pedidos de hoje. Volte amanhã.')
    await button.trigger('click')
    await flushPromises()
    expect(w.findComponent({ name: 'AgentDrawer' }).exists()).toBe(false)
  })

  it('na demonstração (ou sem permissão) o painel continua, sem o botão', async () => {
    const w = await withAgent({ available: false, reason: 'demo_unavailable', usedToday: 0, dailyLimit: 30, remainingToday: 30 })
    expect(w.find('.problems').text()).toContain('A etapa “Etapa 1” não tem caminho para o Fim.')
    expect(askButton(w)).toBeUndefined()
  })
})

describe('editor de fluxos: falha na implantação no engine (deploy do outbox)', () => {
  beforeEach(() => vi.clearAllMocks())
  const openSettings = async (w: Awaited<ReturnType<typeof render>>) => {
    await w.findAll('button.tm-tab').find((b) => b.text() === 'Configurações')!.trigger('click')
    await flushPromises()
  }
  const versionsTable = (w: Awaited<ReturnType<typeof render>>) => w.findAll('section.tm-panel').find((p) => p.text().includes('Histórico de versões'))!.find('tbody')!
  const published = (deployState?: string, deployError?: string) => ({ version: 4, status: 'published', engineDeployed: false, ...(deployState ? { deployState, ...(deployError ? { deployError } : {}) } : {}) })
  const over = { status: 'published', flow: { publishedVersion: 4, hasDraft: false, draftVersion: null } }

  it('deployState FAILED: o spinner "implantando no engine" some, o aviso traz o motivo e a tabela diz "Falha"', async () => {
    const motivo = 'A condição da saída "Aprovado" não existe no diagrama.'
    const w = await render(() => ({ edit: edit() }), undefined, { ...over, version: published('FAILED', motivo), versions: [published('FAILED', motivo)] })
    expect(w.text()).not.toContain('implantando no engine')
    const note = w.find('[data-testid="deploy-failed-note"]')
    expect(note.exists()).toBe(true)
    expect(note.text()).toContain('Falha ao implantar no engine.')
    expect(note.text()).toContain(motivo)
    expect(note.text()).toContain('Corrija o fluxo e publique uma nova versão.')
    await openSettings(w)
    expect(versionsTable(w).text()).toContain('Falha')
    expect(versionsTable(w).text()).not.toContain('Pendente')
  })

  it('implantação em andamento (SENDING ou sem deployState): segue o comportamento de hoje', async () => {
    for (const deployState of ['SENDING', undefined] as const) {
      const w = await render(() => ({ edit: edit() }), undefined, { ...over, version: published(deployState), versions: [published(deployState)] })
      expect(w.text()).toContain('implantando no engine')
      expect(w.find('[data-testid="deploy-failed-note"]').exists()).toBe(false)
      await openSettings(w)
      expect(versionsTable(w).text()).toContain('Pendente')
    }
  })

  it('publicou e o engine recusou: o polling para de consultar e avisa o erro em vez do sucesso', async () => {
    vi.useFakeTimers()
    try {
      const w = await render(() => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) }))
      const base = vi.mocked(api).getMockImplementation()!
      vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string }) => {
        if (String(path).endsWith('/validate')) return { valid: true, problems: [] }
        if (String(path).endsWith('/publish')) return { ...version({}), status: 'published' }
        if (String(path).includes('/versions/4')) return { ...version({}), status: 'published', engineDeployed: false, deployState: 'FAILED', deployError: 'o engine recusou o BPMN' }
        return base(path, opts)
      })
      await w.find('.editor-head-actions').findAll('button').find((b) => b.text().includes('Publicar'))!.trigger('click')
      await flushPromises()
      w.findComponent({ name: 'PublishDialog' }).vm.$emit('confirm')
      await flushPromises()
      await vi.advanceTimersByTimeAsync(2500)
      expect(notify.error).toHaveBeenCalledWith(expect.any(Error), 'Falha ao implantar no engine')
      const vezes = notify.error.mock.calls.length
      await vi.advanceTimersByTimeAsync(10000)
      expect(notify.error.mock.calls.length).toBe(vezes)
    } finally {
      vi.useRealTimers()
    }
  })
})

describe('editor de fluxos: foco do agente na etapa (F05, boards 04a e 06)', () => {
  beforeEach(() => vi.clearAllMocks())
  const mine = () => ({ edit: edit({ mine: true, holder: { id: 'u1', name: 'Eu' } }) })
  async function withAgent(availability: Record<string, unknown>) {
    vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string }) => {
      if (path.endsWith('/ai-agent/availability')) return availability
      if (path.endsWith('/ai-agent/conversations')) return { data: [] }
      if (path.endsWith('/edit-lock') && opts?.method === 'POST') return mine()
      if (path.endsWith('/edit-lock')) return mine()
      if (path === '/flows/irr') return { flow, versions: [{ version: 4, status: 'draft' }] }
      if (path.includes('/forms/')) return { schema: { components: [] } }
      if (path.includes('/versions/4')) return { ...version(mine().edit), validation: { problems: [] } }
      return null
    })
    const w = mount(FlowEditorView, { props: { flowKey: 'irr' }, global: { stubs: { ...stubs, AgentDrawer: true, AgentButton: true, ProposalDiagram: true }, directives: { tooltip: {} } } })
    mounted.push(w)
    await flushPromises()
    return w
  }
  const diagram =(w: Awaited<ReturnType<typeof withAgent>>) => w.findComponent({ name: 'DiagramTab' })
  const chatOf = (w: Awaited<ReturnType<typeof withAgent>>) => w.findComponent({ name: 'AgentDrawer' }).props('chat') as { focus: { value: unknown }; mode: { value: string }; picking: { value: boolean }; prefill: { value: unknown } }
  /** a aba do diagrama é montada na primeira visita (v-if): abrir a aba antes de olhar o componente */
  async function openDiagram(w: Awaited<ReturnType<typeof withAgent>>) {
    await w.findAll('button.tm-tab').find((b) => b.text().includes('Diagrama BPMN'))!.trigger('click')
    await flushPromises()
  }

  it('board 04a: o diagrama recebe a disponibilidade e "Perguntar ao agente sobre isto" abre a gaveta com foco e modo Perguntar', async () => {
    const w = await withAgent({ available: true, reason: 'available', usedToday: 2, dailyLimit: 30, remainingToday: 28 })
    await openDiagram(w)
    const diag = diagram(w)
    expect(diag.exists()).toBe(true)
    expect(diag.vm.$attrs['agent-ask']).toMatchObject({ visible: true, disabled: false, tip: '' })
    diag.vm.$attrs['onAskAgent']('s1')
    await flushPromises()
    const drawer = w.findComponent({ name: 'AgentDrawer' })
    expect(drawer.exists()).toBe(true)
    const chat = chatOf(w)
    expect(chat.prefill.value).toBeNull()
    expect(chat.focus.value).toEqual({ stageKey: 's1', stageLabel: 'Etapa 1' })
    expect(chat.mode.value).toBe('explain')
    expect(postedAsk()).toBe(false)
  })

  it('board 06: "Apontar uma etapa" muda para o diagrama e o clique escolhe o foco, sem enviar nada', async () => {
    const w = await withAgent({ available: true, reason: 'available', usedToday: 2, dailyLimit: 30, remainingToday: 28 })
    await w.findComponent({ name: 'AgentButton' }).vm.$emit('toggle')
    await flushPromises()
    const chat = chatOf(w)
    chat.picking.value = true
    await flushPromises()
    const diag = diagram(w)
    expect(!!diag.vm.$attrs['picking']).toBe(true)
    expect(w.find('.dg').isVisible()).toBe(true)
    diag.vm.$attrs['onPickStage']('s1')
    await flushPromises()
    expect(chat.picking.value).toBe(false)
    expect(chat.focus.value).toEqual({ stageKey: 's1', stageLabel: 'Etapa 1' })
    expect(postedAsk()).toBe(false)
  })

  it('F02/B07: o diagrama aberto pela pré-visualização (escondido) é avisado ao sair dela, para não ficar em branco', async () => {
    const raf = vi.spyOn(window, 'requestAnimationFrame').mockImplementation((cb: FrameRequestCallback) => { cb(0); return 0 })
    try {
      vi.mocked(api).mockClear()
      const w = await withAgent({ available: true, reason: 'available', usedToday: 2, dailyLimit: 30, remainingToday: 28 })
      await w.findComponent({ name: 'AgentButton' }).vm.$emit('toggle')
      await flushPromises()
      const chat = w.findComponent({ name: 'AgentDrawer' }).props('chat') as { thread: { value: unknown[] }; preview: { value: unknown }; exitPreview: () => void }
      // remoção de etapa: "Ver no diagrama" leva à aba do diagrama já com a pré-visualização por cima
      chat.thread.value = [{ id: 'c1', status: 'proposed', proposal: { items: [{ id: 'i1', type: 'stage', change: 'removed', label: 'Remover Etapa 1', preview: { stageKey: 's1' } }] } }]
      chat.preview.value = { conversationId: 'c1', itemId: 'i1', target: 'diagram' }
      await flushPromises()
      expect(diagramLife.mounted).toBeGreaterThan(0)
      expect(w.findComponent({ name: 'ProposalDiagram' }).exists()).toBe(true)
      expect((w.find('.dg').element as HTMLElement).style.display).toBe('none')
      diagramApi.resized.mockClear()
      chat.exitPreview()
      await flushPromises()
      expect(w.findComponent({ name: 'ProposalDiagram' }).exists()).toBe(false)
      expect((w.find('.dg').element as HTMLElement).style.display).toBe('')
      expect(diagramApi.resized).toHaveBeenCalledTimes(1)
    } finally {
      raf.mockRestore()
    }
  })

  it('no limite do dia o botão da etapa herda a indisponibilidade com o motivo', async () => {
    const w = await withAgent({ available: false, reason: 'daily_limit_reached', usedToday: 30, dailyLimit: 30, remainingToday: 0 })
    await openDiagram(w)
    expect(diagram(w).vm.$attrs['agent-ask']).toMatchObject({ visible: true, disabled: true, tip: 'Você usou os 30 pedidos de hoje. Volte amanhã.' })
  })

  it('na demonstração (ou sem permissão) o diagrama não recebe a ação', async () => {
    const w = await withAgent({ available: false, reason: 'demo_unavailable', usedToday: 0, dailyLimit: 30, remainingToday: 30 })
    await openDiagram(w)
    expect(diagram(w).vm.$attrs['agent-ask']).toMatchObject({ visible: false, disabled: false, tip: '' })
  })

  function postedAsk() {
    return vi.mocked(api).mock.calls.some(([p, o]) => String(p).endsWith('/ai-agent/conversations') && (o as { method?: string } | undefined)?.method === 'POST')
  }
})
