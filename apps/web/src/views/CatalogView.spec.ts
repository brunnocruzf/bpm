import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api, apiBlob } from '@/api/http'
import { flowDocApi } from '@/api/flowDoc'
import type { DocItem } from '@/components/flowdoc/types'
import CatalogView from './CatalogView.vue'
import { useAreaAdmin } from '@/components/area/useAreaAdmin'
import { reactive } from 'vue'
import { createPinia, setActivePinia } from 'pinia'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
const permissions = vi.hoisted(() => ({ admin: true, edit: true }))
const navigation = vi.hoisted(() => ({ replace: vi.fn(), push: vi.fn() }))
const route = reactive({ query: {} as Record<string, string | undefined> })
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ photoUrl: 'blob:minha-foto', refreshMeta: async () => {}, can: (p: string) => p === 'admin' ? permissions.admin : (p === 'design' || p === 'publish') ? permissions.edit : true, meta: { categories: ['Qualidade'] } }) }))
const tourState = reactive({ example: null as null | { status: string; flowKey: string | null }, exampleVisible: false })
vi.mock('@/tour/useTour', () => ({ useTour: () => tourState }))
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => ({ require: vi.fn() }) }))
vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => navigation }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn(), apiBlob: vi.fn() }))
vi.mock('@/api/flowDoc', () => ({
  flowDocApi: {
    list: vi.fn(),
    pin: vi.fn(),
    unarchive: vi.fn(),
    releaseEdit: vi.fn(),
  },
}))

const item = (over = {}) => ({
  id: '1', key: 'irr', name: 'Item Reprovado no Recebimento', category: 'Qualidade', description: null, status: 'active', instancePrefix: 'IRR',
  publishedVersion: { version: 3, deployed: true, publishedAt: '2026-11-03T12:00:00Z' }, latestVersion: { version: 4, status: 'draft' },
  hasDraft: true, draftVersion: 4, instances: 3, openInstances: 1, updatedAt: '2026-11-11T17:50:00Z', canStart: true, draftEditor: null, pinned: false, archived: null, ...over,
})

const emptyDocs = () => ({ data: [], meta: { counts: { all: 0, current: 0, drafting: 0, in_review: 0, returned: 0, archived: 0 } } })

function matchMedia(wide: boolean) {
  window.matchMedia = ((q: string) => ({ matches: q.includes('min-width') ? wide : false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn() })) as never
}

async function render(items: unknown[], wide = true) {
  matchMedia(wide)
  vi.mocked(api).mockResolvedValue({ data: items } as never)
  const w = mount(CatalogView, { attachTo: document.body, global: { stubs: { RouterLink: RouterLinkStub, NewFlowDialog: true, DeleteFlowDialog: true, Menu: true }, directives: { tooltip: {} } } })
  mounted.push(w)
  await flushPromises()
  return w
}

const mounted: { unmount(): void }[] = []
beforeEach(() => {
  setActivePinia(createPinia())
  permissions.admin = true
  permissions.edit = true
  document.cookie = 'catalogo_visualizacao=; Path=/; Max-Age=0'
  route.query = {}
  tourState.example = null
  tourState.exampleVisible = false
  vi.mocked(flowDocApi.list).mockResolvedValue(emptyDocs())
  vi.mocked(flowDocApi.pin).mockResolvedValue(undefined)
  vi.mocked(flowDocApi.unarchive).mockResolvedValue({} as DocItem)
  vi.mocked(flowDocApi.releaseEdit).mockResolvedValue(undefined)
  navigation.replace.mockImplementation(({ query }) => { route.query = query; return Promise.resolve() })
})
afterEach(() => { mounted.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = '' })

