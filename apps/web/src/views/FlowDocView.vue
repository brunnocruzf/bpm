<script setup lang="ts">
/**
 * Tela principal da Documentação de processo (`/doc-flows/:flowKey`).
 * Reúne migalha, cabeçalho (.editor-top), barra do rascunho (.editor-bar) em todas as abas,
 * alternância Vigente | Rascunho, trava exclusiva de edição,
 * 4 abas (Diagrama BPMN, Histórico [oculto para leitor comum], Revisões, Controle de acesso),
 * Ficha do processo, menu Exportar (.bpmn, SVG, PNG, PDF texto) e diálogo Fechar revisão.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Menu from 'primevue/menu'
import type { MenuItem } from 'primevue/menuitem'
import EditLockPill from '@/components/editor/EditLockPill.vue'
import EditLockBanner from '@/components/editor/EditLockBanner.vue'
import EditIdleNotice from '@/components/editor/EditIdleNotice.vue'
import TakeOverDialog from '@/components/editor/TakeOverDialog.vue'
import AutosaveStatus, { type SaveState } from '@/components/editor/AutosaveStatus.vue'
import UndoRedoBar from '@/components/editor/UndoRedoBar.vue'
import { useEditLock, type EditMode } from '@/composables/useEditLock'
import { fmtDayNum, fmtTime } from '@/composables/format'
import { useNotify } from '@/composables/notify'
import { ApiError, errorMessage } from '@/api/http'
import { flowDocApi, isRealFlowDocApi } from '@/api/flowDoc'
import type { EditState } from '@/api/types'
import DocPills from '@/components/flowdoc/DocPills.vue'
import DocDiagramTab from '@/components/flowdoc/DocDiagramTab.vue'
import DocHistoryTab from '@/components/flowdoc/DocHistoryTab.vue'
import DocRevisionsTab from '@/components/flowdoc/DocRevisionsTab.vue'
import DocAccessTab from '@/components/flowdoc/DocAccessTab.vue'
import DocSheetDialog from '@/components/flowdoc/DocSheetDialog.vue'
import CloseRevisionDialog from '@/components/flowdoc/CloseRevisionDialog.vue'
import type {
  DocAccess, DocDraft, DocElement, DocItem, DocProfile, DocRevisionSnapshot, DocValidation, Finding,
} from '@/components/flowdoc/types'

type DocTab = 'diagrama' | 'historico' | 'revisoes' | 'acesso'
type DocViewMode = 'draft' | 'current' | { revision: number }
type DiagramPanelKind = 'flow' | 'elements' | 'validation'

const props = defineProps<{ flowKey: string }>()
const route = useRoute()
const router = useRouter()
const notify = useNotify()

const loading = ref(true)
const error = ref<{ status?: number; message: string } | null>(null)
const item = ref<DocItem | null>(null)
const draft = ref<DocDraft | null>(null)
const snapshot = ref<DocRevisionSnapshot | null>(null)
const access = ref<DocAccess | null>(null)

const tab = ref<DocTab>('diagrama')
const viewMode = ref<DocViewMode>('draft')
const saveState = ref<SaveState>({ kind: 'idle' })
const stackState = ref({ canUndo: false, canRedo: false })

const diagramRef = ref<InstanceType<typeof DocDiagramTab>>()
const revisionsRef = ref<InstanceType<typeof DocRevisionsTab>>()
const exportMenu = ref()

const sheetOpen = ref(false)
const sheetSvg = ref<string | null>(null)
const closeRevOpen = ref(false)
const closeRevBusy = ref(false)
const closeRevError = ref<string | null>(null)
const takeoverOpen = ref(false)

const initialDiagramPanel = computed<DiagramPanelKind | undefined>(() => {
  const p = String(route.query.painel ?? '')
  if (p === 'validacao') return 'validation'
  if (p === 'elementos') return 'elements'
  if (p === 'fluxo') return 'flow'
  return undefined
})

const initialDiagramMode = computed<'view' | 'edit' | undefined>(() => {
  const m = String(route.query.modo ?? '')
  if (m === 'editar') return 'edit'
  if (m === 'visualizar') return 'view'
  return undefined
})

// ---------- trava de edição ----------
const lockBase = computed(() =>
  isRealFlowDocApi && item.value?.permissions.canSeeDraft && viewMode.value === 'draft'
    ? `/doc-flows/${encodeURIComponent(props.flowKey)}`
    : null,
)
const realLock = useEditLock(lockBase, {
  onFreed: () => notify.info('O rascunho foi liberado. Clique em Editar para assumir.'),
})

const mockLockBusy = ref(false)
const mockNotifyWhenFree = ref(false)

const lockBusy = computed(() => mockLockBusy.value || realLock.busy.value)
const lockIdleWarning = computed(() => isRealFlowDocApi && realLock.idleWarning.value)
const lockIdleLeftMin = computed(() => realLock.idleLeftMin.value)
const lockLost = computed(() => (isRealFlowDocApi ? realLock.lost.value : null))
const lockFreed = computed(() => (isRealFlowDocApi ? realLock.freed.value : false))
const lockNotifying = computed(() => (isRealFlowDocApi ? realLock.notifyWhenFree.value : mockNotifyWhenFree.value))

const editState = computed<EditState | null>(() => {
  if (isRealFlowDocApi) return realLock.edit.value
  const e = draft.value?.edit
  if (!e) return null
  return {
    mine: e.mine,
    holder: e.holder ? { id: e.holder.id, name: e.holder.name } : null,
    since: e.since ?? undefined,
    lastActivityAt: e.lastActivityAt ?? undefined,
    expiresAt: e.expiresAt ?? undefined,
    sameUserOtherSession: e.sameUserOtherSession,
    canTakeOver: e.canTakeOver,
    watching: e.watching ?? mockNotifyWhenFree.value,
  } as EditState
})

const editMode = computed<EditMode>(() => {
  if (!item.value?.permissions.canSeeDraft || viewMode.value !== 'draft') return 'none'
  if (isRealFlowDocApi) return realLock.mode.value
  const e = draft.value?.edit
  if (!e || !e.holder) return 'free'
  if (e.mine) return 'mine'
  return e.sameUserOtherSession ? 'other-tab' : 'other'
})

const hasEditLock = computed(() => editMode.value === 'mine')
/** Em tela estreita (< 760 px) ou no modo Visualizar o diagrama é só consulta. */
const diagramEditing = computed(() => !!diagramRef.value?.editing)
const canEditDraft = computed(() =>
  !!item.value?.permissions.canEdit && viewMode.value === 'draft' && hasEditLock.value,
)

