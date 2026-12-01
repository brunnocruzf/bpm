import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api, apiBlob } from '@/api/http'
import CatalogView from './CatalogView.vue'
import { reactive } from 'vue'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
const permissions = vi.hoisted(() => ({ admin: true }))
const navigation = vi.hoisted(() => ({ replace: vi.fn(), push: vi.fn() }))
const route = reactive({ query: {} as Record<string, string | undefined> })
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ photoUrl: 'blob:minha-foto', can: (p: string) => p === 'admin' ? permissions.admin : true, meta: { categories: ['Qualidade'] } }) }))
const tourState = reactive({ example: null as null | { status: string; flowKey: string | null }, exampleVisible: false })
vi.mock('@/tour/useTour', () => ({ useTour: () => tourState }))
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => ({ require: vi.fn() }) }))
vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => navigation }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn(), apiBlob: vi.fn() }))

const item = (over = {}) => ({
  id: '1', key: 'irr', name: 'Item Reprovado no Recebimento', category: 'Qualidade', description: null, status: 'active', instancePrefix: 'IRR',
  publishedVersion: { version: 3, deployed: true, publishedAt: '2026-11-03T12:00:00Z' }, latestVersion: { version: 4, status: 'draft' },
  hasDraft: true, draftVersion: 4, instances: 3, openInstances: 1, updatedAt: '2026-11-11T17:50:00Z', canStart: true, draftEditor: null, pinned: false, archived: null, ...over,
})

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
  permissions.admin = true
  route.query = {}
  tourState.example = null
  tourState.exampleVisible = false
  navigation.replace.mockImplementation(({ query }) => { route.query = query; return Promise.resolve() })
})
afterEach(() => { mounted.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = '' })

describe('catálogo: Em edição por', () => {
  beforeEach(() => vi.clearAllMocks())
  afterEach(() => { delete (window as { matchMedia?: unknown }).matchMedia })

  it('tela larga: coluna própria com a pessoa e a hora; sem edição mostra traço', async () => {
    const w = await render([
      item({ draftEditor: { id: 'u2', name: 'Maria Souza', since: '2026-11-11T17:32:00Z', mine: false } }),
      item({ id: '2', key: 'sc', name: 'Solicitação de Compra', draftEditor: { id: 'u1', name: 'Brunno', since: '2026-11-11T17:32:00Z', mine: true } }),
      item({ id: '3', key: 'adm', name: 'Admissão', hasDraft: false, draftEditor: null }),
    ])
    const heads = w.findAll('th').map((t) => t.text())
    expect(heads).toEqual(['Fluxo', 'Área', 'Versão / estado', 'Em edição por', 'Atualizado', 'Ações'])
    const rows = w.findAll('tbody tr')
    expect(rows[0].text()).toContain('Maria Souza')
    expect(rows[0].text()).toContain('desde')
    expect(rows[1].text()).toContain('Você')
    expect(rows[2].findAll('td')[3].text()).toBe('—')
  })

  it('minha edição mostra a minha foto; a de outra pessoa busca pela API, com a versão', async () => {
    vi.mocked(apiBlob).mockResolvedValue({ blob: new Blob(), fileName: null })
    const w = await render([
      item({ draftEditor: { id: 'u1', name: 'Brunno', since: '2026-11-11T17:32:00Z', mine: true } }),
      item({ id: '2', key: 'b', draftEditor: { id: 'u2', name: 'Maria Souza', since: '2026-11-11T17:32:00Z', mine: false, photo: { version: 'p7' } } }),
    ])
    expect(w.findAll('tbody tr')[0].find('.user-avatar img').attributes('src')).toBe('blob:minha-foto')
    expect(apiBlob).toHaveBeenCalledWith('/definitions/b/versions/4/people/u2/photo', { v: 'p7' })
  })

  it('"Liberar" só na minha edição: chama DELETE do rascunho e recarrega a lista', async () => {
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
    expect(w.findAll('colgroup col')).toHaveLength(6)
  })

  it('tela média: a coluna some, vira pill na Versão / estado e as ações agrupam em "⋯"', async () => {
    const w = await render([item({ draftEditor: { id: 'u2', name: 'Maria Souza', since: '2026-11-11T17:32:00Z', mine: false } })], false)
    expect(w.findAll('th').map((t) => t.text())).toEqual(['Fluxo', 'Versão / estado', 'Atualizado', 'Ações'])
    const row = w.find('tbody tr')
    expect(row.find('.tm-pill.amber').text()).toBe('Em edição por Maria Souza')
    expect(row.find('.tm-flow-sub').text()).toBe('Qualidade · 3 instâncias (1 aberta)')
    expect(row.find('.acts').text()).not.toContain('Acompanhar')
    expect(row.find('button[aria-label="Mais ações"]').exists()).toBe(true)
  })

  it('tela média: minha edição usa "você"', async () => {
    const w = await render([item({ draftEditor: { id: 'u1', name: 'Brunno', since: '2026-11-11T17:32:00Z', mine: true } })], false)
    expect(w.find('tbody .tm-pill.brand').text()).toBe('Em edição por você')
  })
})

describe('catálogo: fixar e mostrar arquivados', () => {
  beforeEach(() => vi.clearAllMocks())
  const archived = { at: '2026-11-17T12:00:00Z', by: { id: 'admin', name: 'Ana' } }
  const rows = (w: Awaited<ReturnType<typeof render>>) => w.findAll('tbody tr[data-flow-key]').map((r) => r.attributes('data-flow-key'))

  it.each([true, false])('agrupa fixados sem mudar a ordem da API dentro dos grupos; wide=%s', async (wide) => {
    const w = await render([item({ key: 'a' }), item({ key: 'b', pinned: true }), item({ key: 'c', pinned: true }), item({ key: 'd' })], wide)
    expect(rows(w)).toEqual(['b', 'c', 'a', 'd'])
    const groups = w.findAll('.flow-group th')
    expect(groups.map((g) => g.text())).toEqual(['Fixados por você', 'Todos os fluxos'])
    expect(groups.every((g) => g.attributes('colspan') === (wide ? '6' : '4'))).toBe(true)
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
  beforeEach(() => vi.clearAllMocks())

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
  beforeEach(() => vi.clearAllMocks())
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