describe('catálogo: Em edição por', () => {
  beforeEach(() => { vi.clearAllMocks(); vi.mocked(flowDocApi.list).mockResolvedValue(emptyDocs()) })
  afterEach(() => { delete (window as { matchMedia?: unknown }).matchMedia })

  const building = () => { route.query = { tab: 'construcao' } }

  it('tela larga: coluna própria com a pessoa e a hora; sem edição mostra traço', async () => {
    building()
    const w = await render([
      item({ draftEditor: { id: 'u2', name: 'Maria Souza', since: '2026-11-11T17:32:00Z', mine: false } }),
      item({ id: '2', key: 'sc', name: 'Solicitação de Compra', draftEditor: { id: 'u1', name: 'Brunno', since: '2026-11-11T17:32:00Z', mine: true } }),
      item({ id: '3', key: 'adm', name: 'Admissão', publishedVersion: null, latestVersion: { version: 1, status: 'draft' }, draftVersion: 1, draftEditor: null }),
    ])
    const heads = w.findAll('th').map((t) => t.text())
    expect(heads).toEqual(['Fluxo', 'Área', 'Situação', 'Em edição por', 'Atualizado', 'Ações'])
    const rows = w.findAll('tbody tr')
    expect(rows[0].text()).toContain('Maria Souza')
    expect(rows[0].text()).toContain('desde')
    expect(rows[1].text()).toContain('Você')
    expect(rows[2].findAll('td')[3].text()).toBe('—')
  })

  it('minha edição mostra a minha foto; a de outra pessoa busca pela API, com a versão', async () => {
    building()
    vi.mocked(apiBlob).mockResolvedValue({ blob: new Blob(), fileName: null })
    const w = await render([
      item({ draftEditor: { id: 'u1', name: 'Brunno', since: '2026-11-11T17:32:00Z', mine: true } }),
      item({ id: '2', key: 'b', draftEditor: { id: 'u2', name: 'Maria Souza', since: '2026-11-11T17:32:00Z', mine: false, photo: { version: 'p7' } } }),
    ])
    expect(w.findAll('tbody tr')[0].find('.user-avatar img').attributes('src')).toBe('blob:minha-foto')
    expect(apiBlob).toHaveBeenCalledWith('/definitions/b/versions/4/people/u2/photo', { v: 'p7' })
  })

  it('"Liberar" só na minha edição: chama DELETE do rascunho e recarrega a lista', async () => {
    building()
    const w = await render([
      item({ draftEditor: { id: 'u1', name: 'Brunno', since: '2026-11-11T17:32:00Z', mine: true } }),
      item({ id: '2', key: 'b', draftEditor: { id: 'u2', name: 'Maria Souza', since: '2026-11-11T17:32:00Z', mine: false } }),
    ])
    const rows = w.findAll('tbody tr')
    expect(rows[1].find('.release').exists()).toBe(false)
    const btn = rows[0].find('.release')
    expect(btn.attributes('aria-label')).toBe('Liberar a edição de Item Reprovado no Recebimento')
    vi.mocked(api).mockClear()
    await btn.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/definitions/irr/versions/4/edit-lock', { method: 'DELETE' })
    expect(vi.mocked(api).mock.calls.at(-1)?.[0]).toBe('/catalog/processes')
  })

  it('tela larga: as ações ficam numa linha, com Acompanhar e Respostas visíveis', async () => {
    const w = await render([item()])
    const acts = w.find('.acts')
    expect(acts.text()).toContain('Iniciar')
    expect(acts.text()).toContain('Acompanhar')
    expect(acts.text()).toContain('Respostas')
    expect(w.findAll('colgroup col')).toHaveLength(5)
  })

  it('tela média, Publicados: a coluna Área some (vira texto no Fluxo) e as ações agrupam em "⋯"', async () => {
    const w = await render([item()], false)
    expect(w.findAll('th').map((t) => t.text())).toEqual(['Fluxo', 'Versão em uso', 'Atualizado', 'Ações'])
    const row = w.find('tbody tr')
    expect(row.find('.tm-flow-sub').text()).toBe('Qualidade · 3 instâncias (1 aberta)')
    expect(row.find('.acts').text()).not.toContain('Acompanhar')
    expect(row.find('button[aria-label="Mais ações"]').exists()).toBe(true)
  })

  it('tela média, Em construção: quem edita vira pill dentro da Situação', async () => {
    building()
    const w = await render([item({ draftEditor: { id: 'u2', name: 'Maria Souza', since: '2026-11-11T17:32:00Z', mine: false } })], false)
    expect(w.findAll('th').map((t) => t.text())).toEqual(['Fluxo', 'Situação', 'Atualizado', 'Ações'])
    const row = w.find('tbody tr')
    expect(row.find('.editor-pill').text()).toBe('Em edição por Maria Souza')
    expect(row.find('.tm-flow-sub').text()).toBe('Qualidade · Nova versão do fluxo publicado')
  })

  it('tela média: minha edição usa "você"', async () => {
    building()
    const w = await render([item({ draftEditor: { id: 'u1', name: 'Brunno', since: '2026-11-11T17:32:00Z', mine: true } })], false)
    expect(w.find('tbody .tm-pill.brand').text()).toBe('Em edição por você')
  })
})

