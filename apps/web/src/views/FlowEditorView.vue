<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useConfirm } from 'primevue/useconfirm'
import Dialog from 'primevue/dialog'
import MultiSelect from 'primevue/multiselect'
import Menu from 'primevue/menu'
import { api, apiBlob, ApiError, errorMessage, saveBlob } from '@/api/http'
import type { AiConversation, CatalogItem, Condition, FormSchema, HistoryRef, HistoryResult, StageAddType, UndoArea, UndoState, ValidationProblem, Version } from '@/api/types'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'
import { useEditLock } from '@/composables/useEditLock'
import { FormUndoStack } from '@/composables/historyText'
import { useDraftTest } from '@/composables/useDraftTest'
import { deleteLocalDraft, localDraftKey, readLocalDraft, saveLocalDraft, type LocalDraft } from '@/composables/localDrafts'
import { fmtTime } from '@/composables/format'
import { fmtDateTime, STAGE_TYPE_LABELS } from '@/composables/format'
import StatusPill from '@/components/StatusPill.vue'
import StagesWorkspace from '@/components/editor/StagesWorkspace.vue'
import PublishDialog from '@/components/editor/PublishDialog.vue'
import EditLockPill from '@/components/editor/EditLockPill.vue'
import EditLockBanner from '@/components/editor/EditLockBanner.vue'
import EditIdleNotice from '@/components/editor/EditIdleNotice.vue'
import TakeOverDialog from '@/components/editor/TakeOverDialog.vue'
import UndoRedoBar from '@/components/editor/UndoRedoBar.vue'
import PrepareTestDialog from '@/components/editor/PrepareTestDialog.vue'
import TestsTab from '@/components/editor/TestsTab.vue'
import AutosaveStatus, { type SaveState } from '@/components/editor/AutosaveStatus.vue'
import HistoryTab from '@/components/editor/HistoryTab.vue'
import HistoryDialogs from '@/components/editor/HistoryDialogs.vue'
import DiagramTab from '@/components/editor/DiagramTab.vue'
import DeleteFlowDialog from '@/components/DeleteFlowDialog.vue'
import FlowArchivePanel from '@/components/editor/FlowArchivePanel.vue'
import FormJsonDialog from '@/components/forms/FormJsonDialog.vue'
import AgentButton from '@/components/agent/AgentButton.vue'
import IconPicker from '@/components/flowIcon/IconPicker.vue'
import { flowIconLabel, isKnownFlowIcon } from '@/components/flowIcon/flowIcons'
import AgentDrawer from '@/components/agent/AgentDrawer.vue'
import ProposalDiagram from '@/components/agent/ProposalDiagram.vue'
import ProposalFormPreview from '@/components/agent/ProposalFormPreview.vue'
import ExampleSeal from '@/components/tour/ExampleSeal.vue'
import { editorGesture } from '@/tour/bus'
import { useTour } from '@/tour/useTour'
import { useAreaAdmin } from '@/components/area/useAreaAdmin'
import { agentButtonState, problemAskState, problemPrompt } from '@/composables/aiAgent'
import { useAgentChat } from '@/composables/useAgentChat'

interface VersionRow { version: number; status: string; hash: string | null; publishedAt: string | null; engineDeployed: boolean; deployState?: Version['deployState']; deployError?: string | null; createdAt: string | null; updatedAt: string | null }

const props = defineProps<{ flowKey: string }>()
const flowKey = computed(() => props.flowKey)
const router = useRouter()
const session = useSession()
const notify = useNotify()
const areaAdmin = useAreaAdmin()
/** N31: a área do fluxo mudou porque uma área foi excluída, renomeada, ou o servidor recusou salvar com uma área que não existe mais */
const areaNote = ref<{ kind: 'moved' | 'renamed' | 'rejected'; from: string; to: string } | null>(null)
const iconError = ref('')
/** depois de trocar o ícone e antes de salvar: lembra qual era (o que está salvo é o ícone do fluxo carregado) */
const iconNote = computed(() => {
  const saved = flow.value?.icon ?? null
  if (!flow.value || settings.icon === saved) return ''
  return `Era ${isKnownFlowIcon(saved) ? '“' + flowIconLabel(saved) + '”' : 'o ícone padrão'}. Falta salvar as configurações.`
})
/** fluxo com área fora da lista (ex.: "Geral" de pacote) aparece como Outros */
const knownArea = (c: string) => (!session.meta?.categories.length || session.meta.categories.includes(c) ? c : 'Outros')
const confirm = useConfirm()

const flow = ref<CatalogItem | null>(null)
const versions = ref<VersionRow[]>([])
const version = ref<Version | null>(null)
const selectedKey = ref<string | null>(null)
const tab = ref<'stages' | 'forms' | 'diagram' | 'settings' | 'history' | 'tests'>('stages')
const schemas = reactive<Record<string, FormSchema>>({})
const pending = reactive<Record<string, FormSchema>>({})
const problems = ref<ValidationProblem[]>([])
const showProblems = ref(true)
const busy = ref(false)
const status = ref('Rascunho não publicado')
const preview = ref(false)
const showLibrary = ref(false)
const library = ref<{ id: string; title: string; formKey: string; flowName: string; version: number; fieldCount: number }[]>([])
const settings = reactive({ name: '', icon: null as string | null, category: '', description: '', instancePrefix: '', initiatorGroups: [] as string[], targetDurationDays: null as number | null, calendarId: null as string | null })
const calendars = ref<{ id: string; name: string; isDefault: boolean }[]>([])
let deployPoll: number | undefined
/** formKey do formulário aberto no diálogo "JSON do formulário" */
const jsonFormKey = ref<string | null>(null)
/** recria o construtor quando o schema muda por fora dele (JSON salvo, modelo copiado) */
const builderRev = ref(0)
// abaixo de 760 px o botão "JSON do formulário" fica só com o ícone e ganha a dica
// ≤900: a faixa de abas fica apertada e o rótulo do Refazer saía cortado (11-mobile) — o par vira só ícones, com as dicas
const narrowQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(max-width: 900px)') : null
const narrow = ref(narrowQuery?.matches ?? false)
const onNarrow = (e: MediaQueryListEvent) => (narrow.value = e.matches)
narrowQuery?.addEventListener('change', onNarrow)

const isDraft = computed(() => version.value?.status === 'draft')
const base = computed(() => `/definitions/${flowKey.value}/versions/${version.value?.version}`)

// edição exclusiva do rascunho: sem ela a tela fica só para ver (quem nega é o servidor; a tela reflete)
const lock = useEditLock(computed(() => (isDraft.value ? base.value : null)), {
  onFreed: () => notify.info('Você pode começar a editar quando quiser.', 'O rascunho foi liberado'),
})
const editable = computed(() => isDraft.value && session.can('design') && lock.mine.value)
const tour = useTour()
watch(editable, (can, before) => {
  if (can) editorGesture(flowKey.value, 'draft-ready')
  else if (before && tour.running && tour.partId === 1 && tour.example?.flowKey === flowKey.value && tour.index > 3) {
    // A edição expirada volta ao passo que ensina a retomá-la; nenhuma edição é assumida pelo tour.
    void tour.startPart(1, true, '1.4')
  }
})
// quem só publica (sem desenhar) publica um rascunho livre; o servidor decide
const canPublishNow = computed(() => !flow.value?.tourExample && (editable.value ? session.can('publish') : isDraft.value && !session.can('design') && session.can('publish') && !lock.edit.value?.holder))
const readOnlyDraft = computed(() => isDraft.value && session.can('design') && !lock.mine.value)
const showTakeover = ref(false)
/** formulário que estava sem salvar quando a edição foi assumida por outra pessoa (para "Copiar JSON") */
const lostForm = ref<{ title: string; schema: FormSchema } | null>(null)

watch(() => (isDraft.value ? version.value?.version ?? null : null), async (v) => {
  try {
    if (v === null) await lock.release()
    else await lock.attach(base.value, session.can('design'), version.value?.edit)
  } catch (e) {
    fail(e)
  }
})

watch(lock.mode, (m) => {
  if (m !== 'lost') { lostForm.value = null; return }
  const key = Object.keys(pending)[0]
  const title = version.value?.stages.find((s) => s.form?.formKey === key)?.form?.title
  lostForm.value = key && title ? { title, schema: pending[key] } : null
  // o que não foi salvo não é guardado nem reenviado: só dá para copiar
  Object.keys(pending).forEach((k) => delete pending[k])
  formStacks.clear()
  builderRev.value++
})

/** Erro de qualquer chamada: o 423 reconcilia a tela com a edição do servidor, e a mensagem dele aparece. */
// M24: publicação recusada porque a pessoa alterou o rascunho; o aviso fica na tela (o detail diz quem pode publicar)
const publishBlocked = ref<string | null>(null)

watch(() => areaAdmin.change.seq, () => {
  const c = areaAdmin.change
  if (!c.kind || !c.from || c.from !== settings.category) return
  if (c.kind === 'deleted') {
    settings.category = c.to || 'Outros'
    if (flow.value) flow.value = { ...flow.value, category: settings.category }
    areaNote.value = { kind: 'moved', from: c.from, to: settings.category }
  } else if (c.kind === 'renamed') {
    settings.category = c.to
    if (flow.value) flow.value = { ...flow.value, category: c.to }
    areaNote.value = { kind: 'renamed', from: c.from, to: c.to }
  }
})

function fail(e: unknown, title?: string) {
  lock.handleError(e)
  if (e instanceof ApiError && e.code === 'publisher_is_author') {
    publishBlocked.value = e.problem.detail || e.problem.title
    return
  }
  notify.error(e, title)
}

async function resetLocal() {
  formStacks.clear()
  Object.keys(schemas).forEach((k) => delete schemas[k])
  Object.keys(pending).forEach((k) => delete pending[k])
  builderRev.value++
  await reloadVersion()
  await ensureSchema(stage.value?.form?.formKey)
}

async function takeEdit(takeover = false) {
  try {
    if (await lock.acquire(takeover)) {
      showTakeover.value = false
      await resetLocal()
    } else {
      showTakeover.value = false
      notify.info('Outra pessoa continua com a edição.', 'Não foi possível assumir')
    }
  } catch (e) {
    fail(e)
  }
}

async function copyLostJson() {
  if (!lostForm.value) return
  try {
    await navigator.clipboard.writeText(JSON.stringify(lostForm.value.schema, null, 2))
    notify.success('JSON do formulário copiado.')
  } catch (e) {
    notify.error(e, 'Não foi possível copiar')
  }
}

