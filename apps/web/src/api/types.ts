// Contratos da API /api/v1 (ver apps/api/openapi.yaml).

export type StageType = 'start' | 'user_task' | 'exclusive_gateway' | 'parallel_gateway' | 'service_task' | 'timer' | 'end'
/** Tipos aceitos por POST stages: "multi_approval" cria uma user_task com config.multiApproval (N11) */
export type StageAddType = StageType | 'multi_approval' | 'call_flow'

/** N14: o que a publicação faria com as solicitações em andamento (GET .../migration-check) */
export interface MigrationReason {
  code: 'stage_removed' | 'route_changed' | 'stage_type' | 'approval_changed' | 'required_field'
  text: string
  /** solicitações afetadas */
  count: number
}
export interface MigrationCheck {
  /** a versão publicada hoje; null se o fluxo nunca foi publicado */
  fromVersion: number | null
  toVersion: number
  runningCount: number
  compatible: boolean
  reasons: MigrationReason[]
  /** o que muda para elas (itens compatíveis do comparar versões) */
  changes: { kind: string; title: string; detail: string }[]
}
export type MigrationStatus = 'pending' | 'running' | 'done' | 'undoing' | 'undone'
export type MigrationItemStatus = 'pending' | 'migrated' | 'migrated_draft' | 'failed' | 'undone' | 'undo_failed'
export interface MigrationCounts { migrated: number; migratedDraftKept: number; failed: number; pending: number; undone: number; undoFailed: number; total: number }
export interface MigrationItem {
  instanceId: string
  number: string
  status: MigrationItemStatus
  reason: string | null
  draftKept: boolean
  processedAt: string | null
}
export interface Migration {
  id: string
  fromVersion: number
  toVersion: number
  status: MigrationStatus
  requestedBy: { id?: string; name: string } | string | null
  createdAt: string
  finishedAt: string | null
  undoneAt: string | null
  counts: MigrationCounts
  canUndo: boolean
  undoBlockedReason: string | null
  /** só no detalhe (GET .../migrations/{id}); a lista não traz */
  items?: MigrationItem[]
}

/** N12: config.callFlow de uma etapa (continua type service_task): abre uma solicitação filha em outro fluxo publicado */
export interface CallFlowConfig {
  flowKey: string | null
  /** null = a publicada mais recente no momento da execução; número = versão fixada */
  version: number | null
  /** true = esperar a filha terminar (padrão); false = só iniciar e seguir */
  wait: boolean
  /** from = campo desta solicitação; to = campo do formulário de abertura da filha */
  inputs: { from: string; to: string }[]
  /** from = campo da filha; to = campo desta solicitação (só vale com wait) */
  outputs: { from: string; to: string }[]
}

/** N12: a filha vista pela mãe (calls[].child e eventos da linha do tempo) */
export interface CallChild {
  number: string
  flowKey: string
  flowName: string
  version: number
  status: string
  resultLabel: string | null
  currentStages: unknown[]
  startedAt: string | null
  endedAt: string | null
  canOpen: boolean
  /** null sem acesso à filha */
  id: string | null
  sentData: { key: string; label: string; value: unknown }[] | null
}
export interface InstanceCall {
  linkId: string
  stageKey: string
  stageName: string
  wait: boolean
  linkStatus: 'running' | 'finished' | 'cancelled'
  /** null enquanto a filha ainda não foi aberta */
  child: CallChild | null
  lockedText: string | null
}
/** N12: a mãe vista pela filha (InstanceDetail.calledBy e evento call_flow.parent) */
export interface CalledBy {
  number: string
  flowKey: string
  flowName: string
  stageName: string
  canOpen: boolean
  id: string | null
  text: string
}

/** N11: config.multiApproval de uma etapa (continua type user_task) */
export interface MultiApprovalConfig {
  approvers: { source: 'list' | 'group' | 'field'; users?: string[]; group?: string; field?: string }
  mode: 'parallel' | 'sequential'
  rule: { type: 'all' | 'majority' | 'first' | 'min'; min?: number }
  rejectEndsNow?: boolean
  showWho?: boolean
  decisionField?: string | null
}

/** Campo que o motor produz e que só as condições das decisões usam (version.virtualFields) */
export interface VirtualField {
  key: string
  label: string
  type: 'textfield' | 'number'
  kind: 'decision' | 'approval'
  stageKey: string
  forStage: string | null
  values: { value: string; label: string }[]
}

/** N11: posição do aprovador na tarefa ("Aprovação 2 de 3") */
export interface TaskApprovalBrief { roundId: string; position: number; total: number; label: string }
export interface TaskApproval extends TaskApprovalBrief {
  mode: 'parallel' | 'sequential'
  ruleLabel: string
  ruleText: string
  showWho: boolean
  decided: boolean
  decisionField: string | null
  answered: number
  /** null quando showWho é falso e a rodada ainda não foi decidida */
  roster: { userId: string; name: string; status: 'responded' | 'pending'; respondedAt: string | null; isYou: boolean }[] | null
  note: string
}

/** N11: rodada de aprovação de uma solicitação (GET /process-instances/{id}/approvals) */
export interface InstanceApproval {
  id: string
  stageKey: string
  stageName: string
  status: 'open' | 'decided'
  mode: 'parallel' | 'sequential'
  rule: string
  ruleLabel: string
  total: number
  answered: number
  decided: boolean
  result: 'aprovado' | 'reprovado' | null
  approvals: number | null
  rejections: number | null
  summary: string | null
  decidedAt: string | null
  /** null para quem não pode ver a lista (showWho desligado) */
  voters: {
    position: number
    userId: string
    name: string
    status: 'responded' | 'pending' | 'cancelled'
    respondedAt: string | null
    vote: 'approve' | 'reject' | null
    justification: string | null
    cancelReason: string | null
    taskId: string | null
  }[] | null
}


export interface ExternalTaskInfo {
  participantId: string
  name: string
  emailHint: string
  status: 'invited' | 'completed' | 'cancelled' | 'expired'
  invitedAt: string
  opened: boolean
  openedAt: string | null
  verifiedAt: string | null
  validUntil: string
  inviteCount: number
  canResend: boolean
  canCancel: boolean
}

export interface ExternalLinkState {
  state: 'invited' | 'expired' | 'cancelled' | 'completed'
  name: string
  emailHint: string
  stageName: string
  validUntil: string
  locked: { until: string } | null
  codeAttempts: number
}

export interface ExternalTask {
  state: 'open' | 'completed'
  participant: { name: string; email: string }
  protocol: string
  flowName: string
  stageName: string
  request: string | null
  dueAt: string | null
  validUntil: string
  data: { key: string; label: string; value: unknown }[]
  form: { title: string; schema: FormSchema } | null
  attachments: AttachmentInfo[]
  maxAttachments: number
  answers?: Record<string, any>
  receipt?: { code: string; completedAt: string; protocol: string } | null
}

