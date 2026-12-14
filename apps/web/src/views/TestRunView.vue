<script setup lang="ts">
/**
 * Execução de um teste de rascunho, em tela cheia (/flows/:flowKey/tests/:id): abrir a solicitação de teste, concluir a
 * etapa atual como o próprio testador, linha do tempo e resumo. E-mail interceptado, API simulada e "avançar o tempo"
 * entram com as fases B e C da API.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api, ApiError, errorMessage } from '@/api/http'
import type { DraftTest, DraftTestEmail, DraftTestIntegration, DraftTestState, DraftTestTask, DraftTestWouldAssign, Version } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { useSession } from '@/stores/session'
import { fmtDateTime, fmtTime } from '@/composables/format'
import TestModeBanner from '@/components/editor/TestModeBanner.vue'
import TestPill from '@/components/editor/TestPill.vue'
import Dialog from 'primevue/dialog'
import FormRenderer from '@/components/forms/FormRenderer.vue'
import TestFlowCard from '@/components/editor/TestFlowCard.vue'
import StageHistory from '@/components/runtime/StageHistory.vue'

const props = defineProps<{ flowKey: string; id: string }>()
const router = useRouter()
const notify = useNotify()
const session = useSession()
const test = ref<DraftTest | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)
/** 404 test_gone: o rascunho foi descartado ou o teste passou do prazo */
const gone = ref<string | null>(null)
const busy = ref(false)
const previousTitle = document.title
const renderers = reactive<Record<string, InstanceType<typeof FormRenderer> | null>>({})
const startRenderer = ref<InstanceType<typeof FormRenderer>>()
/** o desenho do fluxo testado: a versão em rascunho que foi retratada (só leitura) */
const version = ref<Version | null>(null)
const xml = ref<string | null>(null)
const elementOf = (key: string) => version.value?.stages?.find((s) => s.key === key)?.elementId
// etapa atual = tarefa aberta, integração API parada ou espera de prazo (as duas últimas não são tarefas)
const activeKeys = computed(() => [
  ...(test.value?.currentTasks ?? []).map((t) => t.stageKey),
  ...(test.value?.pendingIntegrations ?? []).map((j) => j.stageKey),
  ...(test.value?.waitingTimer ? [test.value.waitingTimer.stageKey] : []),
])
const active = computed(() => activeKeys.value.map(elementOf).filter((e): e is string => !!e))
const completed = computed(() => (test.value?.completedStages ?? []).map((s) => elementOf(s.stageKey)).filter((e): e is string => !!e))
const endElement = computed(() => (test.value?.endStageKey ? elementOf(test.value.endStageKey) ?? null : null))
let poll: number | undefined
let alive = true

const STATE: Record<DraftTestState, { label: string; tone: string }> = {
  preparing: { label: 'Preparando', tone: 'neutral' },
  ready: { label: 'Pronto para abrir', tone: 'green' },
  processing: { label: 'Processando…', tone: 'neutral' },
  running: { label: 'Em andamento', tone: 'amber' },
  paused_ax: { label: 'Aguardando resposta da API (simulado)', tone: 'violet' },
  waiting_timer: { label: 'Esperando o tempo', tone: 'violet' },
  completed: { label: 'Concluído', tone: 'green' },
  stopped: { label: 'Encerrado', tone: 'neutral' },
  failed: { label: 'Falhou', tone: 'red' },
}
const state = computed(() => (test.value ? STATE[test.value.status] : null))
const title = computed(() => test.value?.displayNumber ?? 'Teste')
const finished = computed(() => !!test.value && ['completed', 'stopped', 'failed'].includes(test.value.status))
/** o motor ainda está avançando: a tela consulta de novo com espera crescente, sem travar */
const isReady = computed(() => test.value?.status === 'ready')
const waiting = computed(() => !!test.value && ['preparing', 'processing'].includes(test.value.status))