// ---------- conteúdo ativo (rascunho ou retrato de revisão) ----------
const activeXml = computed(() =>
  viewMode.value === 'draft' ? (draft.value?.xml ?? '') : (snapshot.value?.xml ?? ''),
)
const activeProfile = computed<DocProfile>(() => {
  if (viewMode.value === 'draft' && draft.value) return draft.value.profile
  if (snapshot.value) return snapshot.value.profile
  return {
    objective: '', scope: '', trigger: '', outputs: '', involvedAreas: [], systems: [],
    rules: '', kpis: '', risks: [], glossary: [], related: [],
    executableKey: null, mapping: null, code: null, nextReviewOn: null, tags: [],
  }
})
const activeElements = computed<Record<string, DocElement>>(() =>
  viewMode.value === 'draft' ? (draft.value?.elements ?? {}) : (snapshot.value?.elements ?? {}),
)
const activeValidation = computed<DocValidation | null>(() =>
  viewMode.value === 'draft' ? (draft.value?.validation ?? null) : null,
)
const versionLabel = computed(() => {
  if (viewMode.value === 'draft') {
    return item.value?.current ? `Rascunho sobre Rev. ${item.value.current.number}` : 'Rascunho inicial'
  }
  if (viewMode.value === 'current') {
    return `Rev. ${snapshot.value?.revision.number ?? item.value?.current?.number ?? ''} · vigente`
  }
  return `Retrato · Rev. ${viewMode.value.revision}`
})

const tabs = computed<{ id: DocTab; label: string; icon: string }[]>(() => {
  const list: { id: DocTab; label: string; icon: string }[] = [
    { id: 'diagrama', label: 'Diagrama BPMN', icon: '' },
  ]
  if (item.value?.permissions.canSeeDraft) {
    list.push({ id: 'historico', label: 'Histórico', icon: 'pi-history' })
  }
  list.push({ id: 'revisoes', label: 'Revisões', icon: 'pi-bookmark' })
  list.push({ id: 'acesso', label: 'Controle de acesso', icon: 'pi-lock' })
  return list
})

const lockBlockReason = computed(() => {
  if (editMode.value === 'other') return `${editState.value?.holder?.name ?? 'Outra pessoa'} está editando este rascunho. Aguarde a edição ser liberada.`
  if (editMode.value === 'other-tab') return 'Este rascunho está aberto para edição em outra aba sua. Feche a outra aba ou clique em Continuar aqui.'
  if (editMode.value === 'lost') {
    return editState.value?.canTakeOver
      ? 'Outra pessoa assumiu a edição deste rascunho. Aguarde a liberação ou assuma a edição novamente.'
      : 'Outra pessoa assumiu a edição deste rascunho. Aguarde a edição ser liberada.'
  }
  return null
})

const draftFromRevisionBlock = computed(() => {
  if (lockBlockReason.value) return lockBlockReason.value
  if (editMode.value === 'mine') return null
  if (editMode.value === 'free') return 'Clique em Editar rascunho antes de criar um rascunho a partir de uma revisão.'
  return 'Volte ao rascunho antes de criar um rascunho a partir de uma revisão.'
})
const pendingReason = computed(() =>
  item.value?.pending ? `Há um pedido em análise (Rev. ${item.value.pending.number}). Para pedir outra aprovação, retire-o ou aguarde a decisão.` : null,
)
const blockersCount = computed(() => draft.value?.validation?.blockers.length ?? 0)
const closeDisabledReason = computed(() => pendingReason.value ?? lockBlockReason.value)

const undoBarLabel = computed(() =>
  tab.value === 'diagrama' && diagramEditing.value && stackState.value.canUndo ? 'alteração no diagrama' : null,
)
const redoBarLabel = computed(() =>
  tab.value === 'diagrama' && diagramEditing.value && stackState.value.canRedo ? 'alteração no diagrama' : null,
)

/** Abaixo de 1100 px a barra do rascunho esconde os textos dos botões; o mesmo vale no cabeçalho do cartão ampliado. */
const narrowish = ref(false)
let mqIconOnly: MediaQueryList | null = null
const onMqIconOnly = (e: MediaQueryListEvent) => { narrowish.value = e.matches }

