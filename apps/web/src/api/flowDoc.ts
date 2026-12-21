import { api, apiBlob, ApiError, setEditSession } from './http'
import { holdEdit, releaseDraftEdit, tabSessionId } from '@/composables/useEditLock'
import { useSession } from '@/stores/session'
import type {
  DocAccess, DocCounts, DocCreateBody, DocDiff, DocDraft, DocDraftPatch, DocDraftSaved, DocElement, DocHistoryArea, DocHistoryDetail, DocHistoryItem, DocHistoryPage, DocHistoryResult, DocItem, DocListParams, DocPermissions, DocProfile, DocRestorePreview, DocRevision, DocRevisionSnapshot, DocState, DocValidation, PersonRef, ReviewerRef,
} from '@/components/flowdoc/types'
import { EMPTY_DOC_XML, SAMPLE_DOC_XML } from './flowDocSample'
import { mockValidate, parseNodes } from './flowDocMockValidator'
import { bpmnTypeLabel } from '@/components/flowdoc/docPaletteData'

export interface TakeEditOptions {
  sessionId?: string
  takeover?: boolean
  resumeSessionId?: string | null
}

/**
 * Camada de API do N37 (/api/v1/doc-flows). O contrato é o do Dev Back-end (artifacts/dev-back-end/doc-flows-contrato
 * e apps/api/openapi.yaml), implementado no Back-end 1 (catálogo, rascunho, trava, validação e histórico) e no
 * Back-end 2 (vigente, revisões, comparação, controle de acesso e PDF). As ações que mudam a situação do documento
 * (fechar, aprovar, devolver, retirar, acesso) devolvem o item atualizado em `flow`, para a tela não precisar reler.
 */
export interface FlowDocApi {
  list(params?: DocListParams): Promise<{ data: DocItem[]; meta: { counts: DocCounts } }>
  get(key: string): Promise<DocItem>
  create(body: DocCreateBody): Promise<DocItem>
  patch(key: string, body: { name?: string; area?: string; icon?: string | null; summary?: string | null }): Promise<DocItem>
  archive(key: string): Promise<DocItem>
  unarchive(key: string): Promise<DocItem>
  pin(key: string, on: boolean): Promise<void>
  remove(key: string): Promise<void>
  draft(key: string): Promise<DocDraft>
  saveDraft(key: string, patch: DocDraftPatch): Promise<DocDraftSaved>
  validation(key: string): Promise<DocValidation>
  getEdit(key: string): Promise<DocDraft['edit']>
  takeEdit(key: string, opts?: TakeEditOptions): Promise<DocDraft['edit']>
  renewEdit(key: string, sessionId?: string): Promise<DocDraft['edit']>
  watchEdit(key: string, enabled: boolean): Promise<void>
  releaseEdit(key: string): Promise<void>
  discardOrphan(key: string, elementId: string): Promise<void>
  // BE2: vigente, revisões, comparação, acesso, histórico e PDF (texto)
  current(key: string): Promise<DocRevisionSnapshot>
  revisions(key: string): Promise<{ data: DocRevision[] }>
  revision(key: string, number: number): Promise<DocRevisionSnapshot>
  requestRevision(key: string, body: { title: string; reviewer: { type: 'user' | 'group'; id: string } }): Promise<{ revision: DocRevision; flow: DocItem }>
  approveRevision(key: string, number: number, comment?: string): Promise<{ revision: DocRevision; flow: DocItem }>
  returnRevision(key: string, number: number, comment: string): Promise<{ revision: DocRevision; flow: DocItem }>
  withdrawRevision(key: string, number: number): Promise<{ revision: DocRevision; flow: DocItem }>
  draftFromRevision(key: string, number: number): Promise<DocDraft>
  compare(key: string, from: string, to: string): Promise<DocDiff>
  access(key: string): Promise<DocAccess>
  saveAccess(key: string, body: Partial<{ ownerId: string | null; editors: string[]; reviewers: { type: 'user' | 'group'; id: string }[]; readers: 'all' | { groupIds: string[] } }>): Promise<{ access: DocAccess; flow: DocItem }>
  history(key: string, params?: { area?: DocHistoryArea | ''; userId?: string; from?: string; q?: string; limit?: number; cursor?: string | null }): Promise<DocHistoryPage>
  historyDetail(key: string, id: string): Promise<DocHistoryDetail>
  historyUndo(key: string, id: string): Promise<DocHistoryResult>
  historyRestorePreview(key: string, id: string): Promise<DocRestorePreview>
  historyRestore(key: string, id: string): Promise<DocHistoryResult>
  pdf(key: string, revision: string): Promise<{ blob: Blob; fileName: string | null }>
}

const base = (key: string) => `/doc-flows/${encodeURIComponent(key)}`

const realApi: FlowDocApi = {
  list: (params = {}) => api('/doc-flows', { query: { area: params.area, state: params.state, q: params.q, archived: params.archived ? 1 : undefined } }),
  get: async (key) => (await api<{ flow: DocItem }>(base(key))).flow,
  create: async (body) => (await api<{ flow: DocItem }>('/doc-flows', { method: 'POST', body })).flow,
  patch: async (key, body) => (await api<{ flow: DocItem }>(base(key), { method: 'PATCH', body })).flow,
  archive: async (key) => (await api<{ flow: DocItem }>(`${base(key)}/archive`, { method: 'POST' })).flow,
  unarchive: async (key) => (await api<{ flow: DocItem }>(`${base(key)}/unarchive`, { method: 'POST' })).flow,
  pin: (key, on) => api(`${base(key)}/pin`, { method: on ? 'PUT' : 'DELETE' }),
  remove: (key) => api(base(key), { method: 'DELETE', query: { confirm: key } }),
  draft: (key) => api(`${base(key)}/draft`),
  saveDraft: (key, patch) => api(`${base(key)}/draft`, { method: 'PATCH', body: patch }),
  validation: (key) => api(`${base(key)}/validation`),
  getEdit: async (key) => (await api<{ edit: DocDraft['edit'] }>(`${base(key)}/edit-lock`)).edit,
  takeEdit: async (key, opts = {}) => {
    const sessionId = opts.sessionId ?? tabSessionId()
    const body: Record<string, unknown> = { sessionId }
    if (opts.takeover) body.takeover = true
    if (opts.resumeSessionId) body.resumeSessionId = opts.resumeSessionId
    const edit = (await api<{ edit: DocDraft['edit'] }>(`${base(key)}/edit-lock`, { method: 'POST', body })).edit
    if (edit?.mine) {
      setEditSession(sessionId)
      holdEdit(base(key))
    }
    return edit
  },
  renewEdit: async (key, sessionId = tabSessionId()) => {
    const edit = (await api<{ edit: DocDraft['edit'] }>(`${base(key)}/edit-lock/renew`, { method: 'POST', body: { sessionId } })).edit
    if (edit?.mine) setEditSession(sessionId)
    return edit
  },
  watchEdit: (key, enabled) => api(`${base(key)}/edit-lock/watch`, { method: 'POST', body: { enabled } }),
  releaseEdit: async (key) => {
    await releaseDraftEdit(base(key))
  },
  discardOrphan: (key, elementId) => api(`${base(key)}/orphans/${encodeURIComponent(elementId)}`, { method: 'DELETE' }),
  current: (key) => api(`${base(key)}/current`),
  revisions: (key) => api(`${base(key)}/revisions`),
  revision: (key, number) => api(`${base(key)}/revisions/${number}`),
  requestRevision: (key, body) => api(`${base(key)}/revisions`, { method: 'POST', body }),
  approveRevision: (key, number, comment) => api(`${base(key)}/revisions/${number}/approve`, { method: 'POST', body: { comment: comment || null } }),
  returnRevision: (key, number, comment) => api(`${base(key)}/revisions/${number}/return`, { method: 'POST', body: { comment } }),
  withdrawRevision: (key, number) => api(`${base(key)}/revisions/${number}/withdraw`, { method: 'POST' }),
  draftFromRevision: (key, number) => api(`${base(key)}/revisions/${number}/draft`, { method: 'POST' }),
  compare: (key, from, to) => api(`${base(key)}/compare`, { query: { from, to } }),
  access: async (key) => (await api<{ access: DocAccess }>(`${base(key)}/access`)).access,
  saveAccess: (key, body) => api(`${base(key)}/access`, { method: 'PUT', body }),
  history: (key, params = {}) => api(`${base(key)}/history`, { query: { area: params.area || undefined, userId: params.userId || undefined, from: params.from, q: params.q || undefined, limit: params.limit ?? 30, cursor: params.cursor ?? undefined } }),
  historyDetail: (key, id) => api(`${base(key)}/history/${encodeURIComponent(id)}`),
  historyUndo: (key, id) => api(`${base(key)}/history/${encodeURIComponent(id)}/undo`, { method: 'POST' }),
  historyRestorePreview: (key, id) => api(`${base(key)}/history/${encodeURIComponent(id)}/restore-preview`),
  historyRestore: (key, id) => api(`${base(key)}/history/${encodeURIComponent(id)}/restore`, { method: 'POST' }),
  pdf: (key, revision) => apiBlob(`${base(key)}/pdf`, { revision }),
}

