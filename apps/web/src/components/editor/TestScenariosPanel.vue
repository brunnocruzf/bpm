<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import Dialog from 'primevue/dialog'
import { api, errorMessage } from '@/api/http'
import type { DraftTestSummary, TestScenario, TestScenarioList } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'

const props = defineProps<{ flowKey: string; tests: DraftTestSummary[]; editable: boolean }>()
const notify = useNotify()
const list = ref<TestScenarioList | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)
const working = ref(false)
const dialog = ref(false)
const name = ref('')
const testId = ref('')
let timer: number | undefined

const statusLabel = (s: TestScenario) => ({ never: 'Nunca executado', running: 'Executando', passed: 'Passou', failed: 'Falhou', outdated: 'Desatualizado', error: 'Erro' }[s.situation])
const statusTone = (s: TestScenario) => ({ never: 'neutral', running: 'amber', passed: 'green', failed: 'red', outdated: 'neutral', error: 'red' }[s.situation])
// só testes que já têm número (T-0004) entram na lista: o id cru não é para o usuário
const openTests = computed(() => props.tests.filter((t) => t.displayNumber && !['completed', 'stopped', 'failed'].includes(t.status)))

async function load(quiet = false) {
  if (!quiet) loading.value = true
  error.value = null
  try { list.value = await api<TestScenarioList>(`/definitions/${props.flowKey}/test-scenarios`) }
  catch (e) { error.value = errorMessage(e) }
  finally { loading.value = false }
  schedule()
}
function schedule() {
  window.clearTimeout(timer)
  if (list.value?.running) timer = window.setTimeout(() => void load(true), 2500)
}
async function run() {
  working.value = true
  try { list.value = await api<TestScenarioList>(`/definitions/${props.flowKey}/test-scenarios/run`, { method: 'POST', body: {} }); notify.success('Reexecução dos cenários iniciada.') }
  catch (e) { notify.error(e) }
  finally { working.value = false; schedule() }
}
async function save() {
  if (!testId.value || name.value.trim().length < 3) return
  working.value = true
  try {
    await api(`/definitions/${props.flowKey}/test-scenarios`, { method: 'POST', body: { testId: testId.value, name: name.value.trim() } })
    dialog.value = false; name.value = ''; testId.value = ''
    notify.success('Cenário salvo.')
    await load()
  } catch (e) { notify.error(e) }
  finally { working.value = false }
}
async function accept(s: TestScenario) {
  if (!s.run || s.situation !== 'failed') return
  working.value = true
  try { await api(`/definitions/${props.flowKey}/test-scenarios/${s.id}/accept`, { method: 'POST' }); notify.success('Caminho do teste adotado como esperado.'); await load() }
  catch (e) { notify.error(e) }
  finally { working.value = false }
}
async function remove(s: TestScenario) {
  if (!window.confirm(`Excluir o cenário "${s.name}"?`)) return
  working.value = true
  try { await api(`/definitions/${props.flowKey}/test-scenarios/${s.id}`, { method: 'DELETE' }); notify.success('Cenário excluído.'); await load() }
  catch (e) { notify.error(e) }
  finally { working.value = false }
}
async function setBlock(value: boolean) {
  try { await api(`/flows/${props.flowKey}`, { method: 'PATCH', body: { blockPublishOnFailingScenarios: value } }); if (list.value) list.value.blockPublishOnFailingScenarios = value }
  catch (e) { notify.error(e) }
}
onMounted(() => void load())
onBeforeUnmount(() => window.clearTimeout(timer))
</script>