async function load(quiet = false) {
  if (!quiet) loading.value = true
  error.value = null
  try {
    test.value = await api<DraftTest>(`/draft-tests/${props.id}`)
    document.title = `[TESTE] ${test.value.displayNumber ?? ''} — ${previousTitle}`.replace('  ', ' ')
    if (!version.value || version.value.version !== test.value.draftVersion) {
      const base = `/definitions/${props.flowKey}/versions/${test.value.draftVersion}`
      version.value = await api<Version>(base).catch(() => null)
      xml.value = version.value ? await api<string>(`${base}/bpmn`, { raw: true }).catch(() => null) : null
    }
  } catch (e) {
    if (e instanceof ApiError && (e.code === 'test_gone' || e.status === 404)) gone.value = e.problem.detail || 'Este teste não existe mais: o rascunho foi descartado ou removido.'
    else error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

function schedulePoll(wait = 1000) {
  window.clearTimeout(poll)
  if (!alive || !waiting.value) return
  poll = window.setTimeout(async () => {
    await load(true)
    schedulePoll(Math.min(5000, Math.round(wait * 1.5)))
  }, wait)
}
async function refresh() {
  await load(true)
  schedulePoll()
}

const backToEditor = () => router.push({ name: 'flow-editor', params: { flowKey: props.flowKey } })
/** "Testar de novo" e "Publicar" voltam ao editor, que faz o que foi pedido (o editor é quem salva, valida e pede confirmação) */
const testAgain = () => router.push({ name: 'flow-editor', params: { flowKey: props.flowKey }, query: { run: '1' } })
const publishDraft = () => router.push({ name: 'flow-editor', params: { flowKey: props.flowKey }, query: { publish: '1' } })
/** "O teste parou na etapa …": leva ao editor (a etapa selecionada vem pela consulta) */
const fixStage = () => router.push({ name: 'flow-editor', params: { flowKey: props.flowKey }, query: test.value?.error?.stageKey ? { stage: test.value.error.stageKey } : {} })

async function act(fn: () => Promise<unknown>, ok?: string) {
  busy.value = true
  try {
    await fn()
    if (ok) notify.success(ok)
    await refresh()
  } catch (e) {
    notify.error(e)
    // um 409/423 pode significar que o teste mudou de estado por outro lugar
    if (e instanceof ApiError && e.status >= 400) await load(true)
  } finally {
    busy.value = false
  }
}

async function startTest() {
  const r = await startRenderer.value?.validate()
  if (!r?.valid) { notify.info('Preencha os campos obrigatórios para iniciar o teste.', 'Formulário incompleto'); return }
  await act(() => api(`/draft-tests/${props.id}/start`, { method: 'POST', body: { data: r.data } }), 'Teste iniciado.')
}

async function completeTask(t: DraftTestTask) {
  const r = await renderers[t.id]?.validate()
  if (!r?.valid) { notify.info('Preencha os campos obrigatórios para concluir a etapa.', 'Formulário incompleto'); return }
  await act(() => api(`/draft-tests/${props.id}/tasks/${t.id}/complete`, { method: 'POST', body: { data: r.data, rowVersion: t.rowVersion } }), `Etapa "${t.stageName}" concluída como você.`)
}

// e-mail interceptado: abre da linha do tempo (kind "email"; ref = id do e-mail)
const email = ref<DraftTestEmail | null>(null)
const emailError = ref<string | null>(null)
async function openEmail(ref_: string | null) {
  if (!ref_) return
  emailError.value = null
  email.value = null
  emailOpen.value = true
  try { email.value = await api<DraftTestEmail>(`/draft-tests/${props.id}/emails/${ref_}`) } catch (e) { emailError.value = errorMessage(e) }
}
const emailOpen = ref(false)
const who = (r: { name: string | null; address: string | null; recipient: string }) => [r.name, r.address ? `<${r.address}>` : null].filter(Boolean).join(' ') || r.recipient

// ---------- integração API simulada e espera de prazo (fase C) ----------
/** resposta simulada em edição, por job: os valores padrão da operação até a pessoa mudar */
const answers = reactive<Record<string, Record<string, unknown>>>({})
const failure = reactive<Record<string, { type: string; message: string }>>({})
function answerOf(j: DraftTestIntegration) {
  return (answers[j.jobId] ??= Object.fromEntries(j.outputs.map((o) => [o.key, o.default])))
}
function failureOf(j: DraftTestIntegration) {
  const first = test.value?.failureTypes?.[0]
  return (failure[j.jobId] ??= { type: first?.type ?? 'timeout', message: first?.defaultMessage ?? '' })
}
function pickFailureType(j: DraftTestIntegration, type: string) {
  const f = failureOf(j)
  const old = test.value?.failureTypes?.find((x) => x.type === f.type)
  f.type = type
  // a mensagem padrão acompanha o tipo, a não ser que a pessoa já tenha escrito a dela
  if (!f.message || f.message === old?.defaultMessage) f.message = test.value?.failureTypes?.find((x) => x.type === type)?.defaultMessage ?? ''
}
const resolveAx = (j: DraftTestIntegration) => act(() => api(`/draft-tests/${props.id}/ax/${j.jobId}/resolve`, { method: 'POST', body: { outputs: answerOf(j) } }), 'Resposta simulada enviada.')
const failAx = (j: DraftTestIntegration) => act(() => api(`/draft-tests/${props.id}/ax/${j.jobId}/fail`, { method: 'POST', body: { type: failureOf(j).type, message: failureOf(j).message || undefined } }), 'Falha simulada registrada.')
const advanceTimer = () => act(() => api(`/draft-tests/${props.id}/advance-timer`, { method: 'POST' }), 'O tempo avançou.')
const valueText = (v: unknown) => (v === null || v === undefined || v === '' ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v))

const confirmStop = ref(false)
async function stop() {
  confirmStop.value = false
  await act(() => api(`/draft-tests/${props.id}/stop`, { method: 'POST' }), 'Teste encerrado.')
}

/** "Na vida real iria para o grupo X (N pessoas)" */
function wouldText(w: DraftTestWouldAssign): string {
  const people = w.users.length
  if (w.group) return `o grupo ${w.group.name}${people ? ` (${people} ${people === 1 ? 'pessoa' : 'pessoas'})` : ''}`
  if (people) return people === 1 ? w.users[0].name : `${w.users.map((u) => u.name).join(', ')}`
  return 'ninguém definido'
}

const STOP_TEXT = 'Este teste foi encerrado porque o rascunho foi publicado.'

onMounted(async () => {
  await load()
  schedulePoll()
})
onBeforeUnmount(() => {
  alive = false
  window.clearTimeout(poll)
  document.title = previousTitle
})
</script>

<template>
  <TestModeBanner />
  <div class="tm-crumbs"><RouterLink :to="{ name: 'flow-editor', params: { flowKey } }">{{ test?.flow?.name ?? 'Fluxo' }}</RouterLink><span class="sep">›</span><span>Teste {{ test?.displayNumber ?? '' }}</span></div>
  <div class="run-head">
    <div class="run-title">
      <h1 :title="test?.number ?? undefined">{{ title }}<template v-if="test"> · {{ test.flow?.name }} · rascunho v{{ test.draftVersion }}</template></h1>
      <TestPill />
      <span v-if="state" class="tm-pill" :class="state.tone" role="status"><span v-if="waiting" class="tm-spinner small" aria-hidden="true" /> {{ state.label }}</span>
    </div>
    <div class="tm-actions">
      <button class="tm-btn" @click="backToEditor"><i class="pi pi-angle-left" aria-hidden="true" /> Voltar ao editor</button>
      <button v-if="test && !finished" class="tm-btn ghost danger" :disabled="busy" @click="confirmStop = true"><i class="pi pi-stop-circle" aria-hidden="true" /> Encerrar teste</button>
    </div>
  </div>

  <Dialog v-model:visible="confirmStop" modal header="Encerrar este teste?" :style="{ width: 'min(440px, 96vw)' }">
    <p style="margin:0">Ele ficará como encerrado e não poderá ser retomado.</p>
    <template #footer>
      <button class="tm-btn" @click="confirmStop = false">Cancelar</button>
      <button class="tm-btn danger-solid" @click="stop"><i class="pi pi-stop-circle" aria-hidden="true" /> Encerrar teste</button>
    </template>
  </Dialog>

  <Dialog v-model:visible="emailOpen" modal header="E-mail interceptado" :style="{ width: 'min(640px, 96vw)' }">
    <div v-if="emailError" class="tm-note err" role="alert" style="margin-top:0"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ emailError }}</span></div>
    <div v-else-if="!email" class="tm-muted" role="status">Carregando o e-mail...</div>
    <template v-else>
      <div class="tm-note" style="margin-top:0"><i class="pi pi-info-circle" aria-hidden="true" /><span>Este e-mail é de um teste: foi enviado <b>só para você</b> ({{ email.sentTo.name }} &lt;{{ email.sentTo.address }}&gt;). {{ email.wouldGo || `Na vida real iria para: ${email.originalRecipients.to.map(who).join('; ') || 'ninguém definido'}` }}<template v-if="email.originalRecipients.cc.length"> · cópia: {{ email.originalRecipients.cc.map(who).join('; ') }}</template></span></div>
      <dl class="tm-kv" style="margin:12px 0"><dt>Assunto</dt><dd>{{ email.subject }}</dd><dt v-if="email.reason">Motivo</dt><dd v-if="email.reason">{{ email.reason }}</dd></dl>
      <pre class="email-body">{{ email.body }}</pre>
    </template>
    <template #footer><button class="tm-btn" @click="emailOpen = false">Fechar</button></template>
  </Dialog>

  <div v-if="loading" class="tm-panel tm-empty" role="status">Carregando o teste...</div>
  <div v-else-if="gone" class="tm-panel run-gone" role="alert"><i class="pi pi-ban" aria-hidden="true" /><div><strong>Este teste não existe mais</strong><p>{{ gone }}</p><RouterLink class="tm-btn primary" :to="{ name: 'catalog' }"><i class="pi pi-th-large" aria-hidden="true" /> Voltar ao catálogo</RouterLink></div></div>
  <div v-else-if="error" class="tm-note err" role="alert"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ error }}</span><span class="tm-actions"><button class="tm-btn small" @click="load()">Tentar de novo</button></span></div>

  <template v-else-if="test">
    <!-- o que já foi preenchido no teste, como na tarefa real -->
    <StageHistory :entries="test.history" />

    <!-- preparando / processando -->
    <div v-if="waiting" class="tm-panel tm-empty" role="status"><span class="tm-spinner" aria-hidden="true" /> {{ test.status === 'preparing' ? 'Implantando o teste no motor…' : 'Processando…' }}</div>

    <!-- abrir a solicitação de teste (pronto, falta abrir) -->
    <section v-else-if="test.status === 'ready' && test.startForm" class="tm-panel run-card" aria-label="Abrir solicitação de teste">
      <div class="tm-panel-head"><div><div class="tm-panel-title">Abrir solicitação de teste</div><div class="tm-panel-caption">Etapa "{{ test.startForm.stageName }}": preencha como a pessoa que abre o fluxo. Nada vai para o fluxo real.</div></div></div>
      <div class="run-body"><FormRenderer ref="startRenderer" :schema="test.startForm.schema" :flow-key="flowKey" :version="test.draftVersion" /></div>
      <div class="run-foot"><button class="tm-btn primary" :disabled="busy" @click="startTest"><i class="pi pi-bolt" aria-hidden="true" /> Iniciar teste</button></div>
    </section>

    <!-- etapa atual: o testador conclui como ele mesmo -->
    <template v-else-if="test.status === 'running'">
      <section v-for="t in test.currentTasks" :key="t.id" class="tm-panel run-card" :aria-label="`Etapa atual: ${t.stageName}`">
        <div class="tm-panel-head"><div><div class="tm-panel-title">Etapa atual: {{ t.stageName }}</div><div class="tm-panel-caption">Você conclui esta etapa como você mesmo.</div></div></div>
        <div class="tm-note" style="margin:12px 14px 0"><i class="pi pi-info-circle" aria-hidden="true" /><span>Na vida real iria para <b>{{ wouldText(t.wouldAssignTo) }}</b>.</span></div>
        <div class="run-body"><FormRenderer :ref="(el) => (renderers[t.id] = el as InstanceType<typeof FormRenderer> | null)" :schema="t.schema" :data="t.data" :task-id="t.id" /></div>
        <div class="run-foot"><button class="tm-btn primary" :disabled="busy" @click="completeTask(t)"><i class="pi pi-check" aria-hidden="true" /> Concluir etapa como eu</button></div>
      </section>
      <div v-if="!test.currentTasks.length" class="tm-panel tm-empty">Nenhuma etapa aberta agora.</div>
    </template>

    <!-- integração API simulada: o que seria enviado e a resposta que o testador escolhe -->
    <template v-else-if="test.status === 'paused_ax'">
      <section v-for="j in test.pendingIntegrations ?? []" :key="j.jobId" class="tm-panel run-card" :aria-label="`Integração API: ${j.stageName}`">
        <div class="tm-panel-head"><div><div class="tm-panel-title"><i class="pi pi-cog" aria-hidden="true" /> {{ j.stageName }} · integração API (simulada)</div><div class="tm-panel-caption">Operação: {{ j.operation.label }} ({{ j.operation.axOperation }}). Nada foi enviado à API.</div></div></div>
        <div v-if="j.lastFailure" class="tm-note err" role="alert" style="margin:12px 14px 0"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span><b>Falha simulada ({{ j.lastFailure.type }}):</b> {{ j.lastFailure.message }} Como na vida real: o BPM tenta de novo e, esgotadas as tentativas, a solicitação fica parada nesta etapa até a operação ser reprocessada. Não existe um caminho de erro no fluxo.</span></div>
        <div class="run-body ax-grid">
          <div>
            <h3>O que seria enviado</h3>
            <dl class="tm-kv"><template v-for="i in j.input" :key="i.key"><dt>{{ i.label }}</dt><dd>{{ valueText(i.value) }}</dd></template></dl>
            <p v-if="!j.input.length" class="tm-muted">Sem dados de entrada.</p>
          </div>
          <div>
            <h3>Resposta simulada</h3>
            <div v-for="o in j.outputs" :key="o.key" class="tm-field">
              <label :for="`ax-${j.jobId}-${o.key}`" :title="`Campo técnico: ${o.key}`">{{ o.label }}</label>
              <select v-if="o.type === 'boolean'" :id="`ax-${j.jobId}-${o.key}`" v-model="answerOf(j)[o.key]"><option :value="true">Sim</option><option :value="false">Não</option></select>
              <input v-else :id="`ax-${j.jobId}-${o.key}`" v-model="answerOf(j)[o.key]" :type="o.type === 'number' ? 'number' : 'text'" />
            </div>
            <p v-if="!j.outputs.length" class="tm-muted">Esta operação não devolve campos.</p>
          </div>
        </div>
        <div class="run-foot ax-foot">
          <details class="ax-fail">
            <summary class="tm-btn small"><i class="pi pi-exclamation-triangle" aria-hidden="true" /> Simular falha…</summary>
            <div class="tm-field"><label :for="`axf-${j.jobId}`">Tipo</label>
              <select :id="`axf-${j.jobId}`" :value="failureOf(j).type" @change="pickFailureType(j, ($event.target as HTMLSelectElement).value)"><option v-for="f in test.failureTypes ?? []" :key="f.type" :value="f.type">{{ f.label }}</option></select></div>
            <div class="tm-field"><label :for="`axm-${j.jobId}`">Mensagem</label><input :id="`axm-${j.jobId}`" v-model="failureOf(j).message" /></div>
            <button class="tm-btn small" :disabled="busy" @click="failAx(j)"><i class="pi pi-exclamation-circle" aria-hidden="true" /> Simular esta falha</button>
          </details>
          <button class="tm-btn primary" :disabled="busy" @click="resolveAx(j)"><i class="pi pi-check" aria-hidden="true" /> {{ j.lastFailure ? 'Tentar de novo com esta resposta' : 'Continuar com esta resposta' }}</button>
        </div>
      </section>
      <div v-if="!(test.pendingIntegrations ?? []).length" class="tm-panel tm-empty">Aguardando uma integração.</div>
    </template>

    <!-- etapa de espera: o testador avança o tempo -->
    <section v-else-if="test.status === 'waiting_timer'" class="tm-panel run-card" aria-label="Etapa de espera">
      <div class="tm-panel-head"><div><div class="tm-panel-title"><i class="pi pi-clock" aria-hidden="true" /> {{ test.waitingTimer?.stageName ?? 'Espera' }}</div><div class="tm-panel-caption">Aguardando o prazo<template v-if="test.waitingTimer"> (vence em {{ fmtDateTime(test.waitingTimer.dueAt) }})</template>. No teste você pode avançar o tempo.</div></div></div>
      <div class="run-foot"><button class="tm-btn primary" :disabled="busy" @click="advanceTimer"><i class="pi pi-forward" aria-hidden="true" /> Avançar o tempo</button></div>
    </section>

    <!-- falha: o teste parou -->
    <div v-else-if="test.status === 'failed'" class="tm-note err" role="alert">
      <i class="pi pi-exclamation-triangle" aria-hidden="true" />
      <span><template v-if="test.error?.stageKey"><b>O teste parou na etapa "{{ test.error.stageKey }}".</b> </template>{{ test.error?.message || 'O teste falhou.' }}</span>
      <span class="tm-actions"><button v-if="test.error?.stageKey" class="tm-btn small" @click="fixStage"><i class="pi pi-pencil" aria-hidden="true" /> Corrigir a etapa no editor</button></span>
    </div>

    <!-- encerrado -->
    <div v-else-if="test.status === 'stopped'" class="tm-note warn" role="status"><i class="pi pi-stop-circle" aria-hidden="true" /><span>{{ test.error?.code === 'expired' ? (test.error.message || 'Este teste foi removido por ter passado de 14 dias.') : test.draftChangedSince ? STOP_TEXT : 'Este teste foi encerrado.' }}</span></div>

    <!-- concluído: resumo -->
    <section v-else-if="test.status === 'completed'" class="tm-panel run-card" aria-label="Teste concluído">
      <div class="tm-panel-head"><div><div class="tm-panel-title"><i class="pi pi-check-circle" style="color:var(--green)" aria-hidden="true" /> Teste concluído</div><div class="tm-panel-caption">{{ test.result ? `Resultado: ${test.result}. ` : '' }}{{ test.completedStages.length }} {{ test.completedStages.length === 1 ? 'etapa percorrida' : 'etapas percorridas' }}{{ test.endedAt ? ` · terminou às ${fmtTime(test.endedAt)}` : '' }}</div></div></div>
      <ol class="path">
        <li v-for="s in test.completedStages" :key="s.taskId"><b>{{ s.stageName }}</b> <span class="tm-muted">· {{ fmtTime(s.completedAt) }}<template v-if="s.actedAsTester"> · concluída por você</template></span></li>
      </ol>
      <div v-if="test.coverage" class="coverage">
        <h3>O que o teste cobriu</h3>
        <p>{{ test.coverage.visited.length }} {{ test.coverage.visited.length === 1 ? 'etapa visitada' : 'etapas visitadas' }} · {{ test.coverage.emails }} {{ test.coverage.emails === 1 ? 'e-mail interceptado' : 'e-mails interceptados' }}</p>
        <template v-if="test.coverage.notVisited.length">
          <p><b>Caminhos não percorridos</b> (etapas que este teste não alcançou):</p>
          <ul><li v-for="s in test.coverage.notVisited" :key="s.stageKey">{{ s.stageName }}</li></ul>
        </template>
        <p v-else class="tm-muted">Todas as etapas e finais do fluxo foram alcançados.</p>
      </div>
      <div class="run-foot">
        <button class="tm-btn" @click="backToEditor"><i class="pi pi-angle-left" aria-hidden="true" /> Voltar ao editor</button>
        <button class="tm-btn" @click="testAgain"><i class="pi pi-bolt" aria-hidden="true" /> Testar de novo</button>
        <button v-if="session.can?.('publish')" class="tm-btn primary" @click="publishDraft"><i class="pi pi-send" aria-hidden="true" /> Publicar o rascunho v{{ test.draftVersion }}</button>
      </div>
    </section>

    <TestFlowCard v-if="version && typeof xml === 'string'" :flow-key="flowKey" :version="version.version" :xml="xml" :active="active" :completed="completed" :end-element="endElement" :current-stage="test.currentTasks[0]?.stageName ?? test.pendingIntegrations?.[0]?.stageName ?? test.waitingTimer?.stageName" :changed-since="test.draftChangedSince" :start-collapsed="isReady" />

    <!-- linha do tempo -->
    <div class="tm-tabbar"><button class="tm-tab active" aria-current="true">Linha do tempo</button></div>
    <section v-if="test.timeline.length" class="tm-panel run-card" aria-label="Linha do tempo do teste">
      <ul class="timeline">
        <li v-for="(e, i) in [...test.timeline].reverse()" :key="i"><time :datetime="e.at">{{ fmtDateTime(e.at) }}</time><span><i v-if="e.kind === 'decision_table.evaluated'" class="pi pi-table" style="margin-right:6px" title="Regra de decisão" aria-hidden="true" />{{ e.summary }}<button v-if="e.kind === 'email' && e.ref" class="tm-link-btn" style="margin-left:8px" @click="openEmail(e.ref)"><i class="pi pi-envelope" aria-hidden="true" /> Ver e-mail</button></span></li>
      </ul>
    </section>
  </template>