// ---------------------------------------------------------------------------------------------------------------
// Simulação (dados do protótipo aprovado). Nenhum dado real.
// ---------------------------------------------------------------------------------------------------------------
export const MOCK_PEOPLE: Record<string, PersonRef> = {
  marina: { id: 'u-marina', name: 'Marina Souza' },
  rafael: { id: 'u-rafael', name: 'Rafael Nunes' },
  helena: { id: 'u-helena', name: 'Helena Prado' },
  carlos: { id: 'u-carlos', name: 'Carlos Lima' },
  patricia: { id: 'u-patricia', name: 'Patrícia Alves' },
  juliana: { id: 'u-juliana', name: 'Juliana Costa' },
}
const P = MOCK_PEOPLE

export const MOCK_GROUPS = [
  { id: 'g-compras', name: 'Compras' },
  { id: 'g-financeiro', name: 'Financeiro · Aprovadores' },
  { id: 'g-bpm', name: 'BPM' },
]

interface MockRevisionRecord {
  revision: DocRevision
  xml: string
  profile: DocProfile
  elements: Record<string, DocElement>
}

interface MockSnapshot { xml: string; profile: DocProfile; elements: Record<string, DocElement> }

interface MockHistoryRecord {
  item: DocHistoryItem
  changes: DocHistoryDetail['changes']
  /** estado do rascunho ANTES desta alteração: é o que "Desfazer" devolve */
  snapshot: MockSnapshot
}

const NO_UNDO_REASON = 'Esta entrada é só um registro; não há o que desfazer.'
const KIND_BY_AREA: Record<string, string> = { diagram: 'doc_diagram_saved', doc: 'doc_profile_saved', elems: 'doc_element_saved', edit: 'edit_acquired' }

/** Evento do histórico no formato do servidor (mesmo do editor executável); `edit` é só registro. */
function histEvent(o: Pick<DocHistoryItem, 'id' | 'seq' | 'at' | 'user' | 'area' | 'summary'> & Partial<DocHistoryItem>): DocHistoryItem {
  const registry = o.area === 'edit'
  return {
    kind: KIND_BY_AREA[o.area] ?? o.area, targetKey: null, targetLabel: null, undone: false, undoneBy: null, reverts: null, restoredTo: null, canUndo: !registry, cannotUndoReason: registry ? NO_UNDO_REASON : null, origin: 'user', agent: null, ...o,
  }
}

interface MockDoc {
  item: Omit<DocItem, 'permissions' | 'states'>
  xml: string
  profile: DocProfile
  elements: Record<string, DocElement>
  orphans: DocDraft['orphans']
  draftVersion: number
  revisions: MockRevisionRecord[]
  access: DocAccess
  history: MockHistoryRecord[]
}

const emptyProfile = (): DocProfile => ({
  objective: '', scope: '', trigger: '', outputs: '', involvedAreas: [], systems: [], rules: '', kpis: '', risks: [], glossary: [], related: [],
  executableKey: null, mapping: null, code: null, nextReviewOn: null, tags: [],
})

const clone = <T>(v: T): T => JSON.parse(JSON.stringify(v))

function seedItem(o: Partial<MockDoc['item']> & { key: string; name: string; area: string }): MockDoc['item'] {
  return {
    summary: null, icon: null, code: null, mapping: null, owner: null, tags: [], current: null, pending: null, returned: null, draftChanged: true,
    editing: null, pinned: false, archivedAt: null, updatedAt: '2026-12-18T11:42:00-03:00', ...o,
  }
}

