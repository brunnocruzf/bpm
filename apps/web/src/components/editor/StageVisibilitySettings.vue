<script setup lang="ts">
/**
 * "Visibilidade da etapa" na configuração da etapa (ADR-0029). Padrão: visível para todos (sem `config.visibility`).
 * Ao restringir: por usuário/grupo ou por campo do formulário, com "Mostrar quando" ou "Ocultar quando". Quem executa a
 * etapa e administrador, auditor e gestor de processos sempre a veem; quem aplica a regra é o servidor.
 * A tela só edita a regra: o estado vem de `visibility` e cada mudança sobe em `update` (null = volta para todos).
 */
import { computed, onBeforeUnmount, reactive, ref, useId, watch } from 'vue'
import MultiSelect from 'primevue/multiselect'
import { api } from '@/api/http'
import type { DirectoryPerson, FieldInfo, StageVisibility } from '@/api/types'
import ConditionalPanel from '@/components/forms/ConditionalPanel.vue'
import { fieldsFromFlow } from '@/components/forms/conditions'

const MAX_TARGETS = 20
const FIELD_DEBOUNCE_MS = 700

const props = defineProps<{
  visibility?: StageVisibility | null
  stageKey: string
  stageName: string
  fields: FieldInfo[]
  groups: { key: string; name: string }[]
  editable: boolean
}>()
const emit = defineEmits<{ update: [visibility: StageVisibility | null] }>()

type Mode = 'all' | 'people' | 'field'
const uid = useId()

const clone = (v: StageVisibility | null | undefined): StageVisibility | null => (v ? (JSON.parse(JSON.stringify(v)) as StageVisibility) : null)
/** Forma canônica (ordem das chaves e valores nulos iguais) para saber se a regra do servidor é a que está na tela. */
function canon(v: StageVisibility | null | undefined): string {
  if (!v) return 'all'
  const show = v.show !== false
  if (v.by === 'field') return JSON.stringify(['field', show, v.conjunction === 'any' ? 'any' : 'all', (v.conditions ?? []).map((c) => [c.component, c.operator, c.value ?? null])])
  return JSON.stringify(['people', show, [...(v.users ?? [])], [...(v.groups ?? [])]])
}

const query = ref('')
const results = ref<DirectoryPerson[]>([])
const searching = ref(false)
const searchFailed = ref(false)

// a regra na tela: muda na hora; o envio ao servidor pode esperar (digitação) e a resposta dele não a desfaz no meio
const local = ref<StageVisibility | null>(clone(props.visibility))
let sendTimer: number | undefined
let searchTimer: number | undefined
watch(() => props.visibility, (v) => {
  if (sendTimer !== undefined) return
  if (canon(v) !== canon(local.value)) local.value = clone(v)
}, { deep: true })
// outra etapa no mesmo painel: o que esperava para ser enviado era da etapa anterior e não vale para esta
watch(() => props.stageKey, () => {
  window.clearTimeout(sendTimer)
  sendTimer = undefined
  query.value = ''
  results.value = []
  local.value = clone(props.visibility)
})
onBeforeUnmount(() => {
  window.clearTimeout(searchTimer)
  if (sendTimer !== undefined) { window.clearTimeout(sendTimer); sendTimer = undefined; emit('update', local.value) }
})

function commit(next: StageVisibility | null, delay = 0) {
  local.value = next
  window.clearTimeout(sendTimer)
  if (delay > 0) {
    sendTimer = window.setTimeout(() => { sendTimer = undefined; emit('update', local.value) }, delay)
  } else {
    sendTimer = undefined
    emit('update', next)
  }
}

const mode = computed<Mode>(() => local.value?.by ?? 'all')
const show = computed(() => local.value?.show !== false)
const MODES: { value: Mode; label: string }[] = [
  { value: 'all', label: 'Todos' },
  { value: 'people', label: 'Usuário/grupo' },
  { value: 'field', label: 'Campo do formulário' },
]