// ---------- carga ----------
async function loadAll() {
  loading.value = true
  error.value = null
  try {
    const doc = await flowDocApi.get(props.flowKey)
    item.value = doc

    const qTab = String(route.query.tab ?? '')
    if (qTab === 'revisoes' || qTab === 'acesso' || (qTab === 'historico' && doc.permissions.canSeeDraft)) {
      tab.value = qTab
    } else {
      tab.value = 'diagrama'
    }

    if (doc.permissions.canSeeDraft) {
      const qVisao = String(route.query.visao ?? '')
      if (qVisao === 'vigente' && doc.current) {
        viewMode.value = 'current'
        snapshot.value = await flowDocApi.current(props.flowKey)
      } else {
        viewMode.value = 'draft'
        const d = await flowDocApi.draft(props.flowKey)
        draft.value = d
        if (isRealFlowDocApi) {
          await realLock.attach(`/doc-flows/${encodeURIComponent(props.flowKey)}`, doc.permissions.canEdit, d.edit as EditState | null)
        } else if (doc.permissions.canEdit && !d.edit?.holder) {
          d.edit = await flowDocApi.takeEdit(props.flowKey)
        }
      }
      try { access.value = await flowDocApi.access(props.flowKey) } catch { /* opcional até abrir aba */ }
    } else {
      viewMode.value = 'current'
      snapshot.value = await flowDocApi.current(props.flowKey)
    }

    if (route.query.dialog === 'ficha') {
      openSheetFromHeader()
    }
  } catch (e) {
    const status = e instanceof ApiError ? e.status : undefined
    error.value = { status, message: errorMessage(e) }
  } finally {
    loading.value = false
  }
}

async function switchViewMode(next: DocViewMode) {
  if (!item.value) return
  try {
    if (next === 'draft') {
      if (!item.value.permissions.canSeeDraft) return
      viewMode.value = 'draft'
      draft.value = await flowDocApi.draft(props.flowKey)
      snapshot.value = null
      if (isRealFlowDocApi) {
        await realLock.attach(`/doc-flows/${encodeURIComponent(props.flowKey)}`, item.value.permissions.canEdit, draft.value.edit as EditState | null)
      }
    } else if (next === 'current') {
      snapshot.value = await flowDocApi.current(props.flowKey)
      viewMode.value = 'current'
    } else {
      snapshot.value = await flowDocApi.revision(props.flowKey, next.revision)
      viewMode.value = next
    }
  } catch (e) {
    notify.error(e, 'Não foi possível abrir esta visão')
  }
}

function setTab(next: DocTab) {
  if (next === 'historico' && !item.value?.permissions.canSeeDraft) return
  tab.value = next
  void router.replace({ query: { ...route.query, tab: next === 'diagrama' ? undefined : next } })
}

// ---------- ações da trava ----------
async function takeEdit(takeover = false) {
  if (isRealFlowDocApi) {
    await realLock.acquire(takeover)
    takeoverOpen.value = false
    return
  }
  mockLockBusy.value = true
  try {
    const next = await flowDocApi.takeEdit(props.flowKey, { takeover })
    if (draft.value) draft.value = { ...draft.value, edit: next }
    takeoverOpen.value = false
    notify.success(takeover ? 'Edição assumida nesta aba.' : 'Edição iniciada.')
  } catch (e) {
    notify.error(e, 'Não foi possível iniciar a edição')
  } finally {
    mockLockBusy.value = false
  }
}

async function releaseEdit() {
  if (isRealFlowDocApi) {
    await realLock.releaseKeepViewing()
    return
  }
  mockLockBusy.value = true
  try {
    await flowDocApi.releaseEdit(props.flowKey)
    if (draft.value) draft.value = { ...draft.value, edit: null }
    notify.info('Edição liberada.')
  } catch (e) {
    notify.error(e, 'Não foi possível liberar a edição')
  } finally {
    mockLockBusy.value = false
  }
}

async function toggleNotifyFree() {
  if (isRealFlowDocApi) {
    await realLock.setNotifyWhenFree(!realLock.notifyWhenFree.value)
    return
  }
  mockNotifyWhenFree.value = !mockNotifyWhenFree.value
  await flowDocApi.watchEdit(props.flowKey, mockNotifyWhenFree.value)
  notify.info(mockNotifyWhenFree.value ? 'Você será avisado quando o rascunho liberar.' : 'Aviso desativado.')
}

function diagramElements() {
  return diagramRef.value?.getElements?.() ?? []
}

// ---------- salvamento do rascunho ----------
function onDiagramActivity() {
  if (isRealFlowDocApi) realLock.noteActivity()
}

async function patchDraft(patch: { xml?: string; profile?: Partial<DocProfile>; elements?: Record<string, DocElement | null> }) {
  if (!draft.value || !canEditDraft.value) return
  if (isRealFlowDocApi) realLock.noteActivity()
  saveState.value = { kind: 'saving' }
  try {
    const res = await flowDocApi.saveDraft(props.flowKey, {
      baseDraftVersion: draft.value.draftVersion,
      ...patch,
    })
    const nextProfile = patch.profile ? { ...draft.value.profile, ...patch.profile } : draft.value.profile
    const nextElements = { ...draft.value.elements }
    if (patch.elements) {
      for (const [id, el] of Object.entries(patch.elements)) {
        if (el === null) delete nextElements[id]
        else nextElements[id] = { ...nextElements[id], ...el }
      }
    }
    draft.value = {
      ...draft.value,
      draftVersion: res.draftVersion,
      savedAt: res.savedAt,
      xml: res.xmlChanged && res.xml ? res.xml : (patch.xml ?? draft.value.xml),
      profile: nextProfile,
      elements: nextElements,
      inheritedResponsible: res.inheritedResponsible,
      orphans: res.orphans,
      validation: res.validation,
    }
    if (item.value) {
      item.value = {
        ...item.value,
        code: nextProfile.code,
        mapping: nextProfile.mapping,
        tags: nextProfile.tags,
        draftChanged: true,
      }
    }
    saveState.value = { kind: 'saved', at: new Date(res.savedAt) }
  } catch (e) {
    if (isRealFlowDocApi && realLock.handleError(e)) {
      saveState.value = { kind: 'error', reason: 'edição perdida' }
      return
    }
    saveState.value = { kind: 'error', reason: errorMessage(e) }
    notify.error(e, 'Não foi possível salvar no rascunho')
  }
}

