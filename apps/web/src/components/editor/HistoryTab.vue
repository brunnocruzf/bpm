<script setup lang="ts">
/**
 * Aba Histórico (telas 7, 8, 10 e 11): lista das alterações do rascunho, detalhe, desfazer e voltar a um ponto.
 * Em versão publicada é só leitura. Quem autoriza é o servidor; aqui só se reflete `editable`.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { api, ApiError, errorMessage } from '@/api/http'
import type { HistoryDetail, HistoryItem, HistoryPage, HistoryRef, HistoryResult, RestorePreview } from '@/api/types'
import { AREA_LABEL, composeSummary, dayLabel, splitAgentSummary, whenLabel } from '@/composables/historyText'
import { fmtDayNum, fmtTime } from '@/composables/format'
import UserAvatar from '@/components/UserAvatar.vue'
import { useUserPhotos } from '@/components/admin/users/photos'
import { useSession } from '@/stores/session'
import HistoryDetailPanel from './HistoryDetail.vue'
import HistoryDialogs from './HistoryDialogs.vue'

const props = defineProps<{
  /** `/definitions/{key}/versions/{n}` */
  base: string
  version: number
  /** versão em rascunho (publicada: só leitura) */
  canChange: boolean
  /** esta aba está com a edição */
  editable: boolean
  /** há formulário ainda não salvo nesta sessão */
  unsavedForms: boolean
  /** pedido para selecionar uma entrada (vindo do diálogo de conflito) */
  focus?: { id: string; n: number } | null
}>()
const emit = defineEmits<{
  /** desfazer ou voltar concluído: a versão nova e o estado dos botões */
  result: [res: HistoryResult]
  /** erro de uma mutação: o pai reconcilia a edição (423) e mostra a mensagem */
  failed: [e: unknown]
  conflict: [c: { message: string; blockedBy: HistoryRef | null }]
  /** o pai descarta o que não foi salvo no navegador */
  discardLocal: []
}>()

const AREAS = [['', 'Todas as áreas'], ['stage', 'Etapas'], ['form', 'Formulários'], ['diagram', 'Diagrama'], ['agent', 'Agente'], ['edit', 'Edição']] as const
const PERIODS = [['all', 'Desde a criação do rascunho'], ['today', 'Hoje'], ['7d', '7 dias']] as const

const session = useSession()
const photos = useUserPhotos((id) => `${props.base}/people/${id}/photo`)
const photoOf = (u: HistoryItem['user']) => (u.id === session.me?.id ? session.photoUrl ?? null : photos.get(u.id, u.photo?.version))

const filters = reactive({ area: '', userId: '', period: 'all', q: '' })
const items = ref<HistoryItem[]>([])
const nextCursor = ref<string | null>(null)
const total = ref(0)
const draftCreatedAt = ref<string | null>(null)
const loading = ref(true)
const loadingMore = ref(false)
const error = ref<string | null>(null)
const people = ref(new Map<string, string>())
const selectedId = ref<string | null>(null)
const detail = ref<HistoryDetail | null>(null)
const detailLoading = ref(false)
const detailError = ref<string | null>(null)
const busy = ref(false)

const narrowQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(max-width: 1099px)') : null
const narrow = ref(narrowQuery?.matches ?? false)
const onNarrow = (e: MediaQueryListEvent) => (narrow.value = e.matches)
narrowQuery?.addEventListener('change', onNarrow)

const filtered = computed(() => !!(filters.area || filters.userId || filters.period !== 'all' || filters.q))
const groups = computed(() => {
  const out: { label: string; items: HistoryItem[] }[] = []
  for (const it of items.value) {
    const label = dayLabel(it.at)
    const last = out[out.length - 1]
    if (last?.label === label) last.items.push(it)
    else out.push({ label, items: [it] })
  }
  return out
})