function seed(): Map<string, MockDoc> {
  const docs = new Map<string, MockDoc>()
  const add = (item: MockDoc['item'], extra: Partial<MockDoc> = {}) => {
    const profile: DocProfile = extra.profile ?? { ...emptyProfile(), code: item.code, mapping: item.mapping, tags: item.tags }
    const xml = extra.xml ?? EMPTY_DOC_XML
    const elements = extra.elements ?? {}
    const defaultRevs: MockRevisionRecord[] = []
    if (item.current) {
      defaultRevs.push({
        revision: {
          number: item.current.number, status: 'current', title: item.current.title,
          author: item.owner ?? P.marina, reviewer: { type: 'user', ...item.current.approvedBy },
          requestedAt: item.current.approvedAt, area: item.area, hash: `sha256-rev-${item.current.number}`,
          decision: { by: item.current.approvedBy, at: item.current.approvedAt, comment: 'Aprovada sem ressalvas.' },
          supersededBy: null,
        },
        xml, profile: clone(profile), elements: clone(elements),
      })
    }
    if (item.pending) {
      defaultRevs.unshift({
        revision: {
          number: item.pending.number, status: 'pending', title: item.pending.title,
          author: item.pending.author, reviewer: item.pending.reviewer,
          requestedAt: item.pending.requestedAt, area: item.area, hash: `sha256-rev-${item.pending.number}`,
          decision: null, supersededBy: null,
        },
        xml, profile: clone(profile), elements: clone(elements),
      })
    }
    docs.set(item.key, {
      item, xml, profile, elements, orphans: [], draftVersion: 1,
      revisions: extra.revisions ?? defaultRevs,
      access: extra.access ?? {
        ownerId: item.owner?.id ?? null, owner: item.owner,
        editors: [],
        reviewers: [{ type: 'user', ...P.rafael }, { type: 'group', id: 'g-financeiro', name: 'Financeiro · Aprovadores' }],
        readers: 'all',
      },
      history: extra.history ?? [],
      ...extra,
    })
  }
  const cur = (number: number, approvedAt: string, by = P.rafael) => ({ number, title: `Revisão ${number}`, approvedAt, approvedBy: by })

  const compraProfile: DocProfile = {
    ...emptyProfile(), code: 'POP-COM-001', mapping: 'as-is', nextReviewOn: '2027-06-12', tags: ['compras', 'suprimentos', 'alçada'],
    objective: 'Garantir que toda compra de materiais seja solicitada, cotada, aprovada na alçada correta e recebida com conferência fiscal.',
    scope: 'Começa quando a área requisitante identifica a necessidade e termina com o recebimento conferido no ERP. Não cobre compras de serviços nem importações.',
    involvedAreas: ['Financeiro', 'Almoxarifado'], trigger: 'Necessidade de material identificada pela área requisitante.', outputs: 'Material recebido e conferido; pedido registrado no ERP.',
    systems: ['ERP TMSA', 'Portal do fornecedor'], rules: 'NORMA-COM-07 · Alçada de compras; Política de compras 2026.', kpis: 'Prazo médio de compra: 7 dias · Compras emergenciais: até 3%.',
    risks: [{ risk: 'Compra sem aprovação na alçada', control: 'Bloqueio automático do pedido no ERP' }, { risk: 'Fornecedor fora da base homologada', control: 'Cotação só com fornecedores homologados' }],
    glossary: [{ term: 'Alçada', definition: 'Limite de valor que cada cargo pode aprovar.' }, { term: 'Mapa de cotação', definition: 'Quadro comparativo das propostas recebidas.' }],
    related: [{ title: 'POP-COM-002 · Homologação de fornecedores', kind: 'document', ref: 'homologacao_fornecedores' }, { title: 'Política de compras 2026', kind: 'knowledge', ref: '' }],
  }
  const compraElements: Record<string, DocElement> = {
    t1: { inputs: 'Necessidade validada pela chefia', outputs: 'Solicitação de compra registrada', systems: ['ERP TMSA'], rules: 'Toda solicitação exige centro de custo e justificativa.', reference: 'Até 1 dia útil após a necessidade' },
    t3: { responsible: 'Gerente financeiro', inputs: 'Mapa de cotação', outputs: 'Compra aprovada', systems: ['ERP TMSA'], rules: 'Alçada: compras acima de R$ 10 mil exigem a aprovação do gerente financeiro.', risks: 'Compra sem aprovação na alçada correta', controls: 'Bloqueio do pedido no ERP sem aprovação', evidence: 'Trilha de aprovação no ERP', reference: 'Até 2 dias úteis' },
    t5: { inputs: 'Nota fiscal; pedido de compra', outputs: 'Recebimento registrado no ERP', systems: ['ERP TMSA'], rules: 'Divergência acima de 2% bloqueia o recebimento até a correção pelo fornecedor (NORMA-COM-07).', risks: 'Pagamento de item não recebido', controls: 'Conferência dupla por amostragem', evidence: 'Relatório de conferência (ERP)', reference: 'Até 2 dias úteis após a entrega', docs: [{ title: 'Instrução de trabalho IT-COM-12', kind: 'knowledge', ref: '' }], notes: 'Notas de serviço seguem o fluxo do Financeiro.' },
  }

  add(seedItem({
    key: 'solicitacao_compra_materiais', name: 'Solicitação de compra de materiais', area: 'Compras', icon: 'shopping-cart', code: 'POP-COM-001', mapping: 'as-is', owner: P.marina,
    summary: 'Da identificação da necessidade à conferência da nota fiscal, com alçada de aprovação por valor.', tags: ['compras', 'suprimentos', 'alçada'], pinned: true,
    current: cur(4, '2026-12-12T15:00:00-03:00'),
    pending: { number: 5, title: 'Alçada por valor e conferência da nota', requestedAt: '2026-12-17T16:10:00-03:00', author: P.marina, reviewer: { type: 'user', ...P.rafael } },
    editing: { user: P.marina, mine: true, since: '2026-12-18T10:32:00-03:00' },
  }), {
    xml: SAMPLE_DOC_XML,
    profile: compraProfile,
    elements: compraElements,
    orphans: [{ elementId: 'old_t', name: 'Revisar pedido', type: 'userTask', removedAt: '2026-12-17T16:05:00-03:00', element: { description: 'Revisão do pedido antes do envio.' } }],
    draftVersion: 14,
    revisions: [
      {
        revision: { number: 5, status: 'pending', title: 'Alçada por valor e conferência da nota', author: P.marina, reviewer: { type: 'user', ...P.rafael }, requestedAt: '2026-12-17T16:10:00-03:00', area: 'Compras', hash: 'sha256-r5-a9c8e1', decision: null, supersededBy: null },
        xml: SAMPLE_DOC_XML, profile: clone(compraProfile), elements: clone(compraElements),
      },
      {
        revision: { number: 4, status: 'current', title: 'Inclui recebimento físico e divergência de 2%', author: P.marina, reviewer: { type: 'user', ...P.rafael }, requestedAt: '2026-12-12T11:20:00-03:00', area: 'Compras', hash: 'sha256-r4-f3b210', decision: { by: P.rafael, at: '2026-12-12T15:00:00-03:00', comment: 'Alinhado à NORMA-COM-07.' }, supersededBy: null },
        xml: SAMPLE_DOC_XML, profile: clone({ ...compraProfile, kpis: 'Prazo médio de compra: 8 dias.' }), elements: clone(compraElements),
      },
      {
        revision: { number: 3, status: 'returned', title: 'Ajuste na aprovação do Financeiro', author: P.carlos, reviewer: { type: 'user', ...P.rafael }, requestedAt: '2026-12-08T09:10:00-03:00', area: 'Compras', hash: 'sha256-r3-18de92', decision: { by: P.rafael, at: '2026-12-08T14:40:00-03:00', comment: 'Faltou descrever o limite de divergência na conferência da nota fiscal.' }, supersededBy: null },
        xml: SAMPLE_DOC_XML, profile: clone(compraProfile), elements: clone(compraElements),
      },
      {
        revision: { number: 2, status: 'withdrawn', title: 'Rascunho preliminar de alçada', author: P.marina, reviewer: { type: 'user', ...P.helena }, requestedAt: '2026-11-28T16:00:00-03:00', area: 'Compras', hash: 'sha256-r2-91ab44', decision: null, supersededBy: null },
        xml: SAMPLE_DOC_XML, profile: clone(compraProfile), elements: clone(compraElements),
      },
      {
        revision: { number: 1, status: 'superseded', title: 'Versão inicial homologada', author: P.marina, reviewer: { type: 'user', ...P.helena }, requestedAt: '2026-10-15T10:00:00-03:00', area: 'Compras', hash: 'sha256-r1-004c71', decision: { by: P.helena, at: '2026-10-16T09:30:00-03:00', comment: 'Primeira revisão oficial.' }, supersededBy: 4 },
        xml: SAMPLE_DOC_XML, profile: clone(compraProfile), elements: clone(compraElements),
      },
    ],
    history: [
      {
        item: histEvent({ id: 'h-104', seq: 104, at: '2026-12-18T11:42:00-03:00', user: P.marina, area: 'elems', summary: 'Alterou a documentação do elemento Conferir nota e receber.', targetKey: 't5', targetLabel: 'Conferir nota e receber' }),
        changes: [{ label: 'Regras de negócio', before: 'Conferir a nota contra o pedido de compra.', after: 'Divergência acima de 2% bloqueia o recebimento até a correção pelo fornecedor (NORMA-COM-07).' }],
        snapshot: { xml: SAMPLE_DOC_XML, profile: clone(compraProfile), elements: clone(compraElements) },
      },
      {
        item: histEvent({ id: 'h-103', seq: 103, at: '2026-12-18T10:55:00-03:00', user: P.marina, area: 'diagram', summary: 'Alterou o diagrama: adicionou 1 elemento, criou 1 ligação, removeu 1 elemento.' }),
        changes: [
          { label: 'Elemento adicionado', before: null, after: 'Conferir nota e receber' },
          { label: 'Elemento removido', before: 'Revisar pedido', after: null },
          { label: 'Ligação adicionada', before: null, after: 'Emitir pedido de compra → Conferir nota e receber' },
        ],
        snapshot: { xml: SAMPLE_DOC_XML, profile: clone(compraProfile), elements: clone(compraElements) },
      },
      {
        item: histEvent({ id: 'h-102', seq: 102, at: '2026-12-17T16:15:00-03:00', user: P.carlos, area: 'doc', summary: 'Alterou a documentação do fluxo.' }),
        changes: [{ label: 'Indicadores e metas', before: 'Prazo médio de compra: 8 dias.', after: 'Prazo médio de compra: 7 dias · Compras emergenciais: até 3%.' }],
        snapshot: { xml: SAMPLE_DOC_XML, profile: clone({ ...compraProfile, kpis: 'Prazo médio de compra: 8 dias.' }), elements: clone(compraElements) },
      },
      {
        item: histEvent({ id: 'h-101', seq: 101, at: '2026-12-17T10:32:00-03:00', user: P.marina, area: 'edit', summary: 'Assumiu a edição do rascunho.' }),
        changes: [],
        snapshot: { xml: SAMPLE_DOC_XML, profile: clone(compraProfile), elements: clone(compraElements) },
      },
    ],
  })

  add(seedItem({ key: 'item_reprovado_recebimento', name: 'Item Reprovado no Recebimento (PO 159)', area: 'Qualidade', icon: 'workflow', code: 'PO-159', mapping: 'as-is', owner: P.marina, pinned: true,
    summary: 'PO 159 — tratativa oficial de itens não conformes detectados no recebimento: análise, RACF, plano de ação e disposição.', current: cur(2, '2026-12-14T10:49:00-03:00'), draftChanged: false, updatedAt: '2026-12-14T10:49:00-03:00' }))
  add(seedItem({ key: 'homologacao_fornecedores', name: 'Homologação de fornecedor', area: 'Compras', icon: 'briefcase', code: 'POP-COM-002', mapping: 'to-be', owner: P.carlos,
    summary: 'Avaliação documental, fiscal e de qualidade para aprovação e manutenção de fornecedor homologado.', current: cur(2, '2026-11-30T09:00:00-03:00'),
    editing: { user: P.carlos, mine: false, since: '2026-12-18T09:10:00-03:00' }, updatedAt: '2026-12-18T09:48:00-03:00' }))
  add(seedItem({ key: 'adiantamento_fornecedores', name: 'FOR-1264 · Adiantamento e pagamento de fornecedores', area: 'Financeiro', icon: 'send', code: 'POP-FIN-004', mapping: 'as-is', owner: P.rafael,
    summary: 'Solicitação de adiantamento, programação, alçadas de aprovação e conciliação bancária.', current: cur(3, '2026-12-17T16:54:00-03:00'), draftChanged: false, updatedAt: '2026-12-17T16:54:00-03:00' }))
  add(seedItem({ key: 'fechamento_contabil', name: 'Fechamento contábil mensal', area: 'Financeiro', icon: 'calculator', code: 'POP-FIN-007', mapping: 'as-is', owner: P.patricia,
    summary: 'Calendário, conciliações e aprovações do fechamento contábil de cada mês.', editing: { user: P.marina, mine: true, since: '2026-12-18T08:55:00-03:00' }, updatedAt: '2026-12-18T08:55:00-03:00' }))
  add(seedItem({ key: 'banco_horas_ponto', name: 'FOR-023 · Banco de Horas e Ocorrência de Ponto', area: 'Recursos Humanos', icon: 'calendar', code: 'POP-RH-001', mapping: 'to-be', owner: P.juliana,
    summary: 'Regras de horas extras, banco de horas e ajustes de ponto com aprovação do gestor imediato e do RH.', current: cur(5, '2026-11-12T18:53:00-03:00'), draftChanged: false, updatedAt: '2026-11-12T18:53:00-03:00' }))
  add(seedItem({ key: 'recebimento_expedicao', name: 'Recebimento físico e conferência de materiais', area: 'Operações', icon: 'truck', owner: P.carlos, mapping: 'to-be',
    summary: 'Descarga, conferência cega no almoxarifado e encaminhamento para inspeção da Qualidade.',
    pending: { number: 1, title: 'Primeira revisão', requestedAt: '2026-12-16T17:30:00-03:00', author: P.carlos, reviewer: { type: 'user', ...P.helena } }, updatedAt: '2026-12-16T17:30:00-03:00' }))
  add(seedItem({ key: 'concessao_acesso_sistemas', name: 'Concessão de acesso a sistemas', area: 'TI', icon: 'key-round', code: 'POP-TI-003', mapping: 'as-is', owner: P.helena,
    summary: 'Pedido, aprovação do gestor e liberação de perfis nos sistemas corporativos.', current: cur(1, '2026-11-19T10:00:00-03:00', P.helena),
    returned: { number: 2, decidedAt: '2026-12-15T10:12:00-03:00', comment: 'Faltou o fluxo de revogação de acesso.' }, updatedAt: '2026-12-15T10:12:00-03:00' }))
  add(seedItem({ key: 'controle_contratos', name: 'Controle de contratos de fornecimento', area: 'Compras', icon: 'file-text', code: 'POP-COM-009', mapping: 'as-is', owner: P.helena,
    summary: 'Registro, vigência e renovação dos contratos com fornecedores.', current: cur(3, '2026-08-07T09:00:00-03:00'), draftChanged: false, archivedAt: '2026-11-30T09:00:00-03:00', updatedAt: '2026-11-30T09:00:00-03:00' }))
  return docs
}

