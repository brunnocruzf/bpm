import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, RouterLinkStub } from '@vue/test-utils'
import DocFlowPanel from './DocFlowPanel.vue'
import DocElementPanel from './DocElementPanel.vue'
import DocValidationPanel from './DocValidationPanel.vue'
import DocElementsListPanel from './DocElementsListPanel.vue'
import type { DiagramElementInfo } from './docBpmnModule'
import type { DocItem, DocProfile, DocValidation, Orphan } from './types'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn(), warn: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/stores/session', () => ({
  useSession: () => ({
    me: { id: 'u1', name: 'Carlos Lima' },
    meta: { categories: ['Compras', 'Financeiro', 'Qualidade', 'Outros'] },
    can: () => true,
  }),
}))
vi.mock('./usePeople', () => ({
  usePeople: () => ({
    people: { value: [{ id: 'u1', name: 'Carlos Lima' }, { id: 'u2', name: 'Helena Rocha' }] },
    load: async () => {},
  }),
  searchPeople: async () => [],
}))
// opções dos vínculos: o próprio documento ("compra_doc") não pode ser o detalhe de um elemento seu
vi.mock('./useDocLinkOptions', async (importOriginal) => {
  const { ref } = await import('vue')
  return {
    ...await importOriginal<typeof import('./useDocLinkOptions')>(),
    useDocLinkOptions: () => ({
      documents: ref([{ key: 'compra_doc', label: 'POP-COM-001 · Compra de materiais' }, { key: 'homologacao_fornecedores', label: 'POP-COM-002 · Homologação de fornecedores' }]),
      executables: ref([{ key: 'compra', label: 'Solicitação de compra' }, { key: 'rascunho', label: 'Fluxo novo (em construção)' }]),
      load: async () => {},
    }),
  }
})

const sampleItem = (): DocItem => ({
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
  current: { number: 1, title: 'Inicial', approvedAt: '2026-10-01T10:00:00Z', approvedBy: { id: 'u2', name: 'Helena Rocha' } },
  pending: null,
  returned: null,
  draftChanged: true,
  editing: null,
  updatedAt: '2026-10-02T10:00:00Z',
  permissions: {
    canSeeDraft: true, canEdit: true, canRequestReview: true, canReview: false, canApprove: false,
    canManageAccess: true, canArchive: false, canDelete: false,
  },
})

const sampleProfile = (): DocProfile => ({
  objective: 'Padronizar compras.',
  scope: 'Da requisição ao recebimento.',
  trigger: 'Pedido aprovado.',
  outputs: 'Material recebido.',
  involvedAreas: ['Compras'],
  systems: ['ERP'],
  rules: 'Alçada acima de 5k.',
  kpis: 'Prazo <= 5 dias',
  risks: [{ risk: 'Compra sem cotação', control: '3 orçamentos' }],
  glossary: [{ term: 'OC', definition: 'Ordem de Compra' }],
  related: [],
  executableKey: null,
  mapping: 'as-is',
  code: 'POP-COM-001',
  nextReviewOn: '2027-01-15',
  tags: ['compras'],
})

const elInfo = (over: Partial<DiagramElementInfo> = {}): DiagramElementInfo => ({
  id: 'Task_1',
  bpmnType: 'bpmn:UserTask',
  typeLabel: 'Tarefa de usuário',
  category: 'activity',
  name: 'Cotar fornecedores',
  text: '',
  documentation: 'Solicitar 3 cotações.',
  laneId: 'Lane_1',
  laneName: 'Compras',
  poolId: 'Pool_1',
  poolName: 'Empresa',
  collapsedPool: false,
  isGateway: false,
  isEvent: false,
  isActivity: true,
  isSubprocessOrCall: false,
  outgoing: [],
  x: 100,
  y: 100,
  element: { businessObject: { $type: over.bpmnType ?? 'bpmn:UserTask' } },
  ...over,
})