async function onPatchMeta(body: { name?: string; area?: string; summary?: string | null }) {
  if (!item.value) return
  try {
    item.value = await flowDocApi.patch(props.flowKey, body)
    notify.success('Dados do catálogo atualizados.')
  } catch (e) {
    notify.error(e, 'Não foi possível atualizar nome ou área')
  }
}

async function onChangeOwner(ownerId: string | null) {
  try {
    const res = await flowDocApi.saveAccess(props.flowKey, { ownerId })
    access.value = res.access
    item.value = res.flow
    if (draft.value) draft.value = { ...draft.value, validation: await flowDocApi.validation(props.flowKey) }
    notify.success('Dono do processo atualizado.')
  } catch (e) {
    notify.error(e, 'Não foi possível alterar o dono do processo')
  }
}

async function onDiscardOrphan(elementId: string) {
  try {
    await flowDocApi.discardOrphan(props.flowKey, elementId)
    if (draft.value) {
      draft.value = {
        ...draft.value,
        orphans: draft.value.orphans.filter((o) => o.elementId !== elementId),
        validation: await flowDocApi.validation(props.flowKey),
      }
    }
    notify.info('Documentação removida descartada.')
  } catch (e) {
    notify.error(e, 'Falha ao descartar documentação órfã')
  }
}

async function saveNow() {
  const xml = await diagramRef.value?.getXml()
  await patchDraft(xml ? { xml } : {})
}

async function reloadDraftFromServer() {
  try {
    draft.value = await flowDocApi.draft(props.flowKey)
    saveState.value = { kind: 'idle' }
    notify.info('Rascunho recarregado do servidor.')
  } catch (e) {
    notify.error(e, 'Falha ao recarregar o rascunho')
  }
}

async function runValidate() {
  try {
    const val = await flowDocApi.validation(props.flowKey)
    if (draft.value) draft.value = { ...draft.value, validation: val }
    setTab('diagrama')
    diagramRef.value?.openPanel('validation')
  } catch (e) {
    notify.error(e, 'Falha ao validar o rascunho')
  }
}

function goToValidationPanel() {
  setTab('diagrama')
  window.setTimeout(() => diagramRef.value?.openPanel('validation'), 30)
}

// ---------- fechar revisão ----------
async function openCloseRevision() {
  closeRevError.value = null
  if (viewMode.value !== 'draft') await switchViewMode('draft')
  if (viewMode.value !== 'draft') return
  if (closeDisabledReason.value) { notify.info(closeDisabledReason.value); return }
  if (draft.value) {
    try { draft.value = { ...draft.value, validation: await flowDocApi.validation(props.flowKey) } } catch { /* usa última */ }
  }
  if (!access.value) {
    try { access.value = await flowDocApi.access(props.flowKey) } catch { /* opcional */ }
  }
  closeRevOpen.value = true
}

async function submitCloseRevision(payload: { title: string; reviewer: { type: 'user' | 'group'; id: string } }) {
  closeRevBusy.value = true
  closeRevError.value = null
  try {
    const res = await flowDocApi.requestRevision(props.flowKey, payload)
    closeRevOpen.value = false
    item.value = res.flow
    notify.success(`Rev. ${res.revision.number} enviada para aprovação de ${res.revision.reviewer.name}.`)
    setTab('revisoes')
    await revisionsRef.value?.reload()
  } catch (e) {
    closeRevError.value = errorMessage(e)
    if (e instanceof ApiError && e.code === 'revision_blockers' && draft.value) {
      draft.value = { ...draft.value, validation: { blockers: (e.problem.blockers ?? []) as Finding[], warnings: (e.problem.warnings ?? []) as Finding[] } }
    }
  } finally {
    closeRevBusy.value = false
  }
}

function onFixFinding(finding: Finding) {
  closeRevOpen.value = false
  setTab('diagrama')
  window.setTimeout(() => diagramRef.value?.jumpToFinding(finding), 60)
}

// ---------- exportação ----------
async function downloadPdf(revision?: 'current' | number) {
  if (!item.value) return
  const revToken = revision !== undefined
    ? String(revision)
    : viewMode.value === 'draft' ? 'draft' : viewMode.value === 'current' ? 'current' : String(viewMode.value.revision)
  try {
    const { blob, fileName } = await flowDocApi.pdf(props.flowKey, revToken)
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = fileName ?? `${props.flowKey}-${revToken}.pdf`
    a.click()
    URL.revokeObjectURL(url)
  } catch (e) {
    notify.error(e, 'Não foi possível exportar o PDF')
  }
}