let store = seed()
/** só para os testes */
export function resetFlowDocMock() { store = seed() }

const norm = (s: string) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
const problem = (status: number, code: string, detail: string, extra: Record<string, unknown> = {}) =>
  new ApiError({ type: 'about:blank', title: detail, status, detail, code, ...extra } as never)

function perms(d?: MockDoc['item']): DocPermissions {
  const s = useSession()
  const meId = s.me?.id ?? ''
  const canSeeDraft = s.can('design') || s.can('publish') || s.can('admin') || s.can('audit')
  const canEdit = s.can('design') || s.can('admin')
  const canReview = s.can('publish') || s.can('admin')
  const isPendingAuthor = !!d?.pending && d.pending.author.id === meId
  const canApprove = !!d?.pending && canReview && !isPendingAuthor
  const isOwner = !!d?.owner && d.owner.id === meId
  return {
    canSeeDraft, canEdit, canRequestReview: canEdit, canReview, canApprove,
    canManageAccess: s.can('admin') || isOwner, canArchive: s.can('admin'), canDelete: canEdit && !d?.current,
  }
}
function statesOf(d: MockDoc['item']): DocState[] {
  const out: DocState[] = []
  if (d.current) out.push('current')
  if (!d.current || d.draftChanged) out.push('drafting')
  if (d.pending) out.push('in_review')
  if (d.returned && !d.pending) out.push('returned')
  if (d.archivedAt) out.push('archived')
  return out
}
function view(d: MockDoc['item']): DocItem {
  const p = perms(d)
  return { ...d, states: statesOf(d), permissions: p, editing: p.canSeeDraft ? d.editing : null, draftChanged: p.canSeeDraft ? d.draftChanged : false, pending: p.canSeeDraft ? d.pending : null, returned: p.canSeeDraft ? d.returned : null }
}
const find = (key: string) => { const d = store.get(key); if (!d) throw problem(404, 'not_found', 'Documento não encontrado.'); return d }
const touch = (d: MockDoc) => { d.item.updatedAt = new Date().toISOString() }
const currentUser = (): PersonRef => { const me = useSession().me; return me ? { id: me.id, name: me.name } : P.marina }

