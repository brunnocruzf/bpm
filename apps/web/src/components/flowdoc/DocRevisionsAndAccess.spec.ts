import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import CloseRevisionDialog from './CloseRevisionDialog.vue'
import ReturnRevisionDialog from './ReturnRevisionDialog.vue'
import DocCompareView from './DocCompareView.vue'
import DocAccessTab from './DocAccessTab.vue'
import DocRevisionsTab from './DocRevisionsTab.vue'
import FlowDocView from '@/views/FlowDocView.vue'
import { flowDocApi } from '@/api/flowDoc'
import type { DocAccess, DocDiff, DocDraft, DocItem, DocRevision, DocRevisionSnapshot, Finding } from './types'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn(), warn: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
// O FlowDocView importa a aba do diagrama, que carrega o minimapa; no jsdom o pacote não inicializa (mesmo mock de useDiagramView.spec).
vi.mock('diagram-js-minimap', () => ({ default: {} }))
const route = reactive({ query: {} as Record<string, string | undefined> })
const router = { replace: vi.fn(), push: vi.fn() }
vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => router }))
vi.mock('@/stores/session', () => ({
  useSession: () => ({
    me: { id: 'u1', name: 'Carlos Lima' },
    meta: { categories: ['Compras'], groups: [{ key: 'compras', name: 'Compras' }] },
    can: () => true,
  }),
}))
const directory = vi.hoisted(() => ({
  rows: [
    { id: 'u1', name: 'Carlos Lima', area: 'Compras', type: 'user' as const, is_active: true },
    { id: 'u2', name: 'Helena Rocha', area: 'Qualidade', type: 'user' as const, is_active: true },
    { id: 'u7', name: 'Marcos Tavares', area: 'Operações', type: 'user' as const, is_active: true },
    { id: 'compras', name: 'Compras', area: null, type: 'group' as const, is_active: true },
  ],
}))
vi.mock('./usePeople', () => ({
  usePeople: () => ({
    people: { value: directory.rows.filter((r) => r.type === 'user').slice(0, 2) },
    load: async () => {},
  }),
  // a busca do diretório (GET /directory/people): usuários sempre; grupos só quando pedidos
  searchPeople: vi.fn(async (q: string, opts: { groups?: boolean } = {}) =>
    directory.rows.filter((r) => (opts.groups || r.type === 'user') && r.name.toLowerCase().includes(q.trim().toLowerCase()))),
}))
vi.mock('@/api/flowDoc', () => ({
  isRealFlowDocApi: false,
  MOCK_GROUPS: [{ id: 'compras', name: 'Compras' }, { id: 'qualidade', name: 'Qualidade' }],
  flowDocApi: {
    get: vi.fn(),
    draft: vi.fn(),
    current: vi.fn(),
    revision: vi.fn(),
    revisions: vi.fn(),
    compare: vi.fn(),
    access: vi.fn(),
    saveAccess: vi.fn(),
    takeEdit: vi.fn(),
    releaseEdit: vi.fn(),
    watchEdit: vi.fn(),
    validation: vi.fn(),
    archive: vi.fn(),
    unarchive: vi.fn(),
    remove: vi.fn(),
  },
}))

const DialogStub = {
  props: ['visible', 'header'],
  template: '<div v-if="visible" class="dlg-stub"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>',
}

const makeItem = (over: Partial<DocItem> = {}): DocItem => ({
  key: 'compra_doc',
  name: 'Compra de materiais',
  summary: 'Fluxo de compra',
  area: 'Compras',
  icon: 'shopping-cart',
  code: 'POP-COM-001',
  mapping: 'as-is',
  owner: { id: 'u1', name: 'Carlos Lima' },
  pinned: false,
  archivedAt: null,
  tags: ['compras'],
  states: ['current', 'drafting'],
  current: { number: 2, title: 'Alçadas', approvedAt: '2026-10-01T10:00:00Z', approvedBy: { id: 'u2', name: 'Helena Rocha' } },
  pending: null,
  returned: null,
  draftChanged: true,
  editing: null,
  updatedAt: '2026-10-02T10:00:00Z',
  permissions: {
    canSeeDraft: true,
    canEdit: true,
    canRequestReview: true,
    canReview: false,
    canApprove: false,
    canManageAccess: true,
    canArchive: true,
    canDelete: false,
  },
  ...over,
})