const exportItems = computed<MenuItem[]>(() => [
  {
    label: 'Arquivo BPMN (.bpmn)',
    icon: 'pi pi-code',
    command: () => void diagramRef.value?.exportBpmn(`${props.flowKey}.bpmn`),
  },
  {
    label: 'Imagem vetorial (SVG)',
    icon: 'pi pi-image',
    command: () => void diagramRef.value?.exportSvg(`${props.flowKey}.svg`),
  },
  {
    label: 'Imagem (PNG)',
    icon: 'pi pi-file-export',
    command: () => void diagramRef.value?.exportPng(`${props.flowKey}.png`),
  },
  { separator: true },
  { label: 'Ficha em PDF (texto)', icon: 'pi pi-file-pdf', command: () => void downloadPdf() },
])

function openSheetFromHeader() {
  void (async () => {
    sheetSvg.value = (await diagramRef.value?.getSvg()) ?? null
    sheetOpen.value = true
  })()
}

function onRevisionUpdated(flow?: DocItem) {
  if (flow) item.value = flow
  else void flowDocApi.get(props.flowKey).then((f) => { item.value = f })
}

async function onDraftFromRevision() {
  item.value = await flowDocApi.get(props.flowKey)
  await switchViewMode('draft')
  setTab('diagrama')
}

async function onHistoryRestored() {
  draft.value = await flowDocApi.draft(props.flowKey)
}

watch(() => props.flowKey, () => void loadAll())
onMounted(() => {
  mqIconOnly = typeof window.matchMedia === 'function' ? window.matchMedia('(max-width: 1099px)') : null
  narrowish.value = mqIconOnly?.matches ?? false
  mqIconOnly?.addEventListener('change', onMqIconOnly)
  void loadAll()
})
onBeforeUnmount(() => mqIconOnly?.removeEventListener('change', onMqIconOnly))
</script>

