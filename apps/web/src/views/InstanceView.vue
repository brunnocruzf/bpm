<script setup lang="ts">
import ExampleSeal from '@/components/tour/ExampleSeal.vue'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { api } from '@/api/http'
import type { CancelResult, InstanceDetail, TimelineEvent } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { fmtDate, fmtDateTime, fmtDayNum, fmtTime } from '@/composables/format'
import StatusPill from '@/components/StatusPill.vue'
import BpmnViewer from '@/components/runtime/BpmnViewer.vue'
import TimelineList from '@/components/runtime/TimelineList.vue'
import AttachmentList from '@/components/runtime/AttachmentList.vue'
import InstanceComments from '@/components/runtime/InstanceComments.vue'
import StageHistory from '@/components/runtime/StageHistory.vue'
import ApprovalVotes from '@/components/approval/ApprovalVotes.vue'
import ChildCard from '@/components/callflow/ChildCard.vue'
import CancelInstanceDialog from '@/components/runtime/CancelInstanceDialog.vue'
import InstanceReportDialog from '@/components/reports/InstanceReportDialog.vue'
import { useSession } from '@/stores/session'

const props = defineProps<{ id: string }>()
const notify = useNotify()
const inst = ref<InstanceDetail | null>(null)
const timeline = ref<TimelineEvent[]>([])
const tab = ref<'timeline' | 'comments' | 'attachments' | 'actions'>('timeline')
const commentCount = ref(0)
const session = useSession()
const reportOpen = ref(false)
const reportStage = ref<string | null>(null)
// etapas humanas percorridas (tarefas e submissões), na ordem em que aconteceram
const reportStages = computed(() => {
  const map = new Map<string, { key: string; name: string; done: boolean }>()
  inst.value?.tasks.forEach((t) => map.set(t.stageKey, { key: t.stageKey, name: t.name, done: map.get(t.stageKey)?.done ?? false }))
  inst.value?.submissions.forEach((s) => map.set(s.stageKey, { key: s.stageKey, name: s.stageName, done: true }))
  return [...map.values()]
})
function openReport(stageKey: string | null = null) {
  reportStage.value = stageKey
  reportOpen.value = true
}
let poll: number | undefined

const openTasks = computed(() => inst.value?.tasks.filter((t) => ['open', 'claimed', 'completing'].includes(t.status)) ?? [])
const failed = computed(() => inst.value?.pendingCommands.filter((c) => c.state === 'FAILED') ?? [])
// N01: pedido registrado, engine ainda encerrando; e o cancelamento concluído
const cancelling = computed(() => inst.value?.cancellation?.status === 'requested')
const cancelled = computed(() => inst.value?.cancellation?.status === 'done' ? inst.value.cancellation : null)
const cancelOpen = ref(false)
// N12: a filha que a etapa em espera aguarda (protocolo mostrado em "Esperando outro fluxo")
const waitingChild = computed(() => inst.value?.calls?.find((c) => c.stageKey === inst.value?.waiting?.stageKey)?.child ?? null)
const closedByCancel = computed(() => inst.value?.tasks.filter((t) => t.status === 'cancelled') ?? [])
function onCancelled(res: CancelResult) {
  notify.success(res.message)
  void load()
}

async function load() {
  try {
    const [detail, tl] = await Promise.all([
      api<InstanceDetail>(`/process-instances/${props.id}`),
      api<{ data: TimelineEvent[] }>(`/process-instances/${props.id}/timeline`),
    ])
    inst.value = detail
    commentCount.value = detail.comments?.length ?? 0
    timeline.value = tl.data
    window.clearTimeout(poll)
    // Enquanto o engine processa (start/conclusão/integração/timer/cancelamento), atualiza sozinho.
    const busy = detail.processing || detail.cancellation?.status === 'requested'
    if (busy || detail.status === 'running') poll = window.setTimeout(load, busy ? 2000 : 15000)
  } catch (e) {
    notify.error(e)
  }
}