describe('Painéis de documentação (N37 FE1/FE3)', () => {
  it('DocFlowPanel salva Nome e Área na hora (patchMeta) com nota exata e aviso LGPD', async () => {
    const w = mount(DocFlowPanel, {
      props: {
        item: sampleItem(),
        profile: sampleProfile(),
        validation: { canClose: true, blockers: [], warnings: [] },
        editable: true,
        isCurrentView: false,
        elementCount: 5,
        activityCounts: { done: 2, total: 2 },
      },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })

    expect(w.text()).toContain('Nome e área mudam no catálogo na hora, como no fluxo executável. Não entram no rascunho nem no Histórico.')
    expect(w.text()).toContain('Descreva papéis e sistemas, não dados pessoais (nomes, CPF, e-mails).')

    const nameIn = w.find('#doc-fld-name')
    await nameIn.setValue('Compra de insumos industriais')
    await nameIn.trigger('blur')
    expect(w.emitted('patchMeta')?.[0]).toEqual([{ name: 'Compra de insumos industriais' }])

    const areaSel = w.find('#doc-fld-area')
    await areaSel.setValue('Qualidade')
    expect(w.emitted('patchMeta')?.[1]).toEqual([{ area: 'Qualidade' }])

    // Adiciona etiqueta via Enter
    const tagIn = w.find('input[aria-label="Adicionar etiqueta"]')
    await tagIn.setValue('iso-9001')
    await tagIn.trigger('keydown.enter')
    expect(w.emitted('patchProfile')?.[0]).toEqual([{ tags: ['compras', 'iso-9001'] }])
  })

  it('DocElementPanel: atividade herda responsável da raia e permite Sobrescrever', async () => {
    const w = mount(DocElementPanel, {
      props: {
        info: elInfo(),
        doc: { description: 'Solicitar 3 cotações.' },
        inheritedLaneName: 'Compras',
        validation: null,
        editable: true,
        prevElement: null,
        nextElement: { id: 'Task_2', label: 'Aprovar pedido' },
      },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })

    expect(w.text()).toContain('Herdado da raia: Compras')
    await w.find('.dx-inherit button').trigger('click')
    const respIn = w.find('#dx-el-resp')
    expect(respIn.exists()).toBe(true)
    await respIn.setValue('Comprador Sênior')
    await respIn.trigger('change')
    expect(w.emitted('updateElement')?.[0]).toEqual([{ responsible: 'Comprador Sênior' }])
  })

  it('DocElementPanel: gateway mostra critério e caminhos de saída; dado mostra LGPD; anotação salva só no XML; subprocesso mostra Documento detalhado', async () => {
    // Gateway
    const gw = mount(DocElementPanel, {
      props: {
        info: elInfo({
          id: 'Gw_1',
          bpmnType: 'bpmn:ExclusiveGateway',
          typeLabel: 'Gateway exclusivo',
          category: 'gateway',
          isActivity: false,
          isGateway: true,
          name: 'Valor > R$ 5 mil?',
          outgoing: [
            { flowId: 'F1', label: 'Sim', targetId: 'T2', targetName: 'Aprovar diretoria', isDefault: false, isConditional: true },
            { flowId: 'F2', label: 'Não', targetId: 'T3', targetName: 'Emitir OC', isDefault: true, isConditional: false },
          ],
        }),
        doc: {},
        inheritedLaneName: null,
        validation: null,
        editable: true,
        prevElement: null,
        nextElement: null,
      },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    expect(gw.text()).toContain('Critério da decisão')
    expect(gw.text()).toContain('Caminhos de saída')
    expect(gw.text()).toContain('Aprovar diretoria')
    expect(gw.text()).toContain('(padrão)')

    // DataObjectReference -> armazenamento + checkbox LGPD
    const data = mount(DocElementPanel, {
      props: {
        info: elInfo({
          id: 'Data_1',
          bpmnType: 'bpmn:DataObjectReference',
          typeLabel: 'Objeto de dados',
          category: 'data',
          isActivity: false,
          name: 'Cadastro do fornecedor',
        }),
        doc: { storage: 'ERP', personalData: false },
        inheritedLaneName: null,
        validation: null,
        editable: true,
        prevElement: null,
        nextElement: null,
      },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    expect(data.text()).toContain('Contém dado pessoal (LGPD)')
    await data.find('input[type="checkbox"]').setValue(true)
    expect(data.emitted('updateElement')?.[0]).toEqual([{ personalData: true }])

    // TextAnnotation -> texto salvo só no XML
    const annot = mount(DocElementPanel, {
      props: {
        info: elInfo({
          id: 'Annot_1',
          bpmnType: 'bpmn:TextAnnotation',
          typeLabel: 'Anotação de texto',
          category: 'annotation',
          isActivity: false,
          text: 'Observação original',
        }),
        doc: {},
        inheritedLaneName: null,
        validation: null,
        editable: true,
        prevElement: null,
        nextElement: null,
      },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    expect(annot.text()).toContain('Salvo no próprio diagrama.')
    expect(annot.text()).not.toContain('bpmn:text') // sem jargão de XML na tela
    const ta = annot.find('#dx-el-annot')
    await ta.setValue('Nova observação')
    await ta.trigger('change')
    expect(annot.emitted('updateBpmn')?.[0]).toEqual([{ text: 'Nova observação' }])
    expect(annot.emitted('updateElement')).toBeUndefined()

    // Subprocess -> campo Documento detalhado
    const sub = mount(DocElementPanel, {
      props: {
        info: elInfo({
          id: 'Sub_1',
          bpmnType: 'bpmn:CallActivity',
          typeLabel: 'Atividade chamada',
          category: 'activity',
          isActivity: true,
          isSubprocessOrCall: true,
          name: 'Homologar fornecedor',
        }),
        doc: {},
        inheritedLaneName: 'Qualidade',
        validation: null,
        editable: true,
        prevElement: null,
        nextElement: null,
        flowKey: 'compra_doc',
      },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    const det = sub.find('#dx-el-detail')
    expect(det.exists()).toBe(true)
    // lista de documentos existentes (o servidor recusa chave inexistente), sem o próprio documento aberto
    expect(det.findAll('option').map((o) => o.text())).toEqual(['Nenhum', 'POP-COM-002 · Homologação de fornecedores'])
    await det.setValue('homologacao_fornecedores')
    expect(sub.emitted('updateElement')?.[0]).toEqual([{ detailKey: 'homologacao_fornecedores' }])
    await det.setValue('')
    expect(sub.emitted('updateElement')?.[1]).toEqual([{ detailKey: null }])
  })

  it('DocElementPanel: limites do servidor nos campos de texto e links só com http(s)', async () => {
    const w = mount(DocElementPanel, {
      props: {
        info: elInfo({ category: 'activity', isActivity: true }),
        doc: {},
        inheritedLaneName: null,
        validation: null,
        editable: true,
        prevElement: null,
        nextElement: null,
      },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    const max = (sel: string) => w.find(sel).attributes('maxlength')
    expect(max('#dx-el-desc')).toBe('2000')
    expect(max('#dx-el-resp')).toBe('200')
    expect(max('#dx-el-in')).toBe('500')
    expect(max('#dx-el-rules')).toBe('1000')
    expect(max('#dx-el-ref')).toBe('200')
    expect(max('#dx-el-evid')).toBe('300')
    expect(max('#dx-el-notes')).toBe('1000')
    // rótulo e dica do protótipo aprovado
    expect(w.text()).toContain('Prazo ou frequência de referência')
    expect(w.text()).toContain('Só referência; não é prazo de execução nem SLA.')

    // link: "Incluir" só habilita com URL http(s)
    await w.findAll('.dx-link-btns button')[0].trigger('click')
    const [title, ref] = w.findAll('.dx-link-form input')
    await title.setValue('Portal')
    await ref.setValue('javascript:alert(1)')
    const include = () => w.findAll('.dx-link-acts button')[0]
    expect(include().attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('http:// ou https://')
    await ref.setValue('https://intranet.btech.local/portal')
    expect(include().attributes('disabled')).toBeUndefined()
    await include().trigger('click')
    expect(w.emitted('updateElement')?.at(-1)).toEqual([{ docs: [{ title: 'Portal', kind: 'link', ref: 'https://intranet.btech.local/portal' }] }])
  })

  it('DocElementPanel: dado pessoal e local de guarda com os rótulos do protótipo', () => {
    const w = mount(DocElementPanel, {
      props: {
        info: elInfo({ id: 'Data_1', bpmnType: 'bpmn:DataStoreReference', typeLabel: 'Depósito de dados', category: 'data', isActivity: false }),
        doc: {},
        inheritedLaneName: null,
        validation: null,
        editable: true,
        prevElement: null,
        nextElement: null,
      },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    expect(w.text()).toContain('Sistema ou local de guarda')
    expect(w.text()).toContain('Contém dado pessoal (LGPD)')
    expect(w.text()).not.toContain('Onde fica armazenado')
  })

  it('DocValidationPanel permite saltar para bloqueios e copiar/descartar documentação órfã sem jargão técnico', async () => {
    const validation: DocValidation = {
      blockers: [{ code: 'activity_description_missing', message: 'Atividade sem descrição', elementId: 'Task_2', elementName: 'Aprovar pedido', elementType: 'bpmn:UserTask', field: 'description' }],
      warnings: [{ code: 'doc_orphan', message: '1 elemento removido ainda tem documentação', elementId: 'Old_1', elementName: 'Conferir boleto antigo', elementType: 'bpmn:Task', field: null }],
    }
    const orphans: Orphan[] = [{
      elementId: 'Old_1',
      name: 'Conferir boleto antigo',
      type: 'bpmn:Task',
      element: { description: 'Texto preservado após remoção' },
      removedAt: '2026-10-02T10:00:00Z',
    }]

    const w = mount(DocValidationPanel, {
      props: { validation, orphans, editable: true },
    })

    expect(w.text()).toContain('Documentação de elementos removidos')
    expect(w.text()).not.toContain('FlowDocValidator')
    expect(w.find('.dx-vlist .dx-vitem.bad button').text()).toBe('Corrigir')
    await w.find('.dx-vlist .dx-vitem.bad button').trigger('click')
    expect(w.emitted('jump')?.[0]).toEqual([validation.blockers[0]])

    const discardBtn = w.findAll('.dx-orph .acts button').find((b) => b.text().includes('Descartar'))!
    await discardBtn.trigger('click')
    expect(w.emitted('discardOrphan')?.[0]).toEqual(['Old_1'])
  })

  it('DocElementsListPanel filtra por Sem documentação e Com avisos', async () => {
    const e1 = elInfo({ id: 'T1', name: 'Documentada', documentation: 'Ok' })
    const e2 = elInfo({ id: 'T2', name: 'Sem doc', documentation: '' })
    const w = mount(DocElementsListPanel, {
      props: {
        elements: [e1, e2],
        docs: { T1: { description: 'Ok' } },
        validation: { blockers: [{ code: 'activity_description_missing', message: 'Sem desc', elementId: 'T2', elementName: 'Sem doc', elementType: 'bpmn:UserTask', field: 'description' }], warnings: [] },
        selectedId: null,
      },
    })

    expect(w.findAll('.dx-erow')).toHaveLength(2)
    await w.findAll('.dx-chipf')[1].trigger('click') // Sem documentação
    expect(w.findAll('.dx-erow')).toHaveLength(1)
    expect(w.find('.dx-erow').text()).toContain('Sem doc')

    await w.findAll('.dx-chipf')[2].trigger('click') // Com avisos
    expect(w.findAll('.dx-erow')).toHaveLength(1)
    expect(w.find('.dx-erow').text()).toContain('Sem doc')
  })
})

// ---------------------------------------------------------------------------------------------------------------------
// Sem validação: leitor comum, visão Vigente e retratos. `validation` nula NÃO é "zero pendências": nada de cartão de
// preparo, asterisco nem "obrigatório para fechar revisão", e campo vazio é "—". (Bloqueio da validação final do Designer.)
// ---------------------------------------------------------------------------------------------------------------------
describe('Sem validação (leitor comum, Vigente e retratos)', () => {
  const flowProps = (over: Record<string, unknown> = {}) => ({
    item: sampleItem(), profile: sampleProfile(), validation: null as DocValidation | null, editable: false, isCurrentView: true,
    elementCount: 5, activityCounts: { done: 2, total: 2 }, ...over,
  })
  const mountFlow = (over: Record<string, unknown> = {}) => mount(DocFlowPanel, { props: flowProps(over), global: { stubs: { RouterLink: RouterLinkStub } } })
  const field = (w: ReturnType<typeof mountFlow>, label: string) => w.findAll('.tm-field').find((f) => f.find('label').text().startsWith(label))!

  it('DocFlowPanel: sem o cartão "Para fechar revisão", sem asterisco e sem a tag de obrigatório', () => {
    const w = mountFlow()
    expect(w.find('.dx-prog').exists()).toBe(false)
    expect(w.text()).not.toContain('Para fechar revisão')
    expect(w.text()).not.toContain('obrigatório para fechar revisão')
    expect(w.find('.tm-req').exists()).toBe(false)
    expect(w.text()).toContain('Revisão vigente · somente leitura') // o que vale para leitura continua
  })

  it('DocFlowPanel: campo vazio vira "—", sem "Não informado (obrigatório…)" nem destaque de faltante', () => {
    const w = mountFlow({ profile: { ...sampleProfile(), objective: '', scope: '' }, item: { ...sampleItem(), owner: null } })
    for (const label of ['Objetivo do processo', 'Escopo', 'Dono do processo']) {
      const v = field(w, label).find('.dx-ro-val')
      expect(v.text(), label).toBe('—')
      expect(v.classes(), label).not.toContain('miss')
    }
    expect(w.text()).not.toContain('Não informado (obrigatório')
    expect(w.text()).not.toContain('Não definido (obrigatório')
  })

  it('DocFlowPanel: com validação do rascunho (mesmo em leitura) o vocabulário de preparo continua, porque ali é verdade', () => {
    const w = mountFlow({ validation: { blockers: [], warnings: [] }, isCurrentView: false, profile: { ...sampleProfile(), objective: '' } })
    expect(w.find('.dx-prog').exists()).toBe(true)
    expect(w.text()).toContain('Para fechar revisão')
    expect(w.text()).toContain('Pronto')
    expect(field(w, 'Objetivo do processo').find('.tm-req').exists()).toBe(true)
    expect(field(w, 'Objetivo do processo').find('.dx-ro-val').text()).toBe('Não informado (obrigatório para fechar revisão)')
  })

  it('DocFlowPanel: a próxima revisão sai em dd/mm/aaaa e o fluxo executável pelo nome (a chave só se ele não estiver na lista)', () => {
    const w = mountFlow({ profile: { ...sampleProfile(), nextReviewOn: '2027-01-15', executableKey: 'compra' } })
    expect(field(w, 'Próxima revisão em').find('.dx-ro-val').text()).toBe('15/01/2027')
    expect(field(w, 'Fluxo executável correspondente').find('.dx-ro-val').text()).toBe('Solicitação de compra')

    const arquivado = mountFlow({ profile: { ...sampleProfile(), nextReviewOn: null, executableKey: 'fluxo_arquivado' } })
    expect(field(arquivado, 'Próxima revisão em').find('.dx-ro-val').text()).toBe('—')
    expect(field(arquivado, 'Fluxo executável correspondente').find('.dx-ro-val').text()).toBe('fluxo_arquivado')

    const nenhum = mountFlow({ profile: { ...sampleProfile(), executableKey: null } })
    expect(field(nenhum, 'Fluxo executável correspondente').find('.dx-ro-val').text()).toBe('Nenhum')
  })

  const elProps = (over: Record<string, unknown> = {}) => ({
    info: elInfo({ documentation: '' }), doc: {}, inheritedLaneName: null, validation: null as DocValidation | null, editable: false,
    prevElement: null, nextElement: null, ...over,
  })
  const mountEl = (over: Record<string, unknown> = {}) => mount(DocElementPanel, { props: elProps(over), global: { stubs: { RouterLink: RouterLinkStub } } })

  it('DocElementPanel: atividade sem descrição nem responsável mostra "—", sem asterisco nem tag', () => {
    const w = mountEl()
    expect(w.find('.tm-req').exists()).toBe(false)
    expect(w.find('.dx-reqtag').exists()).toBe(false)
    expect(w.text()).not.toContain('Não informado')
    const resp = w.findAll('.tm-field').find((f) => f.find('label').text().startsWith('Responsável'))!
    expect(resp.find('.dx-ro').text()).toBe('—')
    expect(resp.find('.dx-ro').classes()).not.toContain('miss')
  })

  it('DocElementPanel: no rascunho em leitura (há validação) o obrigatório continua, porque ali é verdade', () => {
    const w = mountEl({ validation: { blockers: [], warnings: [] } })
    expect(w.findAll('.tm-req')).toHaveLength(2) // Descrição e Responsável
    expect(w.text()).toContain('Não informado (obrigatório para fechar revisão)')
    expect(w.text()).toContain('Não informado (obrigatório)')
  })

  it('DocElementPanel: documentos e links são clicáveis (http/https e documento); javascript: nunca vira link', () => {
    const w = mountEl({
      doc: {
        docs: [
          { title: 'Política de compras', kind: 'link', ref: 'https://intranet.exemplo.com/politica' },
          { title: 'Script malicioso', kind: 'link', ref: 'javascript:alert(1)' },
          { title: 'Homologação de fornecedores', kind: 'document', ref: 'homologacao_fornecedores' },
          { title: 'Manual de compras', kind: 'knowledge', ref: '/docs/compras' },
        ],
      },
    })
    const items = w.findAll('.dx-links li')
    expect(items).toHaveLength(4)

    const ext = items[0].find('a')
    expect(ext.attributes('href')).toBe('https://intranet.exemplo.com/politica')
    expect(ext.attributes('target')).toBe('_blank')
    expect(ext.attributes('rel')).toContain('noopener')

    expect(items[1].find('a').exists()).toBe(false) // o texto aparece, o endereço não vira href
    expect(items[1].text()).toContain('Script malicioso')
    expect(w.html()).not.toContain('javascript:')

    expect(items[2].findComponent(RouterLinkStub).props('to')).toEqual({ name: 'doc-flow', params: { flowKey: 'homologacao_fornecedores' } })
    expect(items[3].find('a').exists()).toBe(false) // Base de conhecimento: sem rota própria, fica só o texto

    expect(items.map((li) => li.find('small').text())).toEqual(['Link', 'Link', 'Documento', 'Base de conhecimento'])
  })
})

// ---------------------------------------------------------------------------------------------------------------------
// Front-end 4: foco pedido pela faixa ("Editar", "Falta preencher", lápis) e pelo "Corrigir" da aba Validação. O painel
// pode montar DEPOIS do pedido (outra aba, dock recolhido, elemento selecionado), o campo pode surgir um instante depois
// (Visualizar para Editar) e o pedido vale uma vez: o painel avisa (`focusDone`) e o pai o zera. jsdom não tem layout nem
// rolagem de verdade: o resto (contorno visível, rolagem real) se confere ao vivo.
// ---------------------------------------------------------------------------------------------------------------------
describe('DocFlowPanel: foco pedido por campo', () => {
  const scrollIntoView = vi.fn()
  const reduceMotion = (reduce: boolean) =>
    Object.defineProperty(window, 'matchMedia', { configurable: true, writable: true, value: (q: string) => ({ matches: reduce, media: q }) })
  const panelProps = (over: Record<string, unknown> = {}) => ({
    item: sampleItem(), profile: sampleProfile(), validation: { canClose: false, blockers: [], warnings: [] } as DocValidation,
    editable: true, isCurrentView: false, elementCount: 5, activityCounts: { done: 2, total: 2 }, ...over,
  })
  const mountPanel = (over: Record<string, unknown> = {}) =>
    mount(DocFlowPanel, { props: panelProps(over), attachTo: document.body, global: { stubs: { RouterLink: RouterLinkStub } } })
  const activeId = () => (document.activeElement as HTMLElement | null)?.id ?? ''
  const section = (w: ReturnType<typeof mountPanel>, i: number) => w.findAll('details.dx-sec')[i].element as HTMLDetailsElement
  const semPermissao = () => ({ ...sampleItem().permissions, canManageAccess: false })

  beforeEach(() => {
    scrollIntoView.mockReset()
    Element.prototype.scrollIntoView = scrollIntoView
    reduceMotion(false)
  })
  afterEach(() => {
    vi.useRealTimers()
    document.body.innerHTML = ''
    delete (Element.prototype as { scrollIntoView?: unknown }).scrollIntoView
    delete (window as { matchMedia?: unknown }).matchMedia
  })

  it.each([
    ['objective', 'doc-fld-objective'],
    ['scope', 'doc-fld-scope'],
    ['code', 'doc-fld-code'],
  ])('pedido presente na montagem (outra aba, dock recolhido, elemento selecionado) foca %s e avisa uma vez', (field, id) => {
    const w = mountPanel({ focusField: { field, n: 1 } })
    expect(activeId()).toBe(id)
    expect(w.emitted('focusDone')).toHaveLength(1)
    w.unmount()
  })

  it('painel já montado: um pedido novo foca o campo, abre a seção recolhida e avisa', async () => {
    const w = mountPanel()
    expect(w.emitted('focusDone')).toBeUndefined()
    const objetivoEEscopo = section(w, 1)
    objetivoEEscopo.open = false
    await w.setProps({ focusField: { field: 'scope', n: 1 } })
    expect(objetivoEEscopo.open).toBe(true)
    expect(activeId()).toBe('doc-fld-scope')
    expect(w.emitted('focusDone')).toHaveLength(1)
    w.unmount()
  })

  it('o campo que só existe em modo Editar é focado assim que surge (Visualizar para Editar)', async () => {
    vi.useFakeTimers()
    const w = mountPanel({ editable: false, focusField: { field: 'objective', n: 1 } })
    expect(activeId()).toBe('') // em leitura o campo ainda não existe
    expect(w.emitted('focusDone')).toBeUndefined()
    await w.setProps({ editable: true })
    await vi.advanceTimersByTimeAsync(100)
    expect(activeId()).toBe('doc-fld-objective')
    expect(w.emitted('focusDone')).toHaveLength(1)
    w.unmount()
  })

  it('dono definido: o foco vai ao botão Trocar e a seção Responsáveis, que vem fechada, abre', () => {
    const fechada = mountPanel()
    expect(section(fechada, 2).open).toBe(false)
    fechada.unmount()

    const w = mountPanel({ focusField: { field: 'owner', n: 1 } })
    expect(section(w, 2).open).toBe(true)
    expect(activeId()).toBe('doc-fld-owner-change')
    expect(w.emitted('focusDone')).toHaveLength(1)
    w.unmount()
  })

  it('sem dono, quem pode defini-lo cai no campo de busca do dono', () => {
    const w = mountPanel({ item: { ...sampleItem(), owner: null }, focusField: { field: 'owner', n: 1 } })
    expect(activeId()).toBe('doc-fld-owner')
    w.unmount()
  })

  it('rolagem suave, ou automática quando a pessoa pede menos movimento', () => {
    const a = mountPanel({ focusField: { field: 'objective', n: 1 } })
    expect(scrollIntoView).toHaveBeenLastCalledWith({ block: 'center', behavior: 'smooth' })
    a.unmount()

    reduceMotion(true)
    const b = mountPanel({ focusField: { field: 'objective', n: 2 } })
    expect(scrollIntoView).toHaveBeenLastCalledWith({ block: 'center', behavior: 'auto' })
    b.unmount()
  })

  it('o pedido vale uma vez: depois de atendido o pai o zera e nem um novo desenho nem uma nova montagem roubam o foco', async () => {
    const w = mountPanel({ focusField: { field: 'objective', n: 1 } })
    expect(w.emitted('focusDone')).toHaveLength(1)

    await w.setProps({ focusField: null }) // o pai zera o pedido
    ;(document.getElementById('doc-fld-name') as HTMLElement).focus()
    await w.setProps({ elementCount: 6 }) // qualquer novo desenho
    expect(activeId()).toBe('doc-fld-name')
    expect(w.emitted('focusDone')).toHaveLength(1)
    w.unmount()

    // voltar à aba Fluxo mais tarde monta o painel de novo, agora sem pedido
    const outra = mountPanel()
    expect(activeId()).toBe('')
    expect(outra.emitted('focusDone')).toBeUndefined()
    outra.unmount()
  })

  it('pedido sem campo correspondente desiste sem erro e avisa, para o pai zerá-lo', async () => {
    vi.useFakeTimers()
    const w = mountPanel({ focusField: { field: 'campo_que_nao_existe', n: 1 } })
    expect(w.emitted('focusDone')).toBeUndefined()
    await vi.advanceTimersByTimeAsync(800)
    expect(w.emitted('focusDone')).toHaveLength(1)
    expect(document.activeElement).toBe(document.body)
    w.unmount()
  })

  it('painel que sai antes de atender avisa uma vez, para o pedido não ficar guardado', async () => {
    vi.useFakeTimers()
    const w = mountPanel({ focusField: { field: 'campo_que_nao_existe', n: 1 } })
    w.unmount()
    expect(w.emitted('focusDone')).toHaveLength(1)
    await vi.advanceTimersByTimeAsync(2000)
    expect(w.emitted('focusDone')).toHaveLength(1) // a tentativa cancelada não avisa de novo
  })

  it('dono sem permissão de defini-lo: a dica manda pedir a um administrador, só em edição e só sem dono', () => {
    const a = mountPanel({ item: { ...sampleItem(), owner: null, permissions: semPermissao() } })
    expect(a.text()).toContain('Não definido (obrigatório para fechar revisão)')
    expect(a.text()).toContain('Peça a um administrador para definir.')
    expect(a.find('#doc-fld-owner').exists()).toBe(false)
    a.unmount()

    const comDono = mountPanel({ item: { ...sampleItem(), permissions: semPermissao() } })
    expect(comDono.text()).not.toContain('Peça a um administrador')
    comDono.unmount()

    const admin = mountPanel({ item: { ...sampleItem(), owner: null } }) // pode definir: tem o seletor, não a dica
    expect(admin.text()).not.toContain('Peça a um administrador')
    expect(admin.find('#doc-fld-owner').exists()).toBe(true)
    admin.unmount()

    const leitura = mountPanel({ editable: false, item: { ...sampleItem(), owner: null, permissions: semPermissao() } })
    expect(leitura.text()).not.toContain('Peça a um administrador')
    leitura.unmount()
  })

  it('dono sem permissão de defini-lo: o pedido de foco do Dono cai no bloco de leitura, uma vez, com nome e descrição acessíveis', () => {
    // o "Corrigir" da Validação não pode deixar o foco no corpo da página: o botão clicado sai junto com a aba
    const w = mountPanel({ item: { ...sampleItem(), owner: null, permissions: semPermissao() }, focusField: { field: 'owner', n: 1 } })
    const bloco = document.getElementById('doc-fld-owner-ro')!
    expect(bloco).not.toBeNull()
    expect(activeId()).toBe('doc-fld-owner-ro')
    expect(w.emitted('focusDone')).toHaveLength(1)
    expect(w.find('#doc-fld-owner').exists()).toBe(false)
    expect(w.find('#doc-fld-owner-change').exists()).toBe(false)

    // nome = o rótulo "Dono do processo"; descrição = a dica "Peça a um administrador para definir."
    expect(bloco.getAttribute('role')).toBe('group')
    expect(bloco.getAttribute('tabindex')).toBe('-1')
    const nome = document.getElementById(bloco.getAttribute('aria-labelledby')!)
    const descricao = document.getElementById(bloco.getAttribute('aria-describedby')!)
    expect(nome?.textContent).toContain('Dono do processo')
    expect(descricao?.textContent?.trim()).toBe('Peça a um administrador para definir.')
    expect(bloco.textContent).toContain('Não definido')
    w.unmount()
  })

  it('o bloco de leitura do Dono só é alvo para quem edita sem poder definir o dono', () => {
    // com dono e sem permissão: também é alvo (o pedido não fica no corpo), mas não há dica para descrever
    const comDono = mountPanel({ item: { ...sampleItem(), permissions: semPermissao() } })
    const bloco = document.getElementById('doc-fld-owner-ro')!
    expect(bloco.getAttribute('aria-labelledby')).toBe('doc-fld-owner-label')
    expect(bloco.hasAttribute('aria-describedby')).toBe(false)
    expect(bloco.textContent?.trim()).toBe('Carlos Lima')
    comDono.unmount()

    // quem pode definir o dono tem o seletor: não há bloco
    const admin = mountPanel({ item: { ...sampleItem(), owner: null } })
    expect(document.getElementById('doc-fld-owner-ro')).toBeNull()
    admin.unmount()

    // em leitura o bloco é só texto: sem id, sem tabindex, sem role e sem nome ou descrição própria
    const leitura = mountPanel({ editable: false, item: { ...sampleItem(), owner: null, permissions: semPermissao() } })
    expect(document.getElementById('doc-fld-owner-ro')).toBeNull()
    const dono = leitura.findAll('.tm-field').find((f) => f.find('label').text().startsWith('Dono do processo'))!
    const texto = dono.find('.dx-ro-val')
    expect(texto.attributes('id')).toBeUndefined()
    expect(texto.attributes('tabindex')).toBeUndefined()
    expect(texto.attributes('role')).toBeUndefined()
    expect(texto.attributes('aria-labelledby')).toBeUndefined()
    expect(texto.attributes('aria-describedby')).toBeUndefined()
    leitura.unmount()
  })
})