<template>
  <div class="fd-page">
    <nav class="tm-crumbs" aria-label="Caminho">
      <router-link :to="{ name: 'catalog', query: { tab: 'doc' } }">Catálogo (Documentação de processo)</router-link>
      <template v-if="item">
        <span class="sep" aria-hidden="true">›</span>
        <router-link :to="{ name: 'catalog', query: { tab: 'doc', category: item.area } }">{{ item.area }}</router-link>
        <span class="sep" aria-hidden="true">›</span>
        <span aria-current="page">{{ item.name }}</span>
      </template>
    </nav>

    <div v-if="loading" class="tm-panel fd-loading" role="status">
      <span class="tm-spinner" aria-hidden="true" />
      <span>Carregando documentação do processo…</span>
    </div>

    <div v-else-if="error" class="tm-panel fd-err" role="alert">
      <div class="tm-empty">
        <div class="tm-empty-icon"><i class="pi pi-exclamation-triangle" aria-hidden="true" /></div>
        <strong>{{ error.status === 403 ? 'Sem acesso a este documento' : error.status === 404 ? 'Documento não encontrado' : 'Não foi possível carregar o documento' }}</strong>
        <p>{{ error.message }}</p>
        <div class="tm-actions" style="margin-top:10px">
          <router-link class="tm-btn" :to="{ name: 'catalog', query: { tab: 'doc' } }">Voltar ao catálogo</router-link>
          <button type="button" class="tm-btn primary" @click="loadAll">Tentar de novo</button>
        </div>
      </div>
    </div>

    <template v-else-if="item">
      <!-- Cabeçalho no padrão .editor-top -->
      <header class="editor-top">
        <div class="editor-title">
          <router-link
            class="tm-btn icon"
            :to="{ name: 'catalog', query: { tab: 'doc' } }"
            aria-label="Voltar ao catálogo"
          >
            <i class="pi pi-angle-left" aria-hidden="true" />
          </router-link>

          <div class="editor-title-row">
            <h1>{{ item.name }}</h1>
            <code v-if="item.code" class="dx-code">{{ item.code }}</code>
            <DocPills :doc="item" />
            <span v-if="!canEditDraft || viewMode !== 'draft'" class="tm-pill neutral">
              <i class="pi pi-lock" aria-hidden="true" /> Somente leitura
            </span>
            <EditLockPill
              v-if="viewMode === 'draft' && item.permissions.canSeeDraft"
              :mode="editMode"
              :holder="editState?.holder?.name"
              :expiring="lockIdleWarning"
              :minutes-left="lockIdleLeftMin"
            />
            <template v-if="canEditDraft && editMode === 'mine'">
              <button
                type="button"
                class="tm-btn small editor-release"
                :disabled="lockBusy"
                @click="releaseEdit"
              >
                <i class="pi pi-lock-open" aria-hidden="true" /> Liberar edição
              </button>
              <span class="editor-lock-note">
                Você está com a edição desde {{ fmtTime(editState?.since) }} · libera após 15 min sem atividade ·
                <button type="button" class="tm-link-btn" @click="setTab('historico')">histórico</button>
              </span>
            </template>
          </div>
        </div>

        <p class="tm-subtitle editor-subtitle">
          {{ item.area }} · Dono:
          <template v-if="item.owner">{{ item.owner.name }}</template>
          <span v-else class="tm-muted">não definido</span>
          <template v-if="item.mapping === 'as-is'"> · Como é hoje (as-is)</template>
          <template v-else-if="item.mapping === 'to-be'"> · Como deve ser (to-be)</template>
          · <span class="dx-nonexec"><i class="pi pi-info-circle" aria-hidden="true" /> Só desenho e documentação: não gera solicitações nem tarefas.</span>
        </p>

        <div class="editor-head-actions">
          <div v-if="item.permissions.canSeeDraft && item.current" class="dg-modes" role="group" aria-label="Versão exibida">
            <button type="button" :aria-pressed="viewMode === 'current'" @click="switchViewMode('current')">
              <i class="pi pi-check-circle" aria-hidden="true" /> Vigente · Rev. {{ item.current.number }}
            </button>
            <button type="button" :aria-pressed="viewMode === 'draft'" @click="switchViewMode('draft')">
              <i class="pi pi-file-edit" aria-hidden="true" /> Rascunho
            </button>
          </div>

          <button type="button" class="tm-btn" @click="openSheetFromHeader">
            <i class="pi pi-id-card" aria-hidden="true" /> Ficha do processo
          </button>

          <button
            v-if="!canEditDraft"
            type="button"
            class="tm-btn"
            aria-haspopup="menu"
            @click="(e) => exportMenu.toggle(e)"
          >
            <i class="pi pi-download" aria-hidden="true" /> Exportar <i class="pi pi-chevron-down" aria-hidden="true" />
          </button>
          <Menu ref="exportMenu" :model="exportItems" popup />

          <button
            v-if="item.permissions.canRequestReview && viewMode === 'draft'"
            type="button"
            class="tm-btn primary"
            :disabled="!!closeDisabledReason"
            :title="closeDisabledReason ?? undefined"
            aria-describedby="close-hint"
            @click="openCloseRevision"
          >
            <i class="pi pi-send" aria-hidden="true" /> Fechar revisão e pedir aprovação
          </button>
        </div>

        <!-- Barra do rascunho em todas as abas -->
        <div v-if="canEditDraft" class="editor-bar-wrap">
          <div class="editor-bar">
            <UndoRedoBar
              :undo-label="undoBarLabel"
              :redo-label="redoBarLabel"
              @undo="diagramRef?.undo()"
              @redo="diagramRef?.redo()"
            />
            <div class="tm-btn-group" role="group" aria-label="Ações do rascunho">
              <button type="button" class="tm-btn" aria-label="Salvar rascunho" @click="saveNow">
                <i class="pi pi-save" aria-hidden="true" /><span class="bar-text">Salvar rascunho</span>
              </button>
              <button type="button" class="tm-btn" aria-label="Validar" @click="runValidate">
                <i class="pi pi-check-square" aria-hidden="true" /><span class="bar-text">Validar</span>
                <span v-if="blockersCount" class="tm-tab-count red">{{ blockersCount }}</span>
              </button>
              <button
                type="button"
                class="tm-btn"
                aria-haspopup="menu"
                aria-label="Exportar"
                @click="(e) => exportMenu.toggle(e)"
              >
                <i class="pi pi-download" aria-hidden="true" /><span class="bar-text">Exportar</span>
                <i class="pi pi-chevron-down" aria-hidden="true" />
              </button>
            </div>
            <span class="bar-fill" />
            <AutosaveStatus class="bar-autosave" :state="saveState" :local-count="0" />
            <button
              type="button"
              class="tm-btn ghost danger"
              title="Recarregar última versão salva"
              @click="reloadDraftFromServer"
            >
              <i class="pi pi-trash" aria-hidden="true" /><span class="bar-text">Descartar rascunho</span>
            </button>
          </div>
          <p v-if="draft?.validation" id="close-hint" class="test-hint">
            <template v-if="pendingReason">{{ pendingReason }}</template>
            <template v-else-if="blockersCount">
              Corrija {{ blockersCount }} {{ blockersCount === 1 ? 'bloqueio' : 'bloqueios' }} antes de pedir aprovação ·
              <button type="button" class="tm-link-btn" @click="goToValidationPanel">ver bloqueios</button>
            </template>
            <template v-else>Pronto para pedir aprovação.</template>
          </p>
        </div>
      </header>

      <!-- Trava de edição quando não está comigo (somente na visão rascunho) -->
      <div v-if="viewMode === 'draft' && item.permissions.canSeeDraft && editMode !== 'mine'" class="dx-lock-wrap">
        <EditLockBanner
          :mode="editMode"
          :edit="editState"
          :lost="lockLost"
          :freed="lockFreed"
          :notifying="lockNotifying"
          flush
          edit-label="Editar rascunho"
          @history="setTab('historico')"
          @release="releaseEdit"
          @takeover="takeoverOpen = true"
          @edit="takeEdit(false)"
          @notify="toggleNotifyFree"
        />

        <div v-if="item.permissions.canEdit" class="dx-lock-acts">
          <template v-if="editMode === 'free'">
            <button type="button" class="tm-btn small primary" :disabled="lockBusy" @click="takeEdit(false)">
              <i class="pi pi-pencil" aria-hidden="true" /> Editar rascunho
            </button>
          </template>
          <template v-else-if="editMode === 'other-tab'">
            <button type="button" class="tm-btn small primary" :disabled="lockBusy" @click="takeEdit(true)">
              <i class="pi pi-lock-open" aria-hidden="true" /> Continuar aqui
            </button>
          </template>
          <template v-else-if="editMode === 'other'">
            <button type="button" class="tm-btn small" @click="toggleNotifyFree">
              <i class="pi pi-bell" aria-hidden="true" />
              {{ lockNotifying ? 'Aviso ativado' : 'Avisar quando liberar' }}
            </button>
            <button v-if="editState?.canTakeOver" type="button" class="tm-btn small warn" @click="takeoverOpen = true">
              <i class="pi pi-lock-open" aria-hidden="true" /> Assumir edição
            </button>
          </template>
        </div>
      </div>

      <!-- Faixas de contexto (revisão pendente, vigente, retrato, devolvida) -->
      <div v-if="item.pending && viewMode === 'draft' && item.permissions.canSeeDraft" class="tm-note info dx-ctx-note" role="status">
        <i class="pi pi-send" aria-hidden="true" />
        <span><b>A Rev. {{ item.pending.number }} aguarda decisão de {{ item.pending.reviewer.name }} desde {{ fmtDayNum(item.pending.requestedAt) }}.</b> O rascunho continua editável: a revisão é um retrato fechado e não muda.</span>
      </div>

      <div v-if="viewMode === 'current' && item.current" class="tm-note dx-ctx-note" role="status">
        <i class="pi pi-check-circle" aria-hidden="true" />
        <span>
          <b>Revisão vigente · Rev. {{ item.current.number }},</b> aprovada em {{ fmtDayNum(item.current.approvedAt) }} por {{ item.current.approvedBy.name }}.
          Revisões aprovadas não mudam; para alterar, cria-se um rascunho.
        </span>
        <span v-if="item.permissions.canSeeDraft" class="tm-actions">
          <button type="button" class="tm-btn small" @click="switchViewMode('draft')">Ir ao rascunho</button>
        </span>
      </div>

      <div v-if="typeof viewMode === 'object'" class="tm-note info dx-ctx-note">
        <i class="pi pi-eye" aria-hidden="true" />
        <span>Visualizando retrato somente leitura da <b>Rev. {{ viewMode.revision }}</b>.</span>
        <span class="tm-actions">
          <button v-if="item.permissions.canSeeDraft" type="button" class="tm-btn small" @click="switchViewMode('draft')">Voltar ao rascunho</button>
          <button v-else-if="item.current" type="button" class="tm-btn small" @click="switchViewMode('current')">Voltar à vigente</button>
        </span>
      </div>

      <div v-if="item.returned && !item.pending && item.permissions.canSeeDraft" class="tm-note warn dx-ctx-note" role="status">
        <i class="pi pi-reply" aria-hidden="true" />
        <span><b>Rev. {{ item.returned.number }} devolvida:</b> {{ item.returned.comment }}</span>
      </div>

      <!-- Barra de abas -->
      <div class="tm-tabbar" role="tablist" aria-label="Seções do documento">
        <button
          v-for="t in tabs"
          :key="t.id"
          type="button"
          role="tab"
          class="tm-tab"
          :aria-selected="tab === t.id"
          :class="{ active: tab === t.id }"
          @click="setTab(t.id)"
        >
          <i v-if="t.icon" class="pi" :class="t.icon" aria-hidden="true" style="margin-right:5px;font-size:11px" />{{ t.label }}
          <span
            v-if="t.id === 'diagrama' && canEditDraft && diagramEditing"
            class="dirty-dot"
            role="img"
            aria-label="Rascunho com edição ativa"
            title="Rascunho em edição"
          />
          <span v-if="t.id === 'revisoes' && item.pending" class="tm-tab-count blue">1</span>
        </button>
      </div>

      <!-- Conteúdo das abas -->
      <div v-show="tab === 'diagrama'" role="tabpanel" aria-label="Diagrama BPMN">
        <DocDiagramTab
          ref="diagramRef"
          :item="item"
          :xml="activeXml"
          :profile="activeProfile"
          :elements="activeElements"
          :inherited-responsible="draft?.inheritedResponsible ?? {}"
          :orphans="draft?.orphans ?? []"
          :validation="activeValidation"
          :can-edit="canEditDraft"
          :is-current-view="viewMode === 'current'"
          :version-label="versionLabel"
          :initial-panel="initialDiagramPanel"
          :initial-mode="initialDiagramMode"
          :active="tab === 'diagrama'"
          @xml-changed="(xml) => patchDraft({ xml })"
          @patch-meta="onPatchMeta"
          @patch-profile="(p) => patchDraft({ profile: p })"
          @change-owner="onChangeOwner"
          @update-element="({ elementId, patch }) => patchDraft({ elements: { [elementId]: patch } })"
          @discard-orphan="onDiscardOrphan"
          @open-sheet="(svg) => { sheetSvg = svg; sheetOpen = true }"
          @stack="(s) => { stackState = s }"
          @activity="onDiagramActivity"
        >
          <!-- Cabeçalho do cartão ampliado (Front-end 5): os mesmos componentes e props do cabeçalho da página. -->
          <template #expanded-bar>
            <template v-if="canEditDraft">
              <UndoRedoBar
                :undo-label="undoBarLabel"
                :redo-label="redoBarLabel"
                :icon-only="narrowish"
                @undo="diagramRef?.undo()"
                @redo="diagramRef?.redo()"
              />
              <AutosaveStatus :state="saveState" :local-count="0" />
            </template>
            <span v-if="!canEditDraft || viewMode !== 'draft'" class="tm-pill neutral">
              <i class="pi pi-lock" aria-hidden="true" /> Somente leitura
            </span>
            <EditLockPill
              v-if="viewMode === 'draft' && item.permissions.canSeeDraft"
              :mode="editMode"
              :holder="editState?.holder?.name"
              :expiring="lockIdleWarning"
              :minutes-left="lockIdleLeftMin"
            />
          </template>
        </DocDiagramTab>
      </div>

      <div v-if="tab === 'historico' && item.permissions.canSeeDraft" role="tabpanel" aria-label="Histórico">
        <DocHistoryTab
          :flow-key="item.key"
          :editable="canEditDraft"
          @go-revisions="setTab('revisoes')"
          @restored="onHistoryRestored"
          @failed="(e) => notify.error(e, 'Erro no histórico')"
        />
      </div>

      <div v-if="tab === 'revisoes'" role="tabpanel" aria-label="Revisões">
        <DocRevisionsTab
          ref="revisionsRef"
          :item="item"
          :profile="activeProfile"
          :validation="activeValidation"
          :close-block="closeDisabledReason"
          :draft-block="draftFromRevisionBlock"
          @open-close-dialog="openCloseRevision"
          @go-history="setTab('historico')"
          @view-revision="(v) => { void switchViewMode(v === 'current' ? 'current' : { revision: v }); setTab('diagrama') }"
          @draft-created="onDraftFromRevision"
          @export-revision="downloadPdf"
          @updated="onRevisionUpdated"
        />
      </div>

      <div v-if="tab === 'acesso'" role="tabpanel" aria-label="Controle de acesso">
        <DocAccessTab
          :item="item"
          @updated="onRevisionUpdated"
          @deleted="router.push({ name: 'catalog', query: { tab: 'doc' } })"
        />
      </div>

      <!-- Modais -->
      <DocSheetDialog
        :visible="sheetOpen"
        :item="item"
        :profile="activeProfile"
        :elements="diagramElements()"
        :element-docs="activeElements"
        :version-label="versionLabel"
        :svg-preview="sheetSvg"
        @update:visible="(v) => { sheetOpen = v }"
        @export-pdf="downloadPdf"
      />

      <CloseRevisionDialog
        :visible="closeRevOpen"
        :validation="draft?.validation ?? null"
        :access="access"
        :busy="closeRevBusy"
        :error="closeRevError"
        @update:visible="(v) => { closeRevOpen = v }"
        @submit="submitCloseRevision"
        @fix="onFixFinding"
      />

      <TakeOverDialog
        :visible="takeoverOpen"
        :edit="editState"
        :busy="lockBusy"
        @update:visible="(v) => { takeoverOpen = v }"
        @confirm="takeEdit(true)"
      />

      <EditIdleNotice
        :visible="lockIdleWarning"
        @keep="realLock.keepEditing()"
        @release="releaseEdit"
      />
    </template>
  </div>