// ---------- desfazer e refazer ----------
// duas camadas, na ordem: o que ainda não foi salvo (só no navegador) e depois o que já foi salvo (undo-state da API)
const formStacks = new Map<string, FormUndoStack>()
const formStackRev = ref(0)
const undoState = ref<UndoState | null>(null)
const undoBusy = ref(false)
const diagramRef = ref<InstanceType<typeof DiagramTab> | null>(null)
const diagramStack = reactive({ canUndo: false, canRedo: false })
const showUndoBar = computed(() => editable.value && (tab.value === 'stages' || tab.value === 'forms' || tab.value === 'diagram'))
const undoArea = computed<UndoArea | null>(() => (tab.value === 'stages' || tab.value === 'forms' || tab.value === 'diagram' ? tab.value : null))
// o Map e a pilha são objetos comuns: `formStackRev` avisa quando eles mudam por dentro
const currentStack = computed(() => {
  formStackRev.value
  const key = stage.value?.form?.formKey
  return (tab.value === 'stages' || tab.value === 'forms') && key ? formStacks.get(key) ?? null : null
})
const localUndoLabel = computed(() => {
  formStackRev.value
  if (tab.value === 'diagram') return diagramStack.canUndo ? 'mexeu no diagrama (ainda não salvo)' : null
  const l = currentStack.value?.undoLabel()
  return l ? l + ' (ainda não salvo)' : null
})
const localRedoLabel = computed(() => {
  formStackRev.value
  if (tab.value === 'diagram') return diagramStack.canRedo ? 'refez a mudança no diagrama (ainda não salvo)' : null
  const l = currentStack.value?.redoLabel()
  return l ? l + ' (ainda não salvo)' : null
})
const undoLabel = computed(() => localUndoLabel.value ?? (undoArea.value ? undoState.value?.[undoArea.value]?.undo?.summary ?? null : null))
const redoLabel = computed(() => localRedoLabel.value ?? (undoArea.value ? undoState.value?.[undoArea.value]?.redo?.summary ?? null : null))

/** Estado dos botões do servidor. A rota é da fase B da API: enquanto não existir, os botões só valem para o que não foi salvo. */
async function loadUndoState() {
  if (!isDraft.value || !lock.mine.value || !version.value) return
  try {
    undoState.value = await api<UndoState>(base.value + '/history/undo-state')
  } catch {
    undoState.value = null
  }
}
watch(() => [lock.mine.value, version.value?.version], () => void loadUndoState())

function applyLocalForm(schema: FormSchema | null, key: string, stack: FormUndoStack) {
  if (!schema) return
  if (stack.atBase) delete pending[key]
  else pending[key] = schema
  builderRev.value++
  formStackRev.value++
}

async function applyHistoryResult(res: HistoryResult) {
  applyVersion(res.version)
  undoState.value = res.undoState ?? null
  Object.keys(schemas).forEach((k) => delete schemas[k])
  builderRev.value++
  await ensureSchema(stage.value?.form?.formKey)
}

// ---------- Agente de BPMN (IA, ADR-0030): a tela só reflete o que a API devolve; quem aplica é o servidor ----------
const agentBase = computed(() => (version.value && session.can('design') ? base.value : null))
const agent = useAgentChat(agentBase, { beforeApply: () => savePending() })
const agentOpen = ref(false)
// abaixo de 960 px a gaveta é tela cheia: ao ver a proposta no diagrama ou no formulário ela sai da frente; "Sair da pré-visualização" a traz de volta
const agentFullQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(max-width: 960px)') : null
const agentFull = ref(agentFullQuery?.matches ?? false)
const onAgentFull = (e: MediaQueryListEvent) => (agentFull.value = e.matches)
agentFullQuery?.addEventListener('change', onAgentFull)
onBeforeUnmount(() => agentFullQuery?.removeEventListener('change', onAgentFull))
const agentButtonRef = ref<InstanceType<typeof AgentButton> | null>(null)
const agentButton = computed(() => agentButtonState(agent.availability.value, { holderName: lock.edit.value?.holder?.name, canAdmin: session.can('admin') }))
watch([agentBase, () => lock.mode.value, () => version.value?.status], () => {
  if (agentBase.value) void agent.loadAvailability()
  else agent.availability.value = null
}, { immediate: true })
watch(agentBase, (now, before) => { if (now !== before) { agentOpen.value = false; agent.stopPolling(); agent.thread.value = []; agent.exitPreview() } })
// sem a edição (ou com o agente indisponível) a gaveta fecha: só o limite do dia deixa abrir para consulta
watch(() => agentButton.value.visible && !agentButton.value.disabled, (ok) => { if (!ok && agentOpen.value) closeAgent(false) })
// F03: vindo do "Criar e montar com o agente" do catálogo, a gaveta já abre (a proposta está sendo preparada)
const pendingNewFlow = ref(router.currentRoute?.value.query?.agente === 'novo')
watch(() => agentButton.value.visible && !agentButton.value.disabled, (ok) => {
  if (ok && pendingNewFlow.value) {
    pendingNewFlow.value = false
    agentOpen.value = true
    const query = { ...router.currentRoute?.value.query }
    delete query.agente
    void router.replace?.({ query })
  }
}, { immediate: true })
function closeAgent(refocus = true) {
  agentOpen.value = false
  agent.stopPolling()
  agent.exitPreview()
  // F05 (board 06): "Apontar uma etapa" pendente não sobrevive ao fecho da gaveta
  agent.picking.value = false
  if (refocus) void nextTick(() => agentButtonRef.value?.focus())
}
function toggleAgent() {
  if (agentOpen.value) closeAgent()
  else agentOpen.value = true
}
// F04 (boards 17 e 17b): "Perguntar ao agente" em cada problema da validação. Só abre a gaveta com o pedido escrito; nada é enviado.
const problemAsk = computed(() => problemAskState(agentButton.value, agent.availability.value))
function askAgentAbout(p: ValidationProblem) {
  if (!problemAsk.value.visible || problemAsk.value.disabled) return
  const stageName = p.stageKey ? version.value?.stages.find((s) => s.key === p.stageKey)?.name ?? null : null
  agent.prefill.value = { text: problemPrompt(p.message), stageName, severity: p.severity }
  agentOpen.value = true
}
/** a gaveta ocupa o lado direito: a página reserva o espaço enquanto ela está aberta */
watch(agentOpen, (open) => document.querySelector('.tm-main')?.classList.toggle('agent-open', open))
onBeforeUnmount(() => document.querySelector('.tm-main')?.classList.remove('agent-open'))
/** F05 (board 04a): "Perguntar ao agente sobre isto" na etapa selecionada do diagrama; abre a gaveta com o foco e o modo Perguntar */
function askAgentAboutStage(stageKey: string) {
  if (!problemAsk.value.visible || problemAsk.value.disabled) return
  const stage = version.value?.stages.find((s) => s.key === stageKey)
  if (!stage) return
  agent.focus.value = { stageKey, stageLabel: stage.name }
  agent.mode.value = 'explain'
  agentOpen.value = true
}
/** F05 (board 06): a etapa apontada no diagrama vira o foco do próximo pedido */
function pickAgentStage(stageKey: string) {
  const stage = version.value?.stages.find((s) => s.key === stageKey)
  if (!stage) return
  agent.focus.value = { stageKey, stageLabel: stage.name }
  agent.picking.value = false
}
// "Apontar uma etapa" leva ao diagrama, que mostra a dica de seleção
watch(() => agent.picking.value, (picking) => { if (picking) void switchTab('diagram') })
async function refreshAfterAgent() {
  await reloadVersion()
  Object.keys(schemas).forEach((k) => delete schemas[k])
  builderRev.value++
  await ensureSchema(stage.value?.form?.formKey)
  await loadUndoState()
}
async function onAgentApplied(c: AiConversation) {
  await refreshAfterAgent()
  const found = c.applied?.validation.problems
  if (found) problems.value = found as unknown as ValidationProblem[]
  // B08: a descrição e o ícone aplicados ficam no cadastro do fluxo, fora da versão: recarrega o cabeçalho
  if (c.applied?.itemIds.some((id) => c.proposal?.items.some((i) => i.id === id && i.type === 'flow_info'))) {
    try {
      const res = await api<{ flow: CatalogItem }>(`/flows/${flowKey.value}`)
      flow.value = res.flow
      settings.description = res.flow.description ?? ''
      settings.icon = res.flow.icon ?? null
    } catch { /* o rascunho aplicado continua valendo; o cabeçalho volta na próxima abertura */ }
  }
}
async function onAgentUndone(res: HistoryResult) {
  await applyHistoryResult(res)
  problems.value = res.version.validation?.problems ?? problems.value
}
const agentPreview = computed(() => {
  const p = agent.preview.value
  const c = agent.previewConversation.value
  return p && c ? { p, c } : null
})
const diagramPreview = computed(() => (agentPreview.value?.p.target === 'diagram' && tab.value === 'diagram' ? agentPreview.value : null))
const formPreview = computed(() => (agentPreview.value?.p.target === 'form' && tab.value === 'forms' ? agentPreview.value : null))
watch(() => agent.preview.value, (p) => {
  if (p?.target === 'diagram' && tab.value !== 'diagram') void switchTab('diagram')
  if (p?.target === 'form' && tab.value !== 'forms') void switchTab('forms')
})
watch(tab, (t) => {
  const target = agent.preview.value?.target
  if (target && ((target === 'diagram' && t !== 'diagram') || (target === 'form' && t !== 'forms'))) agent.exitPreview()
})
function agentHistory(entryId: string) {
  historyFocus.value = { id: entryId, n: (historyFocus.value?.n ?? 0) + 1 }
  void switchTab('history')
}
function agentFocusStage(key: string) { selectedKey.value = key; void switchTab('stages') }

const conflict = ref<{ message: string; blockedBy: HistoryRef | null } | null>(null)
const historyFocus = ref<{ id: string; n: number } | null>(null)

/** Erro de desfazer/refazer/voltar: o 409 abre o diálogo de conflito; o resto segue o tratamento comum. */
function onUndoError(e: unknown) {
  if (e instanceof ApiError && e.status === 409 && e.code === 'undo_conflict') conflict.value = { message: errorMessage(e), blockedBy: e.problem.blockedBy ?? null }
  else fail(e)
}

async function serverUndo(slot: 'undo' | 'redo') {
  const eventId = undoArea.value ? undoState.value?.[undoArea.value]?.[slot]?.eventId : null
  if (!eventId) return
  undoBusy.value = true
  try {
    await applyHistoryResult(await api<HistoryResult>(base.value + '/history/' + eventId + '/undo', { method: 'POST' }))
  } catch (e) {
    onUndoError(e)
  } finally {
    undoBusy.value = false
  }
}

async function doUndo() {
  if (!showUndoBar.value || undoBusy.value) return
  if (tab.value === 'diagram' && diagramStack.canUndo) return diagramRef.value?.undo()
  const stack = currentStack.value
  const key = stage.value?.form?.formKey
  if (stack?.canUndo && key) return applyLocalForm(stack.undo(), key, stack)
  await serverUndo('undo')
}

async function doRedo() {
  if (!showUndoBar.value || undoBusy.value) return
  if (tab.value === 'diagram' && diagramStack.canRedo) return diagramRef.value?.redo()
  const stack = currentStack.value
  const key = stage.value?.form?.formKey
  if (stack?.canRedo && key) return applyLocalForm(stack.redo(), key, stack)
  await serverUndo('redo')
}

/** Ctrl+Z / Ctrl+Y / Ctrl+Shift+Z valem fora de campos de texto e do editor de código; dentro deles vale o desfazer nativo. */
function onUndoKey(e: KeyboardEvent) {
  if (!(e.ctrlKey || e.metaKey) || e.altKey || e.defaultPrevented || !showUndoBar.value) return
  const k = e.key.toLowerCase()
  if (k !== 'z' && k !== 'y') return
  const t = e.target as HTMLElement | null
  if (t?.closest('input, textarea, select, [contenteditable=""], [contenteditable="true"], .ace_editor, .CodeMirror, .p-dialog')) return
  e.preventDefault()
  if (k === 'y' || e.shiftKey) void doRedo()
  else void doUndo()
}
window.addEventListener('keydown', onUndoKey)

