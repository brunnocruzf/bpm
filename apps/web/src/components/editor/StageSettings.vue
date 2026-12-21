<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api } from '@/api/http'
import type { DecisionTableSummary, DecisionTableDetail } from '@/components/decision/types'
import { loadPublishedDecisionTable } from '@/components/decision/published'
import MultiSelect from 'primevue/multiselect'
import type { AssignmentMode, Condition, FieldInfo, Stage, StageType, StageVisibility, UserFieldInfo, VirtualField } from '@/api/types'
import { STAGE_TYPE_LABELS } from '@/composables/format'
import { useSession } from '@/stores/session'
import DeadlineReminders from './DeadlineReminders.vue'
import RoutingEditor from './RoutingEditor.vue'
import StageNotification from './StageNotification.vue'
import StageVisibilitySettings from './StageVisibilitySettings.vue'
import MultiApprovalSettings from '@/components/approval/MultiApprovalSettings.vue'
import CallFlowSettings from '@/components/callflow/CallFlowSettings.vue'

const props = defineProps<{ stage: Stage; stages: Stage[]; fields: FieldInfo[]; virtualFields?: VirtualField[]; flowKey?: string; userFields?: UserFieldInfo[]; editable: boolean; isOpening: boolean; apiBase?: string; calendarId?: string | null }>()
const emit = defineEmits<{
  update: [attrs: Record<string, unknown>]
  delete: []
  openForm: []
  transitions: [t: { target: string; condition: Condition | null; isDefault: boolean; label: string | null }[]]
}>()
const session = useSession()

const name = ref('')
const description = ref('')
const config = ref<Record<string, any>>({})
let nameTimer: number | undefined
let descTimer: number | undefined

watch(() => props.stage.key, () => {
  name.value = props.stage.name
  description.value = props.stage.description ?? ''
  config.value = JSON.parse(JSON.stringify(props.stage.config ?? {}))
}, { immediate: true })
watch(() => props.stage.config, (c) => { config.value = JSON.parse(JSON.stringify(c ?? {})) })

const groups = computed(() => session.meta?.groups ?? [])
const dateFields = computed(() => props.fields.filter((f) => f.type === 'datetime'))
const selectedOperation = computed(() => session.meta?.serviceOperations.find((o) => o.key === config.value.operation) ?? null)
const changeableTypes: StageType[] = ['user_task', 'exclusive_gateway', 'parallel_gateway', 'service_task', 'timer']
const assignmentModes: { value: AssignmentMode; label: string }[] = [
  { value: 'group', label: 'Grupo' },
  { value: 'field', label: 'Campo do formulário' },
  { value: 'requester', label: 'Solicitante' },
  { value: 'requester_manager', label: 'Gestor do solicitante' },
  { value: 'decision_table', label: 'Resultado de uma regra de decisão' },
]
const assignmentMode = computed<AssignmentMode>(() => config.value.assignment?.mode ?? 'group')
const assignmentFields = computed<string[]>(() => config.value.assignment?.fields ?? [])
const freeUserFields = computed(() => (props.userFields ?? []).filter((f) => !assignmentFields.value.includes(f.key)))

const isGateway = computed(() => props.stage.type === 'exclusive_gateway')
const decisionTables = ref<DecisionTableSummary[]>([])
const activeDecisionTable = ref<DecisionTableDetail | null>(null)
const publishedDecisionTables = computed(() => decisionTables.value.filter((t) => t.publishedVersion != null))
/** Resultados possíveis da regra publicada (sem repetir), incluindo o da linha padrão ~. */
const decisionResults = computed(() => {
  const t = activeDecisionTable.value
  if (!t) return []
  return t.results ?? []
})

async function loadDecisionTables() {
  try {
    const res = await api<{ data: DecisionTableSummary[] }>('/admin/decision-tables')
    decisionTables.value = res.data || []
  } catch {
    decisionTables.value = []
  }
}
async function loadDecisionTableDetail(id: string) {
  if (!id) { activeDecisionTable.value = null; return }
  try {
    activeDecisionTable.value = await loadPublishedDecisionTable(id)
  } catch {
    activeDecisionTable.value = null
  }
}

const ruleTableId = computed<string | undefined>(() => (isGateway.value ? config.value.decision?.decisionTableId : config.value.assignment?.decisionTableId))
watch(ruleTableId, (id) => {
  if (id) void loadDecisionTableDetail(id)
  else activeDecisionTable.value = null
}, { immediate: true })

onMounted(() => {
  void loadDecisionTables()
})

// N11: aprovação múltipla é uma user_task com config.multiApproval; os aprovadores vêm dela, não de "Quem executa?"
// N12: Chamar fluxo é uma service_task com config.callFlow; não usa operação de integração
const isCall = computed(() => props.stage.type === 'service_task' && !!config.value.callFlow)
const isMulti = computed(() => props.stage.type === 'user_task' && !!config.value.multiApproval)
const laneIsAssignee = computed(() => props.stage.type === 'user_task' && !isMulti.value && assignmentMode.value === 'group')
const deadlineUnit = computed(() => config.value.slaUnit ?? (config.value.slaDays ? 'days' : 'days'))
const deadlineValue = computed<number | null>(() => config.value.slaValue ?? config.value.slaDays ?? null)
const dueTargets = computed(() => props.stages.filter((s) => s.key !== props.stage.key && (s.type === 'user_task' || s.type === 'end')))
const escalation = computed(() => (config.value.escalation ?? []) as { trigger: { mode: 'at_due' | 'business_hours_after'; value?: number }; action: { type: 'notify' | 'reassign' | 'route'; groupKey?: string; targetKey?: string } }[])