/** Leitor comum: só o vigente, nenhuma ação. */
const readerPermissions: DocItem['permissions'] = {
  canSeeDraft: false,
  canEdit: false,
  canRequestReview: false,
  canReview: false,
  canApprove: false,
  canManageAccess: false,
  canArchive: false,
  canDelete: false,
}

const makeAccess = (over: Partial<DocAccess> = {}): DocAccess => ({
  ownerId: 'u1',
  owner: { id: 'u1', name: 'Carlos Lima' },
  editors: [],
  reviewers: [{ type: 'user', id: 'u2', name: 'Helena Rocha' }],
  readers: 'all',
  ...over,
})

const makeDraft = (): DocDraft => ({
  draftVersion: 1,
  savedAt: '2026-10-02T10:00:00Z',
  xml: '<bpmn:definitions xmlns:bpmn="http://www.omg.org/spec/BPMN/20100524/MODEL"><bpmn:process id="P1"/></bpmn:definitions>',
  profile: {
    objective: 'Padronizar compras.',
    scope: 'Da requisição ao recebimento.',
    trigger: '',
    outputs: '',
    involvedAreas: [],
    systems: [],
    rules: '',
    kpis: '',
    risks: [],
    glossary: [],
    related: [],
    executableKey: null,
    mapping: 'as-is',
    code: 'POP-COM-001',
    nextReviewOn: null,
    tags: [],
  },
  elements: {},
  inheritedResponsible: {},
  orphans: [],
  validation: { blockers: [], warnings: [] },
  edit: { mine: true, holder: { id: 'u1', name: 'Carlos Lima' }, since: '2026-10-02T10:00:00Z' },
})

const makeSnapshot = (): DocRevisionSnapshot => ({
  revision: {
    number: 2,
    title: 'Alçadas',
    status: 'current',
    author: { id: 'u1', name: 'Carlos Lima' },
    reviewer: { type: 'user', id: 'u2', name: 'Helena Rocha' },
    requestedAt: '2026-10-01T09:00:00Z',
    area: 'Compras',
    hash: 'sha256:1f2e3d',
    decision: { by: { id: 'u2', name: 'Helena Rocha' }, at: '2026-10-01T10:00:00Z', comment: null },
    supersededBy: null,
  },
  xml: '<bpmn:definitions xmlns:bpmn="http://www.omg.org/spec/BPMN/20100524/MODEL"><bpmn:process id="P1"/></bpmn:definitions>',
  profile: makeDraft().profile,
  elements: {},
})

beforeEach(() => {
  vi.clearAllMocks()
  route.query = {}
})