describe('catálogo: fixar e mostrar arquivados', () => {
  beforeEach(() => { vi.clearAllMocks(); vi.mocked(flowDocApi.list).mockResolvedValue(emptyDocs()) })
  const archived = { at: '2026-11-17T12:00:00Z', by: { id: 'admin', name: 'Ana' } }
  const rows = (w: Awaited<ReturnType<typeof render>>) => w.findAll('tbody tr[data-flow-key]').map((r) => r.attributes('data-flow-key'))

  it.each([true, false])('agrupa fixados sem mudar a ordem da API dentro dos grupos; wide=%s', async (wide) => {
    const w = await render([item({ key: 'a' }), item({ key: 'b', pinned: true }), item({ key: 'c', pinned: true }), item({ key: 'd' })], wide)
    expect(rows(w)).toEqual(['b', 'c', 'a', 'd'])
    const groups = w.findAll('.flow-group th')
    expect(groups.map((g) => g.text())).toEqual(['Fixados por você', 'Todos os fluxos'])
    expect(groups.every((g) => g.attributes('colspan') === (wide ? '5' : '4'))).toBe(true)
    expect(w.find('.tm-toolbar').text()).toContain('4 fluxo(s)')
    await w.find('input[aria-label="Buscar processo"]').setValue('não existe')
    expect(w.find('.flow-group').exists()).toBe(false)
    expect(w.text()).toContain('Nenhum fluxo encontrado')
  })

  it('com todos fixados mostra só "Fixados por você", sem cabeçalho vazio embaixo', async () => {
    const w = await render([item({ key: 'a', pinned: true }), item({ key: 'b', pinned: true })])
    expect(w.findAll('.flow-group th').map((g) => g.text())).toEqual(['Fixados por você'])
  })

  it('sem fixados não mostra grupos; filtros consideram só os fixados visíveis', async () => {
    const w = await render([item({ key: 'a', name: 'Ponto' }), item({ key: 'b', name: 'Compra', category: 'Compras', pinned: true })])
    await w.find('select').setValue('Qualidade')
    expect(rows(w)).toEqual(['a'])
    expect(w.find('.flow-group').exists()).toBe(false)
  })

  it('fixa imediatamente, mantém foco ao mover e impede chamadas duplicadas', async () => {
    permissions.admin = false
    const w = await render([item({ key: 'a' }), item({ key: 'b', name: 'Compra' })])
    let resolve!: () => void
    vi.mocked(api).mockReturnValueOnce(new Promise<void>((r) => { resolve = r }))
    const pin = w.find<HTMLButtonElement>('[data-flow-key="b"].flow-pin')
    pin.element.focus()
    await pin.trigger('click')
    expect(rows(w)).toEqual(['b', 'a'])
    expect(pin.attributes('aria-pressed')).toBe('true')
    expect(document.activeElement).toBe(pin.element)
    await pin.trigger('click')
    expect(vi.mocked(api).mock.calls.filter(([p]) => p.endsWith('/pin'))).toHaveLength(1)
    expect(api).toHaveBeenCalledWith('/flows/b/pin', { method: 'PUT' })
    resolve()
    await flushPromises()
    expect(notify.success).toHaveBeenCalledWith('Fixado no topo.')
    vi.mocked(api).mockResolvedValueOnce(null)
    await pin.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/flows/b/pin', { method: 'DELETE' })
    expect(rows(w)).toEqual(['a', 'b'])
    expect(notify.success).toHaveBeenCalledWith('Fixação removida.')
  })

  it('falha ao fixar desfaz a mudança e mostra o erro do servidor', async () => {
    const w = await render([item({ key: 'a' }), item({ key: 'b' })])
    const error = new Error('Este fluxo não está disponível.')
    vi.mocked(api).mockRejectedValueOnce(error)
    const pin = w.find<HTMLButtonElement>('[data-flow-key="b"].flow-pin')
    pin.element.focus()
    await pin.trigger('click')
    await flushPromises()
    expect(rows(w)).toEqual(['a', 'b'])
    expect(pin.attributes('aria-pressed')).toBe('false')
    expect(document.activeElement).toBe(pin.element)
    expect(notify.error).toHaveBeenCalledWith(error)
  })

  it('admin preserva categoria e arquivados na rota e envia includeArchived', async () => {
    route.query = { category: 'Qualidade', archived: '1' }
    const w = await render([item({ archived, pinned: true, startDraft: { savedAt: '2026-11-17T12:00:00Z' } }), item({ key: 'a', pinned: true })])
    expect(api).toHaveBeenCalledWith('/catalog/processes', { query: { includeArchived: 1 } })
    expect((w.find('#catalog-archived').element as HTMLInputElement).checked).toBe(true)
    expect(rows(w)).toEqual(['a', 'irr'])
    const row = w.find('tr[data-flow-key="irr"]')
    expect(row.text()).toContain('Arquivado')
    expect(row.text()).toContain('Desarquivar')
    expect(row.text()).toContain('Acompanhar')
    expect(row.text()).toContain('Respostas')
    expect(row.text()).not.toContain('Iniciar')
    expect(row.find('.flow-pin').exists()).toBe(false)
    expect(row.find('.flow-pin-spacer').attributes('aria-hidden')).toBe('true')
    expect(w.find('.draft-cards').exists()).toBe(false)
    await w.find('select').setValue('Todas')
    expect(route.query.archived).toBe('1')
    await w.find('select').setValue('Qualidade')
    await w.find('#catalog-archived').setValue(false)
    await flushPromises()
    expect(route.query.category).toBe('Qualidade')
    expect(route.query.archived).toBeUndefined()
    expect(rows(w)).toEqual(['a'])
  })

  it('arquivados ficam num grupo próprio no fim, separados dos demais', async () => {
    route.query = { archived: '1' }
    const w = await render([item({ key: 'a', archived }), item({ key: 'b' }), item({ key: 'c', pinned: true }), item({ key: 'd', archived, pinned: true })])
    expect(rows(w)).toEqual(['c', 'b', 'a', 'd'])
    expect(w.findAll('.flow-group th').map((g) => g.text())).toEqual(['Fixados por você', 'Todos os fluxos', 'Arquivados'])
  })

  it('só arquivados e nenhum fixado: grupos "Todos os fluxos" e "Arquivados"; sem arquivados nem fixados, sem grupos', async () => {
    route.query = { archived: '1' }
    const w = await render([item({ key: 'a', archived }), item({ key: 'b' })])
    expect(w.findAll('.flow-group th').map((g) => g.text())).toEqual(['Todos os fluxos', 'Arquivados'])
    const only = await render([item({ key: 'a', archived })])
    expect(only.findAll('.flow-group th').map((g) => g.text())).toEqual(['Arquivados'])
  })

  it('não admin não vê caixa nem arquivados, mesmo com archived=1 na URL', async () => {
    permissions.admin = false
    route.query = { archived: '1' }
    const w = await render([item(), item({ key: 'old', archived })])
    expect(w.find('#catalog-archived').exists()).toBe(false)
    expect(rows(w)).toEqual(['irr'])
    expect(vi.mocked(api).mock.calls[0]?.[1]).toBeUndefined()
    expect(w.find('.flow-pin').exists()).toBe(true)
  })

  it('desarquiva sem confirmação, recarrega e volta a oferecer o início e o alfinete', async () => {
    route.query = { archived: '1' }
    const w = await render([item({ archived, pinned: true })])
    vi.mocked(api).mockResolvedValueOnce({ flow: item({ pinned: true }) }).mockResolvedValueOnce({ data: [item({ pinned: true })] })
    await w.find('tr[data-flow-key="irr"] .acts button').trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/flows/irr/unarchive', { method: 'POST' })
    expect(w.find('tr[data-flow-key="irr"]').text()).toContain('Iniciar')
    expect(w.find('.flow-pin').attributes('aria-pressed')).toBe('true')
    expect(notify.success).toHaveBeenCalledWith('Fluxo desarquivado.')
  })
})