/** "Voltar a este ponto" descarta também o que não foi salvo no navegador */
function discardLocalEdits() {
  Object.keys(pending).forEach((k) => delete pending[k])
  formStacks.clear()
  builderRev.value++
}

function seeLaterChange() {
  const id = conflict.value?.blockedBy?.id
  conflict.value = null
  if (!id) return
  tab.value = 'history'
  historyFocus.value = { id, n: (historyFocus.value?.n ?? 0) + 1 }
}

// o diagrama é montado na primeira visita e não é mais destruído ao trocar de aba
const diagramVisited = ref(false)
watch(tab, (t) => { if (t === 'diagram') diagramVisited.value = true }, { immediate: true })
// o canvas ficou escondido (outra aba, ou a pré-visualização da proposta do agente por cima): recalcula o tamanho ao voltar.
// F02: aberta pela pré-visualização, a aba nasce escondida e adia o carregamento; sem este aviso ao sair dela, ficava em branco
watch(() => tab.value === 'diagram' && !diagramPreview.value, (shown) => {
  if (shown) requestAnimationFrame(() => diagramRef.value?.resized?.())
}, { immediate: true })
// outra versão: o diagrama novo é montado de novo na próxima visita
watch(() => version.value?.version, (v, old) => { if (old !== undefined && v !== old && tab.value !== 'diagram') diagramVisited.value = false })

// ---------- salvamento automático (formulários) e cópia local (diagrama e formulários) ----------
const AUTOSAVE_MS = 5_000
const RETRY_MS = 15_000
const LOCAL_COPY_MS = 2_000
const saveState = ref<SaveState>({ kind: 'idle' })
/** o que ainda não chegou ao servidor: formulários pendentes e o diagrama não aplicado */
const localCount = computed(() => Object.keys(pending).length + (diagramStack.canUndo ? 1 : 0))
let autoTimer: number | undefined
let retryTimer: number | undefined

function scheduleAutosave() {
  if (!editable.value) return
  window.clearTimeout(autoTimer)
  autoTimer = window.setTimeout(() => void autosave(), AUTOSAVE_MS)
}

/** motivo curto para "Não salvou: ..." */
function saveFailReason(e: unknown): string {
  if (!(e instanceof ApiError)) return 'erro inesperado'
  if (e.status === 0) return 'sem conexão'
  if (e.status === 423) return e.code === 'edit_lock_lost' ? 'a edição foi assumida por outra pessoa' : 'você não está com a edição'
  if (e.status === 409) return 'o rascunho foi alterado em outro lugar'
  if (e.status === 422) return 'o formulário tem erros'
  return errorMessage(e)
}

/**
 * Salva os formulários pendentes (mesmo endpoint de "Salvar formulário"). Em conflito ou sem a edição não insiste nem
 * sobrescreve: o que está na tela continua lá. Sem conexão, tenta de novo a cada 15 s.
 */
async function autosave(): Promise<boolean> {
  window.clearTimeout(autoTimer)
  window.clearTimeout(retryTimer)
  const keys = Object.keys(pending)
  if (!keys.length || !editable.value || !version.value) return true
  saveState.value = { kind: 'saving' }
  for (const key of keys) {
    const schema = pending[key]
    try {
      const res = await api<{ schema: FormSchema; lockVersion: number; warnings?: FormSaveWarning[] }>(`${base.value}/forms/${key}`, { method: 'PUT', body: { schema } })
      schemas[key] = res.schema
      await showFormWarnings(res.warnings)
      // se mudou de novo enquanto salvava, o pendente novo fica para o próximo salvamento
      if (pending[key] === schema) {
        delete pending[key]
        formStacks.delete(key)
        formStackRev.value++
      }
    } catch (e) {
      saveState.value = { kind: 'error', reason: saveFailReason(e) }
      if (e instanceof ApiError && e.status === 423) lock.handleError(e)
      else if (e instanceof ApiError && e.status === 0) retryTimer = window.setTimeout(() => void autosave(), RETRY_MS)
      void persistLocal()
      return false
    }
  }
  saveState.value = { kind: 'saved', at: new Date() }
  status.value = 'Rascunho não publicado · alterações salvas no servidor'
  await reloadVersion().catch(() => undefined)
  void loadUndoState()
  void persistLocal()
  return true
}

// trocar de etapa/formulário salva o que estava pendente
watch(selectedKey, () => { if (Object.keys(pending).length) void autosave() })

const localKey = computed(() => (session.me && version.value && isDraft.value ? localDraftKey(session.me.id, flowKey.value, version.value.version) : null))
let localTimer: number | undefined
/** há uma gravação local agendada que ainda não terminou */
let localWriting = false

function scheduleLocalCopy() {
  if (!editable.value) return
  localWriting = true
  window.clearTimeout(localTimer)
  localTimer = window.setTimeout(() => void persistLocal(), LOCAL_COPY_MS)
}

async function persistLocal() {
  window.clearTimeout(localTimer)
  const key = localKey.value
  const v = version.value
  if (!key || !v || !editable.value) { localWriting = false; return }
  try {
    const xml = diagramStack.canUndo ? (await diagramRef.value?.getXml?.()) ?? null : null
    const forms: LocalDraft['forms'] = {}
    for (const [k, schema] of Object.entries(pending)) {
      forms[k] = { title: v.stages.find((s) => s.form?.formKey === k)?.form?.title ?? k, schema }
    }
    if (!xml && !Object.keys(forms).length) await deleteLocalDraft(key)
    else await saveLocalDraft({ key, lockVersion: v.lockVersion, at: Date.now(), xml, forms })
  } finally {
    localWriting = false
  }
}

function onDiagramStack(s: { canUndo: boolean; canRedo: boolean }) {
  Object.assign(diagramStack, s)
  scheduleLocalCopy()
}

/** confirmação nativa só enquanto a cópia local ainda não foi gravada */
function onBeforeUnload(e: BeforeUnloadEvent) {
  if (!localWriting) return
  void persistLocal()
  e.preventDefault()
}
window.addEventListener('beforeunload', onBeforeUnload)

// ---------- recuperar depois de recarregar ou fechar (tela 14) ----------
const recovery = ref<{ draft: LocalDraft; stale: boolean } | null>(null)
watch(() => [lock.mine.value, localKey.value] as const, async ([mine, key]) => {
  recovery.value = null
  // sem a edição não se oferece restaurar: a cópia fica até voltar a ter a edição ou vencer
  if (!mine || !key || !version.value) return
  const d = await readLocalDraft(key)
  if (d && (d.xml || Object.keys(d.forms).length)) recovery.value = { draft: d, stale: d.lockVersion !== version.value.lockVersion }
})
const recoveryWhat = computed(() => {
  const d = recovery.value?.draft
  if (!d) return ''
  const n = Object.keys(d.forms).length
  const parts = [d.xml ? 'o diagrama em edição' : '', n === 1 ? 'o formulário "' + Object.values(d.forms)[0].title + '"' : n > 1 ? n + ' formulários' : ''].filter(Boolean)
  return parts.join(' e ') + ', guardados às ' + fmtTime(new Date(d.at))
})

async function restoreLocal() {
  const d = recovery.value?.draft
  if (!d) return
  recovery.value = null
  for (const [k, f] of Object.entries(d.forms)) pending[k] = f.schema
  builderRev.value++
  if (Object.keys(d.forms).length) scheduleAutosave()
  if (d.xml) {
    diagramVisited.value = true
    tab.value = 'diagram'
    await nextTick()
    await diagramRef.value?.restore?.(d.xml)
  }
  notify.success('Alterações restauradas. O diagrama só vai ao rascunho quando você aplicar.')
}

async function discardLocal() {
  const key = localKey.value
  recovery.value = null
  if (key) await deleteLocalDraft(key)
}

async function copyRecoveredJson() {
  const forms = recovery.value?.draft.forms ?? {}
  try {
    await navigator.clipboard.writeText(JSON.stringify(Object.fromEntries(Object.entries(forms).map(([k, f]) => [k, f.schema])), null, 2))
    notify.success('JSON dos formulários copiado.')
  } catch (e) {
    notify.error(e, 'Não foi possível copiar')
  }
}

function downloadRecoveredXml() {
  const xml = recovery.value?.draft.xml
  if (xml) saveBlob(new Blob([xml], { type: 'application/xml' }), flowKey.value + '-v' + version.value?.version + '-recuperado.bpmn')
}
// painel "Pacote do processo" (aba Configurações): versão escolhida para exportar; vazio = a versão aberta
const exportVersion = ref<number | null>(null)
const exportTarget = computed(() => exportVersion.value ?? version.value?.version ?? null)
const exportVersionLabel = (v: VersionRow) => `${v.status === 'draft' ? 'Rascunho' : 'Publicada'} v${v.version}`
async function downloadPackage() {
  const target = exportTarget.value
  if (target == null) return
  try {
    const result = await apiBlob(`/definitions/${flowKey.value}/versions/${target}/package`)
    const hash = result.headers?.get('X-Package-Hash')
    saveBlob(result.blob, result.fileName ?? `${flowKey.value}-v${target}.bpmpkg`)
    notify.success(hash ? `Pacote gerado. Hash: ${hash.slice(0, 16)}…` : 'Pacote gerado.')
  } catch (e) { notify.error(e, 'Não foi possível exportar o pacote') }
}

// ---------- Testar rascunho ----------
// o gate do servidor é o de editar o fluxo (designer ou admin), com ou sem a edição exclusiva; quem só publica não testa
const canTest = computed(() => isDraft.value && session.can('design'))
const draftTest = useDraftTest(() => base.value, async () => (Object.keys(pending).length ? await autosave() : true))
const testBlocked = computed(() => errorCount.value > 0)
const testLabel = computed(() => (draftTest.phase.value === 'saving' ? 'Salvando antes de testar…' : draftTest.phase.value === 'preparing' ? 'Preparando o teste…' : 'Testar rascunho'))
// rótulo da barra estreita
const testShort = computed(() => (draftTest.phase.value === 'saving' ? 'Salvando…' : draftTest.phase.value === 'preparing' ? 'Preparando…' : 'Testar'))

// menu "Mais" da barra (só quando não cabe): descartar o rascunho ou excluir o fluxo, em vermelho
const moreMenu = ref<InstanceType<typeof Menu> | null>(null)
const moreBtn = ref<HTMLButtonElement | null>(null)
const moreOpen = ref(false)
const moreItems = computed(() => [
  flow.value?.publishedVersion
    ? { label: 'Descartar rascunho', icon: 'pi pi-trash', hint: 'Descarta só o rascunho; a versão publicada continua', danger: true, disabled: busy.value, command: () => { deleting.value = 'draft' } }
    : { label: 'Excluir fluxo', icon: 'pi pi-trash', hint: 'O fluxo nunca foi publicado: pode ser excluído', danger: true, disabled: busy.value, command: () => { deleting.value = 'flow' } },
])
function onMoreHide() {
  moreOpen.value = false
  moreBtn.value?.focus()
}
async function runTest() {
  if (testBlocked.value) return
  const t = await draftTest.start()
  if (t) { router.push({ name: 'flow-test', params: { flowKey: flowKey.value, id: t.id } }); return }
  if (draftTest.problems.value) {
    // o servidor achou erros que a validação local ainda não tinha
    problems.value = draftTest.problems.value
    showProblems.value = true
  }
}
const testsCount = ref<number | null>(null)
// o contador da aba vem de uma consulta leve ao abrir o editor (a aba o atualiza quando é aberta)
watch(canTest, async (can) => {
  if (!can || testsCount.value !== null) return
  try { testsCount.value = (await api<{ data: unknown[] }>(base.value + '/tests')).data.length } catch { /* sem contador */ }
}, { immediate: false })
const seeTests = () => { draftTest.cancel(); void switchTab('tests') }
function showProblemsPanel() {
  showProblems.value = true
  void nextTick(() => document.querySelector<HTMLElement>('.problems')?.scrollIntoView({ block: 'nearest' }))
}

