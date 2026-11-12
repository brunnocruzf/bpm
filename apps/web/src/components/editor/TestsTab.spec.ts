import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import type { DraftTestSummary } from '@/api/types'
import TestsTab from './TestsTab.vue'

vi.mock('@/composables/notify', () => ({ useNotify: () => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const BASE = '/definitions/x/versions/2'
const t = (over: Partial<DraftTestSummary> = {}): DraftTestSummary => ({
  id: 't1', number: 'IRR-T0003', displayNumber: 'T-0003', status: 'running', createdBy: { id: 'u1', name: 'Diego Designer' }, createdAt: '2026-11-12T15:00:00Z', startedAt: null, endedAt: null,
  draftVersion: 2, draftHash: 'abc', draftChangedSince: false, reusedDeployment: false, expiresAt: '2026-11-26T15:00:00Z', ...over,
})
const dialogStub = { props: ['visible', 'header'], template: '<div v-if="visible" class="dlg"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>' }

async function render(list: DraftTestSummary[]) {
  vi.mocked(api).mockResolvedValue({ data: list } as never)
  const w = mount(TestsTab, { props: { base: BASE }, global: { stubs: { Dialog: dialogStub }, directives: { tooltip: {} } } })
  await flushPromises()
  return w
}
beforeEach(() => vi.clearAllMocks())

describe('aba Testes', () => {
  it('lista os testes com número, estado, quem, rascunho e o selo "O rascunho mudou depois deste teste"', async () => {
    const w = await render([t(), t({ id: 't2', displayNumber: 'T-0002', status: 'stopped', draftChangedSince: true })])
    expect(vi.mocked(api)).toHaveBeenCalledWith(`${BASE}/tests`)
    const rows = w.findAll('tbody tr')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('T-0003')
    expect(rows[0].text()).toContain('Em andamento')
    expect(rows[0].text()).toContain('Diego Designer')
    expect(rows[1].text()).toContain('Encerrado')
    expect(rows[1].text()).toContain('O rascunho mudou depois deste teste')
    expect(w.emitted('count')?.[0]).toEqual([2])
    expect(w.text()).toContain('1 em andamento')
  })

  it('Abrir leva ao teste; Encerrar só existe em teste em andamento e chama stop', async () => {
    const w = await render([t(), t({ id: 't2', status: 'completed' })])
    const rows = w.findAll('tbody tr')
    await rows[0].findAll('button').find((b) => b.text().includes('Abrir'))!.trigger('click')
    expect(w.emitted('open')?.[0]).toEqual(['t1'])
    expect(rows[1].findAll('button').some((b) => b.text().includes('Encerrar'))).toBe(false)
    vi.mocked(api).mockClear()
    vi.mocked(api).mockResolvedValue({ data: [] } as never)
    await rows[0].findAll('button').find((b) => b.text().includes('Encerrar'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/draft-tests/t1/stop', { method: 'POST' })
  })

  it('Excluir e Limpar todos pedem confirmação antes de chamar a API', async () => {
    const w = await render([t()])
    vi.mocked(api).mockClear()
    vi.mocked(api).mockResolvedValue({ data: [] } as never)
    await w.find('button[aria-label^="Excluir o teste"]').trigger('click')
    expect(api).not.toHaveBeenCalled()
    expect(w.find('.dlg').text()).toContain('Excluir este teste?')
    await w.findAll('.dlg button').find((b) => b.text().includes('Excluir'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/draft-tests/t1', { method: 'DELETE' })

    const w2 = await render([t()])
    vi.mocked(api).mockClear()
    vi.mocked(api).mockResolvedValue({ data: [] } as never)
    await w2.findAll('button').find((b) => b.text().includes('Limpar todos'))!.trigger('click')
    expect(w2.find('.dlg').text()).toContain('Limpar todos os testes?')
    await w2.findAll('.dlg button').find((b) => b.text().includes('Limpar todos'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith(`${BASE}/tests`, { method: 'DELETE' })
  })

  it('vazio: explica e oferece Testar rascunho', async () => {
    const w = await render([])
    expect(w.text()).toContain('Nenhum teste ainda')
    await w.findAll('button').find((b) => b.text().includes('Testar rascunho'))!.trigger('click')
    expect(w.emitted('run')).toHaveLength(1)
  })
})