export interface Problem {
  type?: string
  title: string
  status: number
  detail?: string
  code?: string
  correlationId?: string
  errors?: Record<string, string[]>
  problems?: ValidationProblem[]
  /** 423 de edição exclusiva: o estado atual da edição vem junto, sem outra chamada */
  edit?: EditState | null
  /** 422 revision_blockers (N37): o que ainda impede fechar a revisão e os avisos, no formato de `Finding` da documentação */
  blockers?: unknown[]
  warnings?: unknown[]
  /** 409 undo_conflict: a alteração posterior que impede desfazer só esta */
  blockedBy?: HistoryRef | null
  /** 409 integrations_confirmation_required (N01): integrações de escrita já concluídas */
  completedIntegrations?: CancelInfo['completedIntegrations']
  /** 409 area_changed e 422 de área (N31): a contagem e os fluxos atuais da área, ou a área atual do fluxo */
  counts?: unknown
  flows?: unknown
  currentCategory?: string | null
  snapshot?: string
  /** 409 ai_prompt_personal_data e 422 ai_prompt_personal_data_blocked (B09): só tipos e contagens, nunca o valor detectado */
  types?: AiPersonalDataType[]
}
export interface AiPersonalDataType { type: 'cpf' | 'cnpj' | 'email' | 'phone'; count: number }

/** Quem está com a edição exclusiva do rascunho (`holder` nulo = livre). */
export interface EditState {
  holder: { id: string; name: string; photo?: { version?: string } | null } | null
  since: string | null
  lastActivityAt: string | null
  expiresAt: string | null
  mine: boolean
  sameUserOtherSession: boolean
  canTakeOver: boolean
  watching?: boolean
}

/** Áreas do histórico de um rascunho (as Configurações do fluxo ficam de fora). */
export type HistoryArea = 'stage' | 'form' | 'diagram' | 'edit' | 'history' | 'agent'
/** Áreas que têm Desfazer/Refazer, uma por aba do editor. */
export type UndoArea = 'stages' | 'forms' | 'diagram'
export interface HistoryUser { id: string; name: string; photo?: { version?: string } | null }
export interface HistoryRef { id: string; at: string; user?: HistoryUser; summary?: string }

export interface HistoryItem {
  id: string
  seq: number
  at: string
  user: HistoryUser
  area: HistoryArea
  kind: string
  /** texto completo em português, sem horário: a hora é composta na tela a partir de `at`, `reverts` e `restoredTo` */
  summary: string
  targetKey?: string | null
  targetLabel?: string | null
  undone: boolean
  undoneBy: { eventId: string; at: string; user: HistoryUser } | null
  /** este evento é um desfazer: a alteração que ele desfez */
  reverts?: { id: string; at: string } | null
  /** este evento é "voltar a um ponto": o ponto */
  restoredTo?: { id: string; at: string } | null
  canUndo: boolean
  cannotUndoReason?: string | null
  /** agent = aplicado pelo agente de BPMN (selo "via agente") */
  origin?: "user" | "agent"
  agent?: { itemCount: number; itemTitles: string[]; requestSummary: string; /** itens da proposta que ficaram de fora; `number` é a posição (1 a N) na proposta */ skippedItems?: { number: number; title: string; reason: 'not_selected' | string }[] } | null
}

export interface HistoryPage {
  items: HistoryItem[]
  nextCursor: string | null
  total: number
  /** só alterações (sem os eventos de edição); enquanto a API não mandar, a tela conta as da página quando ela é a única */
  changeCount?: number
  draftCreatedAt: string | null
}
export interface HistoryDetail {
  event: HistoryItem
  context: { stageName?: string | null; formTitle?: string | null }
  changes: { label: string; before: string | null; after: string | null }[]
  laterChanges: { id: string; at: string; user: HistoryUser; summary: string }[]
}
export interface RestorePreview {
  events: { id: string; at: string; user: HistoryUser; summary: string }[]
  total: number
  othersCount: number
  others: { id: string; name: string; count: number }[]
}
export interface UndoSlot { eventId: string; summary: string; at: string }
export type UndoState = Record<UndoArea, { undo: UndoSlot | null; redo: UndoSlot | null }>
export interface HistoryResult { version: Version; event: HistoryItem; undoState: UndoState }

/** Edição ativa de um rascunho, como o catálogo a lista. */
export interface DraftEditor { id: string; name: string; since: string; mine: boolean; photo?: { version?: string } | null }

export interface Me {
  id: string
  name: string
  email: string | null
  area: string | null
  roles: string[]
  groups: { key: string; name: string }[]
  permissions: {
    design: boolean; publish: boolean; start: boolean; work: boolean; audit: boolean; admin: boolean
    // permissões granulares (Gates no servidor) — apenas apresentação
    settingsManage: boolean; processesManage: boolean; auditRead: boolean; auditExport: boolean
    reportsInstance: boolean; reportsOperational: boolean; reportsTemplates: boolean; dataSensitive: boolean
    /** console de tenants e domínios: só a conta SuperAdmin */
    platformTenantsManage: boolean
  }
  counters: { openTasks: number }
  /** dados restaurados aguardando a revisão de um administrador */
  safeMode?: boolean
  /** foto importada do Entra ID (só a versão; os bytes vêm de /me/photo) */
  photo?: { version: string } | null
  /** tempo real (ADR-0028): chave pública e prefixo do WebSocket; null/ausente = só a consulta periódica */
  realtime?: { key: string; path: string } | null
  /** método do login atual; SuperAdmin traz a expiração absoluta da sessão */
  auth: { method: 'entra' | 'google' | 'demo' | 'superadmin' | 'local'; expiresAt?: string; idleMinutes?: number }
}

export interface Option { key: string; label: string }

export interface Meta {
  groups: { key: string; name: string; description: string | null }[]
  categories: string[]
  autoSources: Option[]
  /** system: onde a consulta é feita ("API", sistema do catálogo ou "cadastro de usuários") — usado nas mensagens */
  lookupSources: { key: string; label: string; system?: string; fields: (Option & { serverOnly?: boolean })[] }[]
  /** active = false: mapeamento personalizado inativo (a etapa falha até ativar em Integrações → Mapeamentos) */
  serviceOperations: { key: string; label: string; inputs: string[]; outputs: string[]; active: boolean }[]
  endResults: Option[]
  conditionOperators: Option[]
  /** M05: pacotes de componentes ativos na organização (chaves de FORM_PACKAGES); ausente = todos, como antes do recurso */
  formPackages?: string[]
}

export interface CatalogItem {
  /** Tour guiado (N30): o fluxo é o exemplo da própria pessoa */
  tourExample?: boolean
  id: string
  key: string
  name: string
  category: string
  /** ícone do fluxo (id Lucide em kebab-case); null/ausente = padrão (workflow) */
  icon?: string | null
  description: string | null
  status: string
  archived: { at: string; by: { id: string; name: string } } | null
  /** Preferência pessoal, devolvida pelo catálogo para o usuário autenticado. */
  pinned: boolean
  instancePrefix: string
  initiatorGroups?: string[]
  publishedVersion: { version: number; deployed: boolean; publishedAt: string | null } | null
  latestVersion: { version: number; status: string } | null
  hasDraft: boolean
  draftVersion: number | null
  instances: number
  openInstances: number
  updatedAt: string | null
  canStart?: boolean
  draftEditor?: DraftEditor | null
  /** N01: só em GET/PATCH /flows/{key} (o editor usa este tipo); o solicitante pode cancelar antes de etapa concluída (padrão true).
   *  A tela da solicitação usa `InstanceDetail.cancel`, não este campo. */
  requesterCanCancel?: boolean
  /** M08: rascunho da abertura do usuário neste fluxo ("Continuar de onde parei"; GET /catalog/processes) */
  startDraft?: { savedAt: string } | null
  targetDurationDays?: number | null
}

export interface ConditionRule { field: string; operator: string; value: string | number | boolean | null }
export interface Condition { match: 'all' | 'any'; rules: ConditionRule[] }

export interface Transition {
  id: string
  elementId: string
  target: string
  targetName: string
  condition: Condition | null
  conditionText: string
  isDefault: boolean
  label: string | null
}