const activityEvents = ['pointerdown', 'keydown', 'input'] as const
const onActivity = () => lock.noteActivity()
const stage = computed(() => version.value?.stages.find((s) => s.key === selectedKey.value) ?? null)
const humanStages = computed(() => version.value?.stages.filter((s) => s.type === 'user_task') ?? [])
const errorCount = computed(() => problems.value.filter((p) => p.severity === 'error').length)
const pendingCount = computed(() => Object.keys(pending).length)

// Descartar (ou Excluir) fica à vista na barra enquanto cabe; com overflow, vai para "Mais" ('collapsed').
// `fullWidth` guarda quanto a barra precisava com eles à vista, para saber quando voltam a caber.
const bar = ref<HTMLElement | null>(null)
const barMode = ref<'full' | 'collapsed'>('full')
let fullWidth = 0
function fitBar() {
  const el = bar.value
  if (!el) return
  if (barMode.value === 'full') {
    if (el.scrollWidth > el.clientWidth + 1) {
      fullWidth = el.scrollWidth
      barMode.value = 'collapsed'
    }
  } else if (el.clientWidth >= fullWidth) {
    barMode.value = 'full'
    void nextTick(fitBar)
  }
}
const barObserver = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(() => fitBar())
watch(bar, (el, old) => {
  if (old) barObserver?.unobserve(old)
  if (el) barObserver?.observe(el)
})
// outro estado (com/sem edição, quem edita, fluxo publicado): outros botões; recomeça com tudo à vista
watch(() => [editable.value, readOnlyDraft.value, lock.mode.value, flow.value?.publishedVersion], () => {
  fullWidth = 0
  barMode.value = 'full'
  void nextTick(fitBar)
})
// mesmo estado com outro texto (contador do Salvar, rótulo do Testar): só confere de novo
watch(() => [pendingCount.value, testLabel.value], () => void nextTick(fitBar))
onBeforeUnmount(() => barObserver?.disconnect())

// exclusão de rascunho: fluxo nunca publicado (inteiro) ou rascunho de fluxo já publicado
const deleting = ref<'flow' | 'draft' | null>(null)
function afterDelete() {
  if (localKey.value) void deleteLocalDraft(localKey.value)
  const mode = deleting.value
  deleting.value = null
  if (mode === 'flow') router.push('/')
  else load(flow.value?.publishedVersion?.version)
}

async function load(versionNumber?: number) {
  busy.value = true
  publishBlocked.value = null
  try {
    const res = await api<{ flow: CatalogItem; versions: VersionRow[] }>(`/flows/${flowKey.value}`)
    flow.value = res.flow
    versions.value = res.versions
    const v = versionNumber ?? res.flow.draftVersion ?? res.versions[res.versions.length - 1]?.version ?? 1
    applyVersion(await api<Version>(`/definitions/${flowKey.value}/versions/${v}`))
    problems.value = version.value?.validation?.problems ?? []
    Object.assign(settings, { name: res.flow.name, icon: res.flow.icon ?? null, category: knownArea(res.flow.category), description: res.flow.description ?? '', instancePrefix: res.flow.instancePrefix, initiatorGroups: res.flow.initiatorGroups ?? [], targetDurationDays: version.value?.settings?.targetDurationDays ?? res.flow.targetDurationDays ?? null, calendarId: (res.flow as CatalogItem & { calendarId?: string | null }).calendarId ?? null })
    try { calendars.value = (await api<{ data: { id: string; name: string; isDefault: boolean }[] }>('/business-calendars')).data } catch { calendars.value = [] }
  } catch (e) {
    fail(e)
  } finally {
    busy.value = false
  }
}

function applyVersion(v: Version) {
  const switched = version.value?.version !== v.version
  version.value = v
  if (switched) {
    formStacks.clear()
    undoState.value = null
    Object.keys(schemas).forEach((k) => delete schemas[k])
    Object.keys(pending).forEach((k) => delete pending[k])
  }
  if (!v.stages.some((s) => s.key === selectedKey.value)) {
    selectedKey.value = v.stages.find((s) => s.type === 'user_task')?.key ?? v.stages[0]?.key ?? null
  }
  status.value = v.status === 'draft' ? 'Rascunho não publicado · alterações salvas no servidor' : v.engineDeployed ? 'Versão publicada e implantada no engine' : v.deployState === 'FAILED' ? 'Publicada · falha ao implantar no engine' : 'Publicada · implantação no engine em andamento'
}

async function reloadVersion() {
  if (version.value) applyVersion(await api<Version>(base.value))
}

async function ensureSchema(formKey?: string | null) {
  if (!formKey || schemas[formKey]) return
  try {
    const res = await api<{ schema: FormSchema }>(`${base.value}/forms/${formKey}`)
    schemas[formKey] = res.schema
  } catch (e) {
    fail(e)
  }
}
watch([stage, tab], () => ensureSchema(stage.value?.form?.formKey), { immediate: true })

async function mutate(fn: () => Promise<Version | { version: Version }>, ok?: string, failTitle?: string | ((e: unknown) => string | undefined)) {
  busy.value = true
  try {
    const res: any = await fn()
    applyVersion(res.version && res.stages === undefined ? res.version : res)
    if (ok) notify.success(ok)
    return res
  } catch (e) {
    fail(e, typeof failTitle === 'function' ? failTitle(e) : failTitle)
  } finally {
    busy.value = false
  }
}

async function addStage(type: StageAddType) {
  await savePending()
  const res: any = await mutate(() => api(`${base.value}/stages`, { method: 'POST', body: { type, after: selectedKey.value } }),
    type === 'user_task' ? 'Nova etapa criada com formulário já associado.' : type === 'multi_approval' ? 'Aprovação múltipla criada com formulário já associado.' : type === 'call_flow' ? 'Chamada de fluxo adicionada; escolha o fluxo chamado.' : `${STAGE_TYPE_LABELS[type]} adicionado(a); não possui formulário.`)
  if (res?.stage) selectedKey.value = res.stage.key
}

const updateStage = (stageKeyOrAttrs: string | Record<string, unknown>, maybeAttrs?: Record<string, unknown>) => {
  const key = typeof stageKeyOrAttrs === 'string' ? stageKeyOrAttrs : selectedKey.value
  const attrs = typeof stageKeyOrAttrs === 'string' ? (maybeAttrs ?? {}) : stageKeyOrAttrs
  // erro de campo do prazo não é falha genérica: o título diz onde olhar
  const failTitle = (e: unknown) => (e instanceof ApiError && e.status === 422 && /prazo/i.test(`${e.problem.detail ?? ''} ${e.problem.title ?? ''}`) ? 'Prazo inválido' : undefined)
  return mutate(() => api(`${base.value}/stages/${key}`, { method: 'PATCH', body: attrs }), undefined, failTitle)
}
const setTransitions = (
  stageKeyOrTransitions: string | { target: string; condition: Condition | null; isDefault: boolean; label: string | null }[],
  maybeTransitions?: { target: string; condition: Condition | null; isDefault: boolean; label: string | null }[],
) => {
  const key = typeof stageKeyOrTransitions === 'string' ? stageKeyOrTransitions : selectedKey.value
  const transitions = typeof stageKeyOrTransitions === 'string' ? (maybeTransitions ?? []) : stageKeyOrTransitions
  return mutate(() => api(`${base.value}/stages/${key}/transitions`, { method: 'PUT', body: { transitions } }), 'Roteamento salvo.')
}
const reorder = (keys: string[]) => mutate(() => api(`${base.value}/stages-order`, { method: 'PUT', body: { keys } }))

function deleteStage(stageKeyOrNone?: string) {
  const s = stageKeyOrNone
    ? version.value?.stages.find((item) => item.key === stageKeyOrNone) ?? null
    : stage.value
  if (!s) return
  confirm.require({
    header: 'Excluir etapa',
    message: `Excluir "${s.name}"${s.form ? ' e o formulário associado' : ''}? A alteração vale apenas para este rascunho.`,
    acceptLabel: 'Excluir', rejectLabel: 'Cancelar', acceptClass: 'p-button-danger',
    accept: async () => {
      delete pending[s.form?.formKey ?? '']
      formStacks.delete(s.form?.formKey ?? '')
      await mutate(() => api(`${base.value}/stages/${s.key}`, { method: 'DELETE' }), 'Etapa removida.')
    },
  })
}

function onBuilderChange(formKey: string, schema: FormSchema) {
  const saved = schemas[formKey]
  if (saved) {
    let stack = formStacks.get(formKey)
    if (!stack) formStacks.set(formKey, (stack = new FormUndoStack(saved)))
    // eco de um desfazer (o construtor recriado devolve o mesmo schema): não é mudança nova
    if (!stack.push(schema)) return
    formStackRev.value++
  }
  pending[formKey] = schema
  status.value = 'Formulário com alterações não salvas'
  scheduleAutosave()
  scheduleLocalCopy()
}

interface FormSaveWarning { code: string; stageKey: string; message: string }

/** M12: o servidor desliga a "Aprovação simples" da etapa quando o formulário deixa de servir a ela e avisa aqui. */
async function showFormWarnings(warnings: FormSaveWarning[] | undefined) {
  if (!warnings?.length) return
  for (const w of warnings) notify.warn(w.message, 'Aprovação simples desligada')
  await reloadVersion()
}

async function saveForm(formKey: string, quiet = false) {
  const schema = pending[formKey]
  if (!schema || !version.value) return true
  try {
    const res = await api<{ schema: FormSchema; lockVersion: number; warnings?: FormSaveWarning[] }>(`${base.value}/forms/${formKey}`, { method: 'PUT', body: { schema } })
    schemas[formKey] = res.schema
    showFormWarnings(res.warnings)
    delete pending[formKey]
    formStacks.delete(formKey)
    await reloadVersion()
    void loadUndoState()
    if (!quiet) notify.success('Formulário salvo. Componentes não suportados ou scripts foram removidos pelo servidor.')
    return true
  } catch (e) {
    fail(e, 'Formulário não salvo')
    return false
  }
}

async function savePending() {
  for (const k of Object.keys(pending)) {
    if (!(await saveForm(k, true))) return false
  }
  return true
}

/** Salvar do diálogo "JSON do formulário": os erros do servidor voltam para o diálogo, que os lista por campo. */
async function saveJson(formKey: string, schema: FormSchema) {
  const res = await api<{ schema: FormSchema; lockVersion: number; warnings?: FormSaveWarning[] }>(`${base.value}/forms/${formKey}`, { method: 'PUT', body: { schema } })
  schemas[formKey] = res.schema
  showFormWarnings(res.warnings)
  delete pending[formKey]
  formStacks.delete(formKey)
  builderRev.value++
  // os ajustes já apareceram na nota do diálogo antes de salvar
  notify.success('Formulário salvo.')
  reloadVersion().catch((e) => fail(e))
}