function onName() {
  window.clearTimeout(nameTimer)
  nameTimer = window.setTimeout(() => { if (name.value.trim() && name.value !== props.stage.name) emit('update', { name: name.value.trim() }) }, 600)
}
function onDescription() {
  window.clearTimeout(descTimer)
  descTimer = window.setTimeout(() => emit('update', { description: description.value }), 800)
}
function saveConfig() {
  emit('update', { config: config.value })
}
function setConfig(key: string, value: unknown) {
  config.value = { ...config.value, [key]: value }
  saveConfig()
}
function setServiceOperation(operation: string) {
  const next: Record<string, any> = { ...config.value, operation: operation || null }
  if (operation !== config.value.operation) delete next.inputMap
  config.value = next
  saveConfig()
}
// ADR-0029: sem a chave a etapa é visível para todos; "Todos" tira a chave em vez de gravar um valor
function setVisibility(value: StageVisibility | null) {
  if (value) return setConfig('visibility', value)
  const next = { ...config.value }
  delete next.visibility
  config.value = next
  saveConfig()
}
// campos do formulário desta etapa, para definir a resposta fixa registrada ao vencer o prazo
const dueFields = computed(() => (props.fields ?? []).filter((f) => f.stages?.includes(props.stage.key)))
const dueAnswers = computed<Record<string, unknown>>(() => (config.value.dueAnswers as Record<string, unknown> | undefined) ?? {})
function setDueAnswer(key: string, raw: string) {
  const next = { ...dueAnswers.value }
  if (raw === '') delete next[key]
  else next[key] = raw === 'true' ? true : raw === 'false' ? false : raw
  setConfig('dueAnswers', Object.keys(next).length ? next : null)
}
// o restante da regra (excludeFields, requiredUnless) não tem controle na tela e é preservado pelo espalhamento
function setAssignment(patch: Record<string, unknown>) {
  setConfig('assignment', { ...config.value.assignment, ...patch })
}
// valor e unidade vão sempre juntos, num único PATCH; o campo legado slaDays sai da configuração (a API só recebe slaValue + slaUnit)
function saveDeadline(value: number | null, unit: string) {
  const next: Record<string, any> = { ...config.value, slaUnit: unit }
  delete next.slaDays
  // sem prazo a chave sai por inteiro: a API recusa slaValue nulo
  if (value === null) delete next.slaValue
  else next.slaValue = value
  config.value = next
  saveConfig()
}
function setDeadlineValue(raw: string) {
  const n = raw === '' ? null : Math.max(1, Math.round(Number(raw)) || 1)
  saveDeadline(n, deadlineUnit.value)
}
function setDeadlineUnit(unit: string) {
  saveDeadline(deadlineValue.value, unit)
}
// níveis em edição ficam só na tela; a API recebe apenas os completos (grupo ou etapa escolhidos)
type EscalationRule = (typeof escalation.value)[number]
const cloneRules = (rules: EscalationRule[]) => JSON.parse(JSON.stringify(rules)) as EscalationRule[]
const escalationRows = ref<EscalationRule[]>(cloneRules(escalation.value))
const ruleComplete = (r: EscalationRule) =>
  (r.trigger.mode === 'at_due' || (r.trigger.value ?? 0) > 0) && (r.action.type === 'route' ? !!r.action.targetKey : !!r.action.groupKey)
function ruleHint(r: EscalationRule) {
  if (ruleComplete(r)) return null
  if (r.trigger.mode !== 'at_due' && !(r.trigger.value ?? 0)) return 'Informe as horas para ativar este nível'
  return r.action.type === 'route' ? 'Escolha a etapa para ativar este nível' : 'Escolha o grupo para ativar este nível'
}
watch(escalation, (saved) => {
  if (JSON.stringify(escalationRows.value.filter(ruleComplete)) !== JSON.stringify(saved)) escalationRows.value = cloneRules(saved)
})
watch(() => props.stage.key, () => { escalationRows.value = cloneRules(escalation.value) })
function commitEscalation() {
  const done = cloneRules(escalationRows.value.filter(ruleComplete))
  if (JSON.stringify(done) !== JSON.stringify(escalation.value)) setConfig('escalation', done)
}
function setEscalation(index: number, patch: Record<string, unknown>) {
  escalationRows.value = escalationRows.value.map((rule, i) => i === index ? { ...rule, ...patch } as EscalationRule : rule)
  commitEscalation()
}
function addEscalation() {
  escalationRows.value = [...escalationRows.value, { trigger: { mode: 'at_due' }, action: { type: 'notify' } }]
}
function removeEscalation(index: number) {
  escalationRows.value = escalationRows.value.filter((_, i) => i !== index)
  commitEscalation()
}
function setDecision(patch: Record<string, unknown>) {
  setConfig('decision', { ...config.value.decision, mode: 'decision_table', ...patch })
}
function setGatewayMode(mode: string) {
  if (mode === 'decision_table') setDecision({ decisionTableId: '', inputs: {} })
  else setConfig('decision', null)
}
function setAssignmentMode(mode: AssignmentMode) {
  if (mode === 'group') setConfig('assignment', null)
  else setAssignment({ mode, fallbackGroup: config.value.assignment?.fallbackGroup ?? props.stage.lane ?? undefined })
}
function moveAssignmentField(index: number, delta: number) {
  const fields = [...assignmentFields.value]
  fields.splice(index + delta, 0, ...fields.splice(index, 1))
  setAssignment({ fields })
}
function userFieldLabel(key: string) {
  return props.userFields?.find((f) => f.key === key)?.label ?? key
}
</script>