export interface Stage {
  id: string
  key: string
  elementId: string
  name: string
  type: StageType
  lane: string | null
  position: number
  description: string | null
  /** N02: `reminders` só em tarefa humana com slaDays; ausente ou null = desligado */
  config: Record<string, any> & {
    reminders?: StageReminders | null
    slaValue?: number | null
    slaUnit?: 'hours' | 'days' | 'business_hours' | 'business_days' | null
    onDue?: 'none' | 'route' | 'auto_complete'
    dueTargetKey?: string | null
    dueAnswers?: Record<string, unknown> | null
    escalation?: EscalationRule[]
    multiApproval?: MultiApprovalConfig
    callFlow?: CallFlowConfig
    /** ADR-0029: ausente = visível para todos */
    visibility?: StageVisibility
  }
  form: { id: string; formKey: string; title: string; status: string; fieldCount: number } | null
  incomingCount: number
  outgoing: Transition[]
}

/** Condição de visibilidade no formato do Form.io v5 (`ConditionalEvaluator` no servidor). */
export interface VisibilityCondition { component: string; operator: string; value?: string | number | boolean | null }

/**
 * Visibilidade da etapa (ADR-0029). `show: true` é "Mostrar quando" e `false` é "Ocultar quando". Com `by: 'people'` valem
 * `users` e `groups`; com `by: 'field'`, `conjunction` e `conditions`. Quem executa a etapa e administrador, auditor e
 * gestor de processos sempre a veem.
 */
export interface StageVisibility {
  show: boolean
  by: 'people' | 'field'
  users?: string[]
  groups?: string[]
  conjunction?: 'all' | 'any'
  conditions?: VisibilityCondition[]
}

/** Opção de `GET /directory/people`: usuário ativo ou grupo, para o editor de fluxos. */
export interface DirectoryPerson { type: 'user' | 'group'; id: string; name: string; area: string | null; active: boolean }

export interface EscalationRule {
  trigger: { mode: 'at_due' | 'business_hours_after'; value?: number }
  action: { type: 'notify' | 'reassign' | 'route'; groupKey?: string; targetKey?: string }
}

export interface FieldInfo { key: string; label: string; type: string; values: { value: string; label: string }[]; stages: string[] }

export type AssignmentMode = 'group' | 'field' | 'requester' | 'requester_manager' | 'decision_table' | 'external'

/** Campo que guarda um usuário do sistema (preenchido por consulta de colaborador). */
export interface UserFieldInfo { key: string; label: string; stages: string[] }

export interface ValidationProblem { severity: 'error' | 'warning' | 'info'; code: string; message: string; stageKey: string | null }

export interface Version {
  id: string
  version: number
  status: 'draft' | 'published' | 'retired' | 'suspended'
  lockVersion: number
  hash: string | null
  publishedAt: string | null
  engineDeployed: boolean
  /** Estado do último comando DEPLOY do outbox para esta versão (ADR-0005); ausente ou null quando não há comando. */
  deployState?: 'PENDING' | 'SENDING' | 'FAILED' | 'CONFIRMED' | 'RECONCILIATION_REQUIRED' | null
  /** Motivo da falha do último DEPLOY, redigido pelo servidor (sem stack nem payload). */
  deployError?: string | null
  validation: { problems: ValidationProblem[]; at: string } | null
  catalog: { key: string; name: string; category: string; description: string | null; instancePrefix: string }
  stages: Stage[]
  fields: FieldInfo[]
  virtualFields?: VirtualField[]
  userFields: UserFieldInfo[]
  openingStageKey: string | null
  targetDurationDays?: number | null
  settings?: { targetDurationDays: number | null }
  edit?: EditState | null
}

/**
 * Teste de rascunho (Testar rascunho): execução real e isolada numa cópia oculta do rascunho (openapi.yaml:
 * DraftTestSummary e DraftTest). `displayNumber` ("T-0003") vai nos títulos; `number` ("IRR-T0003") só em detalhe.
 */
export type DraftTestState = 'preparing' | 'ready' | 'processing' | 'running' | 'paused_ax' | 'waiting_timer' | 'completed' | 'stopped' | 'failed'
export interface DraftTestSummary {
  id: string
  number: string | null
  displayNumber: string | null
  status: DraftTestState
  createdBy: { id: string; name: string }
  createdAt: string
  startedAt: string | null
  endedAt: string | null
  draftVersion: number
  draftHash: string
  /** o rascunho mudou depois deste teste (o teste roda a versão retratada) */
  draftChangedSince: boolean
  reusedDeployment: boolean
  expiresAt: string
}
export interface DraftTestWouldAssign { group: { key: string; name: string } | null; users: { id: string; name: string }[] }
export interface DraftTestTask {
  id: string
  stageKey: string
  stageName: string
  rowVersion: number
  schema: FormSchema
  /** contexto já preenchido por etapas anteriores */
  data: Record<string, unknown>
  wouldAssignTo: DraftTestWouldAssign
}
/** E-mail interceptado de um teste: vai só ao testador, com o assunto marcado [TESTE]. */
export interface DraftTestEmail {
  id: string
  event: string
  subject: string
  body: string
  state: string
  sentTo: { name: string; address: string }
  originalRecipients: { to: { recipient: string; name: string | null; address: string | null }[]; cc: { recipient: string; name: string | null; address: string | null }[] }
  originalSubject: string
  /** frase pronta: "Na vida real ele iria para: o grupo GEF (3 pessoas)" */
  wouldGo?: string
  reason: string | null
  createdAt: string
}
/** O que o teste cobriu: etapas visitadas e as de tarefa/fim que não foram (decisões e integrações não entram). */
export interface DraftTestCoverage {
  visited: string[]
  notVisited: { stageKey: string; stageName: string; type: string }[]
  emails: number
}

/** Etapa de integração (API) parada à espera da resposta simulada do testador. */
export interface DraftTestIntegration {
  jobId: string
  stageKey: string
  stageName: string
  operation: { key: string; label: string; axOperation: string }
  /** o que seria enviado à API, já resolvido */
  input: { key: string; label: string; value: unknown }[]
  /** campos de saída da operação, com valores padrão para a resposta simulada */
  outputs: { key: string; label: string; type: string; default: unknown }[]
  lastFailure: { type: string; message: string; at: string } | null
}
export interface DraftTestFailureType { type: string; label: string; defaultMessage: string }

export interface DraftTest extends DraftTestSummary {
  flow: { key: string; name: string }
  result: string | null
  endStageKey: string | null
  /** formulário de abertura, só em `ready` */
  startForm: { stageKey: string; stageName: string; schema: FormSchema } | null
  currentTasks: DraftTestTask[]
  completedStages: { taskId: string; stageKey: string; stageName: string; completedAt: string; actedAsTester: boolean; wouldAssignTo: DraftTestWouldAssign }[]
  timeline: { at: string; kind: string; summary: string; stageKey: string | null; ref: string | null }[]
  /** o que foi preenchido em cada etapa do teste (mesmo formato da tarefa e da solicitação) */
  history: HistoryEntry[]
  /** em `failed`: engine_unavailable, routing_error ou assignment_error */
  /** fase C: integrações paradas, tipos de falha simulável e espera de prazo */
  pendingIntegrations?: DraftTestIntegration[]
  failureTypes?: DraftTestFailureType[]
  waitingTimer?: { stageKey: string; stageName: string; dueAt: string } | null
  /** null antes de abrir */
  coverage?: DraftTestCoverage | null
  error: { code: string; message: string; stageKey: string | null } | null
}