function setMode(next: Mode) {
  if (!props.editable || next === mode.value) return
  if (next === 'all') return commit(null)
  commit(next === 'people'
    ? { show: show.value, by: 'people', users: [], groups: [] }
    : { show: show.value, by: 'field', conjunction: 'all', conditions: [] })
}
function setShow(value: boolean) {
  if (!props.editable || !local.value || value === show.value) return
  commit({ ...local.value, show: value })
}
function arrowKeys(e: KeyboardEvent, move: (delta: number) => void) {
  const delta = e.key === 'ArrowRight' || e.key === 'ArrowDown' ? 1 : e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? -1 : 0
  if (!delta) return
  e.preventDefault()
  move(delta)
  const group = e.currentTarget as HTMLElement | null
  setTimeout(() => group?.parentElement?.querySelector<HTMLElement>('[aria-checked="true"]')?.focus(), 0)
}
const onModeKey = (e: KeyboardEvent) => arrowKeys(e, (d) => setMode(MODES[(MODES.findIndex((m) => m.value === mode.value) + d + MODES.length) % MODES.length].value))
const onShowKey = (e: KeyboardEvent) => arrowKeys(e, () => setShow(!show.value))

// ---- usuário/grupo ----
const chosenUsers = computed(() => local.value?.users ?? [])
const chosenGroups = computed(() => local.value?.groups ?? [])
const known = reactive<Record<string, DirectoryPerson>>({})
const userName = (id: string) => known[id]?.name ?? 'Usuário não encontrado'
const userGone = (id: string) => known[id] !== undefined && known[id].active === false

async function resolveNames() {
  const missing = chosenUsers.value.filter((id) => !known[id])
  if (!missing.length) return
  try {
    const res = await api<{ data: DirectoryPerson[] }>('/directory/people', { query: { ids: missing.join(',') } })
    for (const p of res.data) if (p.type === 'user') known[p.id] = p
  } catch {
    /* o nome fica como "Usuário não encontrado"; a regra continua valendo */
  }
}
watch(chosenUsers, () => { void resolveNames() }, { immediate: true })

function onQuery() {
  window.clearTimeout(searchTimer)
  const q = query.value.trim()
  if (q.length < 2) { results.value = []; searching.value = false; return }
  searchTimer = window.setTimeout(async () => {
    searching.value = true
    searchFailed.value = false
    try {
      const res = await api<{ data: DirectoryPerson[] }>('/directory/people', { query: { q } })
      if (query.value.trim() === q) results.value = res.data.filter((p) => p.type === 'user')
    } catch {
      searchFailed.value = true
      results.value = []
    } finally {
      searching.value = false
    }
  }, 300)
}
const options = computed(() => results.value.filter((p) => !chosenUsers.value.includes(p.id)))
const usersFull = computed(() => chosenUsers.value.length >= MAX_TARGETS)

function addUser(p: DirectoryPerson) {
  if (!props.editable || !local.value || usersFull.value || chosenUsers.value.includes(p.id)) return
  known[p.id] = p
  commit({ ...local.value, users: [...chosenUsers.value, p.id] })
  query.value = ''
  results.value = []
}
function removeUser(id: string) {
  if (!props.editable || !local.value) return
  commit({ ...local.value, users: chosenUsers.value.filter((u) => u !== id) })
}
function setGroups(keys: string[]) {
  if (!props.editable || !local.value) return
  commit({ ...local.value, groups: keys.slice(0, MAX_TARGETS) })
}

