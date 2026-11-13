import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api, apiBlob } from '@/api/http'
import CatalogView from './CatalogView.vue'

vi.mock('@/composables/notify', () => ({ useNotify: () => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }) }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ photoUrl: 'blob:minha-foto', can: () => true, meta: { categories: ['Qualidade'] } }) }))
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => ({ require: vi.fn() }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn(), apiBlob: vi.fn() }))

const item = (over = {}) => ({
  id: '1', key: 'irr', name: 'Item Reprovado no Recebimento', category: 'Qualidade', description: null, status: 'active', instancePrefix: 'IRR',
  publishedVersion: { version: 3, deployed: true, publishedAt: '2026-11-03T12:00:00Z' }, latestVersion: { version: 4, status: 'draft' },
  hasDraft: true, draftVersion: 4, instances: 3, openInstances: 1, updatedAt: '2026-11-11T17:50:00Z', canStart: true, draftEditor: null, ...over,
})

function matchMedia(wide: boolean) {
  window.matchMedia = ((q: string) => ({ matches: q.includes('min-width') ? wide : false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn() })) as never
}

async function render(items: unknown[], wide = true) {
  matchMedia(wide)
  vi.mocked(api).mockResolvedValue({ data: items } as never)
  const w = mount(CatalogView, { global: { stubs: { RouterLink: RouterLinkStub, NewFlowDialog: true, DeleteFlowDialog: true, Menu: true }, directives: { tooltip: {} } } })
  await flushPromises()
  return w
}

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