export interface FormSchema { display?: string; components: any[] }

export interface CurrentTask { id: string; name: string; candidateGroup: string | null; candidateGroupName: string | null; assigneeName: string | null; dueAt: string | null; overdue: boolean }

export interface InstanceSummary {
  /** Tour guiado (N30): a solicitação nasceu do exemplo da própria pessoa */
  tourExample?: boolean
  id: string
  number: string
  flow: { key: string; name: string; category: string }
  version: number
  requesterName: string
  requesterArea: string | null
  startedAt: string
  endedAt: string | null
  status: 'starting' | 'running' | 'completed' | 'cancelled' | 'error'
  result: string | null
  resultLabel: string | null
  processing: boolean
  currentTasks: CurrentTask[]
  ageDays: number
  dueAt?: string | null
}

/** Motivo de uma ação bloqueada na tarefa (missing_role, not_in_group, assigned_to_other, task_closed, not_tester, reassign_forbidden). */
export interface TaskBlock { code: string; message: string }

export interface TaskSummary {
  /** Tour guiado (N30): tarefa de uma solicitação do exemplo */
  tourExample?: boolean
  id: string
  name: string
  stageKey: string
  status: 'open' | 'claimed' | 'completing' | 'completed' | 'cancelled' | 'returned'
  candidateGroup: string | null
  candidateGroupName: string | null
  assignee: { id: string; name: string } | null
  completedBy: string | null
  dueAt: string | null
  createdAt: string
  completedAt: string | null
  ageHours: number
  overdue: boolean
  rowVersion: number
  canWork: boolean
  canClaim: boolean
  canRelease: boolean
  canReassign: boolean
  /** por que a conta não pode trabalhar, assumir ou reatribuir; null quando pode. A mensagem vem pronta em pt-BR. */
  workBlock?: TaskBlock | null
  claimBlock?: TaskBlock | null
  reassignBlock?: TaskBlock | null
  /** M13:quem assumiu pode passar a tarefa a um colega do mesmo grupo */
  canPass?: boolean
  /** M09: a etapa permite devolver e quem pergunta pode executá-la */
  canReturn?: boolean
  /** M12: aprovação simples da etapa e se pode concluir em lote */
  simpleApproval?: boolean
  canCompleteInBatch?: boolean
  /** N11: aprovação múltipla; null/ausente = tarefa comum */
  approval?: TaskApprovalBrief | null
  instance?: { id: string; number: string; flowKey: string; flowName: string; requesterName: string; requesterArea: string | null; startedAt: string; status: string }
}


/** M12: item do retorno de POST /tasks/batch */
export interface BatchItem {
  taskId: string
  number: string | null
  taskName: string | null
  ok: boolean
  code: string | null
  message: string | null
  task: TaskSummary | null
}

export interface BatchResult {
  batchId: string
  action: 'claim' | 'release' | 'reassign' | 'complete'
  total: number
  succeeded: number
  failed: number
  items: BatchItem[]
}

export interface AnalyticsSummary {
  totalDuration: { averageSeconds: number | null; medianSeconds: number | null; p90Seconds: number | null }
  onTime: { tasksPercent: number | null; instancesPercent: number | null }
  volume: { opened: number; completed: number; cancelled: number }
  sampleSize: number
}

export interface AnalyticsStage {
  stageKey: string
  stageName: string
  waitingSeconds: number | null
  executionSeconds: number | null
  onTimePercent: number | null
  openCount: number
  oldestOpenAt: string | null
  reworkCount: number
  sampleSize: number
}

export interface AnalyticsTrend { date: string; opened: number; completed: number; cancelled: number }

export interface TimelineEvent { at: string; type: string; title: string; detail: string; taskId?: string; data?: Record<string, any>; child?: CallChild | null; parent?: CalledBy | null }

export interface AttachmentInfo { id: string; name: string; size: number; type: string; fieldKey: string | null; avStatus: string; taskId: string | null; supplierActionId: string | null; uploadedAt: string }

export interface InstanceComment {
  id: string
  author: { id: string; name: string }
  body: string
  createdAt: string
  hidden: boolean
  hiddenBy: { name: string; reason: string; at: string } | null
  attachments: AttachmentInfo[]
  canHide: boolean
}

export interface CommentPerson { id: string; name: string; area: string | null }
export interface InstanceCommentsResponse { data: InstanceComment[]; people: CommentPerson[] }

export interface HistoryEntry {
  id: string
  kind: 'form' | 'system'
  stageKey: string
  stageName: string
  authorName: string
  createdAt: string
  revision: number | null
  form?: { title: string; schema: FormSchema; hash: string | null }
  payload?: Record<string, any>
  metadata?: { lookups?: Record<string, { source: string; value: string; transport: string; at: string }> }
  attachments?: AttachmentInfo[]
}

export interface SupplierActionInfo {
  id: string
  kind: string
  action: string
  responsible: string
  dueDate: string | null
  location: string | null
  notes: string | null
  status: 'pending' | 'done' | 'superseded'
  completedBy: string | null
  completedAt: string | null
  completionNotes: string | null
  evidences: AttachmentInfo[]
}

export interface TaskDetail extends TaskSummary {
  /** N11: detalhe da rodada para o aprovador */
  approval?: TaskApproval | null
  description: string | null
  form: { id: string; formKey: string; title: string; schema: FormSchema } | null
  data: Record<string, any>
  draft: Record<string, any> | null
  submission: { id: string; authorName: string; createdAt: string; revision: number } | null
  actionPlan: { mode: 'capture' | 'execute'; actions: SupplierActionInfo[] } | null
  attachments: AttachmentInfo[]
  timeline: TimelineEvent[]
  history: HistoryEntry[]
  /** M13: a última passagem foi feita por quem pergunta e a tarefa segue aberta com outra pessoa */
  passedByYou?: { toName: string; at: string } | null
  /** M09: a tarefa foi reaberta por uma devolução */
  returnedFrom?: { fromStageName: string; byName: string; reason: string; at: string } | null
}

/** M09: etapa humana já concluída para onde a solicitação pode voltar (GET /tasks/{id}/return-targets) */
export interface ReturnTarget {
  stageKey: string
  stageName: string
  completedByName: string | null
  completedAt: string | null
  /** quem concluiu antes, se ainda ativo; null = a tarefa vai para o grupo */
  reopensTo: { id: string; name: string } | null
  groupName: string | null
  available: boolean
  unavailableReason: 'parallel_open' | 'parallel_branch' | 'integration' | null
  unavailableText: string | null
}

/** M13: colega ativo do grupo candidato (GET /tasks/{id}/colleagues) */
export interface TaskColleague { id: string; name: string; area: string | null; openTasks: number }

/** M11: solicitação achada pela busca global (GET /search) */
export interface SearchResult {
  id: string
  number: string
  flowKey: string
  flowName: string
  requesterName: string
  status: string
  startedAt: string
  /** etapas em aberto */
  currentStages: string[]
  /** onde o termo foi achado: protocolo, solicitante ou um campo marcado como pesquisável */
  match: { kind: 'number' | 'requester' | 'field'; label: string | null; value: string } | null
}

export interface SearchResponse {
  query: string
  data: SearchResult[]
  /** scope=top conta só até 100: acima disso total = 100 e totalCapped = true */
  meta: { page: number; total: number; totalCapped: boolean; lastPage: number }
  /** só na página 1: até 5 fluxos cujo nome contém o termo */
  flows: { key: string; name: string; runningCount: number }[]
}