function fromDate(): string | undefined {
  if (filters.period === 'today') return new Date(new Date().setHours(0, 0, 0, 0)).toISOString()
  if (filters.period === '7d') return new Date(Date.now() - 7 * 86_400_000).toISOString()
  return undefined
}

let loadSeq = 0
async function load(more = false) {
  const seq = ++loadSeq
  if (more) loadingMore.value = true
  else { loading.value = true; error.value = null }
  try {
    const page = await api<HistoryPage>(`${props.base}/history`, {
      query: { area: filters.area, userId: filters.userId, from: fromDate(), q: filters.q.trim(), limit: 30, cursor: more ? nextCursor.value : undefined },
    })
    if (seq !== loadSeq) return
    items.value = more ? [...items.value, ...page.items] : page.items
    nextCursor.value = page.nextCursor
    total.value = page.changeCount ?? (page.nextCursor || more ? page.total : page.items.filter((i) => i.area !== 'edit').length)
    draftCreatedAt.value = page.draftCreatedAt
    for (const it of page.items) people.value.set(it.user.id, it.user.name)
  } catch (e) {
    if (seq !== loadSeq) return
    if (more) emit('failed', e)
    else error.value = errorMessage(e)
  } finally {
    if (seq === loadSeq) { loading.value = false; loadingMore.value = false }
  }
}

async function loadDetail(id: string) {
  detailLoading.value = true
  detailError.value = null
  try {
    const d = await api<HistoryDetail>(`${props.base}/history/${id}`)
    if (selectedId.value === id) detail.value = d
  } catch (e) {
    if (selectedId.value === id) detailError.value = errorMessage(e)
  } finally {
    if (selectedId.value === id) detailLoading.value = false
  }
}

function select(id: string) {
  selectedId.value = id
  detail.value = null
  void loadDetail(id)
}
const closeDetail = () => { selectedId.value = null; detail.value = null }

let searchTimer: number | undefined
watch(() => filters.q, () => { window.clearTimeout(searchTimer); searchTimer = window.setTimeout(() => load(), 300) })
watch(() => [filters.area, filters.userId, filters.period], () => load())
watch(() => props.base, () => { closeDetail(); void load() })
watch(() => props.focus?.n, () => {
  if (props.focus) select(props.focus.id)
})

// ---------- desfazer a partir da lista ----------
const confirmUndo = ref<{ id: string; summary: string } | null>(null)
const askUndo = (it: HistoryItem) => { confirmUndo.value = { id: it.id, summary: composeSummary(it) } }

async function afterChange(res: HistoryResult) {
  emit('result', res)
  await load()
  if (selectedId.value) void loadDetail(selectedId.value)
}

async function doUndo() {
  const target = confirmUndo.value
  if (!target) return
  busy.value = true
  try {
    const res = await api<HistoryResult>(`${props.base}/history/${target.id}/undo`, { method: 'POST' })
    confirmUndo.value = null
    await afterChange(res)
  } catch (e) {
    confirmUndo.value = null
    if (e instanceof ApiError && e.status === 409 && e.code === 'undo_conflict') emit('conflict', { message: errorMessage(e), blockedBy: e.problem.blockedBy ?? null })
    else emit('failed', e)
  } finally {
    busy.value = false
  }
}

// ---------- voltar a este ponto ----------
const restore = ref<{ id: string; at: string; summary: string; preview: RestorePreview | null; loading: boolean; error: string | null } | null>(null)
/** aviso verde depois de voltar (tela 11), com o Desfazer da entrada nova */
const restored = ref<{ at: string; count: number; eventId: string } | null>(null)
let restoredTimer: number | undefined

async function openRestore() {
  const ev = detail.value?.event
  if (!ev) return
  restore.value = { id: ev.id, at: ev.at, summary: composeSummary(ev), preview: null, loading: true, error: null }
  try {
    const preview = await api<RestorePreview>(`${props.base}/history/${ev.id}/restore-preview`)
    if (restore.value?.id === ev.id) restore.value = { ...restore.value, preview, loading: false }
  } catch (e) {
    if (restore.value?.id === ev.id) restore.value = { ...restore.value, loading: false, error: errorMessage(e) }
  }
}