</template>

<style scoped>
.run-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin: 14px 0; }
.run-title { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; min-width: 0; }
.run-title h1 { margin: 0; min-width: 0; overflow-wrap: anywhere; }
.run-card { margin-bottom: 14px; }
.email-body { margin: 0; padding: 12px; max-height: 320px; overflow: auto; white-space: pre-wrap; word-break: break-word; font: inherit; font-size: 12px; background: #fafbfc; border: 1px solid #e9eef2; border-radius: 8px; }
.coverage { padding: 0 14px 14px; font-size: 13px; }
.coverage h3 { margin: 0 0 6px; font-size: 13px; }
.coverage p { margin: 4px 0; }
.coverage ul { margin: 4px 0 0; padding-left: 20px; }
.ax-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
.ax-grid h3 { margin: 0 0 8px; font-size: 13px; }
@media (max-width: 760px) { .ax-grid { grid-template-columns: 1fr; } }
.ax-foot { justify-content: space-between; align-items: flex-start; flex-wrap: wrap; }
.ax-fail summary { list-style: none; display: inline-flex; width: fit-content; }
.ax-fail summary::-webkit-details-marker { display: none; }
.ax-fail[open] summary { margin-bottom: 10px; }
.ax-fail { max-width: 360px; }
.run-gone { display: flex; gap: 16px; align-items: flex-start; padding: 24px; }
.run-gone > i { font-size: 22px; color: #5a3d86; }
.run-gone p { margin: 6px 0 14px; color: #526677; }
.danger-solid { color: #fff; background: var(--red); border-color: var(--red); }
.run-body { padding: 14px; }
.run-foot { display: flex; justify-content: flex-end; gap: 8px; padding: 12px 14px; border-top: 1px solid #edf1f4; }
.path { margin: 0; padding: 14px 14px 14px 34px; font-size: 13px; display: flex; flex-direction: column; gap: 6px; }
.timeline { list-style: none; margin: 0; padding: 6px 14px 12px; }
.timeline li { display: flex; gap: 12px; padding: 7px 0; border-top: 1px solid #edf1f4; font-size: 12px; }
.timeline li:first-child { border-top: 0; }
.timeline time { flex: none; width: 110px; color: #667788; }
.tm-spinner.small { width: 10px; height: 10px; border-width: 2px; }
@media (max-width: 560px) { .timeline li { flex-direction: column; gap: 2px; } .timeline time { width: auto; } }
</style>
