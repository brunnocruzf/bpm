import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import AdminDecisionTableDetailView from './AdminDecisionTableDetailView.vue'

const error = vi.fn()
vi.mock('@/composables/notify', () => ({ useNotify: () => ({ error, success: vi.fn(), info: vi.fn(), warn: vi.fn() }) }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const saved = {
  id: 't1', name: 'Quem aprova', description: null, publishedVersion: 1, draftVersion: 2, hasDraft: true, usedInFlowsCount: 0, updatedAt: '2026-11-13T10:00:00Z',
  inputs: [{ key: 'valor', label: 'Valor', type: 'currency' }],
  output: { key: 'nivel', label: 'Nível', type: 'string' },
  rows: [{ id: '1', conditions: { valor: '> 100' }, result: 'Gerência' }],
  defaultRow: { result: 'Gestor' },
  usedIn: [], versions: [1, 2],
}

async function render(id: string) {
  const w = mount(AdminDecisionTableDetailView, {
    props: { id },
    global: { stubs: { RouterLink: RouterLinkStub } },
  })
  await flushPromises()
  return w
}

const buttonByText = (w: Awaited<ReturnType<typeof render>>, text: string) => w.findAll('button').filter((b) => b.text().includes(text))

describe('N13: tabela de decisão — tela de detalhe', () => {
  beforeEach(() => { vi.clearAllMocks() })

  it('tabela nova nasce vazia: sem entradas, sem linhas e só a linha padrão ~ em branco', async () => {
    const w = await render('new')
    expect(api).not.toHaveBeenCalled()
    expect(w.findAll('tbody tr').length).toBe(1)
    expect(w.find('tr.def').exists()).toBe(true)
    const inputs = w.findAll('input').map((i) => (i.element as HTMLInputElement).value)
    expect(inputs.every((v) => v === '')).toBe(true)
    expect(w.text()).not.toContain('Diretoria')
    expect(w.text()).toContain('Nenhuma entrada ainda')
  })

  it('em tabela nova o Testar fica desabilitado com a dica "Salve o rascunho para testar" e não chama a API', async () => {
    const w = await render('new')
    const testar = buttonByText(w, 'Testar')
    expect(testar.length).toBeGreaterThan(0)
    for (const b of testar) expect(b.attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('Salve o rascunho para testar.')
    await testar[0].trigger('click')
    expect(api).not.toHaveBeenCalled()
  })

  it('Testar numa tabela salva chama POST /test com as entradas digitadas e mostra o que a API devolveu', async () => {
    vi.mocked(api).mockResolvedValueOnce(saved as never)
    const w = await render('t1')
    await w.find('#dt-test-0').setValue('1.500,50')
    vi.mocked(api).mockResolvedValueOnce({ matchedRow: 1, result: 'Gerência', message: 'A linha 1 casou: Valor > 100.' } as never)
    await buttonByText(w, 'Testar')[1].trigger('click')
    await flushPromises()
    expect(api).toHaveBeenLastCalledWith('/admin/decision-tables/t1/test', { method: 'POST', body: { inputs: { valor: 1500.5 }, useDraft: true } })
    expect(w.text()).toContain('A linha 1 casou: Valor > 100.')
  })

  it('se o publish-diff falhar, mostra o erro e não abre o diálogo de publicação', async () => {
    vi.mocked(api).mockResolvedValueOnce(saved as never)
    const w = await render('t1')
    vi.mocked(api).mockRejectedValueOnce(new Error('indisponível'))
    await buttonByText(w, 'Publicar')[0].trigger('click')
    await flushPromises()
    expect(error).toHaveBeenCalled()
    expect(w.find('[role="dialog"]').exists()).toBe(false)
    expect(w.text()).not.toContain('passou na conferência')
  })

  it('com edição pendente, grava o rascunho antes de pedir o diff', async () => {
    vi.mocked(api).mockResolvedValueOnce(saved as never)
    const w = await render('t1')
    await w.find('#dt-name').setValue('Quem aprova v2')
    vi.mocked(api)
      .mockResolvedValueOnce({} as never) // PUT draft
      .mockResolvedValueOnce({ ...saved, name: 'Quem aprova v2' } as never) // reload
      .mockResolvedValueOnce({ fromVersion: 1, toVersion: 2, changes: [], usedInFlowsCount: 0, usedInFlowsNotice: 'Nenhum fluxo usa esta tabela.', isValid: true, validationMessage: 'Tudo certo.' } as never)
    await buttonByText(w, 'Publicar')[0].trigger('click')
    await flushPromises()
    const calls = vi.mocked(api).mock.calls.map((c) => c[0])
    expect(calls.slice(-3)).toEqual(['/admin/decision-tables/t1/draft', '/admin/decision-tables/t1', '/admin/decision-tables/t1/publish-diff'])
    expect(w.text()).toContain('Nenhum fluxo usa esta tabela.')
  })
})