<template>
  <section class="tm-panel settings">
    <div class="tm-panel-head">
      <div><div class="tm-panel-title">Configuração da etapa</div><div class="tm-panel-caption">Quem faz, o que preenche e o que ocorre depois</div></div>
      <button v-if="editable && stage.type !== 'start'" class="tm-btn ghost small danger" @click="emit('delete')"><i class="pi pi-trash" /> Excluir</button>
    </div>
    <div class="tm-panel-body">
      <div class="tm-field">
        <label for="st-name">Nome da etapa <span class="tm-req">*</span></label>
        <input id="st-name" v-model="name" maxlength="120" :disabled="!editable" @input="onName" />
      </div>
      <div class="tm-field">
        <label for="st-type">Tipo de etapa</label>
        <select v-if="changeableTypes.includes(stage.type) && !isMulti && !isCall" id="st-type" :value="stage.type" :disabled="!editable" @change="emit('update', { type: ($event.target as HTMLSelectElement).value })">
          <option v-for="t in changeableTypes" :key="t" :value="t">{{ STAGE_TYPE_LABELS[t] }}</option>
        </select>
        <input v-else id="st-type" :value="isMulti ? 'Aprovação múltipla' : isCall ? 'Chamar fluxo' : STAGE_TYPE_LABELS[stage.type]" disabled />
        <div class="tm-hint">
          <template v-if="isMulti">Várias pessoas respondem ao mesmo formulário; uma regra decide.</template>
          <template v-else-if="isCall">A etapa abre outra solicitação, num fluxo já publicado.</template>
          <template v-else-if="stage.type === 'user_task'">Tarefa humana pede responsável e formulário.</template>
          <template v-else-if="stage.type === 'exclusive_gateway'">Decisão escolhe UM caminho conforme dados de etapas anteriores; não tem formulário.</template>
          <template v-else-if="stage.type === 'parallel_gateway'">Divide em trilhas simultâneas ou sincroniza trilhas (várias entradas).</template>
          <template v-else-if="stage.type === 'service_task'">Executada automaticamente pelo worker de integrações (API).</template>
          <template v-else-if="stage.type === 'timer'">Aguarda um prazo ou uma data informada em formulário.</template>
          <template v-else-if="stage.type === 'start'">Ponto de partida. A primeira tarefa humana após o início é o formulário de abertura (botão "Iniciar").</template>
          <template v-else>Encerra o caminho com um resultado de negócio.</template>
        </div>
      </div>

      <template v-if="isGateway">
        <div class="tm-field">
          <label for="st-gw-mode">Como decide?</label>
          <select id="st-gw-mode" :value="config.decision?.mode === 'decision_table' ? 'decision_table' : 'conditions'" :disabled="!editable" @change="setGatewayMode(($event.target as HTMLSelectElement).value)">
            <option value="conditions">Pelas condições dos caminhos</option>
            <option value="decision_table">Pelo resultado de uma regra de decisão</option>
          </select>
        </div>
        <template v-if="config.decision?.mode === 'decision_table'">
          <div class="tm-field">
            <label for="st-gw-table">Regra de decisão <span class="tm-req">*</span></label>
            <select id="st-gw-table" :value="config.decision?.decisionTableId ?? ''" :disabled="!editable" @change="setDecision({ decisionTableId: ($event.target as HTMLSelectElement).value, inputs: {} })">
              <option value="">Selecione uma regra...</option>
              <option v-for="dt in publishedDecisionTables" :key="dt.id" :value="dt.id">{{ dt.name }}</option>
            </select>
            <div v-if="activeDecisionTable?.publishedVersion" class="tm-hint">Usa sempre a versão publicada. Hoje: v{{ activeDecisionTable.publishedVersion }}.</div>
            <div v-else class="tm-hint">Só aparecem regras com versão publicada.</div>
          </div>
          <template v-if="activeDecisionTable">
            <div v-for="inp in activeDecisionTable.inputs" :key="inp.key" class="tm-field">
              <label>{{ inp.label }} — de qual campo <span class="tm-req">*</span></label>
              <select :value="config.decision?.inputs?.[inp.key] ?? ''" :disabled="!editable" @change="setDecision({ inputs: { ...(config.decision?.inputs ?? {}), [inp.key]: ($event.target as HTMLSelectElement).value } })">
                <option value="">Selecione o campo do formulário...</option>
                <option v-for="f in fields" :key="f.key" :value="f.key">{{ f.label }}</option>
              </select>
            </div>
            <div class="tm-hint">O teste do rascunho usa a versão publicada da regra, não o rascunho dela.</div>
            <div class="tm-hint">Em «O que ocorre depois?», cada caminho escolhe o campo «Resultado da regra» e um dos resultados: {{ decisionResults.join(', ') }}. O caminho «Caso contrário» vale para o que não tiver caminho.</div>
          </template>
        </template>
      </template>

      <MultiApprovalSettings v-if="isMulti" :config="config.multiApproval" :groups="groups" :fields="fields" :user-fields="userFields" :editable="editable" @update="(c) => setConfig('multiApproval', c)" />

      <template v-if="stage.type === 'user_task' && !isMulti">
        <div class="tm-field" data-tour="etapa-quem-executa" :data-tour-group="session.groupName(stage.lane)">
          <label for="st-who">Quem executa? <span class="tm-req">*</span></label>
          <select id="st-who" :value="assignmentMode" :disabled="!editable || isOpening" @change="setAssignmentMode(($event.target as HTMLSelectElement).value as AssignmentMode)">
            <option v-for="m in assignmentModes" :key="m.value" :value="m.value">{{ m.label }}</option>
          </select>
          <div v-if="isOpening" class="tm-hint">A etapa de abertura é preenchida pelo solicitante: o grupo define quem pode abrir.</div>
          <div v-else-if="assignmentMode !== 'group'" class="tm-hint">A tarefa vai só para esta pessoa, e o grupo da raia não a vê. O sistema define o responsável ao criar a tarefa.</div>
        </div>
        
        <!-- N13: Resultado de uma regra de decisão -->
        <template v-if="assignmentMode === 'decision_table'">
          <div class="tm-field">
            <label for="st-decision-table">Regra de decisão <span class="tm-req">*</span></label>
            <select
              id="st-decision-table"
              :value="config.assignment?.decisionTableId ?? ''"
              :disabled="!editable"
              @change="setAssignment({ decisionTableId: ($event.target as HTMLSelectElement).value, inputs: {}, resultGroupMap: {} })"
            >
              <option value="">Selecione uma regra...</option>
              <option v-for="dt in publishedDecisionTables" :key="dt.id" :value="dt.id">{{ dt.name }}</option>
            </select>
            <div v-if="activeDecisionTable?.publishedVersion" class="tm-hint">Usa sempre a versão publicada. Hoje: v{{ activeDecisionTable.publishedVersion }}.</div>
            <div v-else class="tm-hint">Só aparecem regras com versão publicada.</div>
          </div>

          <template v-if="activeDecisionTable">
            <div v-for="inp in activeDecisionTable.inputs" :key="inp.key" class="tm-field">
              <label>{{ inp.label }} — de qual campo <span class="tm-req">*</span></label>
              <select
                :value="config.assignment?.inputs?.[inp.key] ?? ''"
                :disabled="!editable"
                @change="setAssignment({ inputs: { ...(config.assignment?.inputs ?? {}), [inp.key]: ($event.target as HTMLSelectElement).value } })"
              >
                <option value="">Selecione o campo do formulário...</option>
                <option v-for="f in fields" :key="f.key" :value="f.key">{{ f.label }}</option>
              </select>
            </div>

            <div class="tm-field">
              <label>O resultado «{{ activeDecisionTable.output.label }}» vira o grupo</label>
              <div v-for="res in decisionResults" :key="res" style="display:flex;align-items:center;gap:8px;margin-bottom:6px">
                <span style="min-width:140px;font-size:13px">{{ res }} →</span>
                <select
                  :value="config.assignment?.resultGroupMap?.[res] ?? ''"
                  :disabled="!editable"
                  @change="setAssignment({ resultGroupMap: { ...(config.assignment?.resultGroupMap ?? {}), [res]: ($event.target as HTMLSelectElement).value } })"
                >
                  <option value="">Selecione o grupo...</option>
                  <option v-for="g in groups" :key="g.key" :value="g.key">{{ g.name }}</option>
                </select>
              </div>
              <div class="tm-hint">Cada resultado precisa apontar para um grupo existente.</div>
            </div>
          </template>
        </template>

        <div v-if="assignmentMode === 'field'" class="tm-field">
          <label for="st-who-field">Campos que definem o responsável <span class="tm-req">*</span></label>
          <ol v-if="assignmentFields.length" class="who-list">
            <li v-for="(key, i) in assignmentFields" :key="key">
              <span>{{ userFieldLabel(key) }}</span>
              <template v-if="editable">
                <button class="tm-btn ghost small" type="button" :disabled="i === 0" aria-label="Subir" @click="moveAssignmentField(i, -1)"><i class="pi pi-arrow-up" /></button>
                <button class="tm-btn ghost small" type="button" :disabled="i === assignmentFields.length - 1" aria-label="Descer" @click="moveAssignmentField(i, 1)"><i class="pi pi-arrow-down" /></button>
                <button class="tm-btn ghost small" type="button" aria-label="Remover" @click="setAssignment({ fields: assignmentFields.filter((f) => f !== key) })"><i class="pi pi-times" /></button>
              </template>
            </li>
          </ol>
          <select id="st-who-field" :value="''" :disabled="!editable || !freeUserFields.length" @change="setAssignment({ fields: [...assignmentFields, ($event.target as HTMLSelectElement).value] })">
            <option value="">{{ (userFields ?? []).length ? 'Adicionar campo...' : 'Nenhum campo disponível' }}</option>
            <option v-for="f in freeUserFields" :key="f.key" :value="f.key">{{ f.label }}</option>
          </select>
          <div class="tm-hint">O primeiro preenchido vence. Só aparecem campos de consulta de colaborador em que o usuário é confirmado pelo servidor, nunca valores digitados.</div>
          <div v-if="!userFields?.length" class="tm-hint who-empty">Este fluxo ainda não tem campo que identifique um usuário. Em uma etapa anterior, abra a consulta de colaborador e, em "Preencher campos com o resultado", ligue "ID do colaborador" ou "ID do gestor imediato" a uma chave nova, sem criar campo no formulário.</div>
        </div>
        <div v-if="assignmentMode !== 'group'" class="tm-field">
          <label for="st-who-fallback">Grupo de contingência <span class="tm-req">*</span></label>
          <select id="st-who-fallback" :value="config.assignment?.fallbackGroup ?? ''" :disabled="!editable" @change="setAssignment({ fallbackGroup: ($event.target as HTMLSelectElement).value || undefined })">
            <option value="">Selecione o grupo...</option>
            <option v-for="g in groups" :key="g.key" :value="g.key">{{ g.name }}</option>
          </select>
          <div class="tm-hint">Recebe a tarefa quando o responsável não puder executá-la (inativo, sem permissão ou impedido pela regra).</div>
        </div>
        <label v-if="assignmentMode === 'field' || assignmentMode === 'requester_manager'" class="who-check">
          <input type="checkbox" :checked="!!config.assignment?.excludeRequester" :disabled="!editable" @change="setAssignment({ excludeRequester: ($event.target as HTMLInputElement).checked })" />
          <span>Não permitir o solicitante</span>
        </label>
      </template>

      <div v-if="['user_task', 'service_task', 'start', 'end', 'exclusive_gateway', 'parallel_gateway', 'timer'].includes(stage.type)" class="tm-field">
        <label for="st-lane">{{ laneIsAssignee ? 'Grupo responsável' : 'Raia no diagrama' }} <span v-if="laneIsAssignee" class="tm-req">*</span></label>
        <select id="st-lane" :value="stage.lane ?? ''" :disabled="!editable" @change="emit('update', { lane: ($event.target as HTMLSelectElement).value || null })">
          <option value="">{{ laneIsAssignee ? 'Selecione o grupo...' : 'Automática (herda da etapa vizinha)' }}</option>
          <option v-for="g in groups" :key="g.key" :value="g.key">{{ g.name }}</option>
        </select>
      </div>

      <template v-if="stage.type === 'user_task'">
        <div class="tm-field">
          <label for="st-desc">Instrução para o usuário</label>
          <textarea id="st-desc" v-model="description" :disabled="!editable" placeholder="Explique o que deve ser feito nesta etapa..." @input="onDescription" />
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
          <div class="tm-field full-row" data-tour="etapa-prazo">
            <label for="st-sla">Prazo</label>
            <div class="deadline-row">
              <input id="st-sla" type="number" min="1" :value="config.slaValue ?? config.slaDays ?? ''" :disabled="!editable" @change="setDeadlineValue(($event.target as HTMLInputElement).value)" />
              <select id="st-sla-unit" :value="deadlineUnit" :disabled="!editable" @change="setDeadlineUnit(($event.target as HTMLSelectElement).value)">
                <option value="hours">Horas</option>
                <option value="days">Dias</option>
                <option value="business_hours">Horas úteis</option>
                <option value="business_days">Dias úteis</option>
              </select>
            </div>
            <div v-if="['business_hours', 'business_days'].includes(deadlineUnit) && !props.calendarId" class="tm-note warn" style="margin-top:8px"><i class="pi pi-calendar" aria-hidden="true" /><span>Associe um calendário ao fluxo para usar prazos em dias ou horas úteis na etapa “{{ stage.name }}”.</span></div>
            <div v-if="deadlineValue && ((deadlineUnit === 'hours' || deadlineUnit === 'business_hours') && (deadlineValue < 1 || deadlineValue > 8760) || (deadlineUnit === 'days' || deadlineUnit === 'business_days') && (deadlineValue < 1 || deadlineValue > 365))" class="tm-hint" style="color:var(--red)">O prazo da etapa “{{ stage.name }}” deve ser de 1 a 8.760 horas ou de 1 a 365 dias.</div>
            <div class="tm-hint">O prazo é calculado ao criar a tarefa; mudanças posteriores no calendário não alteram tarefas já abertas.</div>
          </div>
          <DeadlineReminders :config="config.reminders" :editable="editable" :deadline="{ value: deadlineValue, unit: deadlineUnit }" :preview-base="apiBase && !isOpening ? `${apiBase}/stages/${stage.key}` : undefined" @save="(v) => setConfig('reminders', v)" />
          <div class="tm-field full-row">
            <label for="st-on-due">Ao vencer o prazo</label>
            <select id="st-on-due" :value="config.onDue ?? 'none'" :disabled="!editable" @change="setConfig('onDue', ($event.target as HTMLSelectElement).value)">
              <option value="none">Não fazer nada</option>
              <option value="route">Seguir uma rota</option>
              <option value="auto_complete">Concluir com resposta fixa</option>
            </select>
            <div v-if="config.onDue === 'route' || config.onDue === 'auto_complete'" class="tm-field nested">
              <label for="st-due-target">Destino no mesmo fluxo (tarefa humana ou fim do fluxo)</label>
              <select id="st-due-target" :value="config.dueTargetKey ?? ''" :disabled="!editable" @change="setConfig('dueTargetKey', ($event.target as HTMLSelectElement).value || null)">
                <option value="">Selecione...</option>
                <option v-for="target in dueTargets" :key="target.key" :value="target.key">{{ target.type === 'end' ? 'Fim do fluxo' : target.name }}</option>
              </select>
              <div v-if="config.onDue === 'auto_complete'" class="tm-hint">A resposta fixa será registrada pelo sistema nesta etapa, sem sair deste fluxo. Informe abaixo o valor de cada campo do formulário; os obrigatórios precisam de resposta.</div>
              <div v-if="config.onDue === 'auto_complete'" class="due-answers">
                <div v-if="!dueFields.length" class="tm-hint">O formulário desta etapa ainda não tem campos para responder.</div>
                <div v-for="f in dueFields" :key="f.key" class="tm-field due-answer">
                  <label :for="`st-due-ans-${f.key}`">{{ f.label }}</label>
                  <select v-if="f.values?.length" :id="`st-due-ans-${f.key}`" :value="String(dueAnswers[f.key] ?? '')" :disabled="!editable" @change="setDueAnswer(f.key, ($event.target as HTMLSelectElement).value)">
                    <option value="">Sem resposta</option>
                    <option v-for="v in f.values" :key="v.value" :value="v.value">{{ v.label }}</option>
                  </select>
                  <select v-else-if="f.type === 'checkbox'" :id="`st-due-ans-${f.key}`" :value="dueAnswers[f.key] === undefined ? '' : String(dueAnswers[f.key])" :disabled="!editable" @change="setDueAnswer(f.key, ($event.target as HTMLSelectElement).value)">
                    <option value="">Sem resposta</option><option value="true">Sim</option><option value="false">Não</option>
                  </select>
                  <input v-else :id="`st-due-ans-${f.key}`" :value="String(dueAnswers[f.key] ?? '')" :disabled="!editable" placeholder="Valor registrado ao vencer" @change="setDueAnswer(f.key, ($event.target as HTMLInputElement).value)" />
                </div>
              </div>
            </div>
          </div>
          <div class="tm-field escalation-block">
            <label>Escalonamento <span class="tm-muted">(até 3 níveis)</span></label>
            <div v-for="(rule, index) in escalationRows" :key="index">
              <div class="escalation-row">
              <select :value="rule.trigger.mode" :disabled="!editable" aria-label="Momento do escalonamento" @change="setEscalation(index, { trigger: { ...rule.trigger, mode: ($event.target as HTMLSelectElement).value } })">
                <option value="at_due">Ao vencer</option><option value="business_hours_after">Após horas úteis</option>
              </select>
              <input v-if="rule.trigger.mode === 'business_hours_after'" type="number" min="1" :value="rule.trigger.value ?? ''" placeholder="Horas" aria-label="Horas úteis após vencer" :disabled="!editable" @change="setEscalation(index, { trigger: { ...rule.trigger, value: Number(($event.target as HTMLInputElement).value) || undefined } })" />
              <select :value="rule.action.type" :disabled="!editable" aria-label="Ação do escalonamento" @change="setEscalation(index, { action: { ...rule.action, type: ($event.target as HTMLSelectElement).value } })">
                <option value="notify">Notificar grupo</option><option value="reassign">Reatribuir grupo</option><option value="route">Encaminhar etapa</option>
              </select>
              <select v-if="rule.action.type !== 'route'" :value="rule.action.groupKey ?? ''" :disabled="!editable" aria-label="Grupo do escalonamento" @change="setEscalation(index, { action: { ...rule.action, groupKey: ($event.target as HTMLSelectElement).value || undefined } })">
                <option value="">Selecione o grupo...</option><option v-for="g in groups" :key="g.key" :value="g.key">{{ g.name }}</option>
              </select>
              <select v-else :value="rule.action.targetKey ?? ''" :disabled="!editable" aria-label="Destino do escalonamento" @change="setEscalation(index, { action: { ...rule.action, targetKey: ($event.target as HTMLSelectElement).value || undefined } })">
                <option value="">Selecione a etapa...</option><option v-for="target in dueTargets" :key="target.key" :value="target.key">{{ target.type === 'end' ? 'Fim do fluxo' : target.name }}</option>
              </select>
              <button class="tm-btn ghost small" type="button" aria-label="Remover escalonamento" :disabled="!editable" @click="removeEscalation(index)"><i class="pi pi-times" /></button>
              </div>
              <div v-if="ruleHint(rule)" class="tm-hint">{{ ruleHint(rule) }}</div>
            </div>
            <button v-if="editable && escalationRows.length < 3" class="tm-btn small" type="button" @click="addEscalation"><i class="pi pi-plus" /> Adicionar nível</button>
            <div v-if="!escalationRows.length" class="tm-hint">Nenhum escalonamento configurado.</div>
          </div>
          <div class="tm-field full-row">
            <label for="st-plan">Plano de ação</label>
            <select id="st-plan" :value="config.actionPlan?.mode ?? ''" :disabled="!editable" @change="setConfig('actionPlan', ($event.target as HTMLSelectElement).value ? { mode: ($event.target as HTMLSelectElement).value, field: 'acoes' } : null)">
              <option value="">Não usa</option>
              <option value="capture">Registrar ações (repetidor "acoes")</option>
              <option value="execute">Executar ações uma a uma</option>
            </select>
          </div>
        </div>
        <section v-if="!isOpening && !isMulti" class="settings-section settings-section-actions" data-config-section="actions" data-tour="etapa-acoes">
          <h3>Ações do executor</h3>
          <div class="o4-exec">
          <label v-if="!isMulti && !isOpening" class="o4-chk">
            <input type="checkbox" :checked="config.systemTask === true" :disabled="!editable" @change="setConfig('systemTask', ($event.target as HTMLInputElement).checked || undefined)" />
            <span><b>Tarefa de sistema</b><small>Permite que contas de serviço autorizadas concluam esta tarefa pela API.</small></span>
          </label>
          <label class="o4-chk">
            <input type="checkbox" :checked="!!config.allowReturn" :disabled="!editable" @change="setConfig('allowReturn', ($event.target as HTMLInputElement).checked || undefined)" />
            <span><b>Permite devolver à etapa anterior</b><small>Quem executa pode devolver a solicitação a uma etapa humana já concluída, com um motivo.</small></span>
          </label>
          <label class="o4-chk" :class="{ off: assignmentMode !== 'group' }">
            <input type="checkbox" :checked="!!config.allowPass" :disabled="!editable || assignmentMode !== 'group'" @change="setConfig('allowPass', ($event.target as HTMLInputElement).checked || undefined)" />
            <span><b>O responsável pode passar a tarefa</b><small>{{ assignmentMode === 'group' ? 'Pode passar a um colega ativo do mesmo grupo, com uma justificativa.' : 'Indisponível quando o responsável é definido por regra em "Quem executa?".' }}</small></span>
          </label>
          <label class="o4-chk">
            <input type="checkbox" :checked="!!config.simpleApproval" :disabled="!editable" @change="setConfig('simpleApproval', ($event.target as HTMLInputElement).checked || undefined)" />
            <span><b>Aprovação simples <span class="tm-pill brand">novo</span></b><small>Permite concluir várias tarefas desta etapa de uma vez na caixa de tarefas. Só vale para etapas com um único campo de decisão, sem outros campos obrigatórios.</small></span>
          </label>
          </div>
        </section>
        <section v-if="!isOpening" class="settings-section settings-section-visibility" data-config-section="visibility">
          <StageVisibilitySettings
            :visibility="config.visibility" :stage-key="stage.key" :stage-name="stage.name" :fields="fields" :groups="groups" :editable="editable"
            @update="setVisibility"
          />
        </section>
        <section class="settings-section settings-section-notifications" data-config-section="notifications">
          <h3>Notificar ao concluir</h3>
          <div class="tm-field">
            <MultiSelect aria-label="Grupos a notificar ao concluir" :model-value="config.notifyOnComplete ?? []" :options="groups" option-label="name" option-value="key" placeholder="Nenhum grupo" :disabled="!editable" display="chip" style="width:100%" @update:model-value="(v) => setConfig('notifyOnComplete', v)" />
          </div>
          <StageNotification v-if="apiBase && !isOpening" :config="config.notifyAssignee" :editable="editable" :preview-base="`${apiBase}/stages/${stage.key}`" :lane="stage.lane" :assignment="config.assignment" @save="(v) => setConfig('notifyAssignee', v)" />
          <div v-else-if="isOpening" class="tm-hint" style="margin:8px 0">Etapa de abertura: preenchida pelo solicitante, não gera e-mail de nova tarefa.</div>
        </section>
        <section class="settings-section settings-section-form assoc" data-config-section="form">
          <h3 class="assoc-title">Formulário associado</h3>
          <div class="assoc-form"><span class="assoc-icon"><i class="pi pi-file" /></span><span>{{ stage.form?.title ?? 'Formulário da etapa' }}</span></div>
          <div class="tm-hint">{{ stage.form?.fieldCount ?? 0 }} campo(s) · chave técnica <code>{{ stage.form?.formKey }}</code><template v-if="isOpening"> · usado na abertura (Iniciar)</template></div>
          <button class="tm-link-btn" style="margin-top:6px" @click="emit('openForm')">{{ editable ? 'Editar' : 'Ver' }} formulário em tela cheia →</button>
        </section>
      </template>

      <CallFlowSettings v-else-if="isCall" :config="config.callFlow" :self-key="flowKey ?? ''" :editable="editable" @update="(c) => setConfig('callFlow', c)" />

      <template v-else-if="stage.type === 'service_task'">
        <div class="tm-field">
          <label for="st-op">Integração executada</label>
          <select id="st-op" :value="config.operation ?? ''" :disabled="!editable" @change="setServiceOperation(($event.target as HTMLSelectElement).value)">
            <option value="">Selecione...</option>
            <option v-for="op in session.meta?.serviceOperations" :key="op.key" :value="op.key">{{ op.label }}{{ op.active === false ? ' (inativa)' : '' }}</option>
          </select>
          <template v-if="selectedOperation">
            <div class="tm-hint">Lê do processo: {{ selectedOperation.inputs.join(', ') || '—' }}</div>
            <div class="tm-hint">Grava no processo: {{ selectedOperation.outputs.join(', ') || '—' }}</div>
            <div v-if="selectedOperation.active === false" class="tm-hint" style="color:var(--red)">Mapeamento inativo: a etapa vai falhar até ativá-lo em Integrações → Mapeamentos.</div>
          </template>
        </div>
      </template>

      <template v-else-if="stage.type === 'timer'">
        <div class="tm-field">
          <label>Aguardar</label>
          <select :value="config.mode ?? 'duration'" :disabled="!editable" @change="config = { mode: ($event.target as HTMLSelectElement).value, duration: 'P1D' }; saveConfig()">
            <option value="duration">Um prazo fixo</option>
            <option value="date">Até a data de um campo</option>
          </select>
        </div>
        <div v-if="(config.mode ?? 'duration') === 'duration'" class="tm-field">
          <label for="st-dur">Duração (ISO 8601)</label>
          <input id="st-dur" :value="config.duration ?? 'P1D'" :disabled="!editable" placeholder="P2D, PT4H, P1W" @change="setConfig('duration', ($event.target as HTMLInputElement).value)" />
          <div class="tm-hint">Ex.: P2D = 2 dias; PT4H = 4 horas; P30D = 30 dias.</div>
        </div>
        <div v-else class="tm-field">
          <label>Campo de data</label>
          <select :value="config.dateField ?? ''" :disabled="!editable" @change="setConfig('dateField', ($event.target as HTMLSelectElement).value)">
            <option value="">Selecione...</option>
            <option v-for="f in dateFields" :key="f.key" :value="f.key">{{ f.label }} ({{ f.key }})</option>
          </select>
        </div>
      </template>

      <template v-else-if="stage.type === 'end'">
        <div class="tm-field">
          <label>Resultado de negócio</label>
          <select :value="config.result ?? 'concluido'" :disabled="!editable" @change="setConfig('result', ($event.target as HTMLSelectElement).value)">
            <option v-for="r in session.meta?.endResults" :key="r.key" :value="r.key">{{ r.label }}</option>
          </select>
        </div>
        <div class="tm-field">
          <label>Notificar ao encerrar</label>
          <MultiSelect :model-value="config.notify ?? []" :options="groups" option-label="name" option-value="key" placeholder="Somente o solicitante" :disabled="!editable" display="chip" style="width:100%" @update:model-value="(v) => setConfig('notify', v)" />
        </div>
      </template>

      <StageVisibilitySettings
        v-if="stage.type === 'service_task' && !isOpening" :visibility="config.visibility" :stage-key="stage.key" :stage-name="stage.name" :fields="fields" :groups="groups" :editable="editable"
        @update="setVisibility"
      />

      <RoutingEditor :stage="stage" :stages="stages" :fields="fields" :virtual-fields="virtualFields" :editable="editable" @save="(t) => emit('transitions', t)" />
    </div>
  </section>
