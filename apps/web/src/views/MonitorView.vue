<script setup lang="ts">
import ExampleSeal from '@/components/tour/ExampleSeal.vue'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Paginator from 'primevue/paginator'
import { api } from '@/api/http'
import type { CatalogItem, InstanceSummary, Paged } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'
import { DUE_FILTERS, useGridFilters } from '@/composables/gridFilters'
import StatusPill from '@/components/StatusPill.vue'

interface Metrics { running: number; awaitingMe: number; completedThisMonth: number; onTimePercent: number | null; overdueTasks: number }
interface Performance {
  summary: { medianTotalDays: number | null; onTimePercent: number | null; opened: number; completed: number; cancelled: number; reworkPercent: number | null; sample: number; minSample: number }
  stages: { key: string; name: string; waitingDays: number | null; executionDays: number | null; onTimePercent: number | null; occurrences: number; lowSample: boolean }[]
  weekly: { week: string; opened: number; completed: number }[]
  load: { stage: string; assignee: string | null; open: number; overdue: number }[]
  stalled: { instanceId: string; number: string; stage: string; assignee: string | null; idleDays: number; overdue: boolean }[]
  versions: number[]
}

const AGE = [{ value: '0-7', label: 'Até 7 dias' }, { value: '8-30', label: '8 a 30 dias' }, { value: '31-90', label: '31 a 90 dias' }, { value: '91-', label: 'Mais de 90 dias' }]
const STATUS = [{ value: 'starting,running', label: 'Em andamento' }, { value: 'completed', label: 'Concluída' }, { value: 'cancelled', label: 'Cancelada' }, { value: 'error', label: 'Erro de integração' }]

const router = useRouter()
const notify = useNotify()
const flows = ref<CatalogItem[]>([])
const items = ref<InstanceSummary[]>([])
const total = ref(0)
const page = ref(1)
const metrics = ref<Metrics | null>(null)
const loading = ref(false)
const monitorTab = ref<'requests' | 'performance'>('requests')
const performanceFilter = reactive({ flow: '', version: '', period: '30', area: '' })
const perf = ref<Performance | null>(null)
const perfLoading = ref(false)
// Até 14 semanas, uma barra por semana; em períodos maiores, agrupa por mês para caber no painel.
const buckets = computed(() => {
  const weeks = perf.value?.weekly ?? []
  if (weeks.length <= 14) return weeks.map((w) => ({ key: w.week, label: fmtWeek(w.week), title: `Semana de ${fmtWeek(w.week)}`, opened: w.opened, completed: w.completed }))
  const months = new Map<string, { key: string; label: string; title: string; opened: number; completed: number }>()
  for (const w of weeks) {
    const key = w.week.slice(0, 7)
    const label = `${new Date(`${key}-01T00:00:00`).toLocaleDateString('pt-BR', { month: 'short' }).replace('.', '')}/${key.slice(2, 4)}`
    const m = months.get(key) ?? { key, label, title: label, opened: 0, completed: 0 }
    m.opened += w.opened
    m.completed += w.completed
    months.set(key, m)
  }
  return [...months.values()]
})
const barMax = computed(() => Math.max(1, ...buckets.value.flatMap((b) => [b.opened, b.completed])))
const fmtDays = (d: number | null) => (d === null ? '—' : `${d.toLocaleString('pt-BR', { maximumFractionDigits: 1 })} d`)
const fmtPct = (p: number | null) => (p === null ? '—' : `${p}%`)
const fmtWeek = (iso: string) => new Date(`${iso}T00:00:00`).toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' })

let perfSeq = 0
let perfTimer: ReturnType<typeof setTimeout> | undefined
async function loadPerformance() {
  const mine = ++perfSeq
  if (!performanceFilter.flow) { perf.value = null; return }
  perfLoading.value = true
  try {
    const r = await api<Performance>('/process-instances/performance', { query: { ...performanceFilter } })
    if (mine === perfSeq) perf.value = r
  } catch (e) {
    notify.error(e)
  } finally {
    if (mine === perfSeq) perfLoading.value = false
  }
}
watch(() => performanceFilter.flow, () => { performanceFilter.version = '' })
watch(performanceFilter, () => { clearTimeout(perfTimer); perfTimer = setTimeout(loadPerformance, 300) })
const COLUMNS = [
  { key: 'number', label: 'Nº / ano' }, { key: 'requester', label: 'Solicitante' }, { key: 'area', label: 'Área do solicitante' },
  { key: 'started', label: 'Data do registro' }, { key: 'stage', label: 'Etapa atual' }, { key: 'assignee', label: 'Responsável' },
  { key: 'age', label: 'Idade' }, { key: 'due', label: 'Prazo' }, { key: 'status', label: 'Status' },
]
const { filters, active, clear, toggleSort, sortIcon } = useGridFilters(
  ['flow', 'q', 'number', 'requester', 'area', 'startedFrom', 'startedTo', 'stage', 'assignee', 'age', 'due', 'status', 'sort', 'dir'] as const,
  () => { page.value = 1; load() },
)