const jsonForm = computed(() => version.value?.stages.find((s) => s.form?.formKey === jsonFormKey.value)?.form ?? null)

async function validate(showToast = true) {
  if (!(await savePending())) return false
  try {
    const res = await api<{ problems: ValidationProblem[]; valid: boolean }>(`${base.value}/validate`, { method: 'POST' })
    problems.value = res.problems
    showProblems.value = true
    if (showToast) res.valid ? notify.success('Validação concluída: etapas, formulários, rotas e responsáveis estão configurados.') : notify.info(`${errorCount.value} problema(s) para corrigir antes de publicar.`, 'Validação')
    return res.valid
  } catch (e) {
    fail(e)
    return false
  }
}

async function publish() {
  if (flow.value?.tourExample) return
  if (!(await validate(false))) {
    notify.info('Corrija os problemas apontados antes de publicar.', 'Não foi possível publicar')
    return
  }
  // testes em andamento deste rascunho são encerrados pela publicação: avisa antes
  let running = 0
  if (canTest.value) {
    try { running = (await api<{ data: { status: string }[] }>(base.value + '/tests')).data.filter((t) => !['completed', 'stopped', 'failed'].includes(t.status)).length } catch { /* sem aviso */ }
  }
  // M03: o diálogo traz o resumo e a aba Mudanças; publicar só acontece no botão dele
  runningTests.value = running
  showPublish.value = true
}

const showPublish = ref(false)
const runningTests = ref(0)
// N14: migração iniciada pela publicação (a faixa leva ao relatório)
const migrationNotice = ref<{ id: string; total: number; toVersion: number } | null>(null)
async function confirmPublish(opts: { migrate: boolean } = { migrate: false }) {
  if (flow.value?.tourExample) return
  publishBlocked.value = null
  migrationNotice.value = null
  // recusada (inclusive pela segregação autor/publicador): nada muda, o rascunho local fica
  const res: { migration?: { id: string; toVersion: number; counts: { total: number } } | null } | undefined = await mutate(
    () => api(`${base.value}/publish`, { method: 'POST', ...(opts.migrate ? { body: { migrate: true } } : {}) }),
    opts.migrate ? 'Versão publicada. Implantação no engine e migração em andamento.' : 'Versão publicada. Implantação no engine em andamento.',
  )
  showPublish.value = false
  if (!res) return
  if (res.migration) migrationNotice.value = { id: res.migration.id, total: res.migration.counts.total, toVersion: res.migration.toVersion }
  if (localKey.value) void deleteLocalDraft(localKey.value)
  startDeployPoll()
  load(version.value?.version)
}

function startDeployPoll() {
  let tries = 0
  window.clearInterval(deployPoll)
  deployPoll = window.setInterval(async () => {
    tries++
    await reloadVersion().catch(() => undefined)
    if (version.value?.engineDeployed || version.value?.deployState === 'FAILED' || tries > 40) {
      window.clearInterval(deployPoll)
      if (version.value?.engineDeployed) notify.success('Versão implantada no Flowable. O fluxo já pode receber solicitações.')
      // deploy do outbox: o engine recusou a versão; parar de consultar e avisar o motivo (ADR-0005)
      else if (version.value?.deployState === 'FAILED') notify.error(new Error(version.value.deployError ?? 'O engine não aceitou a versão.'), 'Falha ao implantar no engine')
    }
  }, 2500)
}

async function newVersion() {
  const v: any = await mutate(() => api(`/definitions/${flowKey.value}/versions`, { method: 'POST' }), 'Novo rascunho criado a partir da última versão.')
  if (v) { await load(v.version); if (editable.value) editorGesture(flowKey.value, 'draft-ready') }
}

async function openLibrary() {
  showLibrary.value = true
  try {
    library.value = (await api<{ data: typeof library.value }>('/form-library')).data.filter((f) => f.formKey !== stage.value?.form?.formKey || f.version !== version.value?.version)
  } catch (e) {
    fail(e)
  }
}

async function copyFrom(sourceId: string) {
  const formKey = stage.value?.form?.formKey
  if (!formKey) return
  try {
    const res = await api<{ schema: FormSchema }>(`${base.value}/forms/${formKey}/copy-from`, { method: 'POST', body: { sourceFormId: sourceId } })
    schemas[formKey] = res.schema
    delete pending[formKey]
    formStacks.delete(formKey)
    builderRev.value++
    showLibrary.value = false
    await reloadVersion()
    notify.success('Modelo copiado: o formulário desta etapa é independente do original.')
  } catch (e) {
    fail(e)
  }
}

async function saveSettings() {
  iconError.value = ''
  try {
    const res = await api<{ flow: CatalogItem }>(`/flows/${flowKey.value}`, {
      method: 'PATCH',
      body: { name: settings.name, icon: settings.icon, category: settings.category, description: settings.description || null, instancePrefix: settings.instancePrefix, initiatorGroups: settings.initiatorGroups.length ? settings.initiatorGroups : null, calendarId: settings.calendarId },
    })
    const settingsResult = await api<{ settings?: { targetDurationDays: number | null }; lockVersion?: number }>(`/definitions/${flowKey.value}/versions/${version.value?.version}/settings`, {
      method: 'PATCH',
      body: { targetDurationDays: settings.targetDurationDays, lockVersion: version.value?.lockVersion },
    })
    flow.value = res.flow
    settings.targetDurationDays = settingsResult.settings?.targetDurationDays ?? settings.targetDurationDays
    if (version.value && settingsResult.lockVersion !== undefined) version.value.lockVersion = settingsResult.lockVersion
    notify.success('Configurações do fluxo salvas.')
    areaNote.value = null
    iconError.value = ''
  } catch (e) {
    if (e instanceof ApiError && e.status === 422 && e.errors.icon) { iconError.value = e.errors.icon[0]; return }
    // o servidor recusa salvar com uma área que não existe mais e devolve a área atual do fluxo: o campo a recarrega, sem perder o resto
    if (e instanceof ApiError && e.status === 422 && (e.errors.category || e.problem.currentCategory)) {
      const from = settings.category
      const to = e.problem.currentCategory || 'Outros'
      settings.category = to
      if (flow.value) flow.value = { ...flow.value, category: to }
      areaNote.value = { kind: 'rejected', from, to }
      void session.refreshMeta()
      return
    }
    fail(e)
  }
}

// Com a aba Diagrama aberta, o problema centraliza e seleciona a etapa no diagrama, sem trocar de aba.
const diagramFocus = ref<{ key: string; n: number } | null>(null)
function goToProblem(p: ValidationProblem) {
  if (!p.stageKey) return
  selectedKey.value = p.stageKey
  if (tab.value === 'diagram') diagramFocus.value = { key: p.stageKey, n: (diagramFocus.value?.n ?? 0) + 1 }
  else tab.value = 'stages'
}

async function switchTab(t: typeof tab.value) {
  // trocar de aba salva o formulário pendente sem esperar (e sem prender a troca)
  if (Object.keys(pending).length) void autosave()
  tab.value = t
  preview.value = false
  await nextTick()
  editorGesture(flowKey.value, `tab-${t}`)
}

async function selectStage(key: string) {
  selectedKey.value = key
  await nextTick()
  if (key === 'avaliar') editorGesture(flowKey.value, 'evaluation-selected')
  if (key === version.value?.openingStageKey) editorGesture(flowKey.value, 'opening-selected')
}

onMounted(() => {
  void load().then(() => {
    const k = new URLSearchParams(window.location.search).get('stage')
    if (k && version.value?.stages.some((s) => s.key === k)) selectedKey.value = k
    // vindo da tela de teste concluído: "Testar de novo" e "Publicar o rascunho vN" (publicar ainda pede confirmação)
    const q = new URLSearchParams(window.location.search)
    if (q.get('run') || q.get('publish')) window.history.replaceState(null, '', window.location.pathname)
    if (q.get('run') && canTest.value) void runTest()
    else if (q.get('publish') && canPublishNow.value) void publish()
  })
  activityEvents.forEach((ev) => window.addEventListener(ev, onActivity, true))
})
onBeforeUnmount(() => {
  activityEvents.forEach((ev) => window.removeEventListener(ev, onActivity, true))
  window.removeEventListener('keydown', onUndoKey)
  window.removeEventListener('beforeunload', onBeforeUnload)
  window.clearTimeout(retryTimer)
  window.clearTimeout(localTimer)
  // sair da rota: o que estava pendente vai ao servidor e à cópia local
  if (Object.keys(pending).length) void autosave()
  window.clearTimeout(autoTimer)
  window.clearInterval(deployPoll)
  narrowQuery?.removeEventListener('change', onNarrow)
})
</script>