function validateDoc(d: MockDoc): DocValidation {
  return mockValidate(d.xml, d.profile, d.elements, !!d.item.owner, d.orphans)
}
function inherited(d: MockDoc): DocDraft['inheritedResponsible'] {
  const out: DocDraft['inheritedResponsible'] = {}
  const doc = new DOMParser().parseFromString(d.xml, 'application/xml')
  doc.querySelectorAll('lane').forEach((lane) => {
    lane.querySelectorAll('flowNodeRef').forEach((ref) => {
      const id = ref.textContent?.trim() ?? ''
      if (id && !d.elements[id]?.responsible?.trim()) out[id] = { laneId: lane.getAttribute('id') ?? '', laneName: lane.getAttribute('name') ?? '' }
    })
  })
  return out
}
const delay = <T>(v: T) => new Promise<T>((r) => setTimeout(() => r(v), 0))

function resolvePerson(id: string): PersonRef {
  const known = Object.values(P).find((p) => p.id === id)
  if (known) return known
  const me = useSession().me
  if (me && me.id === id) return { id: me.id, name: me.name }
  return { id, name: id }
}

function resolveReviewer(ref: { type: 'user' | 'group'; id: string }): ReviewerRef {
  if (ref.type === 'group') {
    const g = MOCK_GROUPS.find((x) => x.id === ref.id)
    return { type: 'group', id: ref.id, name: g?.name ?? ref.id }
  }
  return { type: 'user', ...resolvePerson(ref.id) }
}

// ---------- histórico simulado: mesmos textos e rótulos do servidor (FlowDocFields / HistoryText) ----------
const PROFILE_LABELS: Record<string, string> = {
  objective: 'Objetivo do processo', scope: 'Escopo', trigger: 'Gatilho e entradas', outputs: 'Saídas e resultados', rules: 'Regras de negócio e normas',
  kpis: 'Indicadores e metas', involvedAreas: 'Áreas envolvidas', systems: 'Sistemas utilizados', tags: 'Etiquetas', risks: 'Riscos e controles',
  glossary: 'Glossário', related: 'Documentos e links', executableKey: 'Fluxo executável correspondente', mapping: 'Situação do mapeamento',
  code: 'Código do documento', nextReviewOn: 'Próxima revisão em',
}
const ELEMENT_LABELS: Record<string, string> = {
  description: 'Descrição', responsible: 'Responsável', inputs: 'Entradas', outputs: 'Saídas', rules: 'Regras de negócio', criterion: 'Critério da decisão',
  risks: 'Riscos', controls: 'Controles', evidence: 'Evidência', reference: 'Prazo ou frequência de referência', storage: 'Sistema ou local de guarda',
  notes: 'Observações', systems: 'Sistemas', docs: 'Documentos e links', detailKey: 'Documento detalhado', personalData: 'Contém dado pessoal (LGPD)',
}

interface SavedEvent { area: DocHistoryArea; summary: string; changes: DocHistoryDetail['changes']; targetKey?: string; targetLabel?: string }

const nextSeq = (d: MockDoc) => d.history.reduce((m, h) => Math.max(m, h.item.seq), 0) + 1

/** Texto de um valor no "antes e depois" do histórico; vazio vira `null` (a tela mostra "—"). */
function shown(v: unknown): string | null {
  if (v === null || v === undefined || v === '' || (Array.isArray(v) && !v.length)) return null
  if (typeof v === 'boolean') return v ? 'Sim' : 'Não'
  if (Array.isArray(v)) return v.map((x) => (typeof x === 'string' ? x : ((x as { title?: string; term?: string; risk?: string }).title ?? (x as { term?: string }).term ?? (x as { risk?: string }).risk ?? ''))).filter(Boolean).join(', ')
  return String(v)
}

