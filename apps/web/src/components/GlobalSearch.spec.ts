import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError } from '@/api/http'
import type { SearchResponse, SearchResult } from '@/api/types'
import GlobalSearch from './GlobalSearch.vue'

const push = vi.hoisted(() => vi.fn())
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const hit = (n: number, over: Partial<SearchResult> = {}): SearchResult => ({
  id: `i${n}`, number: `HF-00000${n}/26`, flowKey: 'hf', flowName: 'Homologação de fornecedor', requesterName: 'Fábio — Fiscal', status: 'running',
  startedAt: '2026-11-10T10:00:00Z', currentStages: ['Avaliar documentação'], match: { kind: 'number', label: null, value: `HF-00000${n}/26` }, ...over,
})
const response = (over: Partial<SearchResponse> = {}): SearchResponse => ({
  query: 'HF-0000', data: [hit(1), hit(2, { requesterName: 'Fernanda — Fornecedor (demo)', match: { kind: 'field', label: 'Código do item', value: 'PAR-7781' } })],
  meta: { page: 1, total: 2, totalCapped: false, lastPage: 1 }, flows: [{ key: 'hf', name: 'Homologação de fornecedor', runningCount: 4 }], ...over,
})

function render() {
  return mount(GlobalSearch, { attachTo: document.body, global: { stubs: { RouterLink: RouterLinkStub, StatusPill: { props: ['status'], template: '<span class="pill">{{ status }}</span>' } } } })
}
async function type(w: ReturnType<typeof render>, text: string) {
  await w.find('input').setValue(text)
  await vi.advanceTimersByTimeAsync(300)
  await flushPromises()
}
const key = (w: ReturnType<typeof render>, k: string) => w.find('input').trigger('keydown', { key: k })

describe('busca global do topo (M11)', () => {
  let w: ReturnType<typeof render>
  beforeEach(() => {
    vi.clearAllMocks()
    vi.useFakeTimers()
    Element.prototype.scrollIntoView = vi.fn() // o jsdom não tem
  })
  afterEach(() => { w?.unmount(); vi.useRealTimers() })

  it('com menos de 3 caracteres avisa e não chama a API', async () => {
    w = render()
    await type(w, 'HF')
    expect(w.find('.o4-sdrop').text()).toBe('Digite pelo menos 3 caracteres para buscar.')
    expect(api).not.toHaveBeenCalled()
  })

  it('espera a digitação parar e busca uma vez no escopo do topo', async () => {
    vi.mocked(api).mockResolvedValue(response() as never)
    w = render()
    await w.find('input').setValue('HF-')
    await vi.advanceTimersByTimeAsync(100)
    await w.find('input').setValue('HF-0000')
    await vi.advanceTimersByTimeAsync(300)
    await flushPromises()

    expect(api).toHaveBeenCalledTimes(1)
    expect(api).toHaveBeenCalledWith('/search', { query: { q: 'HF-0000', scope: 'top', page: 1, perPage: 20 } })
  })

  it('mostra solicitações com onde o termo foi achado, fluxos e o total', async () => {
    vi.mocked(api).mockResolvedValue(response() as never)
    w = render()
    await type(w, 'HF-0000')

    const rows = w.findAll('.o4-sr')
    expect(rows[0]!.find('.o4-sr-id').text()).toBe('HF-000001/26')
    expect(rows[0]!.find('small').text()).toBe('Protocolo · aberta por Fábio — Fiscal')
    expect(rows[1]!.find('small').text()).toBe('Código do item: PAR-7781 · aberta por Fernanda — Fornecedor (demo)')
    expect(rows[2]!.text()).toContain('Homologação de fornecedor · 4 solicitações em andamento')
    expect(w.find('.o4-sfoot').text()).toContain('2 resultados')
    expect(w.find('.o4-sfoot').text()).toContain('Ver todos os resultados')
  })

  it('acima de 100 mostra "mais de 100"', async () => {
    vi.mocked(api).mockResolvedValue(response({ meta: { page: 1, total: 100, totalCapped: true, lastPage: 5 } }) as never)
    w = render()
    await type(w, 'Fábio')
    expect(w.find('.o4-sfoot').text()).toContain('mais de 100 resultados')
  })

  it('nada encontrado explica a regra de visibilidade', async () => {
    vi.mocked(api).mockResolvedValue(response({ query: 'zzz-9999', data: [], flows: [], meta: { page: 1, total: 0, totalCapped: false, lastPage: 1 } }) as never)
    w = render()
    await type(w, 'zzz-9999')
    expect(w.find('.o4-sempty').text()).toContain('Nada encontrado para “zzz-9999”.')
    expect(w.find('.o4-sempty').text()).toContain('A busca mostra só as solicitações que você pode ver.')
  })

  it('o 422 do servidor aparece na lista', async () => {
    vi.mocked(api).mockRejectedValue(new ApiError({ title: 'Erro', status: 422, errors: { q: ['Digite pelo menos 3 caracteres para buscar.'] } } as never))
    w = render()
    await type(w, '   abc')
    expect(w.find('.o4-sdrop').text()).toBe('Digite pelo menos 3 caracteres para buscar.')
  })

  it('setas percorrem as opções com o foco no campo, Enter abre e Esc fecha', async () => {
    vi.mocked(api).mockResolvedValue(response() as never)
    w = render()
    await type(w, 'HF-0000')
    const input = w.find('input')
    input.element.focus()

    await key(w, 'ArrowDown')
    expect(input.attributes('aria-activedescendant')).toBe('gs-r-i1')
    await key(w, 'ArrowUp')
    expect(input.attributes('aria-activedescendant')).toBe('gs-f-hf')
    await key(w, 'ArrowDown')
    await key(w, 'ArrowDown')
    expect(w.findAll('.o4-sr')[1]!.classes()).toContain('sel')
    expect(document.activeElement).toBe(input.element)

    await key(w, 'Enter')
    expect(push).toHaveBeenCalledWith({ name: 'instance', params: { id: 'i2' } })
    expect(w.find('.o4-sdrop').exists()).toBe(false)
    expect(document.activeElement).toBe(input.element)
  })

  it('Esc fecha a lista e mantém o texto; Enter sem opção abre a página com todos', async () => {
    vi.mocked(api).mockResolvedValue(response() as never)
    w = render()
    await type(w, 'HF-0000')
    await key(w, 'Escape')
    expect(w.find('.o4-sdrop').exists()).toBe(false)
    expect((w.find('input').element as HTMLInputElement).value).toBe('HF-0000')

    await key(w, 'Enter')
    expect(push).toHaveBeenCalledWith({ name: 'search', query: { q: 'HF-0000' } })
  })

  it('clique fora fecha a lista', async () => {
    vi.mocked(api).mockResolvedValue(response() as never)
    w = render()
    await type(w, 'HF-0000')
    document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    await flushPromises()
    expect(w.find('.o4-sdrop').exists()).toBe(false)
  })
})