onMounted(load)
onBeforeUnmount(() => window.clearTimeout(poll))
</script>

<template>
  <div class="tm-crumbs">
    <RouterLink :to="{ name: 'monitor' }">Acompanhar</RouterLink><span class="sep">›</span>
    <RouterLink v-if="inst" :to="{ name: 'monitor', query: { flow: inst.flow.key } }">{{ inst.flow.name }}</RouterLink><span class="sep">›</span>
    <span>{{ inst?.number }}</span>
  </div>

  <template v-if="inst">
    <div class="tm-heading instance-heading" data-tour="instancia-cabecalho">
      <div class="instance-heading-text">
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
          <h1>{{ inst.number }}</h1>
          <ExampleSeal v-if="inst.tourExample" />
          <span v-if="cancelling" class="tm-pill amber"><span class="tm-spinner small" aria-hidden="true" /> Cancelando…</span>
          <StatusPill v-else :status="inst.status" />
          <span v-if="inst.resultLabel" class="tm-pill brand">{{ inst.resultLabel }}</span>
          <span v-if="inst.processing" class="tm-processing"><span class="tm-spinner" /> Processando</span>
        </div>
        <p class="tm-subtitle">{{ inst.flow.name }} · versão {{ inst.version }} · aberta por <b>{{ inst.requesterName }}</b>{{ inst.requesterArea ? ` (${inst.requesterArea})` : '' }} em {{ fmtDateTime(inst.startedAt) }}</p>
      </div>
      <div class="tm-actions">
        <button v-if="inst.cancel?.allowed && !cancelling" class="tm-btn danger-outline" @click="cancelOpen = true"><i class="pi pi-times-circle" aria-hidden="true" /> Cancelar solicitação</button>
        <button v-if="session.can('reportsInstance')" class="tm-btn" @click="openReport()"><i class="pi pi-print" aria-hidden="true" /> Relatório / imprimir</button>
        <button class="tm-btn" @click="load"><i class="pi pi-refresh" /> Atualizar</button>
      </div>
    </div>

    <div v-if="inst.calledBy" class="tm-note" style="margin-top:0"><i class="pi pi-sitemap" aria-hidden="true" /><span><strong>{{ inst.calledBy.text }}.</strong> Esta solicitação nasceu da etapa «{{ inst.calledBy.stageName }}» da solicitação <RouterLink v-if="inst.calledBy.canOpen && inst.calledBy.id" :to="{ name: 'instance', params: { id: inst.calledBy.id } }"><strong>{{ inst.calledBy.number }}</strong></RouterLink><strong v-else>{{ inst.calledBy.number }}</strong> ({{ inst.calledBy.flowName }}).</span></div>

    <div v-if="cancelling" class="tm-note warn" role="status" style="margin-top:0"><span class="tm-spinner small" aria-hidden="true" /><span><strong>Cancelamento registrado.</strong> O engine está encerrando a solicitação; a tela atualiza sozinha. Enquanto isso, ninguém consegue concluir a etapa aberta.</span></div>
    <div v-else-if="cancelled" class="tm-note err" style="margin-top:0"><i class="pi pi-times-circle" aria-hidden="true" /><span><strong>Cancelada por {{ cancelled.byName }} em {{ fmtDayNum(cancelled.cancelledAt ?? cancelled.requestedAt) }} {{ fmtTime(cancelled.cancelledAt ?? cancelled.requestedAt) }}.</strong> Motivo: "{{ cancelled.reason }}"</span></div>

    <div v-if="failed.length" class="tm-note err" style="margin-top:0"><i class="pi pi-exclamation-triangle" /><span><strong>Falha de comunicação com o engine.</strong> {{ failed.length }} comando(s) aguardam reconciliação pela administração. Nenhum dado foi perdido.</span></div>

    <div class="tm-metrics">
      <div class="tm-metric"><div class="tm-metric-label">Etapas em aberto</div><div class="tm-metric-value">{{ openTasks.length }}</div></div>
      <div class="tm-metric"><div class="tm-metric-label">Respostas registradas</div><div class="tm-metric-value">{{ inst.submissions.length }}</div></div>
      <div class="tm-metric"><div class="tm-metric-label">Idade</div><div class="tm-metric-value">{{ inst.ageDays }} d</div></div>
      <div v-if="inst.calls?.length" class="tm-metric"><div class="tm-metric-label">Solicitações filhas</div><div class="tm-metric-value">{{ inst.calls.length }}</div></div>
      <div v-else class="tm-metric"><div class="tm-metric-label">{{ inst.endedAt ? 'Encerrada em' : 'Anexos' }}</div><div class="tm-metric-value" style="font-size:17px">{{ inst.endedAt ? fmtDate(inst.endedAt) : inst.attachments.length }}</div></div>
    </div>

    <section v-if="cancelled && !openTasks.length" class="tm-panel" style="margin-bottom:14px">
      <div class="tm-panel-head"><div class="tm-panel-title">Etapas atuais</div></div>
      <p class="tm-panel-body tm-muted" style="margin:0">Nenhuma etapa em aberto.<template v-if="closedByCancel.length"> {{ closedByCancel.map((t) => `"${t.name}"`).join(', ') }} {{ closedByCancel.length === 1 ? 'foi encerrada' : 'foram encerradas' }} pelo cancelamento.</template></p>
    </section>

    <section v-if="openTasks.length" class="tm-panel" style="margin-bottom:14px">
      <div class="tm-panel-head"><div class="tm-panel-title">Etapas atuais</div></div>
      <table class="tm-table" style="min-width:0">
        <thead><tr><th>Etapa</th><th>Grupo</th><th>Responsável</th><th>Prazo</th><th>Status</th><th /></tr></thead>
        <tbody>
          <tr v-for="t in openTasks" :key="t.id">
            <td class="tm-strong">{{ t.name }}</td>
            <td>{{ t.candidateGroupName ?? 'Responsável direto' }}</td>
            <td>{{ t.assignee?.name ?? '—' }}</td>
            <td :class="{ 'tm-overdue': t.overdue }">{{ fmtDateTime(t.dueAt) }}</td>
            <td><StatusPill kind="task" :status="t.status" /></td>
            <td><RouterLink v-if="t.canWork || t.canClaim" class="tm-btn small primary" :to="{ name: 'task', params: { id: t.id } }">Abrir tarefa</RouterLink><RouterLink v-else class="tm-btn small" :to="{ name: 'task', params: { id: t.id } }">Ver</RouterLink></td>
          </tr>
        </tbody>
      </table>
    </section>

    <section v-if="inst.waiting" class="tm-panel" style="margin-bottom:14px">
      <div class="tm-panel-head"><div class="tm-panel-title">Etapa atual</div><span class="tm-pill brand">{{ inst.waiting.label }}</span></div>
      <div class="tm-panel-body">
        <b>{{ inst.waiting.stageName }}</b>
        <div class="tm-muted" style="margin-top:4px;font-size:12px">
          <template v-if="waitingChild">Esperando a solicitação <b>{{ waitingChild.number }}</b> terminar<template v-if="waitingChild.startedAt"> · desde {{ fmtDateTime(waitingChild.startedAt) }}</template></template>
          <template v-else>Esperando a solicitação filha ser aberta.</template>
        </div>
      </div>
    </section>

    <section v-if="inst.calls?.length" class="tm-panel" style="margin-bottom:14px">
      <div class="tm-panel-head"><div class="tm-panel-title">Solicitações filhas</div></div>
      <div class="tm-panel-body" style="display:grid;gap:10px">
        <div v-for="c in inst.calls" :key="c.linkId">
          <div class="tm-muted" style="font-size:12px;margin-bottom:4px">Etapa «{{ c.stageName }}» · {{ c.wait ? 'espera a filha terminar' : 'só iniciou a filha' }}</div>
          <ChildCard v-if="c.child" :child="c.child" :locked-text="c.lockedText" />
          <div v-else class="tm-muted" style="font-size:12px">A filha ainda não foi aberta.</div>
        </div>
      </div>
    </section>

    <ApprovalVotes v-for="r in inst.approvals ?? []" :key="r.id" :round="r" />

    <section class="tm-panel" style="margin-bottom:14px">
      <div class="tm-panel-head">
        <div><div class="tm-panel-title">Diagrama da execução</div><div class="tm-panel-caption">Azul: etapas atuais · verde: concluídas · apagadas: ainda não alcançadas</div></div>
      </div>
      <div style="padding:10px"><BpmnViewer :flow-key="inst.flow.key" :version="inst.version" :xml="inst.diagram.bpmnXml" :active="inst.diagram.activeElements" :completed="inst.diagram.completedElements" :end-element="inst.diagram.endElement" height="420px" /></div>
    </section>

    <StageHistory :entries="inst.history" :printable="session.can('reportsInstance')" @print="openReport" />

    <div class="tm-tabbar">
      <button class="tm-tab" :class="{ active: tab === 'timeline' }" @click="tab = 'timeline'">Linha do tempo</button>
      <button class="tm-tab" :class="{ active: tab === 'comments' }" @click="tab = 'comments'">Comentários <span class="tm-tab-count">{{ commentCount }}</span></button>
      <button class="tm-tab" :class="{ active: tab === 'attachments' }" @click="tab = 'attachments'">Anexos <span class="tm-tab-count">{{ inst.attachments.length }}</span></button>
      <button v-if="inst.supplierActions.length" class="tm-tab" :class="{ active: tab === 'actions' }" @click="tab = 'actions'">Plano de ação <span class="tm-tab-count">{{ inst.supplierActions.filter((a) => a.status !== 'superseded').length }}</span></button>
    </div>

    <section class="tm-panel tm-panel-body">
      <TimelineList v-if="tab === 'timeline'" :events="timeline" />
      <InstanceComments v-else-if="tab === 'comments'" :instance-id="inst.id" @loaded="commentCount = $event" />
      <AttachmentList v-else-if="tab === 'attachments'" :items="inst.attachments" />
      <table v-else class="tm-table" style="min-width:0">
        <thead><tr><th>Ação</th><th>Responsável</th><th>Prazo</th><th>Status</th><th>Concluída por</th></tr></thead>
        <tbody>
          <tr v-for="a in inst.supplierActions" :key="a.id" :style="a.status === 'superseded' ? 'opacity:.55' : ''">
            <td class="tm-strong">{{ a.action }}</td><td>{{ a.responsible }}</td><td>{{ fmtDate(a.dueDate) }}</td>
            <td><span class="tm-pill" :class="a.status === 'done' ? 'green' : a.status === 'pending' ? 'amber' : 'neutral'">{{ a.status === 'done' ? 'Concluída' : a.status === 'pending' ? 'Pendente' : 'Substituída' }}</span></td>
            <td>{{ a.completedBy ?? '—' }}</td>
          </tr>
        </tbody>
      </table>
    </section>
  </template>
  <div v-else class="tm-panel tm-empty">Carregando solicitação...</div>

  <CancelInstanceDialog v-if="inst" v-model:visible="cancelOpen" :instance="inst" @done="onCancelled" />
  <InstanceReportDialog v-if="inst" v-model:visible="reportOpen" :instance-id="inst.id" :number="inst.number" :stages="reportStages" :initial-stage="reportStage" />
</template>

<style scoped>
/* o texto do cabeçalho encolhe para os botões (Cancelar, Relatório, Atualizar) não quebrarem de linha */
.instance-heading-text { flex: 1; min-width: 0; }
</style>
