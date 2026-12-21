<script setup lang="ts">
/**
 * Aba "Histórico" da Documentação de processo (N37).
 * Espelha o layout de HistoryTab.vue (filtros, lista por dia, detalhe lateral / diálogo < 1100 px,
 * Desfazer e Voltar a este ponto com prévia). Oculta para leitor comum (controlado pelo pai).
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import UserAvatar from '@/components/UserAvatar.vue'
import { composeSummary, dayLabel } from '@/composables/historyText'
import { fmtDayNum, fmtTime } from '@/composables/format'
import { errorMessage } from '@/api/http'
import { flowDocApi } from '@/api/flowDoc'
import DocHistoryDetailBody from './DocHistoryDetailBody.vue'
import { areaPill } from './docHistory'
import type { DocHistoryArea, DocHistoryDetail, DocHistoryItem, DocRestorePreview } from './types'

const props = defineProps<{
  flowKey: string
  editable: boolean
}>()

const emit = defineEmits<{
  goRevisions: []
  restored: []
  failed: [e: unknown]
}>()

const AREAS: readonly [DocHistoryArea | '', string][] = [
  ['', 'Todas as áreas'],
  ['diagram', 'Diagrama'],
  ['doc', 'Documentação do fluxo'],
  ['elems', 'Elementos'],
  ['edit', 'Edição'],
]
const PERIODS = [
  ['all', 'Desde a criação do rascunho'],
  ['today', 'Hoje'],
  ['7d', 'Últimos 7 dias'],
] as const

const filters = reactive<{ area: DocHistoryArea | ''; userId: string; period: 'all' | 'today' | '7d'; q: string }>({
  area: '', userId: '', period: 'all', q: '',
})
const items = ref<DocHistoryItem[]>([])
const nextCursor = ref<string | null>(null)
const total = ref(0)
const draftCreatedAt = ref<string | null>(null)
const people = ref(new Map<string, string>())
const loading = ref(true)
const loadingMore = ref(false)
const error = ref<string | null>(null)

const selectedId = ref<string | null>(null)
const detail = ref<DocHistoryDetail | null>(null)
const detailLoading = ref(false)
const detailError = ref<string | null>(null)
const busy = ref(false)

const confirmUndo = ref<DocHistoryItem | null>(null)
const restoreDialog = ref<{
  item: DocHistoryItem
  loading: boolean
  error: string | null
  preview: DocRestorePreview | null
} | null>(null)
const statusBanner = ref<string | null>(null)

const narrowQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(max-width: 1099px)') : null
const narrow = ref(narrowQuery?.matches ?? false)
const onNarrow = (e: MediaQueryListEvent) => { narrow.value = e.matches }
narrowQuery?.addEventListener('change', onNarrow)

const filtered = computed(() => !!(filters.area || filters.userId || filters.period !== 'all' || filters.q.trim()))

const groups = computed(() => {
  const out: { label: string; items: DocHistoryItem[] }[] = []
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
    const page = await flowDocApi.history(props.flowKey, {
      area: filters.area,
      userId: filters.userId || undefined,
      from: fromDate(),
      q: filters.q.trim() || undefined,
      limit: 30,
      cursor: more ? nextCursor.value : undefined,
    })
    if (seq !== loadSeq) return
    items.value = more ? [...items.value, ...page.items] : page.items
    nextCursor.value = page.nextCursor
    // só alterações: assumir e liberar a edição são registros, não mudanças (mesma regra do editor executável)
    total.value = page.changeCount ?? (page.nextCursor || more ? page.total : page.items.filter((i) => i.area !== 'edit').length)
    draftCreatedAt.value = page.draftCreatedAt
    for (const it of page.items) people.value.set(it.user.id, it.user.name)
    if (!narrow.value && !selectedId.value && items.value.length) {
      select(items.value[0].id)
    }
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
    const d = await flowDocApi.historyDetail(props.flowKey, id)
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

function clearFilters() {
  filters.area = ''
  filters.userId = ''
  filters.period = 'all'
  filters.q = ''
}

async function doUndo() {
  const target = confirmUndo.value
  if (!target) return
  busy.value = true
  try {
    await flowDocApi.historyUndo(props.flowKey, target.id)
    confirmUndo.value = null
    statusBanner.value = 'Alteração desfeita no rascunho.'
    emit('restored')
    await load()
    if (selectedId.value) void loadDetail(selectedId.value)
  } catch (e) {
    confirmUndo.value = null
    emit('failed', e)
  } finally {
    busy.value = false
  }
}

async function openRestore(item: DocHistoryItem) {
  restoreDialog.value = { item, loading: true, error: null, preview: null }
  try {
    const preview = await flowDocApi.historyRestorePreview(props.flowKey, item.id)
    if (restoreDialog.value?.item.id === item.id) {
      restoreDialog.value = { item, loading: false, error: null, preview }
    }
  } catch (e) {
    if (restoreDialog.value?.item.id === item.id) {
      restoreDialog.value = { item, loading: false, error: errorMessage(e), preview: null }
    }
  }
}

async function doRestore() {
  const dlg = restoreDialog.value
  if (!dlg) return
  busy.value = true
  try {
    await flowDocApi.historyRestore(props.flowKey, dlg.item.id)
    restoreDialog.value = null
    statusBanner.value = `Rascunho restaurado para o ponto de ${fmtTime(dlg.item.at)}.`
    emit('restored')
    await load()
  } catch (e) {
    restoreDialog.value = null
    emit('failed', e)
  } finally {
    busy.value = false
  }
}

let searchTimer: number | undefined
watch(() => filters.q, () => {
  window.clearTimeout(searchTimer)
  searchTimer = window.setTimeout(() => void load(), 250)
})
watch(() => [filters.area, filters.userId, filters.period], () => void load())
watch(() => props.flowKey, () => { selectedId.value = null; detail.value = null; void load() })

onMounted(() => void load())
onBeforeUnmount(() => {
  window.clearTimeout(searchTimer)
  narrowQuery?.removeEventListener('change', onNarrow)
})

defineExpose({ reload: () => load() })
</script>

<template>
  <div class="h-wrap">
    <div class="tm-note info" style="margin:0 0 14px">
      <i class="pi pi-info-circle" aria-hidden="true" />
      <span>
        O histórico registra <b>cada alteração salva no rascunho</b>.
        Para versões fechadas e aprovadas, veja a aba
        <button type="button" class="tm-link-btn" @click="emit('goRevisions')">Revisões</button>.
      </span>
    </div>

    <div v-if="statusBanner" class="tm-note info" role="status" style="margin:0 0 12px">
      <i class="pi pi-check-circle" aria-hidden="true" />
      <span>{{ statusBanner }}</span>
      <button type="button" class="tm-btn small ghost" style="margin-left:auto" @click="statusBanner = null">Fechar</button>
    </div>

    <div class="tm-toolbar h-bar">
      <div class="tm-toolbar-left">
        <select v-model="filters.area" class="tm-select" aria-label="Filtrar por área">
          <option v-for="[v, l] in AREAS" :key="v" :value="v">{{ l }}</option>
        </select>
        <select v-model="filters.userId" class="tm-select" aria-label="Filtrar por pessoa">
          <option value="">Todas as pessoas</option>
          <option v-for="[id, name] in [...people]" :key="id" :value="id">{{ name }}</option>
        </select>
        <select v-model="filters.period" class="tm-select" aria-label="Filtrar por período">
          <option v-for="[v, l] in PERIODS" :key="v" :value="v">{{ l }}</option>
        </select>
        <input v-model="filters.q" class="tm-input" type="search" placeholder="Buscar no histórico" aria-label="Buscar no histórico" />
      </div>
      <span class="tm-muted h-count" role="status">
        {{ total ? `${total} ${total === 1 ? 'alteração' : 'alterações'}` : 'Nenhuma alteração ainda' }}
        <template v-if="draftCreatedAt"> · rascunho criado em {{ fmtDayNum(draftCreatedAt) }}</template>
      </span>
    </div>

    <div class="h-grid">
      <section class="tm-panel h-list" aria-label="Alterações do rascunho">
        <div v-if="loading" class="h-skel" role="status"><span class="tm-sr-only">Carregando o histórico</span><i v-for="n in 5" :key="n" /></div>
        <div v-else-if="error" class="tm-note err" role="alert" style="margin:14px">
          <i class="pi pi-exclamation-triangle" aria-hidden="true" />
          <span>{{ error }}</span>
          <span class="tm-actions"><button type="button" class="tm-btn small" @click="load()">Tentar de novo</button></span>
        </div>
        <div v-else-if="!items.length" class="tm-empty">
          <div class="tm-empty-icon"><i class="pi pi-history" aria-hidden="true" /></div>
          <strong>{{ filtered ? 'Nenhuma alteração com esses filtros' : 'Nenhuma alteração registrada ainda neste rascunho' }}</strong>
          <span>{{ filtered ? 'Mude os filtros para ver mais.' : 'Quando alguém mudar o diagrama, a Documentação do fluxo ou um elemento, aparece aqui.' }}</span>
          <div v-if="filtered" class="tm-actions" style="margin-top:10px">
            <button type="button" class="tm-btn small" @click="clearFilters">
              <i class="pi pi-filter-slash" aria-hidden="true" /> Limpar filtros
            </button>
          </div>
        </div>

        <template v-else>
          <div v-for="(g, gi) in groups" :key="g.label" class="h-day">
            <h3 class="h-day-head">
              {{ g.label }}
              <small v-if="gi === 0 && !filtered">A entrada mais recente é o estado atual do rascunho</small>
            </h3>
            <ul>
              <li v-for="it in g.items" :key="it.id" class="h-row" :class="{ selected: it.id === selectedId, undone: it.undone }">
                <button type="button" class="h-main" :aria-current="it.id === selectedId ? 'true' : undefined" @click="select(it.id)">
                  <UserAvatar :name="it.user.name" :size="30" />
                  <span class="h-body">
                    <span class="h-who"><b>{{ it.user.name }}</b> <time :datetime="it.at">{{ fmtTime(it.at) }}</time></span>
                    <span class="h-sum">{{ composeSummary(it) }}<span v-if="it.undone" class="tm-sr-only"> (desfeita)</span></span>
                    <span class="h-pills">
                      <span class="tm-pill" :class="areaPill(it.area).tone">{{ areaPill(it.area).label }}</span>
                      <span v-if="it.undone && it.undoneBy" class="tm-pill neutral">Desfeita por {{ it.undoneBy.user.name }} às {{ fmtTime(it.undoneBy.at) }}</span>
                      <span v-if="it.reverts" class="tm-pill neutral">Desfez uma alteração</span>
                      <span v-if="it.restoredTo" class="tm-pill neutral">Voltou ao ponto</span>
                    </span>
                  </span>
                </button>
                <button
                  v-if="editable && it.canUndo && !it.undone"
                  type="button"
                  class="tm-btn small h-undo"
                  :disabled="busy"
                  :aria-label="`Desfazer a alteração de ${fmtTime(it.at)} por ${it.user.name}`"
                  @click="confirmUndo = it"
                >
                  <i class="pi pi-undo" aria-hidden="true" /> Desfazer
                </button>
                <button
                  v-if="narrow"
                  type="button"
                  class="tm-link-btn h-details"
                  @click="select(it.id)"
                >
                  Ver detalhes
                </button>
              </li>
            </ul>
          </div>
          <div class="h-foot">
            <button v-if="nextCursor" type="button" class="tm-btn small" :disabled="loadingMore" @click="load(true)">
              {{ loadingMore ? 'Carregando…' : 'Carregar mais' }}
            </button>
            <span v-else class="tm-muted">O histórico começa a partir daqui</span>
          </div>
        </template>
      </section>

      <aside v-if="!narrow" class="tm-panel h-detail" aria-label="Detalhe da alteração">
        <div class="tm-panel-head">
          <div>
            <div class="tm-panel-title">Detalhe da alteração</div>
            <div class="tm-panel-caption">Antes e depois do que foi salvo no rascunho.</div>
          </div>
        </div>
        <div class="tm-panel-body">
          <div v-if="detailLoading" class="tm-muted">Carregando detalhes…</div>
          <div v-else-if="detailError" class="tm-note err" role="alert">{{ detailError }}</div>
          <div v-else-if="!detail" class="tm-empty" style="padding:24px 12px">
            <div class="tm-empty-icon"><i class="pi pi-list" aria-hidden="true" /></div>
            <strong>Escolha uma alteração</strong>
            <span>Veja aqui o antes e o depois do que mudou.</span>
          </div>
          <DocHistoryDetailBody
            v-else
            :detail="detail"
            :editable="editable"
            :busy="busy"
            @undo="confirmUndo = detail.event"
            @restore="openRestore(detail.event)"
          />
        </div>
      </aside>
    </div>

    <!-- Detalhe em diálogo abaixo de 1100 px -->
    <Dialog
      v-if="narrow"
      :visible="!!selectedId"
      modal
      header="Detalhe da alteração"
      :style="{ width: 'min(560px, 96vw)' }"
      @update:visible="(v: boolean) => { if (!v) { selectedId = null; detail = null } }"
    >
      <div v-if="detailLoading" class="tm-muted">Carregando detalhes…</div>
      <div v-else-if="detailError" class="tm-note err" role="alert">{{ detailError }}</div>
      <DocHistoryDetailBody
        v-else-if="detail"
        :detail="detail"
        :editable="editable"
        :busy="busy"
        @undo="confirmUndo = detail.event"
        @restore="openRestore(detail.event)"
      />
    </Dialog>

    <!-- Confirmar Desfazer -->
    <Dialog
      :visible="!!confirmUndo"
      modal
      header="Desfazer esta alteração?"
      :style="{ width: 'min(460px, 96vw)' }"
      @update:visible="(v: boolean) => { if (!v) confirmUndo = null }"
    >
      <p v-if="confirmUndo" style="margin:0;font-size:13px;line-height:1.5">
        O rascunho vai reverter: <b>{{ composeSummary(confirmUndo) }}</b> A reversão também fica registrada no histórico.
      </p>
      <template #footer>
        <button type="button" class="tm-btn" @click="confirmUndo = null">Cancelar</button>
        <button type="button" class="tm-btn primary" :disabled="busy" @click="doUndo">
          <i class="pi pi-undo" aria-hidden="true" /> Desfazer
        </button>
      </template>
    </Dialog>

    <!-- Confirmar Voltar a este ponto -->
    <Dialog
      :visible="!!restoreDialog"
      modal
      header="Voltar o rascunho a este ponto?"
      :style="{ width: 'min(520px, 96vw)' }"
      @update:visible="(v: boolean) => { if (!v) restoreDialog = null }"
    >
      <div v-if="restoreDialog?.loading" class="tm-muted">Calculando o que será revertido…</div>
      <div v-else-if="restoreDialog?.error" class="tm-note err" role="alert">{{ restoreDialog.error }}</div>
      <div v-else-if="restoreDialog?.preview" class="rs-body">
        <p v-if="!restoreDialog.preview.total" class="rs-none">Nenhuma alteração posterior: o rascunho já está neste ponto.</p>
        <template v-else>
          <p class="rs-lead">
            Voltar a este ponto vai desfazer <b>{{ restoreDialog.preview.total }}</b> {{ restoreDialog.preview.total === 1 ? 'alteração posterior' : 'alterações posteriores' }}. Nada é apagado: a volta fica registrada no histórico.
          </p>
          <div v-if="restoreDialog.preview.othersCount" class="tm-note warn" style="margin:0" role="alert">
            <i class="pi pi-exclamation-triangle" aria-hidden="true" />
            <span>
              {{ restoreDialog.preview.othersCount === 1 ? '1 delas é de outra pessoa' : `${restoreDialog.preview.othersCount} delas são de outras pessoas` }}:
              {{ restoreDialog.preview.others.map((o) => `${o.name} (${o.count})`).join(', ') }}.
            </span>
          </div>
          <ul class="rs-list">
            <li v-for="ev in restoreDialog.preview.events" :key="ev.id">
              <time :datetime="ev.at">{{ fmtTime(ev.at) }}</time> · {{ ev.user.name }} · {{ composeSummary({ summary: ev.summary }) }}
            </li>
          </ul>
        </template>
      </div>
      <template #footer>
        <button type="button" class="tm-btn" @click="restoreDialog = null">Cancelar</button>
        <!-- sem alteração posterior o rascunho já está neste ponto: voltar não faria nada -->
        <button type="button" class="tm-btn primary" :disabled="busy || !restoreDialog?.preview?.total" @click="doRestore">
          <i class="pi pi-replay" aria-hidden="true" /> Voltar a este ponto
        </button>
      </template>
    </Dialog>
  </div>
</template>

<style scoped>
.h-bar { border-radius: 11px; margin-bottom: 14px; }
.h-count { font-size: 12px; }
.h-grid { display: grid; grid-template-columns: minmax(0, 1fr) 440px; gap: 14px; align-items: start; }
@media (max-width: 1099px) { .h-grid { grid-template-columns: 1fr; } }
.h-list { overflow: hidden; }
.h-day-head { margin: 0; padding: 10px 14px; background: #fafcfd; border-bottom: 1px solid #edf1f4; color: #526677; font-size: 11px; font-weight: 750; }
.h-day-head small { margin-left: 8px; font-weight: 500; color: #82909c; }
.h-day ul { list-style: none; margin: 0; padding: 0; }
.h-row { display: flex; align-items: flex-start; gap: 8px; padding-right: 12px; border-bottom: 1px solid #edf1f4; border-left: 3px solid transparent; flex-wrap: wrap; }
.h-row.selected { background: var(--brand-softer); border-left-color: var(--brand); }
.h-main { flex: 1 1 260px; min-width: 0; display: flex; gap: 10px; align-items: flex-start; padding: 12px 6px 12px 12px; border: 0; background: none; text-align: left; font: inherit; color: inherit; cursor: pointer; }
.h-body { min-width: 0; display: flex; flex-direction: column; gap: 4px; font-size: 12px; }
.h-who time { color: #82909c; margin-left: 4px; }
.h-sum { color: #344455; line-height: 1.45; overflow-wrap: anywhere; }
.h-row.undone .h-sum { text-decoration: line-through; color: #82909c; }
.h-pills { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 2px; }
.h-undo { margin-top: 12px; }
.h-details { margin: 4px 0 12px 52px; font-size: 11px; flex-basis: 100%; text-align: left; }
.h-foot { padding: 12px 14px; text-align: center; font-size: 12px; }
.h-skel { padding: 14px; }
.h-skel i { display: block; height: 44px; margin-bottom: 10px; border-radius: 8px; background: #eef2f5; }
.h-detail { position: sticky; top: 12px; }

.rs-body { display: grid; gap: 10px; font-size: 13px; line-height: 1.5; }
.rs-body p { margin: 0; }
.rs-none { color: #5d6d7e; }
.rs-list { margin: 0; padding-left: 18px; display: grid; gap: 4px; color: #344659; max-height: 220px; overflow: auto; }
.rs-list time { font-variant-numeric: tabular-nums; }
</style>
