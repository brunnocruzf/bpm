<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useConfirm } from 'primevue/useconfirm'
import { api } from '@/api/http'
import SettingHeader from '@/components/settings/SettingHeader.vue'
import { useNotify } from '@/composables/notify'

const emit = defineEmits<{ changed: [] }>()

interface Holiday { id?: string; date: string; kind: 'fixed' | 'annual'; name: string }
interface Calendar {
  id: string
  name: string
  timezone: string
  weekdays: number[]
  windows: { start: string; end: string }[]
  holidays: Holiday[]
  isDefault: boolean
}

const DEFAULT_BLOCKED = 'Defina outro calendário padrão antes de excluir este calendário.'

const notify = useNotify()
const confirm = useConfirm()
const calendars = ref<Calendar[]>([])
const loading = ref(false)
const saving = ref(false)
const editingId = ref<string | null>(null)
const blockedId = ref<string | null>(null)
const form = reactive({
  name: '',
  timezone: 'America/Sao_Paulo',
  weekdays: [1, 2, 3, 4, 5] as number[],
  windows: [{ start: '08:00', end: '18:00' }] as { start: string; end: string }[],
  holidays: [] as Holiday[],
  isDefault: false,
})
const WEEKDAYS = [{ value: 1, label: 'Seg' }, { value: 2, label: 'Ter' }, { value: 3, label: 'Qua' }, { value: 4, label: 'Qui' }, { value: 5, label: 'Sex' }, { value: 6, label: 'Sáb' }, { value: 7, label: 'Dom' }]
const editing = computed(() => calendars.value.find((c) => c.id === editingId.value) ?? null)
// o primeiro calendário cadastrado vira o padrão automaticamente; o padrão atual só muda ao escolher outro
const defaultLocked = computed(() => (editing.value ? editing.value.isDefault : !loading.value && !calendars.value.length))

function nextBusinessMorning() {
  const d = new Date()
  d.setDate(d.getDate() + 1)
  d.setHours(9, 0, 0, 0)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}
const simulationStart = ref(nextBusinessMorning())
const simulationHours = ref(8)
const toMinutes = (hhmm: string) => { const [h, m] = hhmm.split(':').map(Number); return h * 60 + m }
const fmtMinutes = (total: number) => `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`
const pad2 = (n: number) => String(n).padStart(2, '0')

const simulation = computed<{ ok: boolean; text: string; detail?: string }>(() => {
  const start = new Date(simulationStart.value)
  if (!simulationStart.value || Number.isNaN(start.getTime()) || !simulationHours.value || simulationHours.value < 1) return { ok: false, text: 'Informe o início e as horas úteis para ver o vencimento previsto.' }
  if (!form.weekdays.length) return { ok: false, text: 'Marque ao menos um dia útil para simular.' }
  const windows = form.windows
    .filter((w) => w.start && w.end && toMinutes(w.end) > toMinutes(w.start))
    .map((w) => ({ open: toMinutes(w.start), close: toMinutes(w.end) }))
    .sort((a, b) => a.open - b.open)
  if (!windows.length) return { ok: false, text: 'O fim do expediente deve ser depois do início.' }
  const fixed = new Set(form.holidays.filter((h) => h.date && h.kind === 'fixed').map((h) => h.date))
  const annual = new Set(form.holidays.filter((h) => h.date && h.kind === 'annual').map((h) => h.date.slice(5)))
  const isHoliday = (d: Date) => {
    const mmdd = `${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`
    return fixed.has(`${d.getFullYear()}-${mmdd}`) || annual.has(mmdd)
  }
  let remaining = Math.round(simulationHours.value * 60)
  const day = new Date(start)
  day.setHours(0, 0, 0, 0)
  let cursor = start.getHours() * 60 + start.getMinutes()
  // dias inteiros sem expediente (fim de semana, folga ou feriado) entre o início e o vencimento
  let skipped = 0
  for (let guard = 0; guard < 800; guard++) {
    const weekday = day.getDay() || 7
    const working = form.weekdays.includes(weekday) && !isHoliday(day)
    if (!working) skipped++
    else {
      for (const w of windows) {
        const from = Math.max(cursor, w.open)
        const available = w.close - from
        if (available <= 0) continue
        if (remaining <= available) {
          const due = from + remaining
          return { ok: true, text: `${day.toLocaleDateString('pt-BR', { weekday: 'long', day: '2-digit', month: '2-digit', year: 'numeric' })} às ${fmtMinutes(due)}`, detail: skipped ? `Pula ${skipped} ${skipped === 1 ? 'dia' : 'dias'} sem expediente ou feriado.` : undefined }
        }
        remaining -= available
      }
    }
    day.setDate(day.getDate() + 1)
    cursor = 0
  }
  return { ok: false, text: 'Não foi possível calcular com estes dias úteis.' }
})