</template>

<style scoped>
.settings { align-self: start; }
.deadline-row { display: grid; grid-template-columns: minmax(72px, 110px) 1fr; gap: 6px; }
.full-row { grid-column: 1 / -1; }
.due-answers { margin-top: 8px; display: grid; gap: 8px; }
.due-answer { margin: 0; }
.nested { margin-top: 8px; }
.escalation-block { grid-column: 1 / -1; }
.escalation-row { display: grid; grid-template-columns: 1.15fr .7fr 1fr 1fr auto; gap: 6px; margin: 6px 0; align-items: center; }
.escalation-row .tm-btn { align-self: stretch; }
@media (max-width: 700px) { .escalation-row { grid-template-columns: 1fr 1fr; } .escalation-row .tm-btn { grid-column: 2; } }
.who-list { list-style: decimal inside; margin: 0 0 6px; padding: 0; display: grid; gap: 4px; }
.who-list li { display: flex; align-items: center; gap: 4px; font-size: 12px; color: #43586a; }
.who-list li span { flex: 1; min-width: 0; }
.who-empty { color: var(--red); }
.who-check { display: flex; gap: 8px; align-items: center; margin-bottom: 12px; font-size: 12px; color: #43586a; }
.settings-section { margin-top: 14px; padding: 12px; border: 1px solid var(--line); border-radius: var(--radius); background: var(--surface); }
.settings-section-actions { border-left: 3px solid var(--brand); background: var(--surface-soft); }
.settings-section-visibility { border-top: 2px solid var(--line-strong); border-right: 1px solid var(--line); border-bottom: 1px solid var(--line); border-left: 1px solid var(--line); background: var(--surface); }
.settings-section-notifications { border-left: 3px solid var(--line-strong); background: var(--surface-soft); }
.settings-section h3 { margin: 0 0 10px; color: var(--ink); font-size: 13px; font-weight: 750; }
.settings-section .tm-field { margin-bottom: 10px; }
.settings-section .tm-field:last-child { margin-bottom: 0; }
.o4-exec { display: grid; gap: 2px; }
.assoc { background: var(--brand-softer); border-color: var(--brand-line); }
.assoc-title { color: var(--ink); }
.assoc-form { margin-top: 7px; display: flex; align-items: center; gap: 8px; color: var(--ink); font-size: 13px; font-weight: 700; }
.assoc-icon { width: 26px; height: 26px; border-radius: 7px; background: var(--brand-soft); color: var(--brand-text); display: grid; place-items: center; font-size: 12px; }
code { font-size: 10px; background: #eef2f5; padding: 1px 4px; border-radius: 4px; }
</style>