describe('Revisões, comparação e acesso (N37 FE2)', () => {
  it('CloseRevisionDialog: desabilita o próprio autor como revisor, bloqueia com bloqueios clicáveis e permite só avisos', async () => {
    const blocker: Finding = { code: 'objective_missing', message: 'Informe o objetivo do processo', elementId: null, elementName: null, elementType: null, field: 'objective' }
    const w = mount(CloseRevisionDialog, {
      props: {
        visible: true,
        validation: { blockers: [blocker], warnings: [] },
        access: makeAccess({ reviewers: [{ type: 'user', id: 'u1', name: 'Carlos Lima' }, { type: 'user', id: 'u2', name: 'Helena Rocha' }] }),
      },
      global: { stubs: { Dialog: DialogStub } },
    })

    // Autor logado (u1) fica desabilitado no select de revisor
    const selfOpt = w.find('option[value="user:u1"]')
    expect(selfOpt.attributes('disabled')).toBeDefined()
    expect(selfOpt.text()).toContain('não pode aprovar')

    // Botão de enviar desabilitado enquanto há bloqueio
    const submitBtn = () => w.findAll('button').find((b) => b.text().includes('Pedir aprovação'))!
    expect(submitBtn().attributes('disabled')).toBeDefined()

    // Clicar em Corrigir emite fix
    await w.find('.rv-val-list button').trigger('click')
    expect(w.emitted('fix')?.[0]).toEqual([blocker])

    // Com apenas avisos (sem bloqueios), permite enviar
    await w.setProps({
      validation: {
        blockers: [],
        warnings: [{ code: 'gateway_no_criterion', message: 'Gateway sem critério', elementId: 'Gw_1', elementName: 'Aprovado?', elementType: 'bpmn:ExclusiveGateway', field: null }],
      },
    })
    await w.find('#rv-title').setValue('Alçada de compras atualizada')
    await w.find('#rv-reviewer').setValue('user:u2')
    expect(submitBtn().attributes('disabled')).toBeUndefined()
    await submitBtn().trigger('click')
    expect(w.emitted('submit')?.[0]).toEqual([{ title: 'Alçada de compras atualizada', reviewer: { type: 'user', id: 'u2' } }])
  })

  it('CloseRevisionDialog: quem não está na lista do diretório se acha pela busca (pessoa ou grupo) e vira o revisor escolhido', async () => {
    const w = mount(CloseRevisionDialog, {
      props: { visible: true, validation: { blockers: [], warnings: [] }, access: makeAccess() },
      global: { stubs: { Dialog: DialogStub } },
    })
    // Marcos Tavares não está entre as pessoas da lista (só as 20 primeiras do diretório)
    expect(w.find('option[value="user:u7"]').exists()).toBe(false)

    const search = w.find('#rv-found')
    await search.trigger('focus') // abre e busca na hora
    await flushPromises()
    const rows = w.findAll('[role="option"]').map((o) => o.text())
    expect(rows.some((t) => t.includes('Marcos Tavares'))).toBe(true)
    expect(rows.some((t) => t.includes('Compras') && t.includes('grupo'))).toBe(true)
    expect(rows.some((t) => t.includes('Carlos Lima'))).toBe(false) // o autor logado nunca é opção

    await w.findAll('[role="option"]').find((o) => o.text().includes('Marcos Tavares'))!.trigger('mousedown')
    await flushPromises()
    expect((w.find('#rv-reviewer').element as HTMLSelectElement).value).toBe('user:u7')
    expect(w.find('option[value="user:u7"]').text()).toBe('Marcos Tavares')

    await w.find('#rv-title').setValue('Inclui a conferência da nota')
    await w.findAll('button').find((b) => b.text().includes('Pedir aprovação'))!.trigger('click')
    expect(w.emitted('submit')?.[0]).toEqual([{ title: 'Inclui a conferência da nota', reviewer: { type: 'user', id: 'u7' } }])
  })

  it('DocAccessTab: dono, editor e revisor (pessoa ou grupo) se escolhem por busca e vão ao servidor com o tipo certo', async () => {
    vi.mocked(flowDocApi.access).mockResolvedValue(makeAccess({ editors: [{ id: 'u2', name: 'Helena Rocha' }], reviewers: [{ type: 'user', id: 'u2', name: 'Helena Rocha' }] }))
    vi.mocked(flowDocApi.saveAccess).mockImplementation(async (_k, body) => ({ access: makeAccess(), flow: makeItem(), ...({ body } as object) }))
    const w = mount(DocAccessTab, { props: { item: makeItem() }, global: { stubs: { Dialog: DialogStub } } })
    await flushPromises()

    const pick = async (inputId: string, text: string) => {
      await w.find(`#${inputId}`).trigger('focus')
      await flushPromises()
      await w.findAll('[role="option"]').find((o) => o.text().includes(text))!.trigger('mousedown')
      await flushPromises()
    }

    // editor: quem já é editor (Helena) não volta na busca
    await w.find('#acc-editor-add').trigger('focus')
    await flushPromises()
    expect(w.findAll('[role="option"]').some((o) => o.text().includes('Helena Rocha'))).toBe(false)
    await w.find('#acc-editor-add').trigger('blur')
    await pick('acc-editor-add', 'Marcos Tavares')
    expect(flowDocApi.saveAccess).toHaveBeenLastCalledWith('compra_doc', { editors: ['u2', 'u7'] })

    // revisor: o grupo sai com o tipo `group`
    await pick('acc-reviewer-add', 'Compras · grupo')
    expect(flowDocApi.saveAccess).toHaveBeenLastCalledWith('compra_doc', { reviewers: [{ type: 'user', id: 'u2' }, { type: 'group', id: 'compras' }] })

    // dono: o cartão mostra o dono atual; "Trocar" abre a busca
    await w.findAll('button').find((b) => b.text() === 'Trocar')!.trigger('click')
    await pick('acc-owner', 'Marcos Tavares')
    expect(flowDocApi.saveAccess).toHaveBeenLastCalledWith('compra_doc', { ownerId: 'u7' })
  })

  it('ReturnRevisionDialog exige comentário de pelo menos 3 caracteres para devolver', async () => {
    const rev: DocRevision = makeSnapshot().revision
    const w = mount(ReturnRevisionDialog, {
      props: { visible: true, revision: rev },
      global: { stubs: { Dialog: DialogStub } },
    })
    const btn = () => w.findAll('button').find((b) => b.text().trim() === 'Devolver')!
    expect(btn().attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('Explique o que precisa mudar (mínimo 3 caracteres).')
    // a dica abre neutra (campo vazio não é erro); vermelha só depois de digitar e ainda não bastar
    const hintColor = () => (w.find('.tm-hint.counter span').element as HTMLElement).style.color
    expect(hintColor()).toBe('')
    // 1 ou 2 letras (ou só espaços) não bastam: evita devolver por engano
    await w.find('#dv-comment').setValue('ab')
    expect(hintColor()).not.toBe('')
    expect(btn().attributes('disabled')).toBeDefined()
    await w.find('#dv-comment').setValue('  a  ')
    expect(btn().attributes('disabled')).toBeDefined()
    await w.find('#dv-comment').setValue('abc')
    expect(hintColor()).toBe('') // bastou: volta a ficar neutra
    await w.find('#dv-comment').setValue('Falta detalhar o prazo da conferência fiscal.')
    expect(btn().attributes('disabled')).toBeUndefined()
    await btn().trigger('click')
    expect(w.emitted('submit')?.[0]).toEqual(['Falta detalhar o prazo da conferência fiscal.'])
  })

  it('DocCompareView exibe aviso de layoutOnly e também lista alterações de elementos e textos', async () => {
    const revisions: DocRevision[] = [makeSnapshot().revision]
    vi.mocked(flowDocApi.compare).mockResolvedValueOnce({
      from: { kind: 'revision', number: 2, xml: '' },
      to: { kind: 'draft', xml: '' },
      layoutOnly: true,
      elements: [],
      docs: [],
    } satisfies DocDiff)

    const w = mount(DocCompareView, {
      props: { flowKey: 'compra_doc', revisions, canSeeDraft: true, initialFrom: '2', initialTo: 'draft' },
    })
    await flushPromises()
    expect(w.text()).toContain('Diagrama reorganizado (sem alterações nos elementos ou textos)')

    vi.mocked(flowDocApi.compare).mockResolvedValueOnce({
      from: { kind: 'revision', number: 1, xml: '' },
      to: { kind: 'revision', number: 2, xml: '' },
      layoutOnly: false,
      elements: [{ change: 'added', elementId: 'T9', name: 'Conferir nota fiscal', type: 'Tarefa de usuário' }],
      docs: [{ scope: 'flow', field: 'objective', label: 'Objetivo', before: 'Antigo', after: 'Novo objetivo' }],
    } satisfies DocDiff)

    await w.find('#cmp-to').setValue('2')
    await flushPromises()
    expect(w.text()).toContain('Conferir nota fiscal')
    expect(w.text()).toContain('Adicionado')
    expect(w.text()).toContain('Novo objetivo')
  })

  it('DocAccessTab: leitor comum vê resumo isolado; dono/admin vê 4 seções e não exclui quando já há revisão aprovada', async () => {
    vi.mocked(flowDocApi.access).mockResolvedValue(makeAccess())

    // Leitor comum -> resumo isolado
    const reader = mount(DocAccessTab, {
      props: {
        item: makeItem({ permissions: readerPermissions }),
      },
      global: { stubs: { Dialog: DialogStub } },
    })
    await flushPromises()
    expect(reader.text()).toContain('A área do catálogo serve só para organizar e filtrar; ela não concede nem restringe acesso.')
    expect(reader.text()).not.toContain('4 · Ciclo de vida')
    expect(reader.find('#acc-owner').exists()).toBe(false)

    // Dono/admin com revisão aprovada -> vê 4 seções, mas Excluir indisponível
    const admin = mount(DocAccessTab, {
      props: { item: makeItem({ current: { number: 2, title: 'Alçadas', approvedAt: '2026-10-01T10:00:00Z', approvedBy: { id: 'u2', name: 'Helena Rocha' } } }) },
      global: { stubs: { Dialog: DialogStub } },
    })
    await flushPromises()
    expect(admin.text()).toContain('1 · Responsável e edição')
    expect(admin.text()).toContain('4 · Ciclo de vida')
    expect(admin.text()).toContain('Excluir não está disponível. Documentos com revisão aprovada só podem ser arquivados.')
  })

  it('DocAccessTab: ao salvar, mostra o acesso do servidor e entrega o item já atualizado (o dono trocado muda as permissões)', async () => {
    vi.mocked(flowDocApi.access).mockResolvedValue(makeAccess())
    const flow = makeItem({ permissions: { ...makeItem().permissions, canEdit: false, canManageAccess: false } })
    vi.mocked(flowDocApi.saveAccess).mockResolvedValue({ access: makeAccess({ readers: { groups: [] } }), flow })
    const w = mount(DocAccessTab, { props: { item: makeItem() }, global: { stubs: { Dialog: DialogStub } } })
    await flushPromises()

    // "Apenas grupos selecionados": o servidor aceita a lista vazia e devolve o item com as permissões de quem pediu
    await w.findAll('input[name="doc-readers"]')[1].trigger('change')
    await flushPromises()

    expect(flowDocApi.saveAccess).toHaveBeenCalledWith('compra_doc', { readers: { groupIds: [] } })
    expect(w.emitted('updated')).toEqual([[flow]])
  })

  it('FlowDocView: com outra pessoa editando o rascunho, fechar revisão e criar rascunho ficam bloqueados com o motivo', async () => {
    route.query = { tab: 'revisoes' }
    vi.mocked(flowDocApi.get).mockResolvedValue(makeItem())
    vi.mocked(flowDocApi.access).mockResolvedValue(makeAccess())
    vi.mocked(flowDocApi.draft).mockResolvedValue({
      ...makeDraft(),
      edit: { mine: false, holder: { id: 'u9', name: 'Marina Souza' }, since: '2026-10-02T10:00:00Z', sameUserOtherSession: false, canTakeOver: false },
    })
    const w = mount(FlowDocView, {
      props: { flowKey: 'compra_doc' },
      global: {
        stubs: {
          RouterLink: RouterLinkStub, Menu: true, DocDiagramTab: true, DocHistoryTab: true, DocRevisionsTab: true, DocAccessTab: true,
          DocSheetDialog: true, CloseRevisionDialog: true, TakeOverDialog: true,
        },
      },
    })
    await flushPromises()

    const reason = 'Marina Souza está editando este rascunho. Aguarde a edição ser liberada.'
    const close = w.findAll('button').find((b) => b.text().includes('Fechar revisão e pedir aprovação'))!
    expect(close.attributes('disabled')).toBeDefined()
    expect(close.attributes('title')).toBe(reason)
    // a aba Revisões escreve o motivo ao lado dos controles bloqueados
    const tab = w.findComponent(DocRevisionsTab)
    expect(tab.props('closeBlock')).toBe(reason)
    expect(tab.props('draftBlock')).toBe(reason)
  })

  it('FlowDocView: fechar revisão olhando um retrato leva ao rascunho e o diálogo recebe a validação do rascunho', async () => {
    route.query = { tab: 'revisoes', visao: 'vigente' } // abre na revisão vigente, sem carregar o rascunho
    vi.mocked(flowDocApi.get).mockResolvedValue(makeItem())
    vi.mocked(flowDocApi.access).mockResolvedValue(makeAccess())
    vi.mocked(flowDocApi.current).mockResolvedValue(makeSnapshot())
    const warning: Finding = { code: 'gateway_no_criterion', message: 'Critério da decisão não informado', elementId: 'g1', elementName: 'Valor alto?', elementType: 'exclusiveGateway', field: null }
    const draft = { ...makeDraft(), validation: { blockers: [], warnings: [warning] } }
    vi.mocked(flowDocApi.draft).mockResolvedValue(draft)
    vi.mocked(flowDocApi.validation).mockResolvedValue(draft.validation)
    const w = mount(FlowDocView, {
      props: { flowKey: 'compra_doc' },
      global: {
        stubs: {
          RouterLink: RouterLinkStub, Menu: true, DocDiagramTab: true, DocHistoryTab: true, DocRevisionsTab: true, DocAccessTab: true,
          DocSheetDialog: true, CloseRevisionDialog: true, TakeOverDialog: true,
        },
      },
    })
    await flushPromises()
    expect(flowDocApi.draft).not.toHaveBeenCalled()

    w.findComponent(DocRevisionsTab).vm.$emit('openCloseDialog')
    await flushPromises()

    expect(flowDocApi.draft).toHaveBeenCalledWith('compra_doc')
    const dialog = w.findComponent(CloseRevisionDialog)
    expect(dialog.props('visible')).toBe(true)
    // sem isto o diálogo mostraria "Sem bloqueios" (a validação de um retrato é nula) mesmo com pendências no rascunho
    expect(dialog.props('validation')).toEqual({ blockers: [], warnings: [warning] })
  })

  it('FlowDocView: com a edição na mão, nada bloqueia fechar revisão; criar rascunho a partir de uma revisão também libera', async () => {
    route.query = { tab: 'revisoes' }
    vi.mocked(flowDocApi.get).mockResolvedValue(makeItem())
    vi.mocked(flowDocApi.access).mockResolvedValue(makeAccess())
    vi.mocked(flowDocApi.draft).mockResolvedValue(makeDraft()) // edit.mine = true
    const w = mount(FlowDocView, {
      props: { flowKey: 'compra_doc' },
      global: {
        stubs: {
          RouterLink: RouterLinkStub, Menu: true, DocDiagramTab: true, DocHistoryTab: true, DocRevisionsTab: true, DocAccessTab: true,
          DocSheetDialog: true, CloseRevisionDialog: true, TakeOverDialog: true,
        },
      },
    })
    await flushPromises()

    const close = w.findAll('button').find((b) => b.text().includes('Fechar revisão e pedir aprovação'))!
    expect(close.attributes('disabled')).toBeUndefined()
    const tab = w.findComponent(DocRevisionsTab)
    expect(tab.props('closeBlock')).toBeNull()
    expect(tab.props('draftBlock')).toBeNull()
  })

  it('FlowDocView: leitor comum nunca vê aba Histórico nem alternador Rascunho | Vigente', async () => {
    const readerItem = makeItem({ permissions: readerPermissions })
    vi.mocked(flowDocApi.get).mockResolvedValue(readerItem)
    vi.mocked(flowDocApi.current).mockResolvedValue(makeSnapshot())
    route.query = { tab: 'historico' } // mesmo tentando forçar pela URL

    const w = mount(FlowDocView, {
      props: { flowKey: 'compra_doc' },
      global: {
        stubs: {
          RouterLink: RouterLinkStub,
          Menu: true,
          DocDiagramTab: true,
          DocHistoryTab: true,
          DocRevisionsTab: true,
          DocAccessTab: true,
          DocSheetDialog: true,
          CloseRevisionDialog: true,
          TakeOverDialog: true,
        },
      },
    })
    await flushPromises()

    const tabLabels = w.findAll('[role="tab"]').map((t) => t.text().trim())
    expect(tabLabels).toEqual(['Diagrama BPMN', 'Revisões', 'Controle de acesso'])
    expect(tabLabels).not.toContain('Histórico')
    expect(w.text()).not.toContain('Fechar revisão e pedir aprovação')
    expect(flowDocApi.current).toHaveBeenCalledWith('compra_doc')
    expect(flowDocApi.draft).not.toHaveBeenCalled()
  })
})