function resetForm() {
  editingId.value = null
  form.name = ''
  form.timezone = 'America/Sao_Paulo'
  form.weekdays = [1, 2, 3, 4, 5]
  form.windows = [{ start: '08:00', end: '18:00' }]
  form.holidays = []
  form.isDefault = false
}
function startEdit(c: Calendar) {
  editingId.value = c.id
  blockedId.value = null
  form.name = c.name
  form.timezone = c.timezone
  form.weekdays = [...c.weekdays]
  form.windows = c.windows.map((w) => ({ ...w }))
  form.holidays = c.holidays.map((h) => ({ date: h.date, kind: h.kind, name: h.name }))
  form.isDefault = c.isDefault
  window.scrollTo({ top: 0, behavior: 'smooth' })
}
function addHoliday() { form.holidays.push({ date: '', kind: 'annual', name: '' }) }
function removeHoliday(index: number) { form.holidays.splice(index, 1) }
function addWindow() {
  const last = form.windows[form.windows.length - 1]
  form.windows.push({ start: last?.end ?? '14:00', end: '' })
}
function removeWindow(index: number) { if (form.windows.length > 1) form.windows.splice(index, 1) }

const incompleteHoliday = computed(() => form.holidays.some((h) => !h.date || !h.name.trim()))
const canSave = computed(() => !!form.name.trim() && !!form.weekdays.length && form.windows.every((w) => w.start && w.end) && !incompleteHoliday.value)

async function load() {
  loading.value = true
  try { calendars.value = (await api<{ data: Calendar[] }>('/business-calendars')).data } catch (e) { notify.error(e) } finally { loading.value = false }
}
async function save() {
  if (!canSave.value) return
  saving.value = true
  const body = {
    name: form.name.trim(),
    timezone: form.timezone,
    weekdays: [...form.weekdays].sort((a, b) => a - b),
    windows: form.windows.map((w) => ({ start: w.start, end: w.end })),
    holidays: form.holidays.map((h) => ({ date: h.date, kind: h.kind, name: h.name.trim() })),
  }
  try {
    if (editingId.value) {
      await api(`/business-calendars/${editingId.value}`, { method: 'PATCH', body: { ...body, ...(form.isDefault && !editing.value?.isDefault ? { isDefault: true } : {}) } })
      notify.success('Calendário atualizado.')
    } else {
      await api('/business-calendars', { method: 'POST', body: { ...body, isDefault: defaultLocked.value || form.isDefault } })
      notify.success('Calendário criado.')
    }
    resetForm()
    emit('changed')
    await load()
  } catch (e) { notify.error(e) } finally { saving.value = false }
}
async function makeDefault(c: Calendar) {
  try { await api('/business-calendars/default', { method: 'PUT', body: { calendarId: c.id } }); await load(); emit('changed'); notify.success('Calendário padrão atualizado.') } catch (e) { notify.error(e) }
}
function askDelete(c: Calendar) {
  if (c.isDefault && calendars.value.length > 1) {
    blockedId.value = c.id
    return
  }
  blockedId.value = null
  confirm.require({
    header: 'Excluir calendário?',
    message: `O calendário “${c.name}” será excluído. Prazos já calculados não mudam.`,
    acceptLabel: 'Excluir',
    rejectLabel: 'Cancelar',
    acceptClass: 'p-button-danger',
    accept: async () => {
      try {
        await api(`/business-calendars/${c.id}`, { method: 'DELETE' })
        if (editingId.value === c.id) resetForm()
        emit('changed')
        await load()
        notify.success('Calendário excluído.')
      } catch (e) { notify.error(e) }
    },
  })
}
onMounted(load)
</script>