function fieldChanges(labels: Record<string, string>, before: Record<string, unknown>, after: Record<string, unknown>): DocHistoryDetail['changes'] {
  const out: DocHistoryDetail['changes'] = []
  for (const [k, label] of Object.entries(labels)) {
    const a = shown(before[k])
    const b = shown(after[k])
    if (a !== b) out.push({ label, before: a, after: b })
  }
  return out
}

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`

/** Evento do diagrama: o que entrou e saiu (elementos e ligações). Só posição mudou: "Reorganizou…". Nada mudou: sem evento. */
function diagramEvent(prevXml: string, nextXml: string): SavedEvent | null {
  if (prevXml === nextXml) return null
  const a = parseNodes(prevXml)
  const b = parseNodes(nextXml)
  const before = new Map(a.nodes.map((n) => [n.id, n]))
  const after = new Map(b.nodes.map((n) => [n.id, n]))
  const beforeFlows = new Map(a.flows.map((f) => [f.id, f]))
  const afterFlows = new Map(b.flows.map((f) => [f.id, f]))
  const nodeName = (m: Map<string, { name: string }>, id: string, fallback: string) => m.get(id)?.name || fallback
  const flowName = (f: { source: string; target: string }, m: Map<string, { name: string }>) => `${nodeName(m, f.source, f.source)} → ${nodeName(m, f.target, f.target)}`
  const changes: DocHistoryDetail['changes'] = []
  const parts: string[] = []
  const addedNodes = [...after.values()].filter((n) => !before.has(n.id))
  const removedNodes = [...before.values()].filter((n) => !after.has(n.id))
  const addedFlows = [...afterFlows.values()].filter((f) => !beforeFlows.has(f.id))
  const removedFlows = [...beforeFlows.values()].filter((f) => !afterFlows.has(f.id))
  addedNodes.forEach((n) => changes.push({ label: 'Elemento adicionado', before: null, after: n.name || bpmnTypeLabel(`bpmn:${n.tag.charAt(0).toUpperCase()}${n.tag.slice(1)}`) }))
  removedNodes.forEach((n) => changes.push({ label: 'Elemento removido', before: n.name || n.id, after: null }))
  addedFlows.forEach((f) => changes.push({ label: 'Ligação adicionada', before: null, after: flowName(f, after) }))
  removedFlows.forEach((f) => changes.push({ label: 'Ligação removida', before: flowName(f, before), after: null }))
  const renamed = [...after.values()].filter((n) => before.has(n.id) && before.get(n.id)!.name !== n.name)
  renamed.forEach((n) => changes.push({ label: 'Elemento renomeado', before: before.get(n.id)!.name || null, after: n.name || null }))
  if (addedNodes.length) parts.push(`adicionou ${plural(addedNodes.length, 'elemento', 'elementos')}`)
  if (addedFlows.length) parts.push(`criou ${plural(addedFlows.length, 'ligação', 'ligações')}`)
  if (removedNodes.length) parts.push(`removeu ${plural(removedNodes.length, 'elemento', 'elementos')}`)
  if (removedFlows.length) parts.push(`removeu ${plural(removedFlows.length, 'ligação', 'ligações')}`)
  if (renamed.length) parts.push(`renomeou ${plural(renamed.length, 'elemento', 'elementos')}`)
  if (!parts.length) return { area: 'diagram', summary: 'Reorganizou a posição dos elementos no diagrama.', changes: [] }
  return { area: 'diagram', summary: `Alterou o diagrama: ${parts.join(', ')}.`, changes }
}

const mockApi: FlowDocApi = {
  async list(params = {}) {
    const p = perms()
    const s = useSession()
    const q = norm(params.q ?? '')
    let rows = [...store.values()].map((d) => d.item).filter((d) => (p.canSeeDraft ? true : !!d.current && !d.archivedAt))
    if (!(params.archived && s.can('admin'))) rows = rows.filter((d) => !d.archivedAt)
    if (params.area && params.area !== 'Todas') rows = rows.filter((d) => d.area === params.area)
    if (q) rows = rows.filter((d) => norm(`${d.name} ${d.summary ?? ''} ${d.code ?? ''} ${d.owner?.name ?? ''} ${d.tags.join(' ')}`).includes(q))
    const counts: DocCounts = { all: rows.length, current: 0, drafting: 0, in_review: 0, returned: 0, archived: 0 }
    rows.forEach((d) => statesOf(d).forEach((st) => { counts[st] += 1 }))
    const shown = params.state ? rows.filter((d) => statesOf(d).includes(params.state as DocState)) : rows
    return delay({ data: shown.map(view), meta: { counts } })
  },
  async get(key) { return delay(view(find(key).item)) },
  async create(body) {
    if (!perms().canEdit) throw problem(403, 'forbidden', 'Você não pode criar documentação.')
    const name = body.name.trim()
    if (name.length < 3) throw new ApiError({ type: 'about:blank', title: 'Dados inválidos', status: 422, detail: 'Dados inválidos', errors: { name: ['Use de 3 a 90 caracteres.'] } } as never)
    const key = body.key || norm(name).replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 48)
    // Como o servidor: 409 `duplicate_key` com a mensagem em `detail` e SEM o mapa `errors` (ApiProblem::conflict). Quem
    // injetava `errors.key` aqui escondia que a tela não mostrava nada.
    if (store.has(key)) throw new ApiError({ type: 'about:blank', title: 'Conflito', status: 409, detail: `Já existe um fluxo ou documento com a chave ${key}. Escolha outra chave.`, code: 'duplicate_key' } as never)
    const me = currentUser()
    const owner = body.ownerId ? resolvePerson(body.ownerId) : null
    const item = seedItem({
      key, name, area: body.area, icon: body.icon ?? null, summary: body.summary ?? null, code: body.code ?? null, mapping: body.mapping ?? null,
      owner, editing: { user: me, mine: true, since: new Date().toISOString() },
      updatedAt: new Date().toISOString(),
    })
    store.set(key, {
      item, xml: EMPTY_DOC_XML, profile: { ...emptyProfile(), code: item.code, mapping: item.mapping }, elements: {}, orphans: [], draftVersion: 1,
      revisions: [],
      access: { ownerId: owner?.id ?? null, owner, editors: [], reviewers: [{ type: 'user', ...P.rafael }], readers: 'all' },
      history: [{ item: histEvent({ id: `h-${Date.now()}`, seq: 1, at: new Date().toISOString(), user: me, area: 'edit', kind: 'draft_created', summary: 'Criou o documento e o rascunho.' }), changes: [], snapshot: { xml: EMPTY_DOC_XML, profile: emptyProfile(), elements: {} } }],
    })
    return delay(view(item))
  },
  async patch(key, body) { const d = find(key); Object.assign(d.item, body); touch(d); return delay(view(d.item)) },
  async archive(key) { const d = find(key); d.item.archivedAt = new Date().toISOString(); return delay(view(d.item)) },
  async unarchive(key) { const d = find(key); d.item.archivedAt = null; return delay(view(d.item)) },
  async pin(key, on) { find(key).item.pinned = on },
  async remove(key) {
    const d = find(key)
    if (d.item.current) throw problem(409, 'has_approved_revision', 'Este documento já teve uma revisão aprovada e não pode ser excluído. Arquive-o.')
    store.delete(key)
  },
  async draft(key) {
    const d = find(key)
    if (!perms(d.item).canSeeDraft) throw problem(403, 'forbidden', 'Você só pode ver a revisão vigente.')
    const e = d.item.editing
    return delay({
      draftVersion: d.draftVersion, xml: d.xml, savedAt: d.item.updatedAt, profile: clone(d.profile), elements: clone(d.elements), inheritedResponsible: inherited(d),
      orphans: clone(d.orphans), validation: validateDoc(d), edit: e ? { mine: e.mine, holder: e.user, since: e.since, canTakeOver: useSession().can('admin') || useSession().can('processesManage') } : null,
    })
  },
  async saveDraft(key, patch) {
    const d = find(key)
    if (patch.baseDraftVersion !== d.draftVersion) throw problem(409, 'draft_changed', 'O rascunho mudou desde que você abriu. Recarregue para continuar.')
    const prevSnapshot: MockSnapshot = { xml: d.xml, profile: clone(d.profile), elements: clone(d.elements) }
    const events: SavedEvent[] = []
    if (patch.xml !== undefined) {
      d.xml = patch.xml
      const diagram = diagramEvent(prevSnapshot.xml, d.xml)
      if (diagram) events.push(diagram)
    }
    if (patch.profile) {
      d.profile = { ...d.profile, ...patch.profile }
      const changes = fieldChanges(PROFILE_LABELS, prevSnapshot.profile as unknown as Record<string, unknown>, d.profile as unknown as Record<string, unknown>)
      if (changes.length) events.push({ area: 'doc', summary: 'Alterou a documentação do fluxo.', changes })
    }
    if (patch.elements) {
      const names = new Map(parseNodes(d.xml).nodes.map((n) => [n.id, n.name]))
      for (const [id, el] of Object.entries(patch.elements)) {
        const before = prevSnapshot.elements[id]
        if (el === null) delete d.elements[id]
        else d.elements[id] = { ...d.elements[id], ...el }
        const label = names.get(id) || id
        const verb = el === null ? 'Removeu a documentação do elemento' : before ? 'Alterou a documentação do elemento' : 'Documentou o elemento'
        const changes = fieldChanges(ELEMENT_LABELS, (before ?? {}) as Record<string, unknown>, (d.elements[id] ?? {}) as Record<string, unknown>)
        if (changes.length) events.push({ area: 'elems', summary: `${verb} ${label}.`, changes, targetKey: id, targetLabel: label })
      }
    }
    if (patch.profile && ('code' in patch.profile || 'mapping' in patch.profile || 'tags' in patch.profile)) Object.assign(d.item, { code: d.profile.code, mapping: d.profile.mapping, tags: d.profile.tags })
    d.draftVersion += 1
    d.item.draftChanged = true
    touch(d)
    for (const e of events) {
      d.history.unshift({
        item: histEvent({
          id: `h-${Date.now()}-${d.draftVersion}-${e.area}${e.targetKey ?? ''}`, seq: nextSeq(d), at: d.item.updatedAt, user: currentUser(),
          area: e.area, summary: e.summary, targetKey: e.targetKey ?? null, targetLabel: e.targetLabel ?? null,
        }),
        changes: e.changes,
        snapshot: prevSnapshot,
      })
    }
    return delay({ draftVersion: d.draftVersion, savedAt: d.item.updatedAt, validation: validateDoc(d), inheritedResponsible: inherited(d), orphans: clone(d.orphans), xmlChanged: false })
  },
  async validation(key) { return delay(validateDoc(find(key))) },
  async getEdit(key) {
    const e = find(key).item.editing
    return delay(e ? { mine: e.mine, holder: e.user, since: e.since, canTakeOver: useSession().can('admin') || useSession().can('processesManage') } : null)
  },
  async takeEdit(key, opts = {}) {
    const d = find(key)
    const me = currentUser()
    if (d.item.editing && !d.item.editing.mine && !opts.takeover) throw problem(423, 'draft_locked', `${d.item.editing.user.name} está editando este documento.`)
    d.item.editing = { user: me, mine: true, since: new Date().toISOString() }
    const e = d.item.editing
    return delay({ mine: e.mine, holder: e.user, since: e.since, canTakeOver: true })
  },
  async renewEdit(key) {
    const e = find(key).item.editing
    return delay(e ? { mine: e.mine, holder: e.user, since: e.since } : null)
  },
  async watchEdit() { return delay(undefined) },
  async releaseEdit(key) { find(key).item.editing = null },
  async discardOrphan(key, elementId) { const d = find(key); d.orphans = d.orphans.filter((o) => o.elementId !== elementId) },

  // ---------- BE2 mock ----------
  async current(key) {
    const d = find(key)
    const rec = d.revisions.find((r) => r.revision.status === 'current')
    if (!rec) throw problem(404, 'not_found', 'Este documento ainda não tem revisão vigente.')
    return delay(clone({ revision: rec.revision, xml: rec.xml, profile: rec.profile, elements: rec.elements, decision: rec.revision.decision }))
  },
  async revisions(key) {
    const d = find(key)
    const p = perms(d.item)
    const list = d.revisions.map((r) => r.revision).filter((r) => p.canSeeDraft || r.status === 'current' || r.status === 'superseded')
    return delay({ data: clone(list) })
  },
  async revision(key, number) {
    const d = find(key)
    const rec = d.revisions.find((r) => r.revision.number === number)
    if (!rec) throw problem(404, 'not_found', 'Revisão não encontrada.')
    return delay(clone({ revision: rec.revision, xml: rec.xml, profile: rec.profile, elements: rec.elements, decision: rec.revision.decision }))
  },
  async requestRevision(key, body) {
    const d = find(key)
    if (d.item.pending) throw problem(409, 'request_open', 'Já existe uma revisão aguardando aprovação.')
    const val = validateDoc(d)
    if (val.blockers.length) throw problem(422, 'revision_blockers', 'Corrija os bloqueios antes de fechar a revisão.', { blockers: val.blockers })
    const me = currentUser()
    const nextNum = Math.max(0, ...d.revisions.map((r) => r.revision.number)) + 1
    const reviewer = resolveReviewer(body.reviewer)
    const now = new Date().toISOString()
    const revision: DocRevision = {
      number: nextNum, status: 'pending', title: body.title.trim(), author: me, reviewer,
      requestedAt: now, area: d.item.area, hash: `sha256-r${nextNum}-${Date.now().toString(16)}`, decision: null, supersededBy: null,
    }
    d.revisions.unshift({ revision, xml: d.xml, profile: clone(d.profile), elements: clone(d.elements) })
    d.item.pending = { number: nextNum, title: revision.title, requestedAt: now, author: me, reviewer }
    d.item.returned = null
    touch(d)
    return delay({ revision: clone(revision), flow: view(d.item) })
  },
  async approveRevision(key, number, comment) {
    const d = find(key)
    const rec = d.revisions.find((r) => r.revision.number === number && r.revision.status === 'pending')
    if (!rec) throw problem(404, 'not_found', 'Pedido de revisão não encontrado.')
    const me = currentUser()
    if (rec.revision.author.id === me.id) throw problem(403, 'author_cannot_review', 'Quem fechou a revisão não pode aprovar a própria revisão.')
    const now = new Date().toISOString()
    for (const prev of d.revisions) {
      if (prev.revision.status === 'current') { prev.revision.status = 'superseded'; prev.revision.supersededBy = number }
    }
    rec.revision.status = 'current'
    rec.revision.decision = { by: me, at: now, comment: comment?.trim() || null }
    d.item.current = { number, title: rec.revision.title, approvedAt: now, approvedBy: me }
    d.item.pending = null
    d.item.returned = null
    d.item.draftChanged = false
    touch(d)
    return delay({ revision: clone(rec.revision), flow: view(d.item) })
  },
  async returnRevision(key, number, comment) {
    const d = find(key)
    const rec = d.revisions.find((r) => r.revision.number === number && r.revision.status === 'pending')
    if (!rec) throw problem(404, 'not_found', 'Pedido de revisão não encontrado.')
    const me = currentUser()
    if (rec.revision.author.id === me.id) throw problem(403, 'author_cannot_review', 'Quem fechou a revisão não pode devolvê-la.')
    if (!comment.trim()) throw problem(422, 'validation_error', 'Informe o comentário da devolução.')
    const now = new Date().toISOString()
    rec.revision.status = 'returned'
    rec.revision.decision = { by: me, at: now, comment: comment.trim() }
    d.item.pending = null
    d.item.returned = { number, decidedAt: now, comment: comment.trim() }
    touch(d)
    return delay({ revision: clone(rec.revision), flow: view(d.item) })
  },
  async withdrawRevision(key, number) {
    const d = find(key)
    const rec = d.revisions.find((r) => r.revision.number === number && r.revision.status === 'pending')
    if (!rec) throw problem(404, 'not_found', 'Pedido de revisão não encontrado.')
    rec.revision.status = 'withdrawn'
    d.item.pending = null
    touch(d)
    return delay({ revision: clone(rec.revision), flow: view(d.item) })
  },
  async draftFromRevision(key, number) {
    const d = find(key)
    const rec = d.revisions.find((r) => r.revision.number === number)
    if (!rec) throw problem(404, 'not_found', 'Revisão não encontrada.')
    d.xml = rec.xml
    d.profile = clone(rec.profile)
    d.elements = clone(rec.elements)
    d.draftVersion += 1
    d.item.draftChanged = true
    touch(d)
    d.history.unshift({
      item: histEvent({ id: `h-${Date.now()}`, seq: nextSeq(d), at: d.item.updatedAt, user: currentUser(), area: 'edit', kind: 'draft_from_revision', summary: `Criou o rascunho a partir da Rev. ${number}.` }),
      changes: [],
      snapshot: { xml: d.xml, profile: clone(d.profile), elements: clone(d.elements) },
    })
    return mockApi.draft(key)
  },
  async compare(key, from, to) {
    const d = find(key)
    const parseSide = (token: string): { kind: 'draft' | 'current' | 'revision'; number?: number; xml: string } => {
      if (token === 'draft') return { kind: 'draft', xml: d.xml }
      if (token === 'current') {
        const curRev = d.revisions.find((r) => r.revision.status === 'current')
        return { kind: 'current', number: curRev?.revision.number, xml: curRev?.xml ?? d.xml }
      }
      const n = Number(token)
      const rev = d.revisions.find((r) => r.revision.number === n)
      return { kind: 'revision', number: n, xml: rev?.xml ?? d.xml }
    }
    const left = parseSide(from)
    const right = parseSide(to)
    if (from === to || (from === '1' && to === '2')) {
      return delay({ from: left, to: right, layoutOnly: true, elements: [], docs: [] })
    }
    return delay({
      from: left, to: right, layoutOnly: false,
      elements: [
        { change: 'added', elementId: 't5', name: 'Conferir nota e receber', type: 'Tarefa de usuário' },
        { change: 'removed', elementId: 'old_t', name: 'Revisar pedido', type: 'Tarefa de usuário' },
        { change: 'renamed', elementId: 't3', name: 'Aprovar compra (alçada)', type: 'Tarefa de usuário', was: 'Aprovar compra' },
        { change: 'retyped', elementId: 't4', name: 'Emitir pedido no ERP', type: 'Tarefa de serviço', was: 'Tarefa manual' },
        { change: 'linked', elementId: 'f5', name: 'Aprovada → Emitir pedido', type: 'Fluxo de sequência' },
      ],
      docs: [
        { scope: 'flow', field: 'kpis', label: 'Indicadores e metas', before: 'Prazo médio de compra: 8 dias.', after: d.profile.kpis || 'Prazo médio de compra: 7 dias · Compras emergenciais: até 3%.' },
        { scope: 'element', elementId: 't5', elementName: 'Conferir nota e receber', field: 'rules', label: 'Regras de negócio', before: '—', after: d.elements.t5?.rules ?? 'Divergência acima de 2% bloqueia o recebimento.' },
      ],
    })
  },
  async access(key) { return delay(clone(find(key).access)) },
  async saveAccess(key, body) {
    const d = find(key)
    if ('ownerId' in body) {
      d.access.ownerId = body.ownerId ?? null
      d.access.owner = body.ownerId ? resolvePerson(body.ownerId) : null
      d.item.owner = d.access.owner
    }
    if (body.editors) d.access.editors = body.editors.map(resolvePerson)
    if (body.reviewers) d.access.reviewers = body.reviewers.map(resolveReviewer)
    if (body.readers) {
      d.access.readers = body.readers === 'all'
        ? 'all'
        : { groups: body.readers.groupIds.map((id) => MOCK_GROUPS.find((g) => g.id === id) ?? { id, name: id }) }
    }
    touch(d)
    return delay({ access: clone(d.access), flow: view(d.item) })
  },
  async history(key, params = {}) {
    const d = find(key)
    let rows = d.history.map((h) => h.item)
    if (params.area) rows = rows.filter((r) => r.area === params.area)
    if (params.userId) rows = rows.filter((r) => r.user.id === params.userId)
    if (params.from) rows = rows.filter((r) => r.at >= params.from!)
    if (params.q) { const q = norm(params.q); rows = rows.filter((r) => norm(`${r.summary} ${r.user.name}`).includes(q)) }
    return delay({ items: clone(rows), nextCursor: null, total: rows.length, changeCount: rows.filter((r) => r.area !== 'edit').length, draftCreatedAt: '2026-12-12T15:05:00-03:00' })
  },
  async historyDetail(key, id) {
    const rec = find(key).history.find((h) => h.item.id === id)
    if (!rec) throw problem(404, 'not_found', 'Entrada do histórico não encontrada.')
    return delay(clone({ event: rec.item, context: { stageName: null, formTitle: null }, changes: rec.changes, laterChanges: [] }))
  },
  async historyUndo(key, id) {
    const d = find(key)
    const rec = d.history.find((h) => h.item.id === id)
    if (!rec) throw problem(404, 'not_found', 'Entrada do histórico não encontrada.')
    const at = new Date().toISOString()
    const me = currentUser()
    const lead = rec.item.summary.charAt(0).toLowerCase() + rec.item.summary.slice(1)
    const ev = histEvent({
      id: `h-${Date.now()}-undo`, seq: nextSeq(d), at, user: me, area: 'history', kind: 'undo', summary: `Desfez a alteração: ${lead}`,
      reverts: { id: rec.item.id, at: rec.item.at }, canUndo: false, cannotUndoReason: null,
    })
    rec.item.undone = true
    rec.item.canUndo = false
    rec.item.cannotUndoReason = 'Esta alteração já foi desfeita.'
    rec.item.undoneBy = { eventId: ev.id, at, user: me }
    d.xml = rec.snapshot.xml
    d.profile = clone(rec.snapshot.profile)
    d.elements = clone(rec.snapshot.elements)
    d.draftVersion += 1
    touch(d)
    d.history.unshift({ item: ev, changes: [], snapshot: { xml: d.xml, profile: clone(d.profile), elements: clone(d.elements) } })
    return delay({ event: clone(ev) })
  },
  async historyRestorePreview(key, id) {
    const d = find(key)
    const idx = d.history.findIndex((h) => h.item.id === id)
    if (idx < 0) throw problem(404, 'not_found', 'Entrada do histórico não encontrada.')
    const me = currentUser()
    const active = d.history.slice(0, idx).filter((h) => !h.item.undone && ['diagram', 'doc', 'elems'].includes(h.item.area))
    const others = new Map<string, { id: string; name: string; count: number }>()
    for (const h of active) if (h.item.user.id !== me.id) others.set(h.item.user.id, { id: h.item.user.id, name: h.item.user.name, count: (others.get(h.item.user.id)?.count ?? 0) + 1 })
    return delay({
      events: active.map((h) => ({ id: h.item.id, at: h.item.at, user: h.item.user, summary: h.item.summary })),
      total: active.length,
      othersCount: active.filter((h) => h.item.user.id !== me.id).length,
      others: [...others.values()],
    })
  },
  async historyRestore(key, id) {
    const d = find(key)
    const idx = d.history.findIndex((h) => h.item.id === id)
    if (idx < 0) throw problem(404, 'not_found', 'Entrada do histórico não encontrada.')
    const point = d.history[idx]
    // o estado logo depois do ponto é o estado de antes da alteração seguinte (ou o atual, se o ponto é o último)
    const after = idx > 0 ? d.history[idx - 1].snapshot : { xml: d.xml, profile: d.profile, elements: d.elements }
    const at = new Date().toISOString()
    const me = currentUser()
    const undone = d.history.slice(0, idx).filter((h) => !h.item.undone && ['diagram', 'doc', 'elems'].includes(h.item.area))
    const n = undone.length
    const ev = histEvent({
      id: `h-${Date.now()}-restore`, seq: nextSeq(d), at, user: me, area: 'history', kind: 'restore',
      summary: `Voltou o rascunho ao estado e desfez ${plural(n, 'alteração', 'alterações')}.`,
      restoredTo: { id: point.item.id, at: point.item.at }, canUndo: false,
      cannotUndoReason: 'Voltar a um ponto não se desfaz. Se não era isso, volte a outro ponto do histórico.',
    })
    for (const h of undone) { h.item.undone = true; h.item.canUndo = false; h.item.cannotUndoReason = 'Esta alteração já foi desfeita.'; h.item.undoneBy = { eventId: ev.id, at, user: me } }
    d.xml = after.xml
    d.profile = clone(after.profile)
    d.elements = clone(after.elements)
    d.draftVersion += 1
    touch(d)
    d.history.unshift({ item: ev, changes: [], snapshot: { xml: d.xml, profile: clone(d.profile), elements: clone(d.elements) } })
    return delay({ event: clone(ev) })
  },
  async pdf(key, revision) {
    const d = find(key)
    const text = `Ficha do processo: ${d.item.name}\nCódigo: ${d.item.code ?? '—'}\nÁrea: ${d.item.area}\nRevisão: ${revision}\nObjetivo: ${d.profile.objective}\nEscopo: ${d.profile.scope}\n`
    return delay({ blob: new Blob([text], { type: 'application/pdf' }), fileName: `${d.item.key}-${revision}.pdf` })
  },
}

/**
 * Modo da camada de API. `real` (padrão) fala com /api/v1/doc-flows. A simulação em memória acima só existe para
 * desenvolver sem servidor (`VITE_FLOWDOC_API=mock npm run dev`). Um build de produção nunca usa a simulação,
 * qualquer que seja a variável.
 */
export const isRealFlowDocApi = import.meta.env.MODE === 'production' || import.meta.env.VITE_FLOWDOC_API !== 'mock'
export const flowDocApi: FlowDocApi = isRealFlowDocApi ? realApi : mockApi