<template>
  <div class="tm-crumbs">
    <RouterLink to="/">Catálogo de fluxos</RouterLink><span class="sep">›</span><span>{{ flow?.name ?? flowKey }}</span>
  </div>

  <!-- cabeçalho: título à esquerda, versão e passo final à direita; a barra do rascunho embaixo -->
  <div v-if="version" class="editor-top" data-tour="editor-cabecalho">
    <div class="editor-title">
      <button class="tm-btn icon" aria-label="Voltar" @click="router.push('/')"><i class="pi pi-angle-left" /></button>
      <div class="editor-title-row">
        <h1>{{ flow?.name }}</h1><ExampleSeal v-if="flow?.tourExample" />
        <StatusPill kind="version" :status="version.status" :label="`${version.status === 'draft' ? 'Rascunho' : version.status === 'published' ? 'Publicado' : 'Substituída'} v${version.version}`" />
        <span v-if="flow?.archived" class="tm-pill neutral"><i class="pi pi-inbox" aria-hidden="true" /> Arquivado</span>
        <EditLockPill v-if="isDraft && session.can('design')" :mode="lock.mode.value" :holder="lock.lost.value?.by ?? lock.edit.value?.holder?.name" :expiring="lock.idleWarning.value" :minutes-left="lock.idleLeftMin.value" />
        <!-- com a edição: a explicação e o "Liberar edição" ficam junto da etiqueta, no lugar da faixa de baixo -->
        <template v-if="editable && lock.mode.value === 'mine'">
          <button class="tm-btn small editor-release" :disabled="busy || lock.busy.value" v-tooltip.bottom="'Outra pessoa passa a poder editar'" @click="lock.releaseKeepViewing()"><i class="pi pi-lock-open" aria-hidden="true" /> Liberar edição</button>
          <span class="editor-lock-note">Você está com a edição desde {{ fmtTime(lock.edit.value?.since) }} · libera após 15 min sem atividade · <button class="tm-link-btn" @click="switchTab('history')">histórico</button></span>
        </template>
        <span v-if="version.status === 'published' && !version.engineDeployed && version.deployState !== 'FAILED'" class="tm-processing"><span class="tm-spinner" /> implantando no engine</span>
      </div>
    </div>
    <p class="tm-subtitle editor-subtitle">Construa o processo em etapas, tarefas humanas, formulários e caminhos.</p>
    <!-- sempre no alto, à direita: qual versão está aberta e o passo final (publicar, nova versão ou voltar ao rascunho) -->
    <div class="editor-head-actions">
      <select class="tm-select" :value="version.version" aria-label="Versão" @change="load(Number(($event.target as HTMLSelectElement).value))">
        <option v-for="v in versions" :key="v.version" :value="v.version">v{{ v.version }} · {{ v.status === 'draft' ? 'rascunho' : v.status === 'published' ? 'publicada' : 'substituída' }}</option>
      </select>
      <RouterLink v-if="flow?.publishedVersion" class="tm-btn" :to="{ name: 'flow-migrations', params: { flowKey: flow.key } }"><i class="pi pi-history" aria-hidden="true" /> Migrações</RouterLink>
      <button v-if="canPublishNow && !flow?.tourExample" data-tour="editor-publicar" class="tm-btn primary" :disabled="busy" @click="publish"><i class="pi pi-send" aria-hidden="true" /> Publicar</button>
      <button v-if="version.status !== 'draft' && session.can('design') && !flow?.hasDraft" data-tour="editor-nova-versao" class="tm-btn primary" :disabled="busy" @click="newVersion"><i class="pi pi-copy" aria-hidden="true" /> Nova versão</button>
      <button v-if="version.status !== 'draft' && flow?.hasDraft" data-tour="editor-retomar" class="tm-btn" @click="load(flow?.draftVersion ?? undefined)"><i class="pi pi-pencil" aria-hidden="true" /> Abrir rascunho v{{ flow?.draftVersion }}</button>
    </div>

    <!-- barra do rascunho em uma linha só; "Mais" só aparece quando os botões não cabem -->
    <div v-if="canTest" class="editor-bar-wrap" data-tour="editor-barra">
      <div ref="bar" class="editor-bar">
        <div v-if="editable" class="tm-btn-group" role="group" aria-label="Ações do rascunho">
          <button class="tm-btn" :disabled="!pendingCount" aria-label="Salvar rascunho" @click="savePending().then((ok) => ok && notify.success('Rascunho salvo.'))"><i class="pi pi-save" aria-hidden="true" /><span class="bar-long">Salvar rascunho</span><span class="bar-short">Salvar</span><span v-if="pendingCount" class="tm-tab-count">{{ pendingCount }}</span></button>
          <button class="tm-btn" :disabled="busy" aria-label="Validar" @click="validate()"><i class="pi pi-check-square" aria-hidden="true" /><span class="bar-text">Validar</span></button>
          <button v-if="canTest" class="tm-btn" :disabled="testBlocked || draftTest.phase.value !== 'idle'" :aria-busy="draftTest.phase.value !== 'idle'" :aria-label="testLabel" :aria-describedby="testBlocked ? 'test-hint' : undefined" @click="runTest"><i class="pi pi-bolt" aria-hidden="true" /><span class="bar-long">{{ testLabel }}</span><span class="bar-short">{{ testShort }}</span></button>
        </div>
        <button v-else-if="canTest" class="tm-btn" :disabled="testBlocked || draftTest.phase.value !== 'idle'" :aria-busy="draftTest.phase.value !== 'idle'" :aria-label="testLabel" :aria-describedby="testBlocked ? 'test-hint' : undefined" @click="runTest"><i class="pi pi-bolt" aria-hidden="true" /><span class="bar-long">{{ testLabel }}</span><span class="bar-short">{{ testShort }}</span></button>

        <template v-if="readOnlyDraft">
          <button v-if="lock.mode.value !== 'free'" class="tm-btn" :class="{ primary: lock.notifyWhenFree.value }" :aria-pressed="lock.notifyWhenFree.value" aria-label="Avisar quando liberar" @click="lock.setNotifyWhenFree(!lock.notifyWhenFree.value)"><i class="pi pi-bell" aria-hidden="true" /><span class="bar-long">Avisar quando liberar</span><span class="bar-short">Avisar</span></button>
          <button v-if="lock.mode.value === 'free'" class="tm-btn primary" :disabled="lock.busy.value" aria-label="Editar" @click="takeEdit()"><i class="pi pi-pencil" aria-hidden="true" /><span class="bar-text">Editar</span></button>
          <button v-else-if="lock.mode.value === 'other-tab'" class="tm-btn warn" :disabled="lock.busy.value" aria-label="Continuar aqui" @click="takeEdit(true)"><i class="pi pi-lock-open" aria-hidden="true" /><span class="bar-text">Continuar aqui</span></button>
          <button v-else-if="lock.edit.value?.canTakeOver" class="tm-btn warn" :disabled="lock.busy.value" aria-label="Assumir edição" @click="showTakeover = true"><i class="pi pi-lock-open" aria-hidden="true" /><span class="bar-long">Assumir edição</span><span class="bar-short">Assumir</span></button>
        </template>

        <span class="bar-fill" />
        <AutosaveStatus v-if="editable" class="bar-autosave" :state="saveState" :local-count="localCount" />
        <template v-if="editable && barMode === 'full'">
          <button v-if="!flow?.publishedVersion" class="tm-btn ghost danger" :disabled="busy" v-tooltip.bottom="'O fluxo nunca foi publicado: pode ser excluído'" @click="deleting = 'flow'"><i class="pi pi-trash" aria-hidden="true" /> Excluir fluxo</button>
          <button v-else class="tm-btn ghost danger" :disabled="busy" v-tooltip.bottom="'Descarta só o rascunho; a versão publicada continua'" @click="deleting = 'draft'"><i class="pi pi-trash" aria-hidden="true" /> Descartar rascunho</button>
        </template>

        <!-- não coube: Descartar/Excluir vai para o menu -->
        <template v-if="editable && barMode === 'collapsed'">
          <button ref="moreBtn" class="tm-btn ghost" aria-haspopup="menu" :aria-expanded="moreOpen" aria-controls="editor-more-menu" aria-label="Mais ações" @click="moreMenu?.toggle($event)"><i class="pi pi-ellipsis-h" aria-hidden="true" /><span class="bar-text">Mais</span></button>
          <Menu id="editor-more-menu" ref="moreMenu" :model="moreItems" popup @show="moreOpen = true" @hide="onMoreHide">
            <template #item="{ item, props: p }">
              <a v-bind="p.action" class="more-item" :class="{ danger: item.danger }">
                <i :class="item.icon" aria-hidden="true" />
                <span><span class="more-label">{{ item.label }}</span><span class="more-hint">{{ item.hint }}</span></span>
              </a>
            </template>
          </Menu>
        </template>
      </div>
    </div>
  </div>

  <PublishDialog v-if="version && flow" v-model:visible="showPublish" :base="base" :flow-name="flow.name" :version="version.version" :running="runningTests" :busy="busy" @confirm="confirmPublish" />
  <div v-if="migrationNotice" class="tm-note" role="status" style="margin:-6px 0 10px"><i class="pi pi-sync" aria-hidden="true" /><span><b>Migração para a v{{ migrationNotice.toVersion }} iniciada.</b> {{ migrationNotice.total }} {{ migrationNotice.total === 1 ? 'solicitação em andamento passa' : 'solicitações em andamento passam' }} para a versão nova, uma de cada vez. <RouterLink :to="{ name: 'flow-migration', params: { flowKey: flow!.key, id: migrationNotice.id } }">Acompanhar a migração</RouterLink></span></div>
  <div v-if="publishBlocked" class="tm-note warn" role="alert" style="margin:-6px 0 14px">
    <i class="pi pi-users" aria-hidden="true" />
    <span><b>Publicação por outra pessoa.</b> {{ publishBlocked }}</span>
    <span class="tm-actions"><button class="tm-btn small" aria-label="Fechar aviso" @click="publishBlocked = null"><i class="pi pi-times" aria-hidden="true" /></button></span>
  </div>
  <!-- deploy do outbox: o engine recusou a versão publicada; o motivo vem do último comando DEPLOY (deployError) -->
  <div v-if="version?.status === 'published' && version.deployState === 'FAILED'" class="tm-note err" role="alert" data-testid="deploy-failed-note" style="margin:-6px 0 14px">
    <i class="pi pi-times-circle" aria-hidden="true" />
    <span><b>Falha ao implantar no engine.</b> {{ version.deployError ?? 'O engine não aceitou a versão.' }} Corrija o fluxo e publique uma nova versão.</span>
  </div>

  <EditLockBanner
    v-if="version && (readOnlyDraft || (editable && lock.mode.value !== 'mine'))"
    :mode="lock.mode.value"
    :edit="lock.edit.value"
    :lost="lock.lost.value"
    :freed="lock.freed.value"
    :unsaved-form="lostForm?.title ?? null"

    @copy-json="copyLostJson"
    @history="switchTab('history')"
  />

  <div v-if="recovery && !recovery.stale" class="tm-note warn" role="alert" style="margin:-6px 0 14px">
    <i class="pi pi-history" aria-hidden="true" />
    <span><b>Encontramos alterações que não chegaram ao servidor:</b> {{ recoveryWhat }}.</span>
    <span class="tm-actions"><button class="tm-btn small" @click="discardLocal">Descartar</button><button class="tm-btn small primary" @click="restoreLocal"><i class="pi pi-replay" aria-hidden="true" /> Restaurar alterações</button></span>
  </div>
  <div v-else-if="recovery" class="tm-note warn" role="alert" style="margin:-6px 0 14px">
    <i class="pi pi-exclamation-triangle" aria-hidden="true" />
    <span><b>Encontramos alterações que não chegaram ao servidor, mas o rascunho foi alterado depois.</b> Para não sobrescrever, elas não podem ser restauradas aqui: {{ recoveryWhat }}.</span>
    <span class="tm-actions">
      <button v-if="Object.keys(recovery.draft.forms).length" class="tm-btn small" @click="copyRecoveredJson"><i class="pi pi-copy" aria-hidden="true" /> Copiar JSON</button>
      <button v-if="recovery.draft.xml" class="tm-btn small" @click="downloadRecoveredXml"><i class="pi pi-download" aria-hidden="true" /> Baixar XML</button>
      <button class="tm-btn small" @click="discardLocal">Descartar</button>
    </span>
  </div>

  <p v-if="canTest && testBlocked" id="test-hint" class="test-hint" role="status">Corrija {{ errorCount }} {{ errorCount === 1 ? 'problema' : 'problemas' }} antes de testar · <button class="tm-link-btn" @click="showProblemsPanel">ver problemas</button></p>

  <div v-if="version && version.status !== 'draft'" class="tm-note" style="margin:-6px 0 14px">
    <i class="pi pi-lock" /><span>Versões publicadas são imutáveis (BPMN, etapas e formulários congelados, hash <code>{{ version.hash?.slice(0, 12) }}</code>). Para alterar, crie uma <b>nova versão</b>.</span>
  </div>

  <div v-if="version" class="tm-tabbar" data-tour="editor-abas">
    <button data-tour="aba-etapas" class="tm-tab" :class="{ active: tab === 'stages' }" @click="switchTab('stages')">Etapas <span class="tm-tab-count">{{ version.stages.length }}</span></button>
    <button data-tour="aba-formularios" class="tm-tab" :class="{ active: tab === 'forms' }" @click="switchTab('forms')">Formulários <span class="tm-tab-count">{{ humanStages.length }}</span></button>
    <button data-tour="aba-diagrama" class="tm-tab" :class="{ active: tab === 'diagram' }" @click="switchTab('diagram')">Diagrama BPMN<span v-if="diagramStack.canUndo" class="dirty-dot" role="img" aria-label="Alterações do diagrama ainda não aplicadas" title="Alterações do diagrama ainda não aplicadas" /></button>
    <button class="tm-tab" :class="{ active: tab === 'settings' }" @click="switchTab('settings')">Configurações</button>
    <button class="tm-tab" :class="{ active: tab === 'history' }" @click="switchTab('history')"><i class="pi pi-history" aria-hidden="true" style="margin-right:5px;font-size:11px" />Histórico</button>
    <button v-if="canTest" class="tm-tab" :class="{ active: tab === 'tests' }" @click="switchTab('tests')"><i class="pi pi-bolt" aria-hidden="true" style="margin-right:5px;font-size:11px" />Testes<span v-if="testsCount !== null" class="tm-tab-count">{{ testsCount }}</span></button>
    <div v-if="showUndoBar" class="undo-slot"><UndoRedoBar :undo-label="undoLabel" :redo-label="redoLabel" :busy="undoBusy" :icon-only="narrow" @undo="doUndo" @redo="doRedo" /></div>
  </div>

  <div v-if="problems.length && showProblems && version" class="problems tm-panel">
    <div class="tm-panel-head">
      <div class="tm-panel-title"><i class="pi" :class="errorCount ? 'pi-exclamation-triangle' : 'pi-check-circle'" :style="{ color: errorCount ? 'var(--red)' : 'var(--green)' }" /> Validação: {{ errorCount }} erro(s), {{ problems.filter((p) => p.severity === 'warning').length }} aviso(s)</div>
      <button class="tm-btn small ghost" @click="showProblems = false">Ocultar</button>
    </div>
    <ul>
      <li v-for="(p, i) in problems" :key="i" :class="p.severity" @click="goToProblem(p)">
        <i class="pi" :class="p.severity === 'error' ? 'pi-times-circle' : p.severity === 'warning' ? 'pi-exclamation-circle' : 'pi-info-circle'" aria-hidden="true" /><span class="m">{{ p.message }}</span>
        <span v-if="problemAsk.visible" class="ask">
          <!-- desabilitado só por aria-disabled: o botão segue focável para a dica aparecer e ser lida (revisão do Designer: cor apagada) -->
          <button
            v-tooltip.top="problemAsk.tip || undefined" class="tm-btn small" :class="{ 'is-disabled': problemAsk.disabled }" type="button" :aria-disabled="problemAsk.disabled ? 'true' : undefined"
            :aria-describedby="problemAsk.tip ? `ask-tip-${i}` : undefined" @click.stop="askAgentAbout(p)"
          ><i class="pi pi-sparkles" aria-hidden="true" /> Perguntar ao agente</button>
          <span v-if="problemAsk.tip" :id="`ask-tip-${i}`" class="tm-sr-only">{{ problemAsk.tip }}</span>
        </span>
      </li>
    </ul>
  </div>

  <template v-if="version">
    <!-- ETAPAS -->
    <ProposalFormPreview
      v-if="formPreview"
      :version="version"
      :conversation="formPreview.c"
      :selected="agent.selection[formPreview.c.id] ?? []"
      :focus-id="formPreview.p.itemId"
      :schemas="schemas"
      @exit="agent.exitPreview()"
    />
    <StagesWorkspace
      v-else-if="tab === 'stages' || tab === 'forms'"
      :key="tab"
      :mode="tab"
      :version="version"
      :stage="stage"
      :selected-key="selectedKey"
      :problems="problems"
      :editable="editable"
      :base="base"
      :schemas="schemas"
      :pending="pending"
      :builder-rev="builderRev"
      :preview="preview"
      @select="selectStage"
      @add="addStage"
      @reorder="reorder"
      @update="updateStage"
      @delete="deleteStage"
      @transitions="setTransitions"
      @load-form="ensureSchema"
      @builder-change="onBuilderChange"
      @save-form="(k) => saveForm(k)"
      @open-json="(k) => (jsonFormKey = k)"
      @open-library="openLibrary"
      @toggle-preview="preview = !preview"
      @open-form="switchTab('forms')"
    />

    <!-- DIAGRAMA: fica vivo fora desta cadeia (abaixo), para o modo Editar não perder o que não foi aplicado -->
    <template v-else-if="tab === 'diagram'" />

    <!-- HISTÓRICO -->
    <HistoryTab
      v-else-if="tab === 'history'"
      :base="base"
      :version="version.version"
      :can-change="isDraft && session.can('design')"
      :editable="editable"
      :unsaved-forms="pendingCount > 0"
      :focus="historyFocus"
      @result="applyHistoryResult"
      @failed="onUndoError"
      @conflict="(c) => (conflict = c)"
      @discard-local="discardLocalEdits"
    />

    <!-- TESTES -->
    <TestsTab
      v-else-if="tab === 'tests' && canTest"
      :base="base"
      :flow-key="flowKey"
      :busy="draftTest.phase.value !== 'idle'"
      @run="runTest"
      @open="(id) => router.push({ name: 'flow-test', params: { flowKey, id } })"
      @count="(n) => (testsCount = n)"
    />

    <!-- CONFIGURAÇÕES -->
    <div v-else class="settings-grid">
      <section class="tm-panel">
        <div class="tm-panel-head"><div class="tm-panel-title">Dados do fluxo</div></div>
        <div class="tm-panel-body">
          <div v-if="areaNote?.kind === 'rejected'" class="tm-note err ar-editor-note" role="alert" data-testid="area-note"><i class="pi pi-times-circle" aria-hidden="true" /><span><b>Não foi possível salvar.</b> A área {{ areaNote.from }} não existe mais (foi excluída). A área atual do fluxo é <b>{{ areaNote.to }}</b>: revise e salve de novo.</span></div>
          <div v-else-if="areaNote" class="tm-note ar-editor-note" role="status" data-testid="area-note"><i class="pi pi-info-circle" aria-hidden="true" /><span>{{ areaNote.kind === 'moved' ? `A área deste fluxo mudou de ${areaNote.from} para ${areaNote.to} porque a área ${areaNote.from} foi excluída. Nada mais foi alterado: versões, solicitações e histórico seguem iguais.` : `A área deste fluxo foi renomeada de ${areaNote.from} para ${areaNote.to}. Nada mais foi alterado.` }}</span></div>
          <div class="tm-field"><label>Nome</label><input v-model="settings.name" :disabled="!session.can('design')" maxlength="90" /></div>
          <IconPicker v-model="settings.icon" variant="settings" :disabled="!session.can('design')" disabled-note="Só quem desenha fluxos altera o ícone." :note="iconNote" />
          <div v-if="iconError" data-testid="icon-error" class="tm-hint" style="color:var(--red);margin:-8px 0 12px" role="alert">{{ iconError }}</div>
          <div class="tm-field"><label for="flow-area">Área / categoria</label><select id="flow-area" v-model="settings.category" :disabled="!session.can('design')"><option v-for="c in session.meta?.categories" :key="c">{{ c }}</option></select><div class="tm-hint">Organiza o catálogo; não controla quem vê ou executa o fluxo.<template v-if="settings.category === 'Outros'">{{ ' ' }}<b>Outros</b> reúne fluxos sem área.</template></div></div>
          <div class="tm-field"><label>Descrição</label><textarea v-model="settings.description" :disabled="!session.can('design')" maxlength="240" /></div>
          <div class="tm-field"><label>Prefixo do número da solicitação</label><input v-model="settings.instancePrefix" :disabled="!session.can('design')" maxlength="6" /><div class="tm-hint">Ex.: {{ settings.instancePrefix || 'IRR' }}-000001/26 (sequência anual transacional).</div></div>
          <div class="tm-field"><label for="flow-target-duration">Meta de duração da solicitação</label><div class="deadline-row"><input id="flow-target-duration" v-model.number="settings.targetDurationDays" type="number" min="1" max="3650" :disabled="!session.can('design')" /><span class="tm-input-suffix">dias</span></div><div class="tm-hint">Exibe a duração total esperada da solicitação e alimenta os indicadores de desempenho.</div></div>
          <div class="tm-field"><label for="flow-calendar">Calendário útil</label><select id="flow-calendar" v-model="settings.calendarId" :disabled="!session.can('design')"><option :value="null">Sem calendário associado</option><option v-for="c in calendars" :key="c.id" :value="c.id">{{ c.name }}{{ c.isDefault ? ' (padrão)' : '' }}</option></select><div class="tm-hint">Obrigatório para etapas com prazo em horas ou dias úteis.</div></div>
          <div class="tm-field">
            <label>Quem pode abrir solicitações (botão Iniciar)</label>
            <MultiSelect v-model="settings.initiatorGroups" :options="session.meta?.groups ?? []" option-label="name" option-value="key" placeholder="Qualquer usuário com papel Iniciador" display="chip" style="width:100%" :disabled="!session.can('design')" />
          </div>
          <div class="tm-hint" style="margin-bottom:10px">Chave técnica: <code>{{ flowKey }}</code> (id do processo no BPMN)</div>
          <button v-if="session.can('design')" class="tm-btn primary" @click="saveSettings">Salvar configurações</button>
        </div>
      </section>
      <div class="settings-col">
      <section v-if="session.can('design') || session.can('audit')" class="tm-panel">
        <div class="tm-panel-head"><div class="tm-panel-title">Pacote do processo</div></div>
        <div class="tm-panel-body">
          <strong>Exportar este fluxo</strong>
          <div class="tm-hint" style="margin:4px 0 10px">O pacote não leva membros de grupos, endereços de integração, senhas nem solicitações já abertas.</div>
          <div class="tm-field">
            <label for="export-version">Versão</label>
            <select id="export-version" :value="exportTarget" @change="exportVersion = Number(($event.target as HTMLSelectElement).value)">
              <option v-for="v in versions.filter((x) => x.status === 'draft' || x.status === 'published')" :key="v.version" :value="v.version">{{ exportVersionLabel(v) }}</option>
            </select>
          </div>
          <button class="tm-btn" :disabled="busy || exportTarget == null" @click="downloadPackage"><i class="pi pi-download" aria-hidden="true" /> Exportar pacote</button>
        </div>
      </section>
      <FlowArchivePanel v-if="flow && session.can('admin')" :flow="flow" @changed="(updated) => { flow = { ...flow!, archived: updated.archived, status: updated.status } }" />
      <section class="tm-panel">
        <div class="tm-panel-head"><div class="tm-panel-title">Histórico de versões</div></div>
        <table class="tm-table" style="min-width:0">
          <thead><tr><th>Versão</th><th>Estado</th><th>Publicada</th><th>Engine</th><th>Hash</th></tr></thead>
          <tbody>
            <tr v-for="v in versions" :key="v.version" class="clickable" @click="load(v.version)">
              <td class="tm-strong">v{{ v.version }}</td>
              <td><StatusPill kind="version" :status="v.status" /></td>
              <td>{{ fmtDateTime(v.publishedAt) }}</td>
              <td>{{ v.status === 'draft' ? '—' : v.engineDeployed ? 'Implantada' : v.deployState === 'FAILED' ? 'Falha' : 'Pendente' }}</td>
              <td><code>{{ v.hash?.slice(0, 10) ?? '—' }}</code></td>
            </tr>
          </tbody>
        </table>
      </section>
      </div>
    </div>

    <!-- montado na primeira visita e mantido: trocar de aba só esconde -->
    <DiagramTab
      v-if="diagramVisited"
      v-show="tab === 'diagram' && !diagramPreview"
      ref="diagramRef"
      @stack="onDiagramStack"
      :flow-key="flowKey"
      :version="version"
      :editable="editable"
      :problems="problems"
      :selected-key="selectedKey"
      :focus-request="diagramFocus"
      :agent-ask="problemAsk"
      :picking="agent.picking.value"
      :active="tab === 'diagram' && !diagramPreview"
      :schemas="schemas"
      :pending="pending"
      :builder-rev="builderRev"
      :lock-mode="lock.mode.value"
      :lock-edit="lock.edit.value"
      :lock-lost="lock.lost.value"
      :lock-freed="lock.freed.value"
      :lock-unsaved-form="lostForm?.title ?? null"
      :lock-notify-on="lock.notifyWhenFree.value"
      @lock-notify="lock.setNotifyWhenFree(!lock.notifyWhenFree.value)"
      @lock-copy-json="copyLostJson"
      @lock-history="switchTab('history')"
      @select="(k) => { selectedKey = k; tab = 'stages' }"
      @open-form="(k) => { selectedKey = k; tab = 'forms'; preview = false }"
      @imported="(v) => applyVersion(v)"
      @ask-agent="askAgentAboutStage"
      @pick-stage="pickAgentStage"
      @update="updateStage"
      @delete="deleteStage"
      @transitions="setTransitions"
      @load-form="ensureSchema"
      @builder-change="onBuilderChange"
      @save-form="(k) => saveForm(k)"
      @open-json="(k) => (jsonFormKey = k)"
    >
      <!-- Cabeçalho do cartão ampliado: os mesmos componentes e props do cabeçalho da página, sem duplicar lógica. -->
      <template #expanded-bar>
        <UndoRedoBar v-if="showUndoBar" :undo-label="undoLabel" :redo-label="redoLabel" :busy="undoBusy" :icon-only="narrow" @undo="doUndo" @redo="doRedo" />
        <AutosaveStatus v-if="editable" :state="saveState" :local-count="localCount" />
        <span v-if="!editable" class="tm-pill neutral"><i class="pi pi-lock" aria-hidden="true" /> Somente leitura</span>
        <EditLockPill v-if="isDraft && session.can('design')" :mode="lock.mode.value" :holder="lock.lost.value?.by ?? lock.edit.value?.holder?.name" :expiring="lock.idleWarning.value" :minutes-left="lock.idleLeftMin.value" />
      </template>
    </DiagramTab>
    <!-- pré-visualização da proposta do agente: desenho só de leitura, o rascunho não muda -->
    <ProposalDiagram
      v-if="diagramPreview"
      :version="version"
      :conversation="diagramPreview.c"
      :selected="agent.selection[diagramPreview.c.id] ?? []"
      :focus-id="diagramPreview.p.itemId"
      @exit="agent.exitPreview()"
    />

    <div class="editor-foot">
      <span class="tm-muted" style="font-size:11px">{{ status }}</span>
      <span class="tm-muted" style="font-size:11px">Versão {{ version.version }} · revisão {{ version.lockVersion }}</span>
    </div>

    <!-- Agente: FAB no canto inferior direito, em qualquer modo do editor -->
    <AgentButton ref="agentButtonRef" :state="agentButton" :open="agentOpen" :preparing="!!agent.preparing.value" @toggle="toggleAgent" @settings="router.push({ name: 'settings-ai-agent' })" />
  </template>
  <div v-else class="tm-panel tm-empty">Carregando fluxo...</div>

  <AgentDrawer
    v-if="agentOpen && version && flow && agentButton.visible"
    v-show="!(agentFull && agent.preview.value)"
    :chat="agent"
    :flow-name="flow.name"
    :version-number="version.version"
    :version-status="version.status"
    :holder-name="lock.edit.value?.holder?.name"
    :can-admin="session.can('admin')"
    @close="closeAgent()"
    @applied="onAgentApplied"
    @undone="onAgentUndone"
    @history="agentHistory"
    @focus-stage="agentFocusStage"
  />

  <Dialog v-model:visible="showLibrary" modal header="Usar formulário como modelo" :style="{ width: 'min(640px, 96vw)' }">
    <p class="tm-muted" style="font-size:12px;margin-top:0">O schema será copiado para o formulário desta etapa como uma cópia independente; alterações futuras no original não afetam esta etapa.</p>
    <table class="tm-table" style="min-width:0">
      <thead><tr><th>Formulário</th><th>Fluxo</th><th>Campos</th><th /></tr></thead>
      <tbody>
        <tr v-for="f in library" :key="f.id">
          <td class="tm-strong">{{ f.title }}</td>
          <td>{{ f.flowName }} · v{{ f.version }}</td>
          <td>{{ f.fieldCount }}</td>
          <td><button class="tm-btn small" @click="copyFrom(f.id)">Copiar</button></td>
        </tr>
      </tbody>
    </table>
  </Dialog>

  <HistoryDialogs :confirm-undo="null" :conflict="conflict" :restore="null" :unsaved-forms="false" :busy="false" @close-conflict="conflict = null" @see-later="seeLaterChange" />
  <PrepareTestDialog :visible="draftTest.dialog.value" :status="draftTest.status.value" :done="draftTest.done.value" :deployed-at="draftTest.deployedAt.value" :error="draftTest.error.value" :error-code="draftTest.errorCode.value" @cancel="draftTest.cancel()" @retry="runTest" @see-tests="seeTests" />
  <EditIdleNotice :visible="lock.idleWarning.value && lock.mine.value" @keep="lock.keepEditing()" @release="lock.releaseKeepViewing()" />
  <TakeOverDialog v-model:visible="showTakeover" :edit="lock.edit.value" :busy="lock.busy.value" @confirm="takeEdit(true)" />
  <DeleteFlowDialog v-if="deleting && flow" :flow="flow" :mode="deleting" :version="version?.version" @close="deleting = null" @deleted="afterDelete" />
  <FormJsonDialog
    v-if="jsonForm && version && schemas[jsonForm.formKey]"
    :title="jsonForm.title"
    :form-key="jsonForm.formKey"
    :version="version.version"
    :schema="pending[jsonForm.formKey] ?? schemas[jsonForm.formKey]"
    :pending="!!pending[jsonForm.formKey]"
    :editable="editable"
    :save="(s) => saveJson(jsonForm!.formKey, s)"
    @close="jsonFormKey = null"
  />