export interface InstanceDetail extends InstanceSummary {
  tasks: TaskSummary[]
  submissions: { id: string; stageKey: string; stageName: string; authorName: string; revision: number; createdAt: string }[]
  attachments: AttachmentInfo[]
  supplierActions: SupplierActionInfo[]
  diagram: { bpmnXml: string | null; activeElements: string[]; completedElements: string[]; endElement: string | null }
  pendingCommands: { id: string; command: string; state: string; attempts: number }[]
  history: HistoryEntry[]
  comments?: InstanceComment[]
  /** N01: se o usuário pode cancelar e o pedido registrado (opcionais até a API entregar) */
  cancel?: CancelInfo
  cancellation?: Cancellation | null
  /** N11: rodadas de aprovação múltipla */
  approvals?: InstanceApproval[]
  /** N12: filhas abertas por etapas Chamar fluxo desta solicitação */
  calls?: InstanceCall[]
  /** N12: a solicitação é filha de outra (null/ausente = aberta de forma normal) */
  calledBy?: CalledBy | null
  /** N12: esta solicitação está esperando outro fluxo terminar */
  waiting?: { label: string; stageKey: string; stageName: string; childFlowKey: string } | null
}

// ---- Onda 1 do roadmap: contrato em openapi.yaml (components.schemas) ----

/** N01: por que o usuário não pode cancelar */
export type CancelBlockedReason = 'closed' | 'cancelling' | 'test' | 'stage_completed' | 'requester_disabled' | 'forbidden'

export interface CancelInfo {
  allowed: boolean
  blockedReason: CancelBlockedReason | null
  /** integrações de escrita já concluídas: com itens, cancelar exige confirmIntegrations=true e não desfaz nada fora */
  completedIntegrations: { name: string; stageName: string; at: string }[]
}

export interface Cancellation {
  /** requested enquanto o engine não confirma */
  status: 'requested' | 'done'
  requestedAt: string
  cancelledAt: string | null
  byName: string
  reason: string
}

/** resposta 202 de POST /process-instances/{id}/cancel (Idempotency-Key obrigatória; reason de 10 a 500) */
export interface CancelResult { instance: InstanceSummary; cancellation: Cancellation; message: string }

/** M08: rascunho da abertura; um por usuário e fluxo, expira 30 dias após o último salvamento */
export interface StartDraft {
  flowKey: string
  /** versão publicada em que foi salvo */
  version: number
  currentVersion: number
  /** version ≠ currentVersion: avisar; `data` já vem só com os campos que ainda existem */
  versionChanged: boolean
  droppedFields: Option[]
  data: Record<string, any>
  savedAt: string
  expiresAt: string
}

/** M10: telas com visões salvas */
export type ViewScreen = 'tasks' | 'my-requests' | 'monitor'

/** visão salva pelo usuário; as abas da tela (Minhas tarefas, Tarefas do meu grupo…) são as prontas, sem registro */
export interface UserView {
  id: string
  screen: ViewScreen
  name: string
  /** parâmetros da grade como na URL (valores string); `scope` diz em qual aba a visão entra */
  query: Record<string, string>
  isDefault: boolean
  /** partes ignoradas ao aplicar */
  warnings: { code: 'flow_missing' | 'group_missing'; message: string }[]
}

/** GET /me/views?screen= (só as salvas) */
export interface UserViews { data: UserView[] }

/** N02: lembretes da etapa humana (Stage.config.reminders); só valem com slaDays e ficam na versão */
export interface StageReminders {
  /** lembrete antes do vencimento */
  enabled: boolean
  /** percent: 10 a 95 do prazo decorrido (padrão 80); hours: 1 a 720 horas antes */
  before: { mode: 'percent' | 'hours'; value: number }
  /** aviso no vencimento */
  overdue: boolean
}

export interface PackagePreview {
  package: { fileName: string; hash: string; formatVersion: number; productVersion: string; exportedAt: string | null; author: string; integrity: string }
  flow: { key: string; name: string; category: string; prefix: string; sourceVersion?: number | null }
  counts: { stages: number; forms: number; notifications: number; scenarios: number }
  destination: { flowExists: boolean; flow?: { key: string; name: string } | null; hasDraft: boolean; nextVersion?: number | null; defaultMode: 'new_version' | 'new_flow'; newVersionBlockedReason?: string | null; suggestedKey: string }
  notIncluded: string[]
  groups: {
    missing: { key: string; name: string; usedIn: number; options: string[]; default: string }[]
    present: { key: string; name: string; usedIn: number; existingName?: string }[]
  }
  operations: {
    missing: { operation: string; label: string; kind: 'lookup' | 'task'; usedIn: number; expects: { inputs: string[]; outputs: string[] }; candidates: { operation: string; label: string; matches: boolean }[]; options: string[]; default: string }[]
    present: { operation: string; label: string; existingLabel?: string; matches: boolean }[]
  }
  pendingCount: number
}

export interface PackageApplyResult {
  flow: Record<string, unknown>
  version: Record<string, unknown>
  mode: 'new_version' | 'new_flow'
  created: { groups: number; scenarios: number }
  pending: { groups: Record<string, unknown>[]; operations: Record<string, unknown>[] }
  validation: { errors: number; warnings: number }
  edit: EditState | null
}

export type ScenarioSituation = 'never' | 'running' | 'passed' | 'failed' | 'outdated' | 'error'
export interface ScenarioPathEntry { stageKey: string; name: string; kind: 'task' | 'integration' | 'timer' | 'end'; differs: boolean }
export interface TestScenarioRun {
  id: string
  status: 'queued' | 'running' | 'passed' | 'failed' | 'outdated' | 'error'
  situation: Exclude<ScenarioSituation, 'never'>
  message: string | null
  startedAt?: string | null
  endedAt?: string | null
  draftVersion?: number | null
  progress: { done: number; total: number }
  expectedPath: ScenarioPathEntry[]
  actualPath: ScenarioPathEntry[] | null
  divergesAt: number | null
  expectedResult: string | null
  actualResult: string | null
}
export interface TestScenario {
  id: string
  name: string
  createdBy: { id: string | null; name: string | null }
  createdAt: string
  sourceVersion: number | null
  steps: number
  expected: { summary: string; stages: number; result: string | null; resultLabel: string | null; finalStatus: string; path: ScenarioPathEntry[] }
  situation: ScenarioSituation
  run: TestScenarioRun | null
}
export interface TestScenarioList {
  data: TestScenario[]
  summary: { total: number; passed: number; failed: number; outdated: number; running: number; error: number; never: number }
  limit: number
  draftVersion: number | null
  running: boolean
  lastRunAt: string | null
  blockPublishOnFailingScenarios: boolean
}

export interface Paged<T> { data: T[]; meta: { page: number; total: number; lastPage: number; perPage?: number } }

// ---------- Configurações ----------
export type SettingStatus = 'configured' | 'incomplete' | 'test_pending' | 'error' | 'disabled'

export interface ValidationCheck { name: string; ok: boolean; code?: string | null; message?: string | null; detail?: string | null; warning?: boolean }

export type BackupScope = 'database' | 'data' | 'full'

export interface BackupEntry {
  id: string
  scope: BackupScope
  origin: 'manual' | 'schedule' | 'pre_restore'
  scheduleId: string | null
  bytes: number
  /** Só no nível Aplicação inteira: imagens ficam fora da pasta do backup, uma vez por digest. */
  imagesBytes: number
  inLocal: boolean
  inAzure: boolean
  keyFingerprint: string
  backupAt: string
  verifiedAt: string | null
  verification: { ok?: boolean } | null
  keepUntil: string | null
}

