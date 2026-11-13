import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { api } from '@/api/http'
import type { SearchResponse } from '@/api/types'
import SearchView from './SearchView.vue'

const route = vi.hoisted(() => ({ query: {} as Record<string, string> }))
const push = vi.hoisted(() => vi.fn())
vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => ({ push }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const response = (over: Partial<SearchResponse> = {}): SearchResponse => ({
  query: 'HF-0000',
  data: [{
    id: 'i1', number: 'HF-000001/26', flowKey: 'hf', flowName: 'Homologação de fornecedor', requesterName: 'Fábio — Fiscal', status: 'running',
    startedAt: '2026-11-10T10:00:00Z', currentStages: ['Avaliar documentação'], match: { kind: 'field', label: 'Código do item', value: 'PAR-7781' },
  }],
  meta: { page: 1, total: 1, totalCapped: false, lastPage: 1 }, flows: [], ...over,
})

async function render(query: Record<string, string>) {
  Object.assign(route, reactive({ query }))
  const w = mount(SearchView, { global: { stubs: { RouterLink: RouterLinkStub, StatusPill: { props: ['status'], template: '<span>{{ status }}</span>' }, Paginator: { props: ['totalRecords', 'first'], template: '<nav class="pg" :data-total="totalRecords" :data-first="first" />' } } } })
  await flushPromises()
  return w
}

describe('página "Ver todos" da busca (M11)', () => {
  beforeEach(() => vi.clearAllMocks())

  it('busca no escopo completo e mostra a tabela com "Encontrado em"', async () => {
    vi.mocked(api).mockResolvedValue(response() as never)
    const w = await render({ q: 'HF-0000' })

    expect(api).toHaveBeenCalledWith('/search', { query: { q: 'HF-0000', scope: 'all', page: 1, perPage: 20 } })
    expect(w.find('h1').text()).toBe('Resultados para “HF-0000”')
    expect(w.find('.tm-subtitle').text()).toContain('1 solicitação que você pode ver.')
    expect(w.findAll('th').map((t) => t.text())).toEqual(['Solicitação', 'Fluxo', 'Solicitante', 'Etapa atual', 'Status', 'Encontrado em'])
    expect(w.find('tbody tr').text()).toContain('Avaliar documentação')
    expect(w.find('.o4-why').text()).toBe('Código do item: PAR-7781')
    expect(w.find('.pg').exists()).toBe(false)
  })

  it('pagina pela URL com a contagem exata', async () => {
    vi.mocked(api).mockResolvedValue(response({ meta: { page: 2, total: 137, totalCapped: false, lastPage: 7 } }) as never)
    const w = await render({ q: 'Fábio', page: '2' })

    expect(api).toHaveBeenCalledWith('/search', { query: { q: 'Fábio', scope: 'all', page: 2, perPage: 20 } })
    expect(w.find('.tm-subtitle').text()).toContain('137 solicitações')
    expect(w.find('.pg').attributes('data-first')).toBe('20')
  })

  it('termo curto não chama a API', async () => {
    const w = await render({ q: 'HF' })
    expect(api).not.toHaveBeenCalled()
    expect(w.text()).toContain('Digite pelo menos 3 caracteres para buscar.')
  })
})