</template>

<style scoped>
.dirty-dot { display: inline-block; width: 7px; height: 7px; margin-left: 6px; border-radius: 50%; background: var(--amber); vertical-align: middle; }
.test-hint { margin: -6px 0 10px; text-align: right; font-size: 12px; color: #87413a; }
.undo-slot { margin-left: auto; align-self: center; flex: none; }
/* cabeçalho em grade: título e versão/Publicar no alto, subtítulo, barra do rascunho embaixo */
.editor-top { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; grid-template-areas: "title . actions" "sub sub sub" "bar bar bar"; column-gap: 16px; align-items: center; margin: 0 0 8px; }
.editor-title { grid-area: title; display: flex; align-items: center; gap: 12px; min-width: 0; }
.editor-title > .tm-btn { flex-shrink: 0; }
.editor-title-row { display: flex; align-items: center; gap: 9px; flex-wrap: wrap; min-width: 0; }
/* "Liberar edição" colado na etiqueta; o aviso vem depois, discreto, e é o que desce se faltar espaço */
.editor-release { flex-shrink: 0; height: 28px; padding: 0 10px; }
.editor-lock-note { color: #8794a1; font-size: 11px; }
.editor-lock-note .tm-link-btn { font-size: 11px; font-weight: 600; }
.editor-subtitle { grid-area: sub; margin: -2px 0 0 46px; }
.editor-head-actions { grid-area: actions; justify-self: end; display: flex; align-items: center; gap: 8px; }
.editor-bar-wrap { grid-area: bar; min-width: 0; margin-top: 8px; container-type: inline-size; }
@media (max-width: 700px) {
  .editor-top { grid-template-columns: minmax(0, 1fr); grid-template-areas: "title" "sub" "actions" "bar"; }
  .editor-head-actions { justify-self: start; flex-wrap: wrap; min-width: 0; max-width: calc(100% - 46px); margin: 10px 0 0 46px; }
}
/* barra do rascunho: uma linha em qualquer largura; a largura dela decide rótulos longos, curtos ou só ícones */
.editor-bar { display: flex; flex-wrap: nowrap; align-items: center; gap: 10px; padding: 8px 10px; background: var(--surface); border: 1px solid var(--line); border-radius: 12px; min-width: 0; overflow: hidden; }
.editor-bar > *, .editor-bar .tm-btn { flex-shrink: 0; white-space: nowrap; }
.editor-bar .tm-btn { gap: 6px; }
.bar-fill { flex: 1 1 auto; min-width: 0; }
.bar-autosave { flex-shrink: 1; min-width: 0; overflow: hidden; }
.bar-autosave :deep(.tm-pill) { max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.bar-short { display: none; }
@container (max-width: 900px) {
  .bar-long { display: none; }
  .bar-short { display: inline; }
  /* some o "Salvo às…"; avisos (não salvou, só neste navegador) continuam */
  .bar-autosave :deep(.tm-pill.green) { display: none; }
}
@container (max-width: 560px) {
  .editor-bar { gap: 6px; }
  .bar-short, .bar-text { display: none; }
}
.more-item { display: flex; align-items: flex-start; gap: 10px; padding: 9px 12px; color: #2c3e50; cursor: pointer; text-decoration: none; }
.more-item .pi { margin-top: 2px; font-size: 13px; }
.more-item.danger { color: #b3261e; }
.more-label { display: block; font-size: 13px; font-weight: 600; }
.more-hint { display: block; margin-top: 2px; color: #667788; font-size: 11px; font-weight: 400; max-width: 240px; white-space: normal; }
.settings-col { display: grid; gap: 14px; min-width: 0; }
.settings-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 14px; align-items: start; }
.deadline-row { display: flex; align-items: center; gap: 8px; }
.deadline-row input { flex: 1; min-width: 0; }
.tm-input-suffix { color: var(--muted); font-size: 12px; }
@media (max-width: 900px) { .settings-grid { grid-template-columns: 1fr; } }
.problems { margin-bottom: 14px; }
/* F04 (board 17): uma linha por problema, com "Perguntar ao agente" à direita */
.problems ul { list-style: none; margin: 0; padding: 0; max-height: 190px; overflow: auto; }
.problems li { display: flex; gap: 10px; align-items: flex-start; padding: 10px 14px; border-top: 1px solid #edf1f4; font-size: 12.5px; line-height: 1.45; cursor: pointer; }
.problems li > i { margin-top: 2px; flex: none; }
.problems li.error > i { color: var(--red, #c0392b); }
.problems li.warning > i { color: var(--amber, #b9770e); }
.problems li.info > i { color: #2a5e9a; }
.problems li .m { flex: 1; min-width: 0; }
.problems li .ask { display: inline-flex; gap: 6px; align-items: center; white-space: nowrap; }
.problems li .ask .tm-btn[aria-disabled='true'], .problems li .ask .tm-btn.is-disabled { opacity: 0.55; cursor: not-allowed; }
@media (max-width: 600px) { .problems ul { max-height: 280px; } .problems li { flex-wrap: wrap; } .problems li .ask { flex-basis: 100%; padding-left: 22px; } }
.editor-foot { display: flex; justify-content: space-between; margin-top: 14px; }
code { font-size: 10px; background: #eef2f5; padding: 1px 4px; border-radius: 4px; }
</style>