export interface BackupJobView {
  id: string
  kind: string
  status: 'pending' | 'running' | 'succeeded' | 'failed'
  backupId: string | null
  stage: string | null
  percent: number
  scope: BackupScope | null
  errorCode: string | null
  errorDetail: string | null
  requestedBy: string | null
  createdAt: string | null
  startedAt: string | null
  finishedAt: string | null
}

export interface BackupStatus {
  mode: 'normal' | 'pause' | 'maintenance' | 'safe'
  organization: string
  agent: { online: boolean; lastBeatAt: string | null }
  lastBackup: BackupEntry | null
  nextRunAt: string | null
  recoveryKey: { fingerprint: string; confirmedAt: string; confirmedBy: string } | null
  lastRestoreTest: { at: string | null; backupId: string; ok: boolean } | null
  warnings: string[]
  activeJob: BackupJobView | null
}

export interface BackupScheduleConfig {
  id?: string
  enabled: boolean
  frequency: 'daily' | 'weekly' | 'monthly'
  time: string
  weekday: number | null
  monthDay: number | 'last' | null
  scope: BackupScope
  azure: boolean
  keep: number
  verify: boolean
  createdAt?: string
}

export interface BackupSettingsValue {
  timezone: string
  localCopies: number
  azure: { enabled: boolean; folder: string }
  schedules: BackupScheduleConfig[]
  recoveryKey: { publicKey: string; fingerprint: string; confirmedAt: string; confirmedBy: string } | null
  azureTarget: { accountName: string | null; container: string | null; pathPrefix: string; emulator: boolean } | null
}

export interface SafeModeView {
  active: boolean
  restoredTo: string | null
  backupId: string | null
  canUndo: boolean
  auditEvents: number
  pendingCommands: number
  pendingEmails: number
  integrations: { instance: string | null; stage: string | null }[]
}

export interface MaintenanceView {
  mode: 'normal' | 'pause' | 'maintenance' | 'safe'
  stage: string | null
  percent: number | null
  failed: string | null
}

export interface SettingView<T = Record<string, any>> {
  key: string
  slug?: string
  label: string
  status: SettingStatus
  statusDetail: string | null
  version: number
  value: T
  updatedAt: string | null
  updatedBy: string | null
  lastValidation: ({ ok: boolean; code?: string; message?: string; step?: string; checks?: ValidationCheck[]; durationMs?: number; by?: string; version?: number } & Record<string, any>) | null
  lastValidatedAt: string | null
  activatedAt: string | null
  requiresActivation: boolean
}

export interface SecretMeta { configured: boolean; source: string | null; updatedAt: string | null; readable: boolean }

export interface Branding { appName: string; orgName: string; tagline: string; colors: { primary: string; secondary: string; accent: string }; derived?: { onPrimary: string; onSecondary: string; primaryText: string; primaryHover: string }; assets: { main: string | null; compact: string | null; favicon: string | null }; links?: BrandingLinks; version: number }

/** Links institucionais da tela de login (https:// ou mailto:; null = não exibido). */
export interface BrandingLinks { support: string | null; privacy: string | null; help: string | null }

export interface SyncRun {
  id: string; mode: 'full' | 'delta' | 'preview'; trigger: string; status: 'queued' | 'running' | 'completed' | 'partial' | 'failed' | 'blocked'
  transport: string; startedAt: string | null; finishedAt: string | null; durationMs: number | null; totals: Record<string, number>
  errorCode: string | null; errorMessage: string | null; cursorAdvanced: boolean; requestedBy: string | null; createdAt: string; correlationId: string | null
  errorsCount: number; errors?: { type: string; id: string | null; code: string; message: string }[]; log?: { at: string; ms: number; level: 'success' | 'info' | 'warning' | 'error'; step: string; message: string; data?: Record<string, unknown> }[]; explain?: { title: string; cause: string; action: string } | null; plan?: { changes: { action: string; type: string; label: string; hint?: string; access?: { roles: string[]; groups: string[] } }[]; note: string } | null
}

export interface AuditEventRow {
  id: string; occurredAt: string; category: string; action: string; label: string; outcome: 'success' | 'failure' | 'blocked'
  actorType: 'user' | 'system'; actorName: string | null; actorUpn: string | null; entityType: string; entityId: string | null; objectName: string | null
  flowKey: string | null; definitionVersion: number | null; instanceNumber: string | null; processInstanceId: string | null; engineProcessInstanceId: string | null
  stageKey: string | null; taskId: string | null; correlationId: string | null; causationId: string | null
  actorOid?: string | null; formSchemaVersionId?: string | null; idempotencyKey?: string | null; outboxId?: string | null; operation?: string | null; ipAddress?: string | null
  data?: Record<string, any>; diff?: Record<string, { from: any; to: any }> | null; related?: AuditEventRow[]
}

export interface ReportJobView {
  id: string; type: string; format: 'pdf' | 'csv' | 'xlsx'; status: 'queued' | 'rendering' | 'ready' | 'failed' | 'expired'; progress: number
  parameters: Record<string, any>; processInstanceId: string | null; renderer: string | null; template: { id: string; version: number } | null
  errorCode: string | null; error: string | null; fileName: string | null; size: number | null; rows: number | null
  createdAt: string; finishedAt: string | null; expiresAt: string | null
}

// ---------- Notificações (N08) ----------
export interface UserNotification {
  id: string
  type: 'task_assigned' | 'task_reassigned' | 'task_passed' | 'task_returned' | 'task_reminder' | 'task_overdue' | 'task_escalated' | 'instance_cancelled' | 'instance_ended'
    | 'instance_comment_mentioned' | 'instance_commented' | 'approval_decided' | 'approval_cancelled' | 'comment_hidden' | 'integration_failed' | 'instance_waiting_fix' | 'call_flow_failed' | 'draft_edit_released'
    | 'docflow_review_requested' | 'docflow_review_decided'
  /** pronto na API; o front não monta o texto */
  title: string
  /** número da solicitação e nome do fluxo, ex.: "IRR-000001/26 · Item Reprovado"; na documentação, "Rev. 2 — título · pedida por Fulana" */
  subtitle: string | null
  /** `doc_flow` (N37, revisão de documentação de processo): sem tarefa nem solicitação, só a chave do documento */
  reference: { kind: 'task' | 'instance' | 'doc_flow'; taskId: string | null; instanceId: string | null; flowKey?: string }
  /** caminho do SPA: a tarefa, se a pessoa ainda pode trabalhar nela, senão a solicitação; na documentação, `/doc-flows/{chave}?tab=revisoes` */
  url: string
  readAt: string | null
  createdAt: string
}
export interface UserNotificationList { data: UserNotification[]; unreadCount: number; meta: { page: number; perPage: number; total: number; lastPage: number } }
export interface TeamsConnection { id: string; name: string; system: string }
export interface TeamsSettingValue {
  enabled: boolean
  connectionId: string | null
  connection: TeamsConnection | null
  eligibleConnections: TeamsConnection[]
  preview: { title: string; subtitle: string; due: string; action: string; note: string }
}