const flowName = computed(() => flows.value.find((f) => f.key === filters.flow)?.name)

let seq = 0
async function load() {
  const mine = ++seq
  loading.value = true
  try {
    const [list, m] = await Promise.all([
      api<Paged<InstanceSummary>>('/process-instances', { query: { ...filters, page: page.value, perPage: 20 } }),
      api<Metrics>('/process-instances/metrics', { query: { flow: filters.flow } }),
    ])
    if (mine !== seq) return // resposta de um filtro já substituído
    items.value = list.data
    total.value = list.meta.total
    metrics.value = m
  } catch (e) {
    notify.error(e)
  } finally {
    if (mine === seq) loading.value = false
  }
}

onMounted(async () => {
  load()
  try { flows.value = (await api<{ data: CatalogItem[] }>('/catalog/instance-flows')).data.filter((f) => f.publishedVersion) } catch { /* filtro opcional */ }
})
</script>

<template>
  <div class="tm-crumbs"><RouterLink to="/">Catálogo de fluxos</RouterLink><span class="sep">›</span><span>Acompanhar</span></div>
  <div class="tm-heading">
    <div><h1>Acompanhar processos</h1><p class="tm-subtitle">Visualize solicitações, suas etapas atuais, responsáveis e prazos. Você vê as solicitações que abriu ou das quais seu grupo participa.</p></div>
    <button class="tm-btn" @click="monitorTab === 'performance' ? loadPerformance() : load()"><i class="pi pi-refresh" /> Atualizar</button>
  </div>
  <div class="tm-tabbar" role="tablist" aria-label="Visão do acompanhamento">
    <button class="tm-tab" :class="{ active: monitorTab === 'requests' }" role="tab" :aria-selected="monitorTab === 'requests'" @click="monitorTab = 'requests'">Solicitações</button>
    <button class="tm-tab" :class="{ active: monitorTab === 'performance' }" role="tab" data-tour="acompanhar-desempenho" :aria-selected="monitorTab === 'performance'" @click="monitorTab = 'performance'">Desempenho</button>
  </div>
  <template v-if="monitorTab === 'performance'">
    <div class="performance-filters">
      <div class="tm-field"><label for="perf-flow">Fluxo *</label><select id="perf-flow" v-model="performanceFilter.flow"><option value="">Selecione um fluxo</option><option v-for="f in flows" :key="f.key" :value="f.key">{{ f.name }}</option></select></div>
      <div class="tm-field"><label for="perf-version">Versão</label><select id="perf-version" v-model="performanceFilter.version"><option value="">Todas</option><option v-for="v in perf?.versions ?? []" :key="v" :value="String(v)">v{{ v }}</option></select></div>
      <div class="tm-field"><label for="perf-period">Período</label><select id="perf-period" v-model="performanceFilter.period"><option value="30">Últimos 30 dias</option><option value="90">Últimos 90 dias</option><option value="180">Últimos 180 dias</option><option value="365">Últimos 12 meses</option></select></div>
      <div class="tm-field"><label for="perf-area">Área do solicitante</label><input id="perf-area" v-model="performanceFilter.area" placeholder="Todas" /></div>
    </div>
    <section v-if="!performanceFilter.flow" class="tm-panel performance-empty">
      <div class="tm-empty"><div class="tm-empty-icon"><i class="pi pi-chart-bar" aria-hidden="true" /></div><strong>Selecione um fluxo para ver o desempenho</strong>Os indicadores respeitarão sua visibilidade e os filtros de período, versão e área.</div>
    </section>
    <template v-else>
      <div v-if="!perf" class="tm-empty">Carregando...</div>
      <div v-else :class="{ busy: perfLoading }">
      <div class="tm-metrics">
        <div class="tm-metric"><div class="tm-metric-label">Tempo total (mediana)</div><div class="tm-metric-value">{{ fmtDays(perf.summary.medianTotalDays) }}</div><div class="tm-hint">{{ perf.summary.sample }} concluída(s){{ perf.summary.medianTotalDays === null ? ` · mínimo de ${perf.summary.minSample}` : '' }}</div></div>
        <div class="tm-metric"><div class="tm-metric-label">Concluídas no prazo</div><div class="tm-metric-value">{{ fmtPct(perf.summary.onTimePercent) }}</div><div class="tm-hint">prazo total da solicitação</div></div>
        <div class="tm-metric"><div class="tm-metric-label">Volume no período</div><div class="tm-metric-value">{{ perf.summary.opened }} · {{ perf.summary.completed }} · {{ perf.summary.cancelled }}</div><div class="tm-hint">abertas · concluídas · canceladas</div></div>
        <div class="tm-metric"><div class="tm-metric-label">Com retrabalho</div><div class="tm-metric-value">{{ fmtPct(perf.summary.reworkPercent) }}</div><div class="tm-hint">etapa repetida na mesma solicitação · mínimo de {{ perf.summary.minSample }}</div></div>
      </div>
      <section class="tm-panel">
        <div class="tm-panel-head"><div><div class="tm-panel-title">Tempo por etapa</div><div class="tm-panel-caption">Medianas das etapas concluídas no período. Espera: da criação até alguém assumir; execução: até concluir.</div></div></div>
        <div class="tm-table-wrap"><table class="tm-table performance-table"><thead><tr><th>Etapa</th><th>Espera</th><th>Execução</th><th>No prazo</th><th>Ocorrências</th></tr></thead><tbody>
          <tr v-if="!perf.stages.length"><td colspan="5"><div class="tm-empty">Nenhuma etapa concluída no período.</div></td></tr>
          <tr v-for="s in perf.stages" :key="s.key"><td>{{ s.name }}</td><td>{{ fmtDays(s.waitingDays) }}</td><td>{{ fmtDays(s.executionDays) }}</td><td>{{ fmtPct(s.onTimePercent) }}</td><td>{{ s.occurrences }}<span v-if="s.lowSample" class="tm-hint"> · amostra pequena</span></td></tr>
        </tbody></table></div>
      </section>
      <div class="performance-grid">
        <section class="tm-panel">
          <div class="tm-panel-head"><div><div class="tm-panel-title">{{ buckets.length === perf.weekly.length ? 'Volume por semana' : 'Volume por mês' }}</div><div class="tm-panel-caption"><span class="legend opened" /> abertas <span class="legend completed" /> concluídas</div></div></div>
          <div class="performance-bars" role="img" :aria-label="`Volume: ${buckets.map((w) => `${w.title} ${w.opened} abertas e ${w.completed} concluídas`).join('; ')}`">
            <div v-for="(w, n) in buckets" :key="w.key" class="bar-week" :class="{ alt: (buckets.length - 1 - n) % 2 === 1 }" :title="`${w.title}: ${w.opened} aberta(s), ${w.completed} concluída(s)`">
              <div class="bar-pair"><span class="bar opened" :style="{ height: `${(100 * w.opened) / barMax}%` }" /><span class="bar completed" :style="{ height: `${(100 * w.completed) / barMax}%` }" /></div>
              <span class="bar-label">{{ w.label }}</span>
            </div>
          </div>
        </section>
        <section class="tm-panel">
          <div class="tm-panel-head"><div><div class="tm-panel-title">Carga atual</div><div class="tm-panel-caption">Solicitações abertas por etapa e responsável.</div></div></div>
          <div v-if="!perf.load.length" class="performance-placeholder"><i class="pi pi-users" aria-hidden="true" /><span>Nenhuma etapa aberta.</span></div>
          <div v-else class="tm-table-wrap"><table class="tm-table"><thead><tr><th>Etapa</th><th>Responsável</th><th>Abertas</th></tr></thead><tbody>
            <tr v-for="l in perf.load" :key="`${l.stage}|${l.assignee}`"><td>{{ l.stage }}</td><td>{{ l.assignee ?? '—' }}</td><td>{{ l.open }}<span v-if="l.overdue" class="tm-pill red" style="margin-left:6px">{{ l.overdue }} vencida(s)</span></td></tr>
          </tbody></table></div>
        </section>
      </div>
      <section class="tm-panel">
        <div class="tm-panel-head"><div><div class="tm-panel-title">Solicitações paradas</div><div class="tm-panel-caption">Etapas abertas há mais de 5 dias, das mais antigas para as mais recentes.</div></div></div>
        <div v-if="!perf.stalled.length" class="performance-placeholder"><i class="pi pi-check-circle" aria-hidden="true" /><span>Nenhuma solicitação parada.</span></div>
        <div v-else class="tm-table-wrap"><table class="tm-table"><thead><tr><th>Nº / ano</th><th>Etapa</th><th>Responsável</th><th>Parada há</th></tr></thead><tbody>
          <tr v-for="s in perf.stalled" :key="`${s.instanceId}|${s.stage}`" class="clickable" @click="router.push({ name: 'instance', params: { id: s.instanceId } })"><td class="tm-strong">{{ s.number }}</td><td>{{ s.stage }}</td><td>{{ s.assignee ?? '—' }}</td><td :class="{ 'tm-overdue': s.overdue }">{{ s.idleDays }} d</td></tr>
        </tbody></table></div>
      </section>
      </div>
    </template>
  </template>
  <template v-else>
  <div v-if="metrics" class="tm-metrics">
    <div class="tm-metric"><div class="tm-metric-label">Solicitações em andamento</div><div class="tm-metric-value">{{ metrics.running }}</div></div>
    <div class="tm-metric"><div class="tm-metric-label">Aguardando minha ação</div><div class="tm-metric-value">{{ metrics.awaitingMe }}</div></div>
    <div class="tm-metric"><div class="tm-metric-label">Concluídas este mês</div><div class="tm-metric-value">{{ metrics.completedThisMonth }}</div></div>
    <div class="tm-metric"><div class="tm-metric-label">Etapas no prazo (30 dias)</div><div class="tm-metric-value">{{ metrics.onTimePercent === null ? '—' : metrics.onTimePercent + '%' }}<span v-if="metrics.overdueTasks" class="tm-pill red" style="margin-left:8px;vertical-align:middle">{{ metrics.overdueTasks }} vencida(s)</span></div></div>
  </div>
  <div class="tm-toolbar">
    <div class="tm-toolbar-left">
      <select v-model="filters.flow" class="tm-select" aria-label="Fluxo">
        <option value="">Todos os fluxos</option>
        <option v-for="f in flows" :key="f.key" :value="f.key">{{ f.name }}</option>
      </select>
      <span class="tm-muted" style="font-size:12px">{{ total }} solicitação(ões){{ flowName ? ` · ${flowName}` : '' }}</span>
    </div>
    <div class="tm-toolbar-left">
      <button v-if="active" class="tm-btn ghost small" @click="clear"><i class="pi pi-filter-slash" /> Limpar filtros</button>
      <input v-model="filters.q" class="tm-input" placeholder="Número, solicitante ou área..." aria-label="Buscar" />
    </div>
  </div>
  <div class="tm-table-wrap" :class="{ busy: loading }">
    <table class="tm-table">
      <thead>
        <tr>
          <th v-for="c in COLUMNS" :key="c.key" class="tm-sortable" :class="{ sorted: filters.sort === c.key }" :aria-sort="filters.sort !== c.key ? 'none' : filters.dir === 'desc' ? 'descending' : 'ascending'" @click="toggleSort(c.key)">
            {{ c.label }} <i :class="sortIcon(c.key)" />
          </th>
        </tr>
        <tr class="tm-filter-row">
          <th><input v-model="filters.number" class="tm-col-filter" :class="{ on: filters.number }" placeholder="Nº ou fluxo" aria-label="Filtrar por número ou fluxo" /></th>
          <th><input v-model="filters.requester" class="tm-col-filter" :class="{ on: filters.requester }" placeholder="Nome" aria-label="Filtrar por solicitante" /></th>
          <th><input v-model="filters.area" class="tm-col-filter" :class="{ on: filters.area }" placeholder="Área" aria-label="Filtrar por área do solicitante" /></th>
          <th>
            <div class="tm-col-range">
              <input v-model="filters.startedFrom" type="date" class="tm-col-filter" :class="{ on: filters.startedFrom }" title="Registrada a partir de" aria-label="Registrada a partir de" />
              <input v-model="filters.startedTo" type="date" class="tm-col-filter" :class="{ on: filters.startedTo }" title="Registrada até" aria-label="Registrada até" />
            </div>
          </th>
          <th><input v-model="filters.stage" class="tm-col-filter" :class="{ on: filters.stage }" placeholder="Etapa" aria-label="Filtrar por etapa atual" /></th>
          <th><input v-model="filters.assignee" class="tm-col-filter" :class="{ on: filters.assignee }" placeholder="Grupo ou pessoa" aria-label="Filtrar por responsável" /></th>
          <th>
            <select v-model="filters.age" class="tm-col-filter" :class="{ on: filters.age }" aria-label="Filtrar por idade">
              <option value="">Todas</option>
              <option v-for="o in AGE" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>
          </th>
          <th>
            <select v-model="filters.due" class="tm-col-filter" :class="{ on: filters.due }" aria-label="Filtrar por prazo">
              <option value="">Todos</option>
              <option v-for="o in DUE_FILTERS" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>
          </th>
          <th>
            <select v-model="filters.status" class="tm-col-filter" :class="{ on: filters.status }" aria-label="Filtrar por status">
              <option value="">Todos</option>
              <option v-for="o in STATUS" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-if="loading && !items.length"><td colspan="9" class="tm-empty">Carregando...</td></tr>
        <tr v-else-if="!items.length"><td colspan="9"><div class="tm-empty"><strong>Nenhuma solicitação</strong>Ajuste os filtros ou abra uma nova pelo catálogo.</div></td></tr>
        <tr v-for="i in items" :key="i.id" class="clickable" :data-tour="i.tourExample ? 'acompanhar-abrir' : undefined" @click="router.push({ name: 'instance', params: { id: i.id } })">
          <td><div class="tm-strong">{{ i.number }} <ExampleSeal v-if="i.tourExample" /></div><div class="tm-flow-sub">{{ i.flow.name }}</div></td>
          <td>{{ i.requesterName }}</td>
          <td>{{ i.requesterArea ?? '—' }}</td>
          <td>{{ fmtDateTime(i.startedAt) }}</td>
          <td>
            <template v-if="i.currentTasks.length"><div v-for="t in i.currentTasks" :key="t.id">{{ t.name }}</div></template>
            <span v-else-if="i.processing" class="tm-processing"><span class="tm-spinner" /> Processando</span>
            <span v-else class="tm-muted">{{ i.resultLabel ?? '—' }}</span>
          </td>
          <td><div v-for="t in i.currentTasks" :key="t.id">{{ t.assigneeName ?? t.candidateGroupName }}</div></td>
          <td>{{ i.ageDays }} d</td>
          <td><div v-for="t in i.currentTasks" :key="t.id" :class="{ 'tm-overdue': t.overdue }">{{ fmtDateTime(t.dueAt) }}</div></td>
          <td><StatusPill :status="i.status" /></td>
        </tr>
      </tbody>
    </table>
  </div>
  <Paginator v-if="total > 20" :rows="20" :total-records="total" :first="(page - 1) * 20" @page="(e) => { page = e.page + 1; load() }" />
  </template>