describe('catálogo: rascunho de abertura (M08)', () => {
  beforeEach(() => { vi.clearAllMocks(); vi.mocked(flowDocApi.list).mockResolvedValue(emptyDocs()) })

  it('mostra o cartão "Você começou uma solicitação" e troca Iniciar por Continuar', async () => {
    const w = await render([item({ startDraft: { savedAt: new Date().toISOString() } }), item({ id: '2', key: 'outro', name: 'Outro fluxo' })])
    expect(w.text()).toContain('Você começou uma solicitação de Item Reprovado no Recebimento')
    expect(w.text()).toContain('apagada em 30 dias se não for enviada')
    expect(w.text()).not.toContain('Outro fluxo começou')
    expect(w.findAll('a').filter((a) => a.text().includes('Continuar')).length).toBe(2)
    expect(w.findAll('a').filter((a) => a.text().includes('Iniciar')).length).toBe(1)
  })

  it('sem rascunho não mostra o cartão', async () => {
    const w = await render([item({ startDraft: null })])
    expect(w.text()).not.toContain('Você começou')
    expect(w.text()).toContain('Iniciar')
  })
})

describe('catálogo: Exemplo do tour (N30)', () => {
  beforeEach(() => { vi.clearAllMocks(); vi.mocked(flowDocApi.list).mockResolvedValue(emptyDocs()) })
  afterEach(() => { delete (window as { matchMedia?: unknown }).matchMedia })
  const hf = () => item({ id: '9', key: 'hf', name: 'Homologação de fornecedor', category: 'Compras' })
  async function renderWithExample(visible: boolean) {
    tourState.example = { status: 'ready', flowKey: 'hf' }
    tourState.exampleVisible = visible
    matchMedia(true)
    vi.mocked(api).mockImplementation((async (path: string) => (path === '/flows/hf' ? { flow: hf() } : { data: [item(), item({ id: '2', key: 'sc', name: 'Solicitação de Compra', category: 'Compras' })] })) as never)
    const w = mount(CatalogView, { attachTo: document.body, global: { stubs: { RouterLink: RouterLinkStub, NewFlowDialog: true, DeleteFlowDialog: true, Menu: true }, directives: { tooltip: {} } } })
    mounted.push(w)
    await flushPromises()
    return w
  }

  it('com o tour em andamento o cartão aparece, com o selo', async () => {
    const w = await renderWithExample(true)
    expect(w.text()).toContain('Homologação de fornecedor')
    expect(w.text()).toContain('Exemplo do tour')
    expect(w.find('[data-tour="catalogo-exemplo-iniciar"]').exists()).toBe(true)
  })

  it.each(['pausado', 'concluído', 'dispensado'])('com o tour %s o cartão não aparece, nem na contagem da lista', async () => {
    const w = await renderWithExample(false)
    expect(w.text()).not.toContain('Homologação de fornecedor')
    expect(w.text()).not.toContain('Exemplo do tour')
    expect(w.find('[data-tour="catalogo-exemplo-iniciar"]').exists()).toBe(false)
    expect(w.text()).toContain('2 fluxo(s)')
  })

  it('mostra e esconde ao mudar o estado do tour, sem recarregar a lista', async () => {
    const w = await renderWithExample(false)
    const calls = vi.mocked(api).mock.calls.length
    tourState.exampleVisible = true
    await flushPromises()
    expect(w.text()).toContain('Exemplo do tour')
    expect(w.text()).toContain('3 fluxo(s)')
    tourState.exampleVisible = false
    await flushPromises()
    expect(w.text()).not.toContain('Exemplo do tour')
    expect(vi.mocked(api).mock.calls.length).toBe(calls)
  })
})