async function doRestore() {
  const r = restore.value
  if (!r?.preview) return
  busy.value = true
  try {
    const res = await api<HistoryResult>(`${props.base}/history/${r.id}/restore`, { method: 'POST' })
    restore.value = null
    if (props.unsavedForms) emit('discardLocal')
    restored.value = { at: r.at, count: r.preview.total, eventId: res.event.id }
    window.clearTimeout(restoredTimer)
    restoredTimer = window.setTimeout(() => (restored.value = null), 15_000)
    await afterChange(res)
  } catch (e) {
    restore.value = null
    emit('failed', e)
  } finally {
    busy.value = false
  }
}


const rowLabel = (it: HistoryItem) => `Desfazer a alteração de ${fmtTime(it.at)} por ${it.user.name}`
const showUndoButton = (it: HistoryItem) => props.canChange && it.area !== 'edit' && !it.restoredTo

onMounted(() => load())
onBeforeUnmount(() => {
  window.clearTimeout(searchTimer)
  window.clearTimeout(restoredTimer)
  narrowQuery?.removeEventListener('change', onNarrow)
})
defineExpose({ reload: () => load(), select })
</script>

<template>
  <div class="h-wrap">
    <div class="tm-toolbar h-bar">
      <div class="tm-toolbar-left">
        <select v-model="filters.area" class="tm-select" aria-label="Filtrar por área"><option v-for="[v, l] in AREAS" :key="v" :value="v">{{ l }}</option></select>
        <select v-model="filters.userId" class="tm-select" aria-label="Filtrar por pessoa"><option value="">Todas as pessoas</option><option v-for="[id, name] in [...people]" :key="id" :value="id">{{ name }}</option></select>
        <select v-model="filters.period" class="tm-select" aria-label="Filtrar por período"><option v-for="[v, l] in PERIODS" :key="v" :value="v">{{ l }}</option></select>
        <input v-model="filters.q" class="tm-input" type="search" placeholder="Buscar no histórico" aria-label="Buscar no histórico" />
      </div>
      <span class="tm-muted h-count" role="status">{{ total ? `${total} ${total === 1 ? 'alteração' : 'alterações'}` : 'Nenhuma alteração ainda' }}<template v-if="draftCreatedAt"> · rascunho v{{ version }} criado em {{ fmtDayNum(draftCreatedAt) }}</template></span>
    </div>

    <div class="h-grid">
      <section class="tm-panel h-list" aria-label="Alterações do rascunho">
        <div v-if="loading" class="h-skel" role="status"><span class="tm-sr-only">Carregando o histórico</span><i v-for="n in 6" :key="n" /></div>
        <div v-else-if="error" class="tm-note err" role="alert" style="margin:14px"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ error }}</span><span class="tm-actions"><button class="tm-btn small" @click="load()">Tentar de novo</button></span></div>
        <div v-else-if="!items.length" class="tm-empty"><div class="tm-empty-icon"><i class="pi pi-history" aria-hidden="true" /></div><strong>{{ filtered ? 'Nenhuma alteração com esses filtros' : 'Nenhuma alteração ainda neste rascunho' }}</strong>{{ filtered ? 'Mude os filtros para ver mais.' : 'Quando alguém mudar etapas, formulários ou o diagrama, aparece aqui.' }}</div>
        <template v-else>
          <div v-for="(g, gi) in groups" :key="g.label" class="h-day">
            <h3 class="h-day-head">{{ g.label }}<small v-if="gi === 0 && !filtered"> A entrada mais recente é o estado atual do rascunho</small></h3>
            <ul>
              <li v-for="it in g.items" :key="it.id" class="h-row" :class="{ selected: it.id === selectedId, undone: it.undone }">
                <button class="h-main" :aria-current="it.id === selectedId ? 'true' : undefined" @click="select(it.id)">
                  <UserAvatar :name="it.user.name" :size="30" :src="photoOf(it.user)" />
                  <span class="h-body">
                    <span class="h-who"><b>{{ it.user.name }}</b> <time :datetime="it.at">{{ fmtTime(it.at) }}</time></span>
                    <span class="h-sum"><template v-if="it.origin === 'agent' && splitAgentSummary(composeSummary(it))"><b>{{ splitAgentSummary(composeSummary(it))!.lead }}</b> {{ splitAgentSummary(composeSummary(it))!.rest }}</template><template v-else>{{ composeSummary(it) }}</template><span v-if="it.undone" class="tm-sr-only"> (desfeita)</span></span>
                    <span v-if="it.restoredTo && it.cannotUndoReason" class="h-reason">{{ it.cannotUndoReason }}</span>
                    <span class="h-pills">
                      <span class="tm-pill" :class="(AREA_LABEL[it.area] ?? AREA_LABEL.edit).tone"><i v-if="it.area === 'agent'" class="pi pi-sparkles" aria-hidden="true" /> {{ (AREA_LABEL[it.area] ?? AREA_LABEL.edit).label }}</span>
                      <span v-if="it.origin === 'agent'" class="tm-pill neutral">via agente</span>
                      <span v-if="it.undone && it.undoneBy" class="tm-pill neutral">Desfeita por {{ it.undoneBy.user.name }} às {{ fmtTime(it.undoneBy.at) }}</span>
                      <span v-if="it.reverts" class="tm-pill neutral">Desfez uma alteração</span>
                      <span v-if="it.restoredTo" class="tm-pill neutral">Voltou ao ponto</span>
                    </span>
                  </span>
                </button>
                <button v-if="showUndoButton(it)" class="tm-btn small h-undo" :disabled="!editable || !it.canUndo || it.undone" :aria-label="rowLabel(it)" @click="askUndo(it)"><i class="pi pi-undo" aria-hidden="true" /> Desfazer</button>
                <button v-if="narrow" class="tm-link-btn h-details" :aria-label="`Ver detalhes da alteração de ${fmtTime(it.at)} por ${it.user.name}`" @click="select(it.id)">Ver detalhes</button>
              </li>
            </ul>
          </div>
          <div class="h-foot">
            <button v-if="nextCursor" class="tm-btn small" :disabled="loadingMore" @click="load(true)">{{ loadingMore ? 'Carregando...' : 'Carregar mais' }}</button>
            <span v-else class="tm-muted">O histórico começa a partir daqui</span>
          </div>
        </template>
      </section>

      <aside v-if="!narrow" class="tm-panel h-detail" aria-label="Detalhe da alteração">
        <HistoryDetailPanel :detail="detail" :loading="detailLoading" :error="detailError" :can-change="canChange" :editable="editable" :busy="busy" @undo="detail && (confirmUndo = { id: detail.event.id, summary: composeSummary(detail.event) })" @restore="openRestore" @retry="selectedId && loadDetail(selectedId)" />
      </aside>
    </div>

    <Dialog v-if="narrow" :visible="!!selectedId" modal header="Detalhe da alteração" :style="{ width: 'min(560px, 96vw)' }" @update:visible="(v: boolean) => { if (!v) closeDetail() }">
      <HistoryDetailPanel :detail="detail" :loading="detailLoading" :error="detailError" :can-change="canChange" :editable="editable" :busy="busy" @undo="detail && (confirmUndo = { id: detail.event.id, summary: composeSummary(detail.event) })" @restore="openRestore" @retry="selectedId && loadDetail(selectedId)" />
    </Dialog>

    <HistoryDialogs
      :confirm-undo="confirmUndo"
      :conflict="null"
      :restore="restore"
      :unsaved-forms="unsavedForms"
      :busy="busy"
      @close-undo="confirmUndo = null"
      @do-undo="doUndo"
      @close-restore="restore = null"
      @do-restore="doRestore"
    />

    <div v-if="restored" class="restored" role="status">
      <strong><i class="pi pi-check-circle" aria-hidden="true" /> Rascunho voltou ao estado de {{ whenLabel(restored.at).split(', ')[1] }}</strong>
      <p>{{ restored.count }} {{ restored.count === 1 ? 'alteração desfeita' : 'alterações desfeitas' }}. Se não era isso, volte a outro ponto do histórico.</p>
      <div class="tm-actions"><button class="tm-btn small ghost" @click="restored = null">Fechar</button></div>
    </div>
  </div>
