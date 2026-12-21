import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flowDocApi } from '@/api/flowDoc'
import { fmtTime } from '@/composables/format'
import DocHistoryTab from './DocHistoryTab.vue'
import type { DocHistoryDetail, DocHistoryItem, DocHistoryPage, DocRestorePreview } from './types'

vi.mock('@/api/flowDoc', () => ({
  flowDocApi: { history: vi.fn(), historyDetail: vi.fn(), historyUndo: vi.fn(), historyRestorePreview: vi.fn(), historyRestore: vi.fn() },
}))
vi.mock('@/stores/session', () => ({ useSession: () => ({ me: { id: 'u1', name: 'Diego Designer' }, can: () => true }) }))

const DialogStub = {
  props: ['visible', 'header'],
  template: '<div v-if="visible" class="dlg-stub"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>',
}

const U1 = { id: 'u1', name: 'Diego Designer', photo: null }
const U2 = { id: 'u2', name: 'Marina Souza', photo: null }

/** Evento no formato que o servidor devolve (mesmo do editor executável). */
const ev = (over: Partial<DocHistoryItem>): DocHistoryItem => ({
  id: 'e1', seq: 1, at: '2026-12-18T14:51:00-03:00', user: U1, area: 'doc', kind: 'doc_profile_saved', summary: 'Alterou a documentação do fluxo.',
  targetKey: null, targetLabel: null, undone: false, undoneBy: null, reverts: null, restoredTo: null, canUndo: true, cannotUndoReason: null, origin: 'user', agent: null, ...over,
})

const undoEvent = ev({
  id: 'e5', seq: 5, at: '2026-12-18T14:55:00-03:00', area: 'history', kind: 'undo', summary: 'Desfez a alteração: alterou a documentação do fluxo.',
  reverts: { id: 'e4', at: '2026-12-18T14:40:00-03:00' }, canUndo: false, cannotUndoReason: 'Esta entrada é só um registro; não há o que desfazer.',
})
const undone = ev({
  id: 'e4', seq: 4, at: '2026-12-18T14:40:00-03:00', undone: true, canUndo: false, cannotUndoReason: 'Esta alteração já foi desfeita.',
  undoneBy: { eventId: 'e5', at: '2026-12-18T14:55:00-03:00', user: U1 },
})
const diagram = ev({ id: 'e3', seq: 3, at: '2026-12-18T14:30:00-03:00', area: 'diagram', kind: 'doc_diagram_saved', user: U2, summary: 'Alterou o diagrama: adicionou 2 elementos, criou 1 ligação.' })
const edit = ev({ id: 'e1', seq: 1, at: '2026-12-18T14:00:00-03:00', area: 'edit', kind: 'edit_acquired', summary: 'Assumiu a edição do rascunho.', canUndo: false, cannotUndoReason: 'Esta entrada é só um registro; não há o que desfazer.' })

const page = (items: DocHistoryItem[]): DocHistoryPage => ({ items, nextCursor: null, total: items.length, changeCount: items.length - 1, draftCreatedAt: '2026-12-18T14:00:00-03:00' })
const detail = (event: DocHistoryItem, over: Partial<DocHistoryDetail> = {}): DocHistoryDetail => ({
  event, context: { stageName: null, formTitle: null }, laterChanges: [],
  changes: [{ label: 'Objetivo do processo', before: null, after: 'Padronizar as compras' }], ...over,
})

async function mountTab(editable = true) {
  const w = mount(DocHistoryTab, { props: { flowKey: 'compra_doc', editable }, global: { stubs: { Dialog: DialogStub } } })
  await flushPromises()
  return w
}

beforeEach(() => {
  vi.clearAllMocks()
  vi.mocked(flowDocApi.history).mockResolvedValue(page([undoEvent, undone, diagram, edit]))
  vi.mocked(flowDocApi.historyDetail).mockImplementation(async (_k, id) => detail([undoEvent, undone, diagram, edit].find((e) => e.id === id)!))
})

