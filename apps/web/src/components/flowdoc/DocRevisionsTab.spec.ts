import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DocRevisionsTab from './DocRevisionsTab.vue'
import DocCompareView from './DocCompareView.vue'
import { flowDocApi } from '@/api/flowDoc'
import type { DocItem, DocProfile, DocRevision } from './types'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn(), warn: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ me: { id: 'u1', name: 'Carlos Lima' } }) }))
vi.mock('@/api/flowDoc', () => ({
  flowDocApi: { revisions: vi.fn(), approveRevision: vi.fn(), returnRevision: vi.fn(), withdrawRevision: vi.fn(), draftFromRevision: vi.fn(), compare: vi.fn() },
}))

const DialogStub = {
  props: ['visible', 'header'],
  template: '<div v-if="visible" class="dlg-stub"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>',
}
const stubs = { Dialog: DialogStub, UserAvatar: true, DocCompareView: true, ReturnRevisionDialog: true }

const U1 = { id: 'u1', name: 'Carlos Lima' }
const U2 = { id: 'u2', name: 'Helena Rocha' }

const rev = (number: number, status: DocRevision['status'], over: Partial<DocRevision> = {}): DocRevision => ({
  number, status, title: `Revisão ${number}`, author: U1, reviewer: { type: 'user', ...U2 }, requestedAt: '2026-10-01T10:00:00Z',
  area: 'Compras', hash: `h${number}`, decision: null, supersededBy: null, ...over,
})

const makeItem = (over: Partial<DocItem['permissions']> = {}, item: Partial<DocItem> = {}): DocItem => ({
  key: 'compra_doc', name: 'Compra de materiais', summary: null, area: 'Compras', icon: null, code: null, mapping: 'as-is', owner: U1, tags: [],
  states: ['current', 'drafting'], current: { number: 2, title: 'Alçadas', approvedAt: '2026-10-01T10:00:00Z', approvedBy: U2 },
  pending: null, returned: null, draftChanged: true, editing: null, pinned: false, archivedAt: null, updatedAt: '2026-10-02T10:00:00Z',
  permissions: { canSeeDraft: true, canEdit: true, canRequestReview: true, canReview: false, canApprove: false, canManageAccess: true, canArchive: true, canDelete: false, ...over },
  ...item,
})

const profile = { objective: 'Padronizar compras.', scope: 'Da requisição ao recebimento.' } as DocProfile

const mountTab = async (props: Record<string, unknown> = {}, item = makeItem()) => {
  const w = mount(DocRevisionsTab, { props: { item, profile, validation: null, ...props }, global: { stubs } })
  await flushPromises()
  return w
}

const button = (w: Awaited<ReturnType<typeof mountTab>>, text: string) => w.findAll('button').find((b) => b.text().includes(text))!

beforeEach(() => {
  vi.clearAllMocks()
  vi.mocked(flowDocApi.revisions).mockResolvedValue({ data: [rev(3, 'withdrawn'), rev(2, 'current', { decision: { by: U2, at: '2026-10-01T11:00:00Z', comment: null } }), rev(1, 'superseded', { supersededBy: 2 })] })
})