describe('catálogo: abas Publicados / Em construção / Documentação e visualização', () => {
  beforeEach(() => { vi.clearAllMocks(); vi.mocked(flowDocApi.list).mockResolvedValue(emptyDocs()) })
  afterEach(() => { delete (window as { matchMedia?: unknown }).matchMedia })
  const pub = () => item({ key: 'pub', name: 'Publicado simples', hasDraft: false, draftVersion: null })
  const nov = () => item({ key: 'nov', name: 'Fluxo novo', publishedVersion: null, latestVersion: { version: 1, status: 'draft' }, hasDraft: true, draftVersion: 1 })
  const both = () => item({ key: 'both', name: 'Publicado com rascunho' })
  const keys = (w: Awaited<ReturnType<typeof render>>) => w.findAll('tbody tr[data-flow-key]').map((r) => r.attributes('data-flow-key'))
  const tabs = (w: Awaited<ReturnType<typeof render>>) => w.findAll('[role="tab"]')

  it('abre em Publicados, em lista, sem cookie; publicado com nova versão aparece nas duas abas', async () => {
    const w = await render([pub(), nov(), both()])
    expect(tabs(w).map((t) => t.text())).toEqual(['Publicados 2', 'Em construção 2', 'Documentos 0'])
    expect(tabs(w)[0].attributes('aria-selected')).toBe('true')
    expect(w.find('.tm-table').exists()).toBe(true)
    expect(w.find('.cards3').exists()).toBe(false)
    expect(keys(w)).toEqual(['pub', 'both'])
    expect(w.find('.tm-toolbar').text()).toContain('2 fluxo(s)')
    expect(w.find('.x-chip').text()).toContain('v4 em edição')
    await tabs(w)[1].trigger('click')
    expect(navigation.replace).toHaveBeenCalledWith({ query: { tab: 'construcao', sit: undefined } })
    await flushPromises()
    expect(keys(w)).toEqual(['nov', 'both'])
    expect(w.findAll('th').map((t) => t.text())).toEqual(['Fluxo', 'Área', 'Situação', 'Em edição por', 'Atualizado', 'Ações'])
    expect(w.find('tbody').text()).toContain('Nunca publicado')
    expect(w.find('tbody').text()).toContain('Em uso: v3 publicada')
    expect(w.find('tbody').text()).not.toContain('Acompanhar')
    expect(w.find('tbody').text()).toContain('Continuar editando')
    await tabs(w)[0].trigger('click')
    expect(navigation.replace).toHaveBeenLastCalledWith({ query: { tab: undefined, sit: undefined } })
  })

  it('o chip "v4 em edição" leva à aba Em construção', async () => {
    const w = await render([both()])
    await w.find('.x-chip').trigger('click')
    expect(navigation.replace).toHaveBeenCalledWith({ query: { tab: 'construcao', sit: undefined } })
  })

  it('os contadores seguem a busca e a área; podem chegar a 0', async () => {
    const w = await render([pub(), nov(), both()])
    await w.find('input[aria-label="Buscar processo"]').setValue('Fluxo novo')
    expect(tabs(w).map((t) => t.text())).toEqual(['Publicados 0', 'Em construção 1', 'Documentos 0'])
    expect(w.text()).toContain('Nenhum fluxo encontrado')
    await w.find('input[aria-label="Buscar processo"]').setValue('')
    await w.find('select').setValue('Qualidade')
    expect(tabs(w).map((t) => t.text())).toEqual(['Publicados 2', 'Em construção 2', 'Documentos 0'])
  })

  it('quem não edita fluxos vê Publicados e Documentos, mas não vê Em construção nem rascunhos executáveis', async () => {
    permissions.edit = false
    const w = await render([pub(), nov(), both()])
    expect(w.find('[role="tablist"]').exists()).toBe(true)
    expect(tabs(w).map((t) => t.text())).toEqual(['Publicados 2', 'Documentos 0'])
    expect(keys(w)).toEqual(['pub', 'both'])
    expect(w.find('.x-chip').exists()).toBe(false)
    expect(w.find('.tm-toolbar').text()).toContain('2 fluxo(s)')
    route.query = { tab: 'construcao' }
    await flushPromises()
    expect(keys(w)).toEqual(['pub', 'both'])
  })

  it('?tab=construcao abre a aba certa, com o painel ligado à aba', async () => {
    route.query = { tab: 'construcao' }
    const w = await render([pub(), nov()])
    expect(tabs(w)[1].attributes('aria-selected')).toBe('true')
    expect(tabs(w)[1].attributes('tabindex')).toBe('0')
    expect(tabs(w)[0].attributes('tabindex')).toBe('-1')
    expect(keys(w)).toEqual(['nov'])
    const panel = w.find('[role="tabpanel"]')
    expect(panel.attributes('aria-labelledby')).toBe('catalog-tab-construcao')
    expect(tabs(w)[1].attributes('id')).toBe('catalog-tab-construcao')
    expect(tabs(w)[1].attributes('aria-controls')).toBe(panel.attributes('id'))
  })

  it('?tab=doc abre Documentos sem nunca mostrar Iniciar, Acompanhar nem Respostas', async () => {
    vi.mocked(flowDocApi.list).mockResolvedValue({
      data: [{
        key: 'compra_doc', name: 'Compra de materiais', summary: 'Descrição oficial', area: 'Compras', icon: 'shopping-cart',
        code: 'POP-COM-001', mapping: 'as-is', owner: { id: 'u1', name: 'Carlos Lima' }, tags: [], states: ['current'],
        current: { number: 2, title: 'Alçadas', approvedAt: '2026-10-01T10:00:00Z', approvedBy: { id: 'u2', name: 'Helena' } },
        pending: null, returned: null, draftChanged: false, editing: null, pinned: false, archivedAt: null,
        updatedAt: '2026-10-01T10:00:00Z',
        permissions: { canSeeDraft: true, canEdit: true, canRequestReview: true, canReview: false, canApprove: false, canManageAccess: true, canArchive: true, canDelete: false },
      }],
      meta: { counts: { all: 1, current: 1, drafting: 0, in_review: 0, returned: 0, archived: 0 } },
    })
    route.query = { tab: 'doc' }
    const w = await render([pub()])
    expect(tabs(w)[2].attributes('aria-selected')).toBe('true')
    expect(w.find('.x-tabs-hint').text()).toBe('Documentos de processo: desenho e documentação oficial. Não recebem solicitações.')
    expect(w.text()).toContain('Compra de materiais')
    expect(w.text()).toContain('1 documento(s)')
    expect(w.text()).toContain('Abrir')
    expect(w.text()).not.toContain('Iniciar')
    expect(w.text()).not.toContain('Acompanhar')
    expect(w.text()).not.toContain('Respostas')
  })

  it('setas, Home e End trocam de aba e levam o foco', async () => {
    const w = await render([pub(), nov()])
    await tabs(w)[0].trigger('keydown', { key: 'ArrowRight' })
    expect(navigation.replace).toHaveBeenLastCalledWith({ query: { tab: 'construcao', sit: undefined } })
    await flushPromises()
    expect(document.activeElement).toBe(tabs(w)[1].element)
    await tabs(w)[1].trigger('keydown', { key: 'Home' })
    await flushPromises()
    expect(navigation.replace).toHaveBeenLastCalledWith({ query: { tab: undefined, sit: undefined } })
    expect(document.activeElement).toBe(tabs(w)[0].element)
    await tabs(w)[0].trigger('keydown', { key: 'End' })
    expect(navigation.replace).toHaveBeenLastCalledWith({ query: { tab: 'doc', sit: undefined } })
  })

  it('cookie cartoes abre em cartões; os botões trocam a visualização e gravam o cookie', async () => {
    document.cookie = 'catalogo_visualizacao=cartoes; Path=/'
    const w = await render([pub(), nov(), both()])
    expect(w.find('.cards3').exists()).toBe(true)
    expect(w.find('.tm-table').exists()).toBe(false)
    expect(w.findAll('.fc').map((c) => c.attributes('data-flow-key'))).toEqual(['pub', 'both'])
    const [cards, list] = w.findAll('.x-view-btn')
    expect(cards.attributes('aria-pressed')).toBe('true')
    expect(list.attributes('aria-pressed')).toBe('false')
    await list.trigger('click')
    expect(w.find('.tm-table').exists()).toBe(true)
    expect(document.cookie).toContain('catalogo_visualizacao=lista')
    await cards.trigger('click')
    expect(w.find('.cards3').exists()).toBe(true)
    expect(document.cookie).toContain('catalogo_visualizacao=cartoes')
    expect(w.find('[role="group"][aria-label="Visualização"]').exists()).toBe(true)
    expect(cards.attributes('aria-label')).toBe('Ver em cartões')
  })

  it('cartões em construção: contêiner listrado com Continuar editando, sem Iniciar nem Acompanhar', async () => {
    document.cookie = 'catalogo_visualizacao=cartoes; Path=/'
    route.query = { tab: 'construcao' }
    const w = await render([pub(), { ...nov(), instances: 0, openInstances: 0 }, both()])
    const box = w.find('.x-card.draft.hatch')
    expect(box.exists()).toBe(true)
    expect(box.findAll('.di').map((c) => c.attributes('data-flow-key'))).toEqual(['nov', 'both'])
    expect(box.text()).toContain('Continuar editando')
    expect(box.text()).not.toContain('Iniciar')
    expect(box.text()).not.toContain('Acompanhar')
    expect(box.text()).toContain('v1 rascunho')
    expect(box.findAll('button[aria-label^="Excluir fluxo"]')).toHaveLength(1) // só o nunca publicado e sem instâncias
  })

  describe('exemplo do tour (N30) nas duas visualizações', () => {
    async function withExample(cookie: string, tab?: string) {
      document.cookie = `catalogo_visualizacao=${cookie}; Path=/`
      if (tab) route.query = { tab }
      tourState.example = { status: 'ready', flowKey: 'hf' }
      tourState.exampleVisible = true
      matchMedia(true)
      vi.mocked(api).mockImplementation((async (path: string) => (path === '/flows/hf' ? { flow: item({ id: '9', key: 'hf', name: 'Homologação de fornecedor', hasDraft: true, draftVersion: 2 }) } : { data: [pub(), nov()] })) as never)
      const w = mount(CatalogView, { attachTo: document.body, global: { stubs: { RouterLink: RouterLinkStub, NewFlowDialog: true, DeleteFlowDialog: true, Menu: true }, directives: { tooltip: {} } } })
      mounted.push(w)
      await flushPromises()
      return w
    }
    it.each(['lista', 'cartoes'])('visualização %s: iniciar e abrir existem, com o selo, na aba Publicados', async (mode) => {
      const w = await withExample(mode)
      expect(w.find('[data-tour="catalogo-exemplo-iniciar"]').exists()).toBe(true)
      expect(w.find('[data-tour="catalogo-exemplo-abrir"]').exists()).toBe(true)
      expect(w.text()).toContain('Exemplo do tour')
      expect(w.find('[role="tab"]').text()).toBe('Publicados 2')
    })
    it('exemplo nunca aparece em Em construção, mesmo com rascunho', async () => {
      tourState.exampleVisible = false
      const w = await withExample('lista', 'construcao')
      tourState.exampleVisible = false
      await flushPromises()
      expect(w.text()).not.toContain('Homologação de fornecedor')
    })
    it('se o tour mostra o exemplo com Em construção ativa, volta para Publicados', async () => {
      route.query = { tab: 'construcao' }
      tourState.example = { status: 'ready', flowKey: 'hf' }
      tourState.exampleVisible = false
      matchMedia(true)
      vi.mocked(api).mockResolvedValue({ data: [pub(), nov()] } as never)
      const w = mount(CatalogView, { attachTo: document.body, global: { stubs: { RouterLink: RouterLinkStub, NewFlowDialog: true, DeleteFlowDialog: true, Menu: true }, directives: { tooltip: {} } } })
      mounted.push(w)
      await flushPromises()
      expect(navigation.replace).not.toHaveBeenCalled()
      tourState.exampleVisible = true
      await flushPromises()
      expect(navigation.replace).toHaveBeenCalledWith({ query: { tab: undefined, sit: undefined } })
    })
  })

  it('fixar e desafixar funcionam em cartões; o botão fica no cartão', async () => {
    document.cookie = 'catalogo_visualizacao=cartoes; Path=/'
    permissions.admin = false
    const w = await render([item({ key: 'a', hasDraft: false }), item({ key: 'b', name: 'Compra', hasDraft: false })])
    const pin = w.find<HTMLButtonElement>('.fc[data-flow-key="b"] .flow-pin')
    expect(pin.exists()).toBe(true)
    await pin.trigger('click')
    expect(api).toHaveBeenCalledWith('/flows/b/pin', { method: 'PUT' })
    await flushPromises()
    expect(w.findAll('.fc').map((c) => c.attributes('data-flow-key'))).toEqual(['b', 'a'])
    expect(w.find('.cards-group').text()).toContain('Fixados por você')
  })
})