// ---------- Agente de BPMN (IA) — ADR-0030 ----------
export type AiProvider = 'anthropic' | 'openai_compatible' | 'mock'
export type AiTestCode = 'credential_invalid' | 'target_blocked' | 'timeout' | 'throttled' | 'provider_error'
export interface AiConnectionTest { ok: boolean; provider: string; model: string; responseTimeMs: number; code: AiTestCode | null; testedAt?: string; current?: boolean }
export interface AiAgentConfig {
  enabled: boolean
  provider: AiProvider
  baseUrl: string | null
  model: string
  requestsPerUserPerDay: number
  maxPromptCharacters: number
  retentionDays: number
  /** B01: preço por milhão de tokens (null = não informado); só alimenta o custo estimado da medição */
  inputPricePerMillion?: number | null
  outputPricePerMillion?: number | null
  /** B13: preço da leitura e da escrita de cache por milhão de tokens (null = não informado; sem ele o custo não conta o cache) */
  cacheReadPricePerMillion?: number | null
  cacheWritePricePerMillion?: number | null
  currency?: AiCurrency
  /** B17: modo de aplicação da organização ("confirm" é o padrão); mudar não invalida o teste de conexão */
  applyMode?: AiApplyMode
  /** B03: provedor reserva (ausente em API antiga) */
  fallback?: AiAgentFallback | null
  /** só metadados: a chave nunca volta da API */
  secret: { configured: boolean; source: string | null; updatedAt: string | null; updatedByName?: string | null }
  lastConnectionTest: AiConnectionTest | null
  /** instância de demonstração: o agente nunca pode ser ligado (PUT e teste dão 409) */
  demo?: boolean
  version: number
}
export type AiCurrency = 'BRL' | 'USD'
/** B17: "confirm" = toda proposta espera a revisão; "auto_low_risk" = aplica sozinho o que for só texto */
export type AiApplyMode = 'confirm' | 'auto_low_risk'
/** B17: preferência da pessoa (GET/PUT /me/ai-agent/preferences); "never" recusa a aplicação automática para ela */
export interface AiAgentPreferences { autoApply: 'organization' | 'never'; /** só resposta: o modo da ORGANIZAÇÃO, sem a preferência pessoal */ organizationApplyMode?: AiApplyMode }
/** B17: por que a proposta não foi aplicada sozinha */
export type AiAutoApplyReason = 'organization_off' | 'person_opted_out' | 'not_low_risk' | 'has_pending' | 'new_errors' | 'locked'
/** Provedor reserva (B03): nasce desligado e só liga depois de um teste bem-sucedido dos valores salvos dele; a chave nunca volta */
export interface AiAgentFallback {
  enabled: boolean
  provider: AiProvider
  baseUrl: string | null
  model: string
  secretConfigured: boolean
  secret?: { configured: boolean; source: string | null; updatedAt: string | null; updatedByName?: string | null }
  lastConnectionTest: AiConnectionTest | null
}
/** null quando falta o preço de entrada ou o de saída */
export type AiAgentCost = { amount: number; currency: AiCurrency } | null
/** Medição do agente (B01): só números e rótulos de modelo, nunca texto de pedido ou de resposta */
export interface AiAgentMetrics {
  period: { from: string; to: string }
  /** applied inclui as aplicadas sozinhas (autoApplied, B17); undone inclui as desfeitas delas (autoUndone) */
  totals: { requests: number; answered: number; proposals: number; applied: number; discarded: number; undone: number; autoApplied?: number; autoUndone?: number; textOnly: number; unsupported: number; invalid: number; providerUnavailable: number; limitReached: number; cancelled: number; stale: number }
  /** entre 0 e 1; null quando o divisor é zero. B17: autoUndoRate e manualUndoRate separam o desfeito das aplicadas sozinhas do das manuais */
  rates: { applyRate: number | null; undoRate: number | null; invalidRate: number | null; autoUndoRate?: number | null; manualUndoRate?: number | null }
  /** p50 e p95 são estimativas por faixa */
  latencyMs: { avg: number | null; p50: number | null; p95: number | null }
  /** B13: cacheRead e cacheWrite são os tokens lidos e gravados no cache de prompt (fora de input) */
  tokens: { input: number; output: number; cacheRead?: number; cacheWrite?: number }
  /** B13: leitura de cache ÷ (leitura + entrada normal); null sem uso de cache */
  cacheHitRate?: number | null
  /** B11: respostas corrigidas pelo agente e corrigidas ÷ tentativas de correção (null sem tentativa) */
  selfCorrected?: number
  correctionSuccessRate?: number | null
  /** B13: tamanho do contexto enviado (entrada normal + leitura + gravação de cache) e pedidos compactados */
  context?: { avgTokens: number | null; maxTokens: number | null; compactedRequests: number }
  /** B10: consultas de ferramenta de leitura, só números e nomes (nunca argumentos nem resultados); byName traz as 10 mais usadas */
  tools?: { calls: number; byName: { name: string; count: number }[] }
  cost: AiAgentCost
  /** só os dias com pedidos */
  byDay: { date: string; requests: number; applied: number; invalid: number; inputTokens: number; outputTokens: number; cacheRead?: number; cacheWrite?: number; cacheHitRate?: number | null }[]
  byModel: { provider: string; model: string | null; requests: number; applyRate: number | null; invalidRate: number | null; avgLatencyMs: number | null; inputTokens: number; outputTokens: number; cacheRead?: number; cacheWrite?: number; cacheHitRate?: number | null; cost: AiAgentCost }[]
  byPromptVersion: { promptVersion: string | null; requests: number; applyRate: number | null; invalidRate: number | null }[]
  topRejections: { message: string; count: number }[]
}
export interface AiAgentUsage { date: string; requests: number; people: number; maxPerPerson: number; resetsAt?: string }
export type AiUnavailableReason = 'organization_disabled' | 'forbidden' | 'edit_locked' | 'published_read_only' | 'daily_limit_reached' | 'demo_unavailable'
export interface AiAvailability {
  available: boolean
  reason: 'available' | AiUnavailableReason | null
  usedToday: number
  dailyLimit: number
  remainingToday: number
  resetsAt?: string
  consentRequired?: boolean
  /** provedor da organização e limite do pedido, para o aviso e o contador da gaveta (opcionais até o servidor mandar) */
  provider?: AiProvider
  maxPromptCharacters?: number
  /** B17: modo efetivo para a pessoa: o da organização, ou "confirm" quando ela escolheu "Nunca aplicar sozinho" */
  applyMode?: AiApplyMode
  /** B12/F05: modo "Perguntar" (só texto, sem trava de edição); vale em versão publicada e em rascunho de outra pessoa */
  explainAvailable?: boolean
  explainReason?: 'available' | 'organization_disabled' | 'forbidden' | 'daily_limit_reached' | 'demo_unavailable'
}
export type AiConversationStatus = 'preparing' | 'text_only' | 'proposal' | 'stale' | 'unsupported' | 'invalid' | 'provider_unavailable' | 'limit_reached' | 'applied' | 'discarded' | 'cancelled'
export type AiChange = 'new' | 'changed' | 'removed'
export type AiItemType = 'stage' | 'route' | 'condition' | 'assignee' | 'form_field' | 'flow_info' | 'text'
/** B08: item flow_info (só em fluxo novo); cada lado traz só o que o agente preencheu */
export interface AiFlowInfo { description?: string | null; icon?: string | null }
export interface AiAssignee {
  kind: string; name: string
  fallbackGroup?: { key: string; name: string } | null
  excludeRequester?: boolean
  fields?: { key: string; label: string }[]
  decisionTable?: { id: string; name: string }
  inputs?: { columnKey: string; columnLabel: string; fieldKey: string; fieldLabel: string }[]
  resultGroupMap?: { result: string; group: { key: string; name: string } | null }[]
}
export interface AiFieldPreview {
  key: string; label: string; type: string; required: boolean
  description?: string; placeholder?: string
  parent?: string; parentLabel?: string
  options?: { label: string; value: string }[]
  validate?: { minLength?: number; maxLength?: number; min?: number; max?: number }
  validateText?: string
  visible?: string | null; calculation?: string | null
}
export interface AiConditionLeg { label: string; toName: string }
/** só as propriedades alteradas: rótulo, descrição e dica do campo, nome e descrição da etapa ('' = sem texto); required é boolean */
export interface AiStageSla { value: number; unit: 'hours' | 'days' | 'business_hours' | 'business_days'; text: string; reminders?: { enabled: boolean; beforePercent: number; text: string } | null }
/** B14: par do mapeamento de uma chamada de fluxo, com os rótulos prontos do servidor (from e to são chaves de campo) */
export interface AiCallFlowPair { from: string; fromLabel: string; to: string; toLabel: string }
/** B14: preview.config.callFlow da etapa nova de subprocesso (kind service_task). flowKey e flowName null = fluxo ainda não escolhido; outputs só com wait */
export interface AiCallFlowPreview { flowKey: string | null; flowName: string | null; wait: boolean; inputs: AiCallFlowPair[]; outputs: AiCallFlowPair[] }
/** B14: aprovação por várias pessoas (config da etapa nova ou before/after de set_multi_approval); text é a frase pronta do servidor, name null = ainda não escolhido */
export interface AiMultiApprovalPreview {
  text: string
  approvers: { kind: 'group' | 'field' | 'list'; name: string | null }
  mode: 'parallel' | 'sequential'
  rule: { type: 'all' | 'majority' | 'first' | 'min'; min?: number }
  rejectEndsNow: boolean
}
/**
 * B14: e-mail ao responsável. before só traz enabled e groupPolicy (o agente não vê o texto gravado). subjectExample e bodyExample são o
 * texto renderizado com valores fictícios marcados como exemplo, nunca dado de solicitação; subject e bodyExample null = o texto atual fica.
 */
