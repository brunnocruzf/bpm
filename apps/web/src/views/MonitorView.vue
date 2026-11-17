<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import Paginator from 'primevue/paginator'
import { api } from '@/api/http'
import type { CatalogItem, InstanceSummary, Paged } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'
import { DUE_FILTERS, useGridFilters } from '@/composables/gridFilters'
import StatusPill from '@/components/StatusPill.vue'

interface Metrics { running: number; awaitingMe: number; completedThisMonth: number; onTimePercent: number | null; overdueTasks: number }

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
const demoStages = [
  { name: 'Etapa de triagem', waiting: '0,4 d', execution: '0,2 d', onTime: '98%', occurrences: 36 },
  { name: 'Análise da solicitação', waiting: '1,1 d', execution: '1,6 d', onTime: '81%', occurrences: 35 },
  { name: 'Avaliação final', waiting: '0,8 d', execution: '0,5 d', onTime: '76%', occurrences: 29 },
]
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
    <button class="tm-btn" @click="load"><i class="pi pi-refresh" /> Atualizar</button>
  </div>
  <div class="tm-tabbar" role="tablist" aria-label="Visão do acompanhamento">
    <button class="tm-tab" :class="{ active: monitorTab === 'requests' }" role="tab" :aria-selected="monitorTab === 'requests'" @click="monitorTab = 'requests'">Solicitações</button>
    <button class="tm-tab" :class="{ active: monitorTab === 'performance' }" role="tab" :aria-selected="monitorTab === 'performance'" @click="monitorTab = 'performance'">Desempenho</button>
  </div>
  <template v-if="monitorTab === 'performance'">
    <span class="tm-pill neutral">Valores demonstrativos</span>
    <div class="performance-filters">
      <div class="tm-field"><label for="perf-flow">Fluxo *</label><select id="perf-flow" v-model="performanceFilter.flow"><option value="">Selecione um fluxo</option><option v-for="f in flows" :key="f.key" :value="f.key">{{ f.name }}</option></select></div>
      <div class="tm-field"><label for="perf-version">Versão</label><select id="perf-version" v-model="performanceFilter.version"><option value="">Todas</option><option value="1">v1</option></select></div>
      <div class="tm-field"><label for="perf-period">Período</label><select id="perf-period" v-model="performanceFilter.period"><option value="30">Últimos 30 dias</option><option value="90">Últimos 90 dias</option></select></div>
      <div class="tm-field"><label for="perf-area">Área do solicitante</label><input id="perf-area" v-model="performanceFilter.area" placeholder="Todas" /></div>
      <div class="tm-actions performance-actions"><button class="tm-btn small" disabled><i class="pi pi-download" /> CSV</button><button class="tm-btn small" disabled><i class="pi pi-file-excel" /> XLSX</button></div>
    </div>
    <section v-if="!performanceFilter.flow" class="tm-panel performance-empty">
      <div class="tm-empty"><div class="tm-empty-icon"><i class="pi pi-chart-bar" aria-hidden="true" /></div><strong>Selecione um fluxo para ver o desempenho</strong>Os indicadores respeitarão sua visibilidade e os filtros de período, versão e área.</div>
    </section>
    <template v-else>
      <div class="tm-note" style="margin:0 0 12px"><i class="pi pi-info-circle" aria-hidden="true" /><span>Os dados reais ainda não estão disponíveis. Esta visão está em preparação.</span></div>
      <div class="tm-metrics">
        <div class="tm-metric"><div class="tm-metric-label">Tempo total (mediana)</div><div class="tm-metric-value">—</div><div class="tm-hint">Referência visual: 6,2 d</div></div>
        <div class="tm-metric"><div class="tm-metric-label">Concluídas no prazo</div><div class="tm-metric-value">—</div><div class="tm-hint">Referência visual: 72%</div></div>
        <div class="tm-metric"><div class="tm-metric-label">Volume no período</div><div class="tm-metric-value">—</div><div class="tm-hint">abertas · concluídas · canceladas</div></div>
        <div class="tm-metric"><div class="tm-metric-label">Com retrabalho</div><div class="tm-metric-value">—</div><div class="tm-hint">amostra mínima de 5 ocorrências</div></div>
      </div>
      <section class="tm-panel">
        <div class="tm-panel-head"><div><div class="tm-panel-title">Tempo por etapa</div><div class="tm-panel-caption">Tabela em preparação; os dados reais ainda não estão disponíveis.</div></div></div>
        <div class="tm-table-wrap"><table class="tm-table performance-table"><thead><tr><th>Etapa</th><th>Espera</th><th>Execução</th><th>No prazo</th><th>Ocorrências</th></tr></thead><tbody><tr v-for="stage in demoStages" :key="stage.name"><td>{{ stage.name }}</td><td>— <span class="tm-hint">ex.: {{ stage.waiting }}</span></td><td>— <span class="tm-hint">ex.: {{ stage.execution }}</span></td><td>— <span class="tm-hint">ex.: {{ stage.onTime }}</span></td><td>— <span class="tm-hint">ex.: {{ stage.occurrences }}</span></td></tr></tbody></table></div>
        <div class="tm-hint performance-footnote">Os valores com “ex.:” são referências visuais e não representam dados do ambiente.</div>
      </section>
      <div class="performance-grid">
        <section class="tm-panel">
          <div class="tm-panel-head"><div><div class="tm-panel-title">Volume por semana</div><div class="tm-panel-caption">Gráfico em preparação.</div></div></div>
          <div class="performance-placeholder"><i class="pi pi-chart-line" aria-hidden="true" /><span>Os dados reais ainda não estão disponíveis.</span></div>
        </section>
        <section class="tm-panel">
          <div class="tm-panel-head"><div><div class="tm-panel-title">Carga atual</div><div class="tm-panel-caption">Solicitações abertas por etapa e responsável.</div></div></div>
          <div class="performance-placeholder"><i class="pi pi-users" aria-hidden="true" /><span>Os dados reais ainda não estão disponíveis.</span></div>
        </section>
      </div>
      <section class="tm-panel">
        <div class="tm-panel-head"><div><div class="tm-panel-title">Solicitações paradas</div><div class="tm-panel-caption">Lista e abertura do detalhe estão em preparação.</div></div></div>
        <div class="performance-placeholder"><i class="pi pi-pause-circle" aria-hidden="true" /><span>Os dados reais ainda não estão disponíveis.</span></div>
      </section>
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
        <tr v-for="i in items" :key="i.id" class="clickable" @click="router.push({ name: 'instance', params: { id: i.id } })">
          <td><div class="tm-strong">{{ i.number }}</div><div class="tm-flow-sub">{{ i.flow.name }}</div></td>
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
.performance-actions { margin-left: auto; }
.performance-empty { margin-top: 14px; }
.performance-table .tm-hint { display: inline; font-size: 11px; }
.performance-footnote { padding: 10px 14px 14px; }
.performance-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-top: 12px; }
.performance-placeholder { min-height: 112px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; padding: 20px; color: var(--muted); font-size: 12px; text-align: center; }
.performance-placeholder i { color: var(--brand); font-size: 22px; }
@media (max-width: 760px) { .performance-actions { margin-left: 0; width: 100%; } }
@media (max-width: 640px) { .performance-grid { grid-template-columns: 1fr; } }
</style>