</template>

<style scoped>
.performance-filters { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; margin: 14px 0 12px; }
.performance-filters .tm-field { min-width: 150px; flex: 1; }
.performance-empty { margin-top: 14px; }
.performance-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-top: 12px; }
.performance-placeholder { min-height: 112px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; padding: 20px; color: var(--muted); font-size: 12px; text-align: center; }
.performance-placeholder i { color: var(--brand); font-size: 22px; }
.performance-bars { display: flex; align-items: flex-end; gap: 4px; padding: 12px 14px 8px; overflow-x: auto; }
.bar-week { flex: 1; min-width: 20px; display: flex; flex-direction: column; align-items: center; gap: 4px; }
.bar-pair { height: 110px; width: 100%; display: flex; align-items: flex-end; justify-content: center; gap: 2px; }
.bar { width: 40%; max-width: 12px; min-height: 1px; border-radius: 3px 3px 0 0; }
.bar.opened, .legend.opened { background: var(--brand); }
.bar.completed, .legend.completed { background: var(--green); }
.bar-label { font-size: 10px; color: var(--muted); }
.legend { display: inline-block; width: 9px; height: 9px; border-radius: 2px; margin: 0 3px 0 6px; vertical-align: middle; }
.performance-grid .tm-table { min-width: 0; }
.busy { opacity: .6; transition: opacity .15s; }
@media (max-width: 640px) { .performance-grid { grid-template-columns: 1fr; } .bar-week.alt .bar-label { visibility: hidden; } }
</style>