describe('aba Revisões ligada ao Back-end 2 (N37 FE2/FE3)', () => {
  it('não duplica o botão Fechar revisão e pedir aprovação (fica apenas no cabeçalho), mantendo a nota informativa', async () => {
    const w = await mountTab()
    expect(w.findAll('button').some((b) => b.text().includes('Fechar revisão e pedir aprovação'))).toBe(false)
    expect(w.find('.tm-note').text()).toContain('Nenhum pedido de aprovação em andamento.')
    expect(w.find('.tm-note').text()).toContain('Quando o rascunho estiver pronto, use Fechar revisão e pedir aprovação.')

    const reason = 'Marina Souza está editando este rascunho. Aguarde a edição ser liberada.'
    const w2 = await mountTab({ closeBlock: reason })
    expect(w2.find('.tm-note').text()).toContain(reason)
  })

  it('revisões anteriores usam linha do tempo vertical (.tm-timeline dx-tl) com ponto vermelho em devolvidas', async () => {
    vi.mocked(flowDocApi.revisions).mockResolvedValue({
      data: [
        rev(3, 'returned', { decision: { by: U2, at: '2026-10-02T10:00:00Z', comment: 'Ajustar a alçada.' } }),
        rev(2, 'current'),
        rev(1, 'superseded', { supersededBy: 2 }),
      ],
    })
    const w = await mountTab()
    expect(w.find('ol.tm-timeline.dx-tl').exists()).toBe(true)
    const items = w.findAll('li.tm-tl-item')
    expect(items).toHaveLength(2)
    expect(items[0].find('.tm-tl-dot').classes()).toContain('red')
    expect(items[1].find('.tm-tl-dot').classes()).toContain('muted')
  })

  it('criar rascunho a partir de uma revisão sem a edição exclusiva: desabilitado, com o motivo na tela, sem chamar o servidor', async () => {
    const reason = 'Clique em Editar rascunho antes de criar um rascunho a partir de uma revisão.'
    const w = await mountTab({ draftBlock: reason })
    const draftBtns = w.findAll('button').filter((b) => b.text().includes('Criar rascunho a partir desta'))
    expect(draftBtns.length).toBeGreaterThan(0)
    expect(draftBtns.every((b) => b.attributes('disabled') !== undefined)).toBe(true)
    expect(w.text()).toContain(reason)
    await draftBtns[0].trigger('click')
    expect(flowDocApi.draftFromRevision).not.toHaveBeenCalled()
  })

  it('com a edição na mão, criar rascunho chama o servidor e avisa a tela; a retirada não oferece rascunho', async () => {
    vi.mocked(flowDocApi.draftFromRevision).mockResolvedValue({} as never)
    const w = await mountTab({ draftBlock: null })
    // rev. 3 está retirada: sem botão; rev. 1 (substituída) tem
    const draftBtns = w.findAll('button').filter((b) => b.text().includes('Criar rascunho a partir desta'))
    expect(draftBtns).toHaveLength(1)
    await draftBtns[0].trigger('click')
    await flushPromises()
    expect(flowDocApi.draftFromRevision).toHaveBeenCalledWith('compra_doc', 1)
    expect(w.emitted('draftCreated')).toHaveLength(1)
  })

  it('Exportar no cartão da vigente pede a revisão vigente, qualquer que seja a visão aberta', async () => {
    const w = await mountTab()
    await button(w, 'Exportar').trigger('click')
    expect(w.emitted('exportRevision')).toEqual([['current']])
  })

  it('revisão retirada diz quem retirou, em vez de "Autor → Autor"; devolvida e substituída seguem com a seta', async () => {
    const ADMIN = { id: 'u9', name: 'Ana Administradora' }
    vi.mocked(flowDocApi.revisions).mockResolvedValue({
      data: [
        rev(5, 'withdrawn', { decision: { by: ADMIN, at: '2026-10-04T10:00:00Z', comment: null } }), // retirada por outra pessoa
        rev(4, 'withdrawn', { decision: { by: U1, at: '2026-10-03T10:00:00Z', comment: null } }), // retirada pelo próprio autor
        rev(3, 'returned', { decision: { by: U2, at: '2026-10-02T10:00:00Z', comment: 'Ajustar a alçada.' } }),
        rev(2, 'current'),
      ],
    })
    const w = await mountTab()
    // os trechos são spans lado a lado (o espaço visual vem do gap): compara sem espaços
    const meta = w.findAll('.dx-trow-meta').map((m) => m.text().replace(/\s+/g, ''))
    expect(meta[0].startsWith('CarlosLima·retiradaporAnaAdministradora·')).toBe(true)
    expect(meta[1].startsWith('RetiradaporCarlosLima·')).toBe(true)
    expect(meta.some((t) => t.includes('CarlosLima→CarlosLima'))).toBe(false)
    expect(meta[2].startsWith('CarlosLima→HelenaRocha·')).toBe(true)
  })

  it('um pedido novo enquanto a comparação está aberta leva de volta ao resumo, onde o cartão novo aparece', async () => {
    const w = await mountTab()
    await button(w, 'Comparar com o rascunho').trigger('click')
    await flushPromises()
    expect(w.findComponent(DocCompareView).exists()).toBe(true)

    // o pai troca o item (fechar revisão devolve o item com o pedido pendente)
    vi.mocked(flowDocApi.revisions).mockResolvedValue({ data: [rev(4, 'pending'), rev(2, 'current')] })
    await w.setProps({ item: makeItem({}, { pending: { number: 4, title: 'Revisão 4', requestedAt: '2026-10-03T10:00:00Z', author: U1, reviewer: { type: 'user', ...U2 } } }) })
    await (w.vm as unknown as { reload: () => Promise<void> }).reload() // o pai recarrega a lista depois de fechar a revisão
    await flushPromises()
    expect(w.findComponent(DocCompareView).exists()).toBe(false)
    expect(w.find('.dx-revcard.pending').exists()).toBe(true)
  })

  it('retirar o pedido devolve o item atualizado para a tela, sem reler o documento', async () => {
    vi.mocked(flowDocApi.revisions).mockResolvedValue({ data: [rev(4, 'pending'), rev(2, 'current')] })
    const flow = makeItem({}, { pending: null })
    vi.mocked(flowDocApi.withdrawRevision).mockResolvedValue({ revision: rev(4, 'withdrawn'), flow })
    const w = await mountTab()
    await button(w, 'Retirar pedido').trigger('click')
    await flushPromises()
    expect(flowDocApi.withdrawRevision).toHaveBeenCalledWith('compra_doc', 4)
    expect(w.emitted('updated')).toEqual([[flow]])
  })
})
