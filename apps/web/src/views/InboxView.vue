<script setup lang="ts">
import ExampleSeal from '@/components/tour/ExampleSeal.vue'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { REFRESH, tourBus } from '@/tour/bus'
import { useRoute, useRouter } from 'vue-router'
import Paginator from 'primevue/paginator'
import { api, errorMessage } from '@/api/http'
import { useConfirm } from 'primevue/useconfirm'
import Dialog from 'primevue/dialog'
import type { CatalogItem, Paged, TaskSummary, UserView, UserViews } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { TASK_STATUS, fmtAge, fmtDateTime } from '@/composables/format'
import { DUE_FILTERS, useGridFilters } from '@/composables/gridFilters'
import StatusPill from '@/components/StatusPill.vue'
import BulkBar from '@/components/tasks/BulkBar.vue'
import BulkActionDialog from '@/components/tasks/BulkActionDialog.vue'
import BulkResultDialog from '@/components/tasks/BulkResultDialog.vue'
import { runBulk, type BulkAction, type BulkItemResult } from '@/composables/bulkTasks'

type Scope = 'mine' | 'groups' | 'started' | 'completed'
const route = useRoute()
const router = useRouter()
const notify = useNotify()
const confirm = useConfirm()
const scope = ref<Scope>((route.query.scope as Scope) || 'mine')
const flows = ref<CatalogItem[]>([])
const tasks = ref<TaskSummary[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const { filters, active, apply, clear, toggleSort, sortIcon } = useGridFilters(
  ['flow', 'q', 'number', 'stage', 'assignee', 'requester', 'age', 'completedFrom', 'completedTo', 'due', 'status', 'sort', 'dir'] as const,
  () => { page.value = 1; load() },
  () => ({ scope: scope.value }),
)

const TABS: { key: Scope; label: string }[] = [
  { key: 'mine', label: 'Minhas tarefas' },
  { key: 'groups', label: 'Tarefas do meu grupo' },
  { key: 'started', label: 'Solicitações abertas por mim' },
  { key: 'completed', label: 'Concluídas por mim' },
]
const columns = computed(() => [
  { key: 'number', label: 'Solicitação' }, { key: 'stage', label: 'Etapa' }, { key: 'assignee', label: 'Grupo / responsável' },
  { key: 'requester', label: 'Solicitante' },
  scope.value === 'completed' ? { key: 'completed', label: 'Concluída' } : { key: 'age', label: 'Idade' },
  { key: 'due', label: 'Prazo' }, { key: 'status', label: 'Status' },
])
const AGE = [{ value: '0-0', label: 'Menos de 1 dia' }, { value: '1-3', label: '1 a 3 dias' }, { value: '4-7', label: '4 a 7 dias' }, { value: '8-', label: 'Mais de 7 dias' }]
const statusOptions = computed(() => (scope.value === 'completed' ? ['completed'] : ['open', 'claimed', 'completing']).map((value) => ({ value, label: TASK_STATUS[value].label })))
const dueOptions = computed(() => scope.value === 'completed'
  ? [{ value: 'overdue', label: 'Fora do prazo' }, { value: 'ontime', label: 'No prazo' }, { value: 'none', label: 'Sem prazo' }]
  : DUE_FILTERS)

// M12: seleção para ações em lote (só nas abas em que há o que assumir, liberar, reatribuir ou concluir)
const selectedIds = ref<Set<string>>(new Set())
const bulkEnabled = computed(() => scope.value === 'mine' || scope.value === 'groups')
const selected = computed(() => tasks.value.filter((t) => selectedIds.value.has(t.id)))
const allSelected = computed(() => tasks.value.length > 0 && selected.value.length === tasks.value.length)
const colspan = computed(() => columns.value.length + (bulkEnabled.value ? 1 : 0))
const bulkAction = ref<'reassign' | 'complete' | null>(null)
const bulkBusy = ref(false)
const bulkResult = ref<{ action: BulkAction; results: BulkItemResult[]; decision?: 'approve' | 'reject' } | null>(null)
function toggleOne(id: string, on: boolean) {
  const next = new Set(selectedIds.value)
  if (on) next.add(id)
  else next.delete(id)
  selectedIds.value = next
}
function togglePage(on: boolean) {
  selectedIds.value = on ? new Set(tasks.value.map((t) => t.id)) : new Set()
}
async function runBulkAction(action: BulkAction) {
  if (action === 'reassign' || action === 'complete') {
    bulkAction.value = action
    return
  }
  const list = action === 'claim' ? selected.value.filter((t) => t.canClaim) : selected.value.filter((t) => t.canRelease)
  bulkBusy.value = true
  try {
    bulkResult.value = { action, results: await runBulk(action, list, {}, crypto.randomUUID()) }
    await load()
  } catch (e) {
    notify.error(e)
  } finally {
    bulkBusy.value = false
  }
}
async function bulkDone(action: BulkAction, results: BulkItemResult[], decision?: 'approve' | 'reject') {
  bulkAction.value = null
  bulkResult.value = { action, results, decision }
  await load()
}

let seq = 0
async function load() {
  const mine = ++seq
  loading.value = true
  try {
    const res = await api<Paged<TaskSummary>>('/tasks', { query: { ...filters, scope: scope.value, page: page.value, perPage: 25 } })
    if (mine !== seq) return // resposta de um filtro já substituído
    tasks.value = res.data
    selectedIds.value = new Set()
    total.value = res.meta.total
  } catch (e) {
    notify.error(e)
  } finally {
    if (mine === seq) loading.value = false
  }
}

function setScope(s: Scope) {
  if (s === scope.value) return
  scope.value = s
  // filtros que só existem em uma das abas
  if (s === 'completed') filters.age = ''
  else { filters.completedFrom = ''; filters.completedTo = '' }
  if (filters.sort === (s === 'completed' ? 'age' : 'completed')) { filters.sort = ''; filters.dir = '' }
  if (!statusOptions.value.some((o) => o.value === filters.status)) filters.status = ''
  if (!dueOptions.value.some((o) => o.value === filters.due)) filters.due = ''
  apply()
}

// M10: visões salvas (aba + filtros + ordem) como abas depois das quatro visões prontas
const views = ref<UserView[]>([])
const activeViewId = ref<string | null>(null)
const activeView = computed(() => views.value.find((v) => v.id === activeViewId.value) ?? null)
const FILTER_LABELS: Record<string, string> = { flow: 'Fluxo', q: 'Busca', number: 'Solicitação', stage: 'Etapa', assignee: 'Grupo / responsável', requester: 'Solicitante', age: 'Idade', completedFrom: 'Concluída a partir de', completedTo: 'Concluída até', due: 'Prazo', status: 'Status' }
const SORT_LABELS: Record<string, string> = { number: 'solicitação', stage: 'etapa', assignee: 'grupo / responsável', requester: 'solicitante', age: 'idade', completed: 'conclusão', due: 'prazo', status: 'status' }
const cleanQuery = (q: Record<string, string>) => Object.fromEntries(Object.entries(q).filter(([, v]) => v !== '' && v !== undefined).sort(([a], [b]) => a.localeCompare(b)))
const currentQuery = computed(() => cleanQuery({ scope: scope.value, ...filters }))
const viewDirty = computed(() => !!activeView.value && JSON.stringify(cleanQuery(activeView.value.query)) !== JSON.stringify(currentQuery.value))
const canSaveView = computed(() => !activeView.value && active.value)
const viewWarnings = computed(() => (activeView.value?.warnings ?? []).map((w) => ({
  code: w.code,
  text: `A visão "${activeView.value?.name}" filtrava ${w.code === 'group_missing' ? 'um grupo' : 'um fluxo'} ${w.code === 'group_missing' ? 'que não está mais disponível' : 'que foi excluído'}. Esse filtro foi ignorado; os outros continuam valendo.`,
})))

async function loadViews() {
  try { views.value = (await api<UserViews>('/me/views', { query: { screen: 'tasks' } })).data } catch { views.value = [] }
}
function goBuiltIn(s: Scope) {
  if (!activeViewId.value) return setScope(s)
  // saindo de uma visão salva para uma visão pronta: volta ao estado limpo da aba
  activeViewId.value = null
  ;(Object.keys(filters) as (keyof typeof filters)[]).forEach((k) => { filters[k] = '' })
  scope.value = s
  apply()
}
function openView(v: UserView) {
  activeViewId.value = v.id
  const q = v.query
  scope.value = (['mine', 'groups', 'started', 'completed'] as Scope[]).includes(q.scope as Scope) ? (q.scope as Scope) : 'mine'
  ;(Object.keys(filters) as (keyof typeof filters)[]).forEach((k) => { filters[k] = q[k] ?? '' })
  apply()
}
const filterValueLabel = (key: string, value: string) => {
  if (key === 'flow') return flows.value.find((f) => f.key === value)?.name ?? value
  if (key === 'due') return dueOptions.value.find((o) => o.value === value)?.label ?? value
  if (key === 'age') return AGE.find((o) => o.value === value)?.label ?? value
  if (key === 'status') return TASK_STATUS[value]?.label ?? value
  return value
}
const sortSummary = computed(() => {
  const { sort, dir } = filters
  if (!sort) return null
  const how = sort === 'due' || sort === 'completed' ? (dir === 'desc' ? 'mais recente primeiro' : 'mais antigo primeiro') : sort === 'age' ? (dir === 'desc' ? 'mais antiga primeiro' : 'mais recente primeiro') : (dir === 'desc' ? 'Z a A' : 'A a Z')
  return `${SORT_LABELS[sort] ?? sort}, ${how}`
})
const summaryLines = computed(() => [
  `Aba: ${TABS.find((t) => t.key === scope.value)?.label}`,
  ...Object.entries(filters).filter(([k, v]) => v !== '' && k !== 'sort' && k !== 'dir').map(([k, v]) => `${FILTER_LABELS[k] ?? k}: ${filterValueLabel(k, v)}`),
  ...(sortSummary.value ? [`Ordem: ${sortSummary.value}`] : []),
])

const dialog = ref<null | 'create' | 'edit'>(null)
const dialogName = ref('')
const dialogDefault = ref(false)
const dialogError = ref('')
const dialogBusy = ref(false)
function openCreate() { dialog.value = 'create'; dialogName.value = ''; dialogDefault.value = false; dialogError.value = '' }
function openEdit() { if (!activeView.value) return; dialog.value = 'edit'; dialogName.value = activeView.value.name; dialogDefault.value = activeView.value.isDefault; dialogError.value = '' }
async function submitDialog() {
  const name = dialogName.value.trim()
  if (!name) { dialogError.value = 'Informe um nome para a visão.'; return }
  dialogBusy.value = true
  dialogError.value = ''
  try {
    if (dialog.value === 'create') {
      const created = await api<UserView>('/me/views', { method: 'POST', body: { screen: 'tasks', name, query: currentQuery.value, isDefault: dialogDefault.value } })
      await loadViews()
      activeViewId.value = created.id
      notify.success(`Visão "${name}" salva.`)
    } else if (activeView.value) {
      const id = activeView.value.id
      await api(`/me/views/${id}`, { method: 'PATCH', body: { name, isDefault: dialogDefault.value } })
      await loadViews()
      notify.success('Visão atualizada.')
    }
    dialog.value = null
  } catch (e) {
    dialogError.value = errorMessage(e)
  } finally {
    dialogBusy.value = false
  }
}
async function saveViewChanges() {
  if (!activeView.value) return
  try {
    await api(`/me/views/${activeView.value.id}`, { method: 'PATCH', body: { query: currentQuery.value } })
    await loadViews()
    notify.success('Alterações salvas na visão.')
  } catch (e) { notify.error(e) }
}
async function dropBrokenFilter() {
  if (!activeView.value) return
  // o servidor já devolve a consulta sem o filtro ausente; gravar essa versão tira o aviso de vez
  try {
    await api(`/me/views/${activeView.value.id}`, { method: 'PATCH', body: { query: cleanQuery(activeView.value.query) } })
    await loadViews()
  } catch (e) { notify.error(e) }
}
async function toggleDefault() {
  if (!activeView.value) return
  try {
    await api('/me/views/default', { method: 'PUT', body: { screen: 'tasks', viewId: activeView.value.isDefault ? null : activeView.value.id } })
    await loadViews()
  } catch (e) { notify.error(e) }
}
function deleteView() {
  const v = activeView.value
  if (!v) return
  confirm.require({
    header: 'Excluir visão?',
    message: `A visão "${v.name}" será excluída. Suas tarefas não mudam.`,
    acceptLabel: 'Excluir',
    rejectLabel: 'Cancelar',
    acceptClass: 'p-button-danger',
    accept: async () => {
      try {
        await api(`/me/views/${v.id}`, { method: 'DELETE' })
        dialog.value = null
        activeViewId.value = null
        await loadViews()
        notify.success('Visão excluída.')
      } catch (e) { notify.error(e) }
    },
  })
}

// Tour guiado: a tarefa do exemplo aparece alguns segundos depois do envio; o tour pede a recarga enquanto procura
const reloadForTour = () => { void load() }
tourBus.addEventListener(REFRESH, reloadForTour)
onBeforeUnmount(() => tourBus.removeEventListener(REFRESH, reloadForTour))
onMounted(async () => {
  await loadViews()
  const hasUrlState = Object.keys(route.query).some((k) => k === 'scope' || k in filters)
  const preferred = views.value.find((v) => v.isDefault)
  if (preferred && !hasUrlState) openView(preferred)
  else load()
  try { flows.value = (await api<{ data: CatalogItem[] }>('/catalog/instance-flows')).data.filter((f) => f.publishedVersion) } catch { /* filtro opcional */ }
})
</script>

<template>
  <div class="tm-crumbs"><span>Início</span><span class="sep">›</span><strong style="color:#36495c">Tarefas</strong></div>
  <div class="tm-heading">
    <div><h1>Tarefas</h1><p class="tm-subtitle">Etapas que aguardam você ou seu grupo. Abra a tarefa para preencher o formulário da etapa.</p></div>
    <button class="tm-btn" @click="load"><i class="pi pi-refresh" /> Atualizar</button>
  </div>
  <div class="tm-tabbar" role="tablist">
    <button v-for="t in TABS" :key="t.key" role="tab" :aria-selected="!activeView && scope === t.key" class="tm-tab" :class="{ active: !activeView && scope === t.key }" @click="goBuiltIn(t.key)">{{ t.label }}</button>
    <template v-if="views.length">
      <span class="tab-sep" aria-hidden="true" />
      <button v-for="v in views" :key="v.id" role="tab" :aria-selected="activeViewId === v.id" class="tm-tab" :class="{ active: activeViewId === v.id }" @click="openView(v)">
        {{ v.name }} <i v-if="v.isDefault" class="pi pi-star-fill star" title="Abre por padrão" aria-label="Abre por padrão" />
      </button>
    </template>
  </div>
  <div v-for="w in viewWarnings" :key="w.code" class="tm-note warn view-warning" role="status">
    <i class="pi pi-exclamation-triangle" aria-hidden="true" />
    <span>{{ w.text }}</span>
    <button class="tm-btn small" type="button" @click="openEdit">Editar visão</button>
    <button class="tm-btn small" type="button" @click="dropBrokenFilter">Remover o filtro</button>
  </div>
  <div v-if="activeView" class="view-bar">
    <button class="tm-link-btn" type="button" :aria-pressed="activeView.isDefault" :title="activeView.isDefault ? 'Deixar de abrir por padrão' : 'Abrir esta visão por padrão'" @click="toggleDefault">
      <i :class="activeView.isDefault ? 'pi pi-star-fill star' : 'pi pi-star'" aria-hidden="true" /> Visão sua<template v-if="activeView.isDefault"> · abre por padrão</template><template v-else> · definir como padrão</template>
    </button>
    <span class="view-bar-actions">
      <button class="tm-btn ghost small" type="button" @click="openEdit"><i class="pi pi-pencil" /> Editar visão</button>
      <button v-if="viewDirty" class="tm-btn small primary" type="button" @click="saveViewChanges"><i class="pi pi-save" /> Salvar alterações</button>
    </span>
  </div>
  <div class="tm-toolbar" data-tour="tarefas-recursos">
    <div class="tm-toolbar-left">
      <select v-model="filters.flow" class="tm-select" aria-label="Fluxo">
        <option value="">Todos os fluxos</option>
        <option v-for="f in flows" :key="f.key" :value="f.key">{{ f.name }}</option>
      </select>
      <span class="tm-muted" style="font-size:12px">{{ total }} tarefa(s)</span>
    </div>
    <div class="tm-toolbar-left">
      <button v-if="active" class="tm-btn ghost small" @click="clear"><i class="pi pi-filter-slash" /> Limpar filtros</button>
      <button v-if="canSaveView" class="tm-btn small" type="button" @click="openCreate"><i class="pi pi-bookmark" /> Salvar como visão</button>
      <input v-model="filters.q" class="tm-input" placeholder="Número, etapa, solicitante ou área..." aria-label="Buscar" />
    </div>
  </div>
  <BulkBar v-if="bulkEnabled && selected.length" :selected="selected" :busy="bulkBusy" @run="runBulkAction" @clear="selectedIds = new Set()" />
  <div class="tm-table-wrap" :class="{ busy: loading }">
    <table class="tm-table">
      <thead>
        <tr>
          <th v-if="bulkEnabled" class="ck"><input type="checkbox" :checked="allSelected" :indeterminate="selected.length > 0 && !allSelected" :disabled="!tasks.length" aria-label="Selecionar todas as tarefas da página" @change="togglePage(($event.target as HTMLInputElement).checked)" /></th>
          <th v-for="c in columns" :key="c.key" class="tm-sortable" :class="{ sorted: filters.sort === c.key }" :aria-sort="filters.sort !== c.key ? 'none' : filters.dir === 'desc' ? 'descending' : 'ascending'" @click="toggleSort(c.key)">
            {{ c.label }} <i :class="sortIcon(c.key)" />
          </th>
        </tr>
        <tr class="tm-filter-row">
          <th v-if="bulkEnabled" class="ck" />
          <th><input v-model="filters.number" class="tm-col-filter" :class="{ on: filters.number }" placeholder="Nº ou fluxo" aria-label="Filtrar por número ou fluxo" /></th>
          <th><input v-model="filters.stage" class="tm-col-filter" :class="{ on: filters.stage }" placeholder="Etapa" aria-label="Filtrar por etapa" /></th>
          <th><input v-model="filters.assignee" class="tm-col-filter" :class="{ on: filters.assignee }" placeholder="Grupo ou pessoa" aria-label="Filtrar por grupo ou responsável" /></th>
          <th><input v-model="filters.requester" class="tm-col-filter" :class="{ on: filters.requester }" placeholder="Nome ou área" aria-label="Filtrar por solicitante ou área" /></th>
          <th>
            <div v-if="scope === 'completed'" class="tm-col-range">
              <input v-model="filters.completedFrom" type="date" class="tm-col-filter" :class="{ on: filters.completedFrom }" title="Concluída a partir de" aria-label="Concluída a partir de" />
              <input v-model="filters.completedTo" type="date" class="tm-col-filter" :class="{ on: filters.completedTo }" title="Concluída até" aria-label="Concluída até" />
            </div>
            <select v-else v-model="filters.age" class="tm-col-filter" :class="{ on: filters.age }" aria-label="Filtrar por idade">
              <option value="">Todas</option>
              <option v-for="o in AGE" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>
          </th>
          <th>
            <select v-model="filters.due" class="tm-col-filter" :class="{ on: filters.due }" aria-label="Filtrar por prazo">
              <option value="">Todos</option>
              <option v-for="o in dueOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>
          </th>
          <th>
            <select v-model="filters.status" class="tm-col-filter" :class="{ on: filters.status }" aria-label="Filtrar por status">
              <option value="">Todos</option>
              <option v-for="o in statusOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-if="loading && !tasks.length"><td :colspan="colspan" class="tm-empty">Carregando...</td></tr>
        <tr v-else-if="!tasks.length"><td :colspan="colspan"><div class="tm-empty"><div class="tm-empty-icon"><i class="pi pi-inbox" /></div><strong>Nada por aqui</strong>Não há tarefas neste filtro.</div></td></tr>
        <tr v-for="t in tasks" :key="t.id" class="clickable" :data-tour="t.tourExample && /avaliar/i.test(t.name) ? 'tarefa-abrir' : undefined" :data-tour-group="t.tourExample ? t.candidateGroupName ?? undefined : undefined" :class="{ sel: selectedIds.has(t.id) }" @click="router.push({ name: 'task', params: { id: t.id } })">
          <td v-if="bulkEnabled" class="ck" @click.stop><input type="checkbox" :checked="selectedIds.has(t.id)" :aria-label="`Selecionar ${t.instance?.number}`" @change="toggleOne(t.id, ($event.target as HTMLInputElement).checked)" /></td>
          <td><div class="tm-strong">{{ t.instance?.number }} <ExampleSeal v-if="t.tourExample" /></div><div class="tm-flow-sub">{{ t.instance?.flowName }}</div></td>
          <td class="tm-strong">{{ t.name }}<div v-if="t.simpleApproval" class="tm-flow-sub"><span class="tm-pill neutral" style="font-size:10px">Aprovação simples</span></div><div v-if="t.approval" class="tm-flow-sub"><span class="tm-pill brand" style="font-size:10px">{{ t.approval.label }}</span></div></td>
          <td>{{ t.candidateGroupName ?? 'Responsável direto' }}<div class="tm-flow-sub">{{ t.assignee?.name ?? 'Não assumida' }}</div></td>
          <td>{{ t.instance?.requesterName }}<div class="tm-flow-sub">{{ t.instance?.requesterArea }}</div></td>
          <td>{{ scope === 'completed' ? fmtDateTime(t.completedAt) : fmtAge(t.ageHours) }}</td>
          <td :class="{ 'tm-overdue': t.overdue }">{{ fmtDateTime(t.dueAt) }}</td>
          <td><StatusPill kind="task" :status="t.status" /></td>
        </tr>
      </tbody>
    </table>
  </div>
  <Dialog :visible="!!dialog" modal :header="dialog === 'edit' ? 'Editar visão' : 'Salvar como visão'" :style="{ width: 'min(480px, 96vw)' }" @update:visible="(v) => { if (!v) dialog = null }">
    <form @submit.prevent="submitDialog">
      <div class="tm-field">
        <label for="view-name">Nome da visão <span class="tm-req">*</span></label>
        <input id="view-name" v-model="dialogName" maxlength="60" autocomplete="off" autofocus />
      </div>
      <div v-if="dialog === 'create'" class="view-summary">
        <div class="view-summary-title">Guarda</div>
        <ul><li v-for="line in summaryLines" :key="line">{{ line }}</li></ul>
      </div>
      <label class="view-default"><input v-model="dialogDefault" type="checkbox" /> <span>Abrir esta visão por padrão em Tarefas</span></label>
      <div v-if="dialogError" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ dialogError }}</span></div>
      <div class="view-dialog-actions">
        <button v-if="dialog === 'edit'" class="tm-btn ghost danger" type="button" @click="deleteView"><i class="pi pi-trash" /> Excluir visão</button>
        <span style="flex:1" />
        <button class="tm-btn" type="button" @click="dialog = null">Cancelar</button>
        <button class="tm-btn primary" type="submit" :disabled="dialogBusy || !dialogName.trim()">{{ dialog === 'edit' ? 'Salvar' : 'Salvar visão' }}</button>
      </div>
    </form>
  </Dialog>
  <BulkActionDialog :action="bulkAction" :tasks="bulkAction === 'complete' ? selected : selected.filter((t) => t.canReassign)" @close="bulkAction = null" @done="bulkDone" />
  <BulkResultDialog v-if="bulkResult" :visible="true" :action="bulkResult.action" :results="bulkResult.results" :decision="bulkResult.decision" @update:visible="bulkResult = null" />
  <Paginator v-if="total > 25" :rows="25" :total-records="total" :first="(page - 1) * 25" @page="(e) => { page = e.page + 1; load() }" />
</template>

<style scoped>
.ck { width: 38px; padding-right: 0 !important; }
.ck input { width: 16px; height: 16px; accent-color: #e25f22; margin: 0; vertical-align: middle; }
tr.sel td { background: var(--brand-soft, #fff6f1) !important; }
.tab-sep { width: 1px; align-self: center; height: 22px; background: var(--line-strong, #cfd8df); flex: none; }
.star { color: #d49a14; font-size: 11px; }
.view-bar { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin: -6px 0 10px; }
.view-bar-actions { display: inline-flex; gap: 6px; }
.view-warning { display: flex; align-items: center; gap: 8px; margin: 0 0 10px; }
.view-warning > span { flex: 1; }
.view-summary { border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; margin: 10px 0; background: var(--surface-soft, #fafcfd); font-size: 13px; }
.view-summary-title { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted, #667); margin-bottom: 4px; }
.view-summary ul { margin: 0; padding-left: 18px; }
.view-default { display: flex; align-items: center; gap: 8px; font-size: 13px; margin: 10px 0; }
.view-dialog-actions { display: flex; align-items: center; gap: 8px; margin-top: 14px; }
</style>