</template>

<style scoped>
/* minmax(0, 1fr): sem isso a coluna cresce até o filho mais largo e a página ganha rolagem horizontal em telas estreitas */
.fd-page { display: grid; grid-template-columns: minmax(0, 1fr); gap: 0; }
.fd-loading { display: flex; align-items: center; justify-content: center; gap: 10px; padding: 36px; font-size: 13px; color: #44566a; }
.fd-err { padding: 20px; }

/* Cabeçalho fiel ao protótipo (.editor-top + .editor-bar) */
.editor-top {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 8px 16px;
  align-items: start;
  margin-bottom: 14px;
}
.editor-title { display: flex; align-items: flex-start; gap: 10px; min-width: 0; grid-column: 1; }
.editor-title > .tm-btn { flex-shrink: 0; }
.editor-title-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; min-width: 0; }
.editor-title-row h1 { font-size: clamp(19px, 2.1vw, 24px); overflow-wrap: anywhere; }
.dx-code { font-size: 12px; padding: 3px 7px; border: 1px solid var(--line); border-radius: 6px; background: #fff; font-weight: 700; }
.editor-release { flex-shrink: 0; height: 28px; padding: 0 10px; }
.editor-lock-note { color: #8794a1; font-size: 11px; }
.editor-lock-note .tm-link-btn { font-size: 11px; font-weight: 600; }
.editor-subtitle { grid-column: 1; margin: 2px 0 0 44px; font-size: 12.5px; }
.dx-nonexec { color: #4e6275; }
.editor-head-actions { grid-column: 2; grid-row: 1 / 3; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: flex-end; }
@media (max-width: 980px) {
  .editor-top { grid-template-columns: 1fr; }
  .editor-head-actions { grid-column: 1; grid-row: auto; justify-content: flex-start; }
  .editor-subtitle { margin-left: 0; }
}
@media (max-width: 600px) {
  .editor-head-actions .tm-btn {
    max-width: 100%; height: auto; min-height: 36px; padding-top: 6px; padding-bottom: 6px;
    white-space: normal; text-align: left;
  }
}

.editor-bar-wrap { grid-column: 1 / -1; margin-top: 6px; min-width: 0; }
.editor-bar {
  display: flex; flex-wrap: wrap; align-items: center; gap: 8px;
  padding: 8px 10px; background: #fff; border: 1px solid var(--line); border-radius: 10px;
}
.editor-bar :deep(.tm-btn-group .tm-btn) { height: 36px; font-size: 12px; padding: 0 14px; }
.bar-fill { flex: 1 1 auto; }
.bar-autosave { flex-shrink: 1; min-width: 0; }
.test-hint { margin: 6px 2px 0; color: var(--muted); font-size: 11.5px; }
@media (max-width: 860px) {
  .editor-bar .bar-text { display: none; }
}

.dx-lock-wrap { display: flex; align-items: flex-start; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; }
.dx-lock-wrap > :first-child { flex: 1 1 320px; margin-bottom: 0 !important; }
.dx-lock-acts { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.dx-ctx-note { margin-top: 0; margin-bottom: 12px; flex-wrap: wrap; }
.tm-note.info { background: var(--blue-soft); color: #20466e; }

.dirty-dot { display: inline-block; width: 7px; height: 7px; margin-left: 6px; border-radius: 50%; background: var(--amber); vertical-align: middle; }
.tm-tab-count.red { background: var(--red-soft); color: var(--red); }
.tm-tab-count.blue { background: var(--blue-soft); color: #2a5e9a; }
</style>