const groupLabel = (key: string) => props.groups.find((g) => g.key === key)?.name ?? key
const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`
const peopleSentence = computed(() => {
  const parts: string[] = []
  if (chosenGroups.value.length) parts.push(chosenGroups.value.length === 1 ? `o grupo ${groupLabel(chosenGroups.value[0])}` : `${chosenGroups.value.length} grupos`)
  if (chosenUsers.value.length) parts.push(plural(chosenUsers.value.length, 'usuário', 'usuários'))
  if (!parts.length) return ''
  const who = parts.join(' e ')
  return show.value ? `Visível só para ${who}.` : `Oculta para ${who}; os demais veem.`
})

// ---- campo do formulário ----
const flowFields = computed(() => fieldsFromFlow(props.fields))
const panelValue = computed(() => ({ show: show.value, conjunction: local.value?.conjunction ?? 'all', conditions: local.value?.conditions ?? [] }))
/** O painel publica ao abrir e a cada mudança; só vale quando a regra mudou de fato e não há erro de preenchimento. */
function onConditions(conditional: Record<string, unknown>, problems: number) {
  if (!props.editable || problems > 0 || local.value?.by !== 'field') return
  const conditions = ((conditional.conditions as StageVisibility['conditions']) ?? []).map((c) => ({ ...c }))
  const next: StageVisibility = { show: show.value, by: 'field', conjunction: conditional.conjunction === 'any' ? 'any' : 'all', conditions }
  if (canon(next) === canon(local.value)) return
  commit(next, FIELD_DEBOUNCE_MS)
}
const subject = computed(() => `a etapa "${props.stageName}"`)
</script>

<template>
  <div class="tm-field vis" data-test="stage-visibility">
    <label :id="`${uid}-label`">Visibilidade da etapa</label>

    <div class="o5-seg" role="radiogroup" :aria-labelledby="`${uid}-label`">
      <button
        v-for="m in MODES" :key="m.value" type="button" role="radio" :class="{ on: mode === m.value }" :aria-checked="mode === m.value"
        :tabindex="mode === m.value ? 0 : -1" :disabled="!editable" :data-mode="m.value" @click="setMode(m.value)" @keydown="onModeKey"
      >{{ m.label }}</button>
    </div>

    <p v-if="mode === 'all'" class="tm-hint">Todos que veem a solicitação veem esta etapa. Escolha usuário/grupo ou um campo do formulário para restringir.</p>

    <template v-else>
      <div class="o5-seg vis-show" role="radiogroup" aria-label="Ação">
        <button type="button" role="radio" :class="{ on: show }" :aria-checked="show" :tabindex="show ? 0 : -1" :disabled="!editable" data-show="true" @click="setShow(true)" @keydown="onShowKey">Mostrar quando</button>
        <button type="button" role="radio" :class="{ on: !show }" :aria-checked="!show" :tabindex="!show ? 0 : -1" :disabled="!editable" data-show="false" @click="setShow(false)" @keydown="onShowKey">Ocultar quando</button>
      </div>

      <div v-if="mode === 'people'" class="vis-people">
        <p class="vis-lead">{{ show ? 'Só quem está na lista vê a etapa.' : 'Todos veem a etapa, menos quem está na lista.' }}</p>

        <label :for="`${uid}-groups`" class="vis-sub">Grupos</label>
        <MultiSelect
          :input-id="`${uid}-groups`" :model-value="chosenGroups" :options="groups" option-label="name" option-value="key" placeholder="Nenhum grupo"
          :disabled="!editable" display="chip" :selection-limit="MAX_TARGETS" style="width:100%" data-test="visibility-groups" @update:model-value="(v) => setGroups(v)"
        />

        <label :for="`${uid}-q`" class="vis-sub">Usuários</label>
        <ul v-if="chosenUsers.length" class="vis-chosen" data-test="visibility-users">
          <li v-for="id in chosenUsers" :key="id" :class="{ gone: userGone(id) || !known[id] }">
            <span>{{ userName(id) }}<small v-if="userGone(id)"> · inativo</small><small v-else-if="known[id]?.area"> · {{ known[id].area }}</small></span>
            <button v-if="editable" type="button" class="vis-x" :aria-label="`Remover ${userName(id)}`" @click="removeUser(id)"><i class="pi pi-times" aria-hidden="true" /></button>
          </li>
        </ul>
        <template v-if="editable">
          <input :id="`${uid}-q`" v-model="query" type="search" autocomplete="off" :disabled="usersFull" :placeholder="usersFull ? `Máximo de ${MAX_TARGETS} usuários` : 'Buscar usuário pelo nome'" @input="onQuery" />
          <ul v-if="options.length" class="vis-results" role="listbox" aria-label="Usuários encontrados" data-test="visibility-results">
            <li v-for="p in options" :key="p.id" role="option">
              <button type="button" @click="addUser(p)">{{ p.name }}<small v-if="p.area"> · {{ p.area }}</small></button>
            </li>
          </ul>
          <p v-else-if="searching" class="tm-hint" aria-live="polite">Buscando…</p>
          <p v-else-if="searchFailed" class="tm-hint err" role="status">Não foi possível buscar agora. Tente de novo.</p>
          <p v-else-if="query.trim().length >= 2" class="tm-hint" aria-live="polite">Nenhum usuário ativo encontrado.</p>
        </template>
        <p v-if="!chosenUsers.length && !chosenGroups.length" class="tm-note warn" role="status">Escolha ao menos um grupo ou usuário. Sem isso a regra não restringe nada e a publicação do fluxo é recusada.</p>
        <p v-else class="vis-sum" aria-live="polite">{{ peopleSentence }}</p>
      </div>

      <div v-else class="vis-field">
        <p v-if="!flowFields.length" class="tm-note warn" role="status">Este fluxo ainda não tem campos de formulário para comparar. Adicione os campos nas etapas anteriores.</p>
        <ConditionalPanel v-else variant="stage" :model-value="panelValue" :fields="flowFields" :component-label="subject" @change="onConditions" />
      </div>

      <p class="tm-hint">Quem executa a etapa, administradores e auditores sempre a veem{{ mode === 'field' ? '. A regra olha os dados da solicitação e muda quando eles mudam' : '' }}.</p>
    </template>
  </div>
</template>

<style>
@import '@/components/approval/approval.css';
</style>

<style scoped>
/* a coluna de configuração é estreita (~250 px): os três modos dividem a largura e o último pode quebrar em duas linhas */
.vis .o5-seg { max-width: 100%; }
.vis .o5-seg button { padding: 7px 10px; font-size: 12px; line-height: 1.25; }
.vis > .o5-seg { display: grid; grid-template-columns: auto auto minmax(0, 1fr); width: 100%; }
.vis .vis-show { margin-top: 10px; }
.vis-lead { font-size: 12px; color: #43566a; margin: 10px 0 8px; }
.vis-sub { display: block; margin: 10px 0 6px; font-size: 11px; font-weight: 700; color: #667789; }
.vis-chosen { list-style: none; margin: 0 0 8px; padding: 0; display: grid; gap: 4px; }
.vis-chosen li { display: flex; align-items: center; gap: 6px; border: 1px solid #d9e2ea; border-radius: 8px; padding: 5px 8px; background: #fff; font-size: 12px; }
.vis-chosen li span { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.vis-chosen li.gone { border-style: dashed; background: var(--amber-soft); color: #7d5418; }
.vis-chosen small, .vis-results small { color: #667789; }
.vis-x { width: 24px; height: 24px; border: 0; border-radius: 6px; background: transparent; color: #33465a; cursor: pointer; display: grid; place-items: center; }
.vis-x:hover { background: #eef2f5; }
.vis-results { list-style: none; margin: 4px 0 0; padding: 4px; border: 1px solid #d9e2ea; border-radius: 8px; background: #fff; max-height: 180px; overflow: auto; }
.vis-results button { width: 100%; text-align: left; border: 0; background: transparent; padding: 6px 8px; border-radius: 6px; font: inherit; font-size: 12px; color: #283b4d; cursor: pointer; }
.vis-results button:hover, .vis-results button:focus-visible { background: var(--brand-softer); }
.vis-sum { margin: 10px 0 0; padding: 10px 12px; border-radius: 9px; background: var(--brand-softer); color: #2f4050; font-size: 12px; line-height: 1.5; }
.tm-hint.err { color: var(--red); }
.vis .tm-note { margin-top: 10px; }
.vis-field { margin-top: 12px; }
.vis button:focus-visible, .vis-results button:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
</style>