<template>
  <SettingHeader :setting="null" title="Calendários úteis" subtitle="Defina expediente, dias úteis, feriados e o fuso usados nos novos prazos." />
  <section class="tm-panel">
    <div class="tm-panel-head">
      <div class="tm-panel-title">{{ editing ? `Editar calendário: ${editing.name}` : 'Novo calendário' }}</div>
    </div>
    <div class="tm-panel-body">
      <div class="two">
        <div class="tm-field"><label for="cal-name">Nome</label><input id="cal-name" v-model="form.name" placeholder="Expediente administrativo" /></div>
        <div class="tm-field"><label for="cal-tz">Fuso</label><input id="cal-tz" v-model="form.timezone" /></div>
      </div>
      <div class="tm-field">
        <label>Expediente</label>
        <div v-for="(w, index) in form.windows" :key="index" class="window-row">
          <input v-model="w.start" type="time" :aria-label="`Início do horário ${index + 1}`" />
          <span class="tm-muted">às</span>
          <input v-model="w.end" type="time" :aria-label="`Fim do horário ${index + 1}`" />
          <button v-if="form.windows.length > 1" class="tm-btn ghost small" type="button" aria-label="Remover horário" @click="removeWindow(index)"><i class="pi pi-times" /></button>
        </div>
        <button v-if="form.windows.length < 6" class="tm-btn small" type="button" @click="addWindow"><i class="pi pi-plus" /> Adicionar horário</button>
      </div>
      <div class="tm-field">
        <label>Dias úteis</label>
        <div class="weekday-picker"><label v-for="day in WEEKDAYS" :key="day.value" class="weekday"><input v-model="form.weekdays" type="checkbox" :value="day.value" /> {{ day.label }}</label></div>
      </div>
      <div class="tm-field">
        <label>Feriados</label>
        <div v-for="(h, index) in form.holidays" :key="index" class="holiday-row">
          <input v-model="h.date" type="date" :aria-label="`Data do feriado ${index + 1}`" />
          <input v-model="h.name" placeholder="Nome do feriado" :aria-label="`Nome do feriado ${index + 1}`" />
          <select v-model="h.kind" :aria-label="`Repetição do feriado ${index + 1}`">
            <option value="annual">Todo ano</option>
            <option value="fixed">Só nesta data</option>
          </select>
          <button class="tm-btn ghost small" type="button" aria-label="Remover feriado" @click="removeHoliday(index)"><i class="pi pi-times" /></button>
        </div>
        <button class="tm-btn small" type="button" @click="addHoliday"><i class="pi pi-plus" /> Adicionar feriado</button>
        <div v-if="!form.holidays.length" class="tm-hint">Nenhum feriado cadastrado. Nos dias de feriado não há expediente.</div>
        <div v-else-if="incompleteHoliday" class="tm-hint" style="color:var(--red)">Preencha a data e o nome de cada feriado, ou remova a linha vazia.</div>
      </div>
      <div class="tm-panel simulation">
        <div class="tm-panel-title">Simular prazo</div>
        <div class="two">
          <div class="tm-field"><label for="cal-sim-start">Início</label><input id="cal-sim-start" v-model="simulationStart" type="datetime-local" /></div>
          <div class="tm-field"><label for="cal-sim-hours">Horas úteis</label><input id="cal-sim-hours" v-model.number="simulationHours" type="number" min="1" /></div>
        </div>
        <div class="sim-result" :class="{ ok: simulation.ok }" role="status" aria-live="polite">
          <template v-if="simulation.ok"><span class="sim-label">Vencimento previsto</span><strong>{{ simulation.text }}</strong><span v-if="simulation.detail" class="tm-hint">{{ simulation.detail }}</span></template>
          <span v-else class="tm-hint">{{ simulation.text }}</span>
        </div>
        <div class="tm-hint">A prévia usa os dias, o expediente e os feriados informados acima, no horário do fuso do calendário.</div>
      </div>
      <label class="default-check">
        <input type="checkbox" :disabled="defaultLocked" :checked="defaultLocked || form.isDefault" @change="form.isDefault = ($event.target as HTMLInputElement).checked" />
        <span>Usar como calendário padrão<template v-if="defaultLocked"> ({{ editing ? 'para trocar, escolha outro calendário como padrão' : 'o primeiro calendário é sempre o padrão' }})</template></span>
      </label>
      <div class="actions">
        <button class="tm-btn primary" :disabled="saving || !canSave" @click="save">{{ editing ? 'Salvar alterações' : 'Adicionar calendário' }}</button>
        <button v-if="editing" class="tm-btn" :disabled="saving" @click="resetForm">Cancelar edição</button>
      </div>
    </div>
  </section>
  <section class="tm-panel" style="margin-top:16px">
    <div class="tm-panel-head"><div class="tm-panel-title">Calendários cadastrados</div></div>
    <div class="tm-panel-body">
      <div v-if="loading" class="tm-empty">Carregando...</div>
      <div v-else-if="!calendars.length" class="tm-empty">Nenhum calendário cadastrado.</div>
      <div v-for="c in calendars" :key="c.id" class="calendar-block">
        <div class="calendar-row" :class="{ editing: c.id === editingId }">
          <div><strong>{{ c.name }}</strong><div class="tm-hint">{{ c.timezone }} · {{ c.weekdays.map((day) => WEEKDAYS.find((item) => item.value === day)?.label).join(', ') }} · {{ c.windows.map((w) => `${w.start}–${w.end}`).join(', ') }} · {{ c.holidays.length }} feriado(s)</div></div>
          <span v-if="c.isDefault" class="tm-pill green">Padrão</span>
          <button v-else class="tm-btn small" @click="makeDefault(c)">Usar como padrão</button>
          <button class="tm-btn small" :aria-label="`Editar ${c.name}`" @click="startEdit(c)"><i class="pi pi-pencil" /> Editar</button>
          <button class="tm-btn small danger" :aria-label="`Excluir ${c.name}`" @click="askDelete(c)"><i class="pi pi-trash" /> Excluir</button>
        </div>
        <div v-if="blockedId === c.id" class="tm-note warn" role="alert"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ DEFAULT_BLOCKED }}</span></div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.two { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.calendar-row { display: flex; align-items: center; gap: 8px; padding: 10px 0; border-top: 1px solid var(--line); }
.calendar-row.editing { background: var(--surface-soft, #fafcfd); }
.calendar-row > div { flex: 1; }
.calendar-block .tm-note { margin-bottom: 10px; }
.window-row { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
.window-row input { max-width: 130px; }
.holiday-row { display: grid; grid-template-columns: 150px 1fr 150px auto; gap: 8px; margin-bottom: 6px; align-items: center; }
.weekday-picker { display: flex; flex-wrap: wrap; gap: 8px; }
.weekday { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; color: var(--ink); }
.simulation { margin: 12px 0; padding: 12px; background: var(--surface-soft, #fafcfd); }
.sim-result { display: flex; flex-direction: column; gap: 2px; padding: 10px 12px; border: 1px dashed var(--line); border-radius: 8px; margin-bottom: 6px; }
.sim-result.ok { border-style: solid; background: var(--green-bg, #eef8f1); }
.sim-label { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted, #667); }
.default-check { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; margin: 0 0 12px; }
.actions { display: flex; gap: 8px; }
@media (max-width: 700px) {
  .two { grid-template-columns: 1fr; }
  .holiday-row { grid-template-columns: 1fr 1fr; }
  .calendar-row { flex-wrap: wrap; }
}
</style>
