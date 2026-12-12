<script setup lang="ts">
import { computed, ref } from 'vue'
import Dialog from 'primevue/dialog'
import { api, errorMessage } from '@/api/http'

export interface RemindersConfig { enabled: boolean; before: { mode: 'percent' | 'hours'; value: number }; overdue: boolean }
interface MailPreview { enabled: boolean; subject: string; body: string; recipients: { name: string; hint: string; kind: string }[] | null }

const props = defineProps<{
  config: RemindersConfig | null | undefined
  editable: boolean
  /** prazo da etapa em valor + unidade (M14); sem prazo os avisos não se aplicam */
  deadline: { value: number | null; unit: string }
  previewBase?: string
}>()
const emit = defineEmits<{ save: [value: RemindersConfig] }>()

const current = computed<RemindersConfig>(() => props.config ?? { enabled: false, before: { mode: 'percent', value: 80 }, overdue: true })
const hasDeadline = computed(() => !!props.deadline.value && props.deadline.value > 0)
const isBusiness = computed(() => props.deadline.unit.startsWith('business'))

function patch(next: Partial<RemindersConfig> & { before?: Partial<RemindersConfig['before']> }) {
  emit('save', { ...current.value, ...next, before: { ...current.value.before, ...(next.before ?? {}) } })
}
function setBeforeMode(mode: string) {
  patch({ before: mode === 'hours' ? { mode: 'hours', value: 24 } : { mode: 'percent', value: 80 } })
}
function setBeforeValue(raw: string) {
  const mode = current.value.before.mode
  const min = mode === 'percent' ? 10 : 1
  const max = mode === 'percent' ? 95 : 720
  const n = Math.min(max, Math.max(min, Math.round(Number(raw)) || min))
  patch({ before: { mode, value: n } })
}

const UNIT_NOUN: Record<string, [string, string]> = { hours: ['hora', 'horas'], days: ['dia', 'dias'], business_hours: ['hora útil', 'horas úteis'], business_days: ['dia útil', 'dias úteis'] }
function plural(n: number, unit: string) { return `${n} ${UNIT_NOUN[unit]?.[n === 1 ? 0 : 1] ?? unit}` }
function fmtHours(hours: number) {
  const total = Math.max(0, Math.round(hours))
  const d = Math.floor(total / 24)
  const h = total % 24
  if (!d) return `${h} h`
  return `${d} ${d === 1 ? 'dia' : 'dias'}${h ? ` e ${h} h` : ''}`
}
// momento do lembrete, contado a partir de quando a etapa fica disponível
const timing = computed(() => {
  const value = props.deadline.value
  if (!value) return ''
  const unit = props.deadline.unit
  const { mode, value: v } = current.value.before
  const label = `Com prazo de ${plural(value, unit)}`
  if (unit === 'hours' || unit === 'days') {
    const totalHours = unit === 'days' ? value * 24 : value
    const afterHours = mode === 'percent' ? (totalHours * v) / 100 : totalHours - v
    if (afterHours <= 0) return `${label}: a antecedência é maior que o prazo, o lembrete sai logo que a tarefa é criada.`
    return `${label}: ${fmtHours(afterHours)} depois de a etapa ficar disponível.`
  }
  if (mode === 'percent') {
    const after = (value * v) / 100
    const shown = Number.isInteger(after) ? after : Math.round(after * 10) / 10
    return `${label}: ${String(shown).replace('.', ',')} ${unit === 'business_days' ? 'dias úteis' : 'horas úteis'} depois de a etapa ficar disponível.`
  }
  return `${label}: ${v} h antes de vencer, contadas no calendário do fluxo.`
})

const open = ref(false)
const tab = ref<'reminder' | 'overdue'>('reminder')
const previews = ref<Partial<Record<'reminder' | 'overdue', MailPreview>>>({})
const loading = ref(false)
const error = ref('')