</template>

<style scoped>
.h-bar { border-radius: 11px; margin-bottom: 14px; }
.h-count { font-size: 12px; }
.h-grid { display: grid; grid-template-columns: minmax(0, 1fr) 460px; gap: 14px; align-items: start; }
@media (max-width: 1099px) { .h-grid { grid-template-columns: 1fr; } }
.h-list { overflow: hidden; }
.h-day-head { margin: 0; padding: 10px 14px; background: #fafcfd; border-bottom: 1px solid #edf1f4; color: #526677; font-size: 11px; font-weight: 750; }
.h-day-head small { margin-left: 8px; font-weight: 500; color: #82909c; }
.h-day ul { list-style: none; margin: 0; padding: 0; }
.h-row { display: flex; align-items: flex-start; gap: 8px; padding-right: 12px; border-bottom: 1px solid #edf1f4; border-left: 3px solid transparent; flex-wrap: wrap; }
.h-row.selected { background: var(--brand-softer); border-left-color: var(--brand); }
.h-main { flex: 1 1 280px; min-width: 0; display: flex; gap: 10px; align-items: flex-start; padding: 12px 6px 12px 12px; border: 0; background: none; text-align: left; font: inherit; color: inherit; cursor: pointer; }
.h-body { min-width: 0; display: flex; flex-direction: column; gap: 4px; font-size: 12px; }
.h-who time { color: #82909c; margin-left: 4px; }
.h-sum { color: #344455; line-height: 1.45; overflow-wrap: anywhere; }
.h-row.undone .h-sum { text-decoration: line-through; color: #82909c; }
.h-reason { color: var(--muted); font-size: 11px; }
.h-pills { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 2px; }
.h-undo { margin-top: 12px; }
.h-details { margin: 6px 0 12px 54px; font-size: 11px; flex-basis: 100%; text-align: left; }
.h-foot { padding: 12px 14px; text-align: center; font-size: 12px; }
.h-skel { padding: 14px; }
.h-skel i { display: block; height: 44px; margin-bottom: 10px; border-radius: 8px; background: #eef2f5; }
@media (prefers-reduced-motion: no-preference) { .h-skel i { animation: h-pulse 1.2s ease-in-out infinite; } }
@keyframes h-pulse { 50% { opacity: 0.45; } }
.h-detail { position: sticky; top: 12px; }
.restored { position: fixed; right: 28px; bottom: 28px; z-index: 1100; width: min(360px, calc(100vw - 32px)); padding: 14px 16px; border: 1px solid var(--line); border-left: 4px solid var(--green); border-radius: 10px; background: #fff; box-shadow: 0 12px 34px rgba(25, 46, 68, 0.18); font-size: 12px; line-height: 1.5; color: #344455; }
.restored strong { display: block; color: var(--green); font-size: 13px; }
.restored strong i { margin-right: 6px; }
.restored p { margin: 6px 0 12px; }
@media (prefers-reduced-motion: no-preference) { .restored { animation: h-in 0.18s ease-out; } }
@keyframes h-in { from { opacity: 0; transform: translateY(8px); } }
</style>