export interface AiNotificationPreview { enabled: boolean; groupPolicy: 'members' | 'group_mailbox'; textChanged?: boolean; subject?: string | null; subjectExample?: string | null; bodyExample?: string | null }
export type AiPropValues = {
  label?: string; description?: string; placeholder?: string; required?: boolean; name?: string; sla?: AiStageSla | null; options?: AiFieldPreview['options']; validate?: AiFieldPreview['validate'] | null; visible?: string | null; calculation?: string | null
  /** B14: changes ["notification"], ["return"] e ["multiApproval"] (before.multiApproval null = a etapa ainda não é aprovação por várias pessoas) */
  notification?: AiNotificationPreview; return?: { allowReturn: boolean }; multiApproval?: AiMultiApprovalPreview | null
}
export interface AiPreview {
  stageKey?: string
  name?: string
  kind?: string
  description?: string
  config?: {
    operation?: { key: string; label: string } | null; timer?: { mode: 'duration' | 'date'; duration?: string; dateField?: string; text: string }
    /** B14: etapa nova de subprocesso e etapa nova de aprovação por várias pessoas */
    callFlow?: AiCallFlowPreview; multiApproval?: AiMultiApprovalPreview
  }
  afterStageKey?: string | null
  assignee?: AiAssignee | null
  /** itens "changed" de campo ou etapa: o que mudou (nomes das propriedades) e os valores antes e depois; a key do campo nunca muda */
  changes?: string[]
  fromKey?: string
  toKey?: string
  fromName?: string
  toName?: string
  before?: AiConditionLeg[] | AiAssignee | AiPropValues | AiFlowInfo
  after?: AiConditionLeg[] | AiAssignee | AiPropValues | AiFlowInfo
  /** B08: nota pronta do servidor (ex.: o Desfazer não reverte descrição e ícone do flow_info) */
  note?: string
  stageName?: string
  field?: AiFieldPreview
  reconnect?: { fromName: string; toName: string }[]
  references?: { kind: string; severity: string; where: string; text: string }[]
}
/** `pending`: o que ainda fica por fazer depois de aplicar (ex.: grupo de contingência, condição da decisão); vazio quando nada */
export interface AiProposalItem { id: string; type: AiItemType; change: AiChange; label: string; description: string; selected: boolean; preview: AiPreview; dependsOn?: string[]; pending?: string[] }
export interface AiValidationProblem { severity?: string; message?: string; stageKey?: string | null; [key: string]: unknown }
/** B12/F05: "ask" pede mudanças; "explain" (Perguntar) responde só em texto */
export type AiMode = 'ask' | 'explain'
/** B12/F05: etapa, campo ou rota do pedido; os rótulos vêm do servidor */
export interface AiFocus {
  stageKey?: string; fieldKey?: string; routeFrom?: string; routeTo?: string
  stageLabel?: string; fieldLabel?: string; routeFromLabel?: string; routeToLabel?: string; routeLabel?: string
}
export interface AiConversation {
  id: string
  status: AiConversationStatus
  prompt?: string | null
  responseText?: string | null
  proposal?: { baseRevision: number; summary: string; items: AiProposalItem[] } | null
  /** B03: o provedor reserva respondeu; provider e model da conversa são os de quem respondeu */
  usedFallback?: boolean
  staleBy?: { name: string; changedAt: string } | null
  errorCode?: AiTestCode | 'invalid_proposal' | 'unsupported_operation' | 'context_too_large' | null
  /** B08: origin "new_flow" = primeiro pedido para montar um fluxo recém-criado e ainda em branco */
  origin?: 'editor' | 'new_flow' | null
  /** null quando só flow_info foi aplicado (sem entrada no histórico para desfazer); B17: automatic = aplicada sozinha */
  applied?: { at: string; itemIds: string[]; skippedItemIds: string[]; historyEntryId: string | null; automatic?: boolean; validation: { valid: boolean; problems: AiValidationProblem[] } } | null
  /** B17: a proposta foi aplicada sozinha (o Desfazer usa applied.historyEntryId) */
  autoApplied?: boolean
  eligibleForAutoApply?: boolean
  /** B17: por que não foi aplicada sozinha; null quando foi ou quando não se aplica */
  autoApplyReason?: AiAutoApplyReason | null
  /** B12/F05: fio (igual ao id do primeiro pedido), número do pedido no fio, modo e foco */
  threadId?: string
  turn?: number
  mode?: AiMode
  focus?: AiFocus | null
  /** B12/F05: perguntas do agente; só perguntas vem como text_only, proposta com perguntas como proposal */
  questions?: string[] | null
  /** B11: o agente corrigiu a própria resposta uma vez; correction traz o motivo e a frase do servidor */
  corrected?: boolean
  correction?: { reason: 'rejected' | 'new_errors' | 'asked'; summary: string } | null
  createdAt: string
  updatedAt: string
}
export interface ServiceAccount {
  id: string
  name: string
  scopes: string[]
  flowKeys: string[]
  allowedIps: string[]
  expiresAt: string
  revokedAt: string | null
}
export interface WebhookSubscription {
  id: string
  name: string
  url: string
  flowKeys: string[]
  events: string[]
  enabled: boolean
}
export interface WebhookDelivery {
  id: string
  subscriptionId: string
  event: string
  status: 'pending' | 'sending' | 'dead' | 'delivered'
  attempts: number
  httpStatus: number | null
  createdAt: string
  updatedAt: string
  availableAt: string
}