async function load(kind: 'reminder' | 'overdue') {
  if (!props.previewBase) return
  loading.value = true
  error.value = ''
  try { previews.value[kind] = await api<MailPreview>(`${props.previewBase}/notification-preview`, { query: { kind } }) } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
async function show() {
  previews.value = {}
  tab.value = 'reminder'
  open.value = true
  await load('reminder')
}
async function pick(kind: 'reminder' | 'overdue') {
  tab.value = kind
  if (!previews.value[kind]) await load(kind)
}
const shown = computed(() => previews.value[tab.value])
const recipients = computed(() => shown.value?.recipients?.map((r) => r.name).join(', ') || null)
</script>

<template>
  <div class="tm-field reminders">
    <div class="reminders-head">
      <label>Avisos de prazo</label>
      <button v-if="previewBase && hasDeadline" class="tm-link-btn" type="button" @click="show"><i class="pi pi-envelope" aria-hidden="true" /> Ver e-mails</button>
    </div>
    <div v-if="!hasDeadline" class="tm-hint">Defina um prazo para a etapa para poder avisar o responsável antes e quando o prazo vencer.</div>
    <template v-else>
      <label class="reminder-check">
        <input type="checkbox" :checked="current.enabled" :disabled="!editable" @change="patch({ enabled: ($event.target as HTMLInputElement).checked })" />
        <span>Lembrar antes de vencer</span>
      </label>
      <div class="tm-hint check-hint">Um e-mail por tarefa, no momento escolhido.</div>
      <template v-if="current.enabled">
        <div class="before-row">
          <input type="number" :value="current.before.value" :min="current.before.mode === 'percent' ? 10 : 1" :max="current.before.mode === 'percent' ? 95 : 720" :disabled="!editable" aria-label="Momento do lembrete" @change="setBeforeValue(($event.target as HTMLInputElement).value)" />
          <select :value="current.before.mode" :disabled="!editable" aria-label="Unidade do lembrete" @change="setBeforeMode(($event.target as HTMLSelectElement).value)">
            <option value="percent">% do prazo</option>
            <option value="hours">{{ isBusiness ? 'horas úteis antes de vencer' : 'horas antes de vencer' }}</option>
          </select>
        </div>
        <div class="tm-hint">{{ timing }}</div>
      </template>
      <label class="reminder-check second">
        <input type="checkbox" :checked="current.overdue" :disabled="!editable" @change="patch({ overdue: ($event.target as HTMLInputElement).checked })" />
        <span>Avisar quando vencer</span>
      </label>
      <div class="tm-hint check-hint">Um e-mail no momento do vencimento.</div>
      <div class="tm-hint">Vai para o responsável; sem responsável, para os membros do grupo da etapa. Reatribuir zera o lembrete, não o prazo. No "Testar rascunho" os e-mails ficam na caixa do teste.</div>
    </template>

    <Dialog v-model:visible="open" modal header="Prévia dos e-mails de prazo" :style="{ width: 'min(640px, 96vw)' }">
      <div class="mail-tabs" role="tablist">
        <button role="tab" type="button" :aria-selected="tab === 'reminder'" :class="{ on: tab === 'reminder' }" @click="pick('reminder')">Lembrete</button>
        <button role="tab" type="button" :aria-selected="tab === 'overdue'" :class="{ on: tab === 'overdue' }" @click="pick('overdue')">Vencimento</button>
      </div>
      <div v-if="loading" class="tm-hint">Carregando...</div>
      <div v-else-if="error" class="tm-note err"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ error }}</span></div>
      <div v-else-if="shown" class="mail">
        <div v-if="!shown.enabled" class="tm-note warn"><i class="pi pi-info-circle" aria-hidden="true" /><span>{{ tab === 'reminder' ? 'O lembrete está desligado nesta etapa.' : 'O aviso de vencimento está desligado nesta etapa.' }} Esta é só a prévia do texto.</span></div>
        <div class="mail-subject">{{ shown.subject }}</div>
        <div class="tm-hint">Para: {{ recipients ?? 'responsável da tarefa' }}</div>
        <pre>{{ shown.body }}</pre>
      </div>
      <div class="tm-hint" style="margin-top:10px">Os dados desta prévia são de exemplo.</div>
    </Dialog>
  </div>
</template>

<style scoped>
.reminders { grid-column: 1 / -1; }
.reminders-head { display: flex; justify-content: space-between; align-items: center; }
.reminder-check { display: flex; align-items: center; gap: 8px; font-size: 13px; margin-top: 4px; }
.reminder-check.second { margin-top: 12px; }
.check-hint { margin: 0 0 4px 24px; }
.before-row { display: grid; grid-template-columns: minmax(72px, 110px) 1fr; gap: 6px; margin: 6px 0 4px 24px; }
.mail-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--line); margin-bottom: 12px; }
.mail-tabs button { border: 0; background: none; padding: 8px 12px; cursor: pointer; font: inherit; color: var(--muted, #667); border-bottom: 2px solid transparent; }
.mail-tabs button.on { color: var(--ink); border-bottom-color: var(--accent, #0e7490); font-weight: 600; }
.mail { border: 1px solid var(--line); border-radius: 8px; padding: 12px; background: #fff; display: grid; gap: 6px; }
.mail-subject { font-weight: 600; }
.mail pre { white-space: pre-wrap; font-family: inherit; font-size: 13px; margin: 6px 0 0; color: #43586a; }
</style>
