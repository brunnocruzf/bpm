import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api, apiBlob, saveBlob } from '@/api/http'
import PublishDialog from './PublishDialog.vue'

vi.mock('@/composables/notify', () => ({ useNotify: () => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn(), apiBlob: vi.fn(), saveBlob: vi.fn() }))

const Dialog = { props: ['visible', 'header'], template: '<div v-if="visible"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>' }
const diff = (over = {}) => ({
  version: 2, against: 1, summary: { added: 3, removed: 1, changed: 5, incompatible: 2 },
  sections: [
    { key: 'stages', items: [
      { kind: 'added', title: '13 — Conferir devolução', detail: 'Tarefa humana · GEF · prazo de 2 dias úteis', incompatible: false },
      { kind: 'removed', title: '12 — Registrar em planilha', detail: 'Tarefa humana · Qualidade', incompatible: true },
    ] },
    { key: 'forms', items: [{ kind: 'field_removed', title: 'Análise · Observação do CQ', detail: '', incompatible: false }] },
    { key: 'notifications', items: [] },
  ], ...over,
})

function render(props: Record<string, unknown> = {}) {
  return mount(PublishDialog, { props: { visible: true, base: '/definitions/irr/versions/2', flowName: 'Item Reprovado', version: 2, running: 0, ...props }, global: { stubs: { Dialog } } })
}

describe('publicar: aba Mudanças (M03)', () => {
  beforeEach(() => vi.clearAllMocks())

  it('mostra o resumo, os itens por seção e o selo Incompatível', async () => {
    vi.mocked(api).mockResolvedValue(diff() as never)
    const w = render()
    await flushPromises()
    expect(vi.mocked(api)).toHaveBeenCalledWith('/definitions/irr/versions/2/diff')
    expect(w.text()).toContain('Comparação do rascunho v2 com a versão publicada v1')
    expect(w.text()).toContain('3 adicionadas')
    expect(w.text()).toContain('1 removida')
    expect(w.text()).toContain('5 alteradas')
    expect(w.text()).toContain('2 incompatíveis com solicitações em andamento')
    expect(w.text()).toContain('Etapas 2 mudanças')
    expect(w.text()).toContain('Incompatível')
    expect(w.text()).toContain('Campo removido')
    expect(w.text()).toContain('Respostas já registradas continuam guardadas nas solicitações existentes.')
    expect(w.text()).not.toContain('Notificações')
  })

  it('primeira versão: "Sem versão anterior" e sem botão de PDF', async () => {
    vi.mocked(api).mockResolvedValue(diff({ against: null, summary: { added: 0, removed: 0, changed: 0, incompatible: 0 }, sections: [] }) as never)
    const w = render()
    await flushPromises()
    expect(w.text()).toContain('Sem versão anterior')
    expect(w.text()).toContain('Tudo o que está no rascunho será publicado.')
    expect(w.text()).not.toContain('Baixar em PDF')
  })

  it('baixa o PDF da mesma comparação', async () => {
    vi.mocked(api).mockResolvedValue(diff() as never)
    vi.mocked(apiBlob).mockResolvedValue({ blob: new Blob(['x']), fileName: 'mudancas-irr-v2.pdf' })
    const w = render()
    await flushPromises()
    await w.findAll('button').find((b) => b.text().includes('Baixar em PDF'))!.trigger('click')
    await flushPromises()
    expect(apiBlob).toHaveBeenCalledWith('/definitions/irr/versions/2/diff.pdf', { against: 1 })
    expect(saveBlob).toHaveBeenCalledWith(expect.any(Blob), 'mudancas-irr-v2.pdf')
  })

  it('o botão Publicar confirma mesmo se a comparação falhar', async () => {
    vi.mocked(api).mockRejectedValue(new Error('sem acesso'))
    const w = render({ running: 2 })
    await flushPromises()
    const publish = w.findAll('button').find((b) => b.text().includes('Publicar e encerrar testes'))!
    await publish.trigger('click')
    expect(w.emitted('confirm')).toHaveLength(1)
  })

  it('a aba Resumo avisa dos testes que a publicação encerra', async () => {
    vi.mocked(api).mockResolvedValue(diff() as never)
    const w = render({ running: 2 })
    await flushPromises()
    await w.findAll('[role="tab"]')[0].trigger('click')
    expect(w.text()).toContain('Publicar encerra 2 testes em andamento.')
  })
})
