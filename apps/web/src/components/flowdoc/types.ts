import type { HistoryDetail, HistoryItem, HistoryPage, RestorePreview } from '@/api/types'

/**
 * N37: Documentação de processo. Formato do contrato proposto pelo Dev Back-end
 * (/api/v1/doc-flows). Nomes `flow_doc` / `FlowDoc`: `Doc*` é da Base de conhecimento.
 */
export type DocState = 'current' | 'drafting' | 'in_review' | 'returned' | 'archived'
export type DocMapping = 'as-is' | 'to-be'
export interface PersonRef { id: string; name: string; photo?: { version?: string } | null }
export interface ReviewerRef { type: 'user' | 'group'; id: string; name: string }

export interface DocPermissions {
  canSeeDraft: boolean
  canEdit: boolean
  canRequestReview: boolean
  canReview: boolean
  canApprove: boolean
  canManageAccess: boolean
  canArchive: boolean
  canDelete: boolean
}

export interface DocItem {
  key: string
  name: string
  summary: string | null
  area: string
  icon: string | null
  code: string | null
  mapping: DocMapping | null
  owner: PersonRef | null
  tags: string[]
  states: DocState[]
  current: { number: number; title: string; approvedAt: string; approvedBy: PersonRef } | null
  pending: { number: number; title: string; requestedAt: string; author: PersonRef; reviewer: ReviewerRef } | null
  returned: { number: number; decidedAt: string; comment: string } | null
  draftChanged: boolean
  editing: { user: PersonRef; mine: boolean; since: string } | null
  pinned: boolean
  archivedAt: string | null
  updatedAt: string
  permissions: DocPermissions
}

export interface DocCounts { all: number; current: number; drafting: number; in_review: number; returned: number; archived: number }

export type LinkKind = 'document' | 'knowledge' | 'link'
export interface DocLink { title: string; kind: LinkKind; ref: string }

export interface DocProfile {
  objective: string
  scope: string
  trigger: string
  outputs: string
  involvedAreas: string[]
  systems: string[]
  rules: string
  kpis: string
  risks: { risk: string; control: string }[]
  glossary: { term: string; definition: string }[]
  related: DocLink[]
  executableKey: string | null
  mapping: DocMapping | null
  code: string | null
  nextReviewOn: string | null
  tags: string[]
}

export interface DocElement {
  description?: string
  responsible?: string
  inputs?: string
  outputs?: string
  rules?: string
  criterion?: string
  risks?: string
  controls?: string
  evidence?: string
  reference?: string
  systems?: string[]
  docs?: DocLink[]
  detailKey?: string | null
  storage?: string
  personalData?: boolean
  notes?: string
}

export interface Finding {
  code: string
  /** Texto curto, sem o nome do elemento ("Descrição obrigatória"): a tela junta `message · “nome”` (ver `findingText`). */
  message: string
  elementId: string | null
  /** Nome do elemento; nas saídas de decisão sem rótulo o servidor manda "Origem → Destino". */
  elementName: string | null
  /** Tipo BPMN como o servidor manda, sem prefixo (`userTask`); o mock manda a forma com prefixo (`bpmn:UserTask`). */
  elementType: string | null
  /** Rótulo do tipo em português ("Tarefa de usuário"); versões antigas da API e o mock não mandam. */
  elementTypeLabel?: string | null
  field: string | null
}
export interface DocValidation { blockers: Finding[]; warnings: Finding[] }

export interface Orphan { elementId: string; name: string; type: string; removedAt: string; element: DocElement }

export interface DocEditState {
  mine: boolean
  holder: PersonRef | null
  since: string | null
  lastActivityAt?: string | null
  expiresAt?: string | null
  sameUserOtherSession?: boolean
  canTakeOver?: boolean
  watching?: boolean
}

export interface DocDraft {
  draftVersion: number
  xml: string
  savedAt: string
  profile: DocProfile
  elements: Record<string, DocElement>
  inheritedResponsible: Record<string, { laneId: string; laneName: string }>
  orphans: Orphan[]
  validation: DocValidation
  edit: DocEditState | null
}

export interface DocDraftPatch { baseDraftVersion: number; xml?: string; profile?: Partial<DocProfile>; elements?: Record<string, DocElement | null> }
export interface DocDraftSaved {
  draftVersion: number
  savedAt: string
  validation: DocValidation
  inheritedResponsible: DocDraft['inheritedResponsible']
  orphans: Orphan[]
  xmlChanged: boolean
  xml?: string
}

export interface DocCreateBody { name: string; area: string; key?: string | null; icon?: string | null; summary?: string | null; ownerId?: string | null; code?: string | null; mapping?: DocMapping | null }
export interface DocListParams { area?: string; state?: DocState; q?: string; archived?: boolean }

// ---------- BE2: Vigente, Revisões, Comparação, Acesso e Histórico ----------

export type DocRevisionStatus = 'pending' | 'current' | 'returned' | 'withdrawn' | 'superseded'

export interface DocRevisionDecision {
  by: PersonRef
  at: string
  comment: string | null
}

export interface DocRevision {
  number: number
  status: DocRevisionStatus
  title: string
  author: PersonRef
  reviewer: ReviewerRef
  requestedAt: string
  area: string
  hash: string
  decision: DocRevisionDecision | null
  supersededBy: number | null
}

export interface DocRevisionSnapshot {
  revision: DocRevision
  xml: string
  profile: DocProfile
  elements: Record<string, DocElement>
  decision?: DocRevisionDecision | null
}

export type DocDiffElementChange = 'added' | 'removed' | 'renamed' | 'retyped' | 'linked'

export interface DocDiffElement {
  change: DocDiffElementChange
  elementId: string
  name: string
  type: string
  was?: string
}

export interface DocDiffField {
  scope: 'flow' | 'element'
  elementId?: string | null
  elementName?: string | null
  field: string
  label: string
  before: string
  after: string
}

export interface DocDiff {
  from: { kind: 'draft' | 'current' | 'revision'; number?: number; xml?: string }
  to: { kind: 'draft' | 'current' | 'revision'; number?: number; xml?: string }
  layoutOnly: boolean
  elements: DocDiffElement[]
  docs: DocDiffField[]
}

export interface DocAccess {
  ownerId: string | null
  owner: PersonRef | null
  editors: PersonRef[]
  reviewers: ReviewerRef[]
  readers: 'all' | { groups: { id: string; name: string }[] }
}

/**
 * Histórico do rascunho: as mesmas rotas e o mesmo formato do editor executável (`@/api/types`), com as áreas da
 * documentação. Os eventos de desfazer e de "voltar a um ponto" chegam com `area: 'history'`.
 */
export type DocHistoryArea = 'diagram' | 'doc' | 'elems' | 'edit'

export type DocHistoryItem = Omit<HistoryItem, 'area'> & { area: DocHistoryArea | 'history' }
export type DocHistoryDetail = Omit<HistoryDetail, 'event'> & { event: DocHistoryItem }
export type DocHistoryPage = Omit<HistoryPage, 'items'> & { items: DocHistoryItem[] }
/** O que "Voltar a este ponto" desfaz: os eventos ativos depois do ponto e quantos são de outras pessoas. */
export type DocRestorePreview = RestorePreview
/** Resposta de desfazer e de voltar a um ponto. O servidor também manda o recurso da versão, que a documentação não usa: depois de qualquer um dos dois, a tela recarrega o rascunho. */
export interface DocHistoryResult { event: DocHistoryItem }