<template>
  <section class="tm-panel scenario-panel" aria-label="Cenários de teste">
    <div class="tm-panel-head">
      <div><div class="tm-panel-title">Cenários de teste <span v-if="list" class="tm-tab-count">{{ list.summary.total }}</span></div><div class="tm-panel-caption">Reexecute caminhos esperados contra o rascunho sem criar solicitações reais.</div></div>
      <div class="tm-actions">
        <button v-if="editable && openTests.length" class="tm-btn small" @click="dialog = true"><i class="pi pi-bookmark" /> Guardar teste como cenário</button>
        <button v-if="list?.summary.total" class="tm-btn small primary" :disabled="working || list.running" @click="run"><i class="pi pi-replay" /> {{ list?.running ? 'Executando…' : 'Reexecutar cenários' }}</button>
      </div>
    </div>
    <div v-if="list" class="scenario-summary">
      <span class="tm-pill green">{{ list.summary.passed }} passaram</span><span class="tm-pill red">{{ list.summary.failed }} falharam</span><span class="tm-pill neutral">{{ list.summary.outdated }} desatualizados</span><span class="tm-muted">{{ list.summary.never }} nunca executados</span>
      <label v-if="editable" class="scenario-block"><input type="checkbox" :checked="list.blockPublishOnFailingScenarios" @change="setBlock(($event.target as HTMLInputElement).checked)" /> bloquear publicação se houver cenário falhando</label>
    </div>
    <div v-if="loading" class="tm-empty" role="status">Carregando os cenários...</div>
    <div v-else-if="error" class="tm-note err" role="alert">{{ error }} <button class="tm-btn small" @click="load()">Tentar de novo</button></div>
    <div v-else-if="!list?.data.length" class="tm-empty"><strong>Nenhum cenário salvo</strong>Abra um teste e guarde o caminho esperado para acompanhar regressões.</div>
    <div v-else class="tm-table-wrap">
      <table class="tm-table scenarios-table"><thead><tr><th>Nome</th><th>Situação</th><th>Esperado</th><th>Última execução</th><th /></tr></thead>
        <tbody><tr v-for="scenario in list.data" :key="scenario.id">
          <td><b>{{ scenario.name }}</b><div class="tm-muted">{{ scenario.steps }} etapas · criado em {{ fmtDateTime(scenario.createdAt) }}</div></td>
          <td><span class="tm-pill" :class="statusTone(scenario)">{{ statusLabel(scenario) }}</span><div v-if="scenario.run?.message" class="tm-hint">{{ scenario.run.message }}</div></td>
          <td>{{ scenario.expected.summary }}<div v-if="scenario.run?.divergesAt !== null && scenario.run?.divergesAt !== undefined" class="tm-hint">Diferença no passo {{ scenario.run.divergesAt + 1 }}</div></td>
          <td>{{ scenario.run?.actualResult ?? '—' }}<div v-if="scenario.run?.progress?.total" class="tm-hint">{{ scenario.run.progress.done }}/{{ scenario.run.progress.total }}</div></td>
          <td class="scenario-actions"><button v-if="scenario.situation === 'failed'" class="tm-btn small" :disabled="working" @click="accept(scenario)">Atualizar caminho</button><button class="tm-btn small icon danger" :disabled="working" aria-label="Excluir cenário" @click="remove(scenario)"><i class="pi pi-trash" /></button></td>
        </tr></tbody>
      </table>
    </div>
  </section>
  <Dialog v-model:visible="dialog" modal header="Guardar teste como cenário" :style="{ width: 'min(520px, 96vw)' }">
    <div class="tm-field"><label for="scenario-test">Teste aberto</label><select id="scenario-test" v-model="testId"><option value="">Selecione</option><option v-for="test in openTests" :key="test.id" :value="test.id">{{ test.displayNumber }} · {{ fmtDateTime(test.createdAt) }}</option></select></div>
    <div class="tm-field"><label for="scenario-name">Nome do cenário</label><input id="scenario-name" v-model="name" minlength="3" maxlength="120" placeholder="Ex.: Solicitação aprovada" /></div>
    <div v-if="list" class="tm-hint">Você tem {{ list.summary.total }} de {{ list.limit }} cenários neste fluxo.</div>
    <template #footer><button class="tm-btn" @click="dialog = false">Cancelar</button><button class="tm-btn primary" :disabled="working || !testId || name.trim().length < 3" @click="save">Guardar cenário</button></template>
  </Dialog>
</template>

<style scoped>
.scenario-summary { display: flex; align-items: center; flex-wrap: wrap; gap: 7px; padding: 0 14px 12px; }
.scenario-block { margin-left: auto; font-size: 12px; color: var(--muted); }
.scenario-actions { white-space: nowrap; text-align: right; }
.scenario-actions .tm-btn + .tm-btn { margin-left: 6px; }
@media (max-width: 700px) { .scenario-block { width: 100%; margin-left: 0; } }
</style>