describe('catálogo: áreas excluídas e renomeadas (N31)', () => {
  beforeEach(() => { vi.clearAllMocks(); vi.mocked(flowDocApi.list).mockResolvedValue(emptyDocs()) })
  afterEach(() => { delete (window as { matchMedia?: unknown }).matchMedia })

  it('relê a lista quando uma área muda, sem recarregar a tela', async () => {
    const w = await render([item({ key: 'a', category: 'Qualidade' })])
    expect(w.text()).toContain('Qualidade')
    vi.mocked(api).mockClear()
    vi.mocked(api).mockResolvedValue({ data: [item({ key: 'a', category: 'Compras' })] } as never)
    await useAreaAdmin().applied({ kind: 'deleted', from: 'Qualidade', to: 'Compras', moved: 1 })
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/catalog/processes', undefined)
    expect(w.find('tbody').text()).toContain('Compras')
    expect(w.find('tbody').text()).not.toContain('Qualidade')
  })

  it('fluxo em Outros aparece normalmente em Todas; filtrar por Outros explica o que é', async () => {
    const w = await render([item({ key: 'a', category: 'Outros', name: 'Pacote antigo' })])
    expect(w.find('tbody').text()).toContain('Pacote antigo')
    expect(w.find('.area-other').exists()).toBe(false)
    route.query = { category: 'Outros' }
    await flushPromises()
    expect(w.find('.area-other').text()).toContain('Outros reúne fluxos e documentos sem área.')
  })
})