describe('Histórico da documentação no formato do servidor (N37 FE2)', () => {
  it('lista por dia: a hora do desfazer entra no resumo e a entrada desfeita mostra quem desfez', async () => {
    const w = await mountTab()
    const text = w.text()
    // o servidor manda "Desfez a alteração: ..." sem horário; a tela compõe a partir de reverts.at
    expect(text).toContain(`Desfez a alteração de ${fmtTime('2026-12-18T14:40:00-03:00')}: alterou a documentação do fluxo.`)
    expect(w.findAll('.h-row')).toHaveLength(4)
    const undoneRow = w.findAll('.h-row').find((r) => r.classes('undone'))!
    expect(undoneRow.text()).toContain('Desfeita por Diego Designer')
    // áreas do histórico: o desfazer vem como "Histórico" e o registro de edição como "Edição"
    expect(w.findAll('.h-row')[0].text()).toContain('Histórico')
    expect(w.findAll('.h-row')[3].text()).toContain('Edição')
    expect(w.text()).toContain('Desfez uma alteração')
  })

  it('o detalhe mostra antes e depois (vazio vira traço) e a nota só aponta Revisões quando o Back-end 2 existe', async () => {
    const w = await mountTab()
    expect(flowDocApi.historyDetail).toHaveBeenCalledWith('compra_doc', 'e5') // a mais recente abre sozinha
    await w.findAll('.h-main')[2].trigger('click')
    await flushPromises()
    const body = w.find('.hd-body')
    expect(body.text()).toContain('Objetivo do processo')
    expect(body.text()).toContain('Padronizar as compras')
    expect(body.find('.bef p').text()).toBe('—')
    // o Back-end 2 existe: o aviso leva à aba Revisões, onde ficam as versões fechadas e aprovadas
    expect(w.text()).toContain('veja a aba')
    expect(w.text()).toContain('Revisões')
  })

  it('alterações posteriores nos mesmos campos e o motivo de não poder desfazer aparecem no detalhe', async () => {
    vi.mocked(flowDocApi.historyDetail).mockResolvedValue(detail({ ...diagram, canUndo: false, cannotUndoReason: 'O que ela mudou foi alterado depois, por Diego Designer. Desfaça primeiro essa alteração.' }, {
      laterChanges: [{ id: 'e9', at: '2026-12-18T14:50:00-03:00', user: U1, summary: 'Alterou o diagrama: adicionou 1 elemento.' }],
    }))
    const w = await mountTab()
    const body = w.find('.hd-body')
    expect(body.text()).toContain('Alterações posteriores nos mesmos campos: 1')
    expect(body.text()).toContain('Diego Designer · Alterou o diagrama: adicionou 1 elemento.')
    expect(body.text()).toContain('Desfaça primeiro essa alteração.')
    const undoBtn = body.findAll('button').find((b) => b.text().includes('Desfazer só esta'))!
    expect(undoBtn.attributes('disabled')).toBeDefined()
  })

  it('Desfazer: confirma, chama a API, avisa o pai para recarregar o rascunho e atualiza a lista', async () => {
    vi.mocked(flowDocApi.historyUndo).mockResolvedValue({ event: undoEvent })
    const w = await mountTab()
    await w.findAll('.h-undo')[0].trigger('click') // só o diagrama (e3) e o desfeito... o primeiro com botão é o e3
    const dialog = w.find('.dlg-stub')
    expect(dialog.text()).toContain('Desfazer esta alteração?')
    await dialog.findAll('button').find((b) => b.text().includes('Desfazer') && !b.text().includes('Cancelar'))!.trigger('click')
    await flushPromises()
    expect(flowDocApi.historyUndo).toHaveBeenCalledWith('compra_doc', 'e3')
    expect(w.emitted('restored')).toHaveLength(1)
    expect(flowDocApi.history).toHaveBeenCalledTimes(2) // recarregou a lista
    expect(w.text()).toContain('Alteração desfeita no rascunho.')
  })

  it('Voltar a este ponto: prévia no formato do servidor, com aviso de alterações de outras pessoas', async () => {
    const preview: DocRestorePreview = {
      events: [
        { id: 'e5', at: '2026-12-18T14:55:00-03:00', user: U1, summary: 'Alterou a documentação do elemento Conferir pedido.' },
        { id: 'e4', at: '2026-12-18T14:40:00-03:00', user: U2, summary: 'Alterou o diagrama: criou 1 ligação.' },
      ],
      total: 2, othersCount: 1, others: [{ id: 'u2', name: 'Marina Souza', count: 1 }],
    }
    vi.mocked(flowDocApi.historyRestorePreview).mockResolvedValue(preview)
    vi.mocked(flowDocApi.historyRestore).mockResolvedValue({ event: undoEvent })
    const w = await mountTab()
    await w.findAll('.h-main')[2].trigger('click')
    await flushPromises()
    await w.findAll('.hd-actions button').find((b) => b.text().includes('Voltar a este ponto'))!.trigger('click')
    await flushPromises()
    expect(flowDocApi.historyRestorePreview).toHaveBeenCalledWith('compra_doc', 'e3')
    const dialog = w.find('.dlg-stub')
    expect(dialog.text()).toContain('vai desfazer 2 alterações posteriores')
    expect(dialog.text()).toContain('1 delas é de outra pessoa: Marina Souza (1)')
    expect(dialog.text()).toContain('Alterou a documentação do elemento Conferir pedido.')
    await dialog.findAll('button').find((b) => b.text().includes('Voltar a este ponto'))!.trigger('click')
    await flushPromises()
    expect(flowDocApi.historyRestore).toHaveBeenCalledWith('compra_doc', 'e3')
    expect(w.emitted('restored')).toHaveLength(1)
  })

  it('Voltar a este ponto sem nenhuma alteração posterior: o botão do diálogo fica desabilitado e nada é enviado', async () => {
    // o rascunho já está neste ponto: confirmar não faria nada, então o botão não pode estar ativo
    vi.mocked(flowDocApi.historyRestorePreview).mockResolvedValue({ events: [], total: 0, othersCount: 0, others: [] })
    const w = await mountTab()
    await w.findAll('.h-main')[2].trigger('click')
    await flushPromises()
    await w.findAll('.hd-actions button').find((b) => b.text().includes('Voltar a este ponto'))!.trigger('click')
    await flushPromises()

    const dialog = w.find('.dlg-stub')
    expect(dialog.text()).toContain('Nenhuma alteração posterior: o rascunho já está neste ponto.')
    const confirm = dialog.findAll('button').find((b) => b.text().includes('Voltar a este ponto'))!
    expect(confirm.attributes('disabled')).toBeDefined()
    await confirm.trigger('click')
    expect(flowDocApi.historyRestore).not.toHaveBeenCalled()
  })

  it('sem edição (leitor, auditor ou outra aba): nenhum botão de Desfazer na lista e as ações do detalhe ficam desabilitadas', async () => {
    const w = await mountTab(false)
    expect(w.findAll('.h-undo')).toHaveLength(0)
    const actions = w.findAll('.hd-actions button')
    expect(actions.length).toBeGreaterThan(0)
    expect(actions.every((b) => b.attributes('disabled') !== undefined)).toBe(true)
    expect(w.text()).toContain('Somente leitura')
  })

  it('entrada de edição é só registro: sem ações no detalhe', async () => {
    const w = await mountTab()
    await w.findAll('.h-main')[3].trigger('click')
    await flushPromises()
    expect(w.find('.hd-actions').exists()).toBe(false)
    expect(w.find('.hd-body').text()).toContain('Esta entrada é só um registro')
  })
})