describe('catálogo: ícone do fluxo', () => {
  beforeEach(() => { vi.clearAllMocks(); vi.mocked(flowDocApi.list).mockResolvedValue(emptyDocs()) })
  afterEach(() => { delete (window as { matchMedia?: unknown }).matchMedia })
  const withIcon = () => item({ key: 'com', name: 'Com ícone', icon: 'truck', hasDraft: false, draftVersion: null })
  const semIcon = () => item({ key: 'sem', name: 'Sem ícone', icon: null, hasDraft: false, draftVersion: null })
  const novo = () => item({ key: 'novo', name: 'Id novo da API', icon: 'icone-que-o-spa-nao-conhece', hasDraft: false, draftVersion: null })
  const svgOf = (el: { find(sel: string): { exists(): boolean; classes(): string[] } }) => el.find('.tm-flow-icon svg')

  it('lista: cada linha mostra o ícone do fluxo; sem ícone ou id desconhecido mostra o padrão (Fluxo de trabalho)', async () => {
    const w = await render([withIcon(), semIcon(), novo()])
    const rows = w.findAll('tbody tr[data-flow-key]')
    const classes = rows.map((r) => svgOf(r).classes().find((c) => c.startsWith('lucide-')))
    expect(classes[0]).toBe('lucide-truck')
    expect(classes[1]).toBe('lucide-workflow')
    expect(classes[2]).toBe('lucide-workflow')
    expect(w.find('.tm-flow-icon i.pi-sitemap').exists()).toBe(false)
    expect(rows[0].find('.tm-flow-icon svg').attributes('aria-hidden')).toBe('true')
  })
  it('cartões: o cartão desenha o ícone do fluxo e o padrão quando é null', async () => {
    document.cookie = 'catalogo_visualizacao=cartoes; Path=/'
    const w = await render([withIcon(), semIcon()])
    const cards = w.findAll('article.fc')
    expect(cards).toHaveLength(2)
    expect(svgOf(cards[0]).classes()).toContain('lucide-truck')
    expect(svgOf(cards[1]).classes()).toContain('lucide-workflow')
    document.cookie = 'catalogo_visualizacao=; Path=/; Max-Age=0'
  })
  it('cartões, aba Em construção: o cartão compacto também mostra o ícone, ou o padrão', async () => {
    document.cookie = 'catalogo_visualizacao=cartoes; Path=/'
    route.query = { tab: 'construcao' }
    const novoComIcone = item({ key: 'n1', name: 'Novo com ícone', icon: 'wallet', publishedVersion: null, latestVersion: { version: 1, status: 'draft' }, hasDraft: true, draftVersion: 1 })
    const novoSem = item({ key: 'n2', name: 'Novo sem ícone', icon: null, publishedVersion: null, latestVersion: { version: 1, status: 'draft' }, hasDraft: true, draftVersion: 1 })
    const w = await render([novoComIcone, novoSem])
    const cards = w.findAll('article.di')
    expect(cards).toHaveLength(2)
    expect(cards[0].find('.tm-flow-icon svg').classes()).toContain('lucide-wallet')
    expect(cards[1].find('.tm-flow-icon svg').classes()).toContain('lucide-workflow')
    document.cookie = 'catalogo_visualizacao=; Path=/; Max-Age=0'
  })
})
