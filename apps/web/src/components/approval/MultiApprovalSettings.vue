<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api } from '@/api/http'
import type { FieldInfo, MultiApprovalConfig, UserFieldInfo } from '@/api/types'

interface UserOption { id: string; name: string; area: string | null; groups: string[] | null; is_active: boolean | null }

const MAX_LIST = 20

const props = defineProps<{
  config: MultiApprovalConfig
  groups: { key: string; name: string }[]
  fields: FieldInfo[]
  userFields?: UserFieldInfo[]
  editable: boolean
}>()
const emit = defineEmits<{ update: [config: MultiApprovalConfig] }>()

const users = ref<UserOption[]>([])
const usersFailed = ref(false)
onMounted(async () => {
  try {
    users.value = (await api<{ data: UserOption[] }>('/admin/users')).data
  } catch {
    usersFailed.value = true
  }
})

const activeUsers = computed(() => users.value.filter((u) => u.is_active !== false))
const source = computed(() => props.config.approvers?.source ?? 'group')
const chosen = computed(() => props.config.approvers?.users ?? [])
const freeUsers = computed(() => activeUsers.value.filter((u) => !chosen.value.includes(u.id)))
const userName = (id: string) => users.value.find((u) => u.id === id)?.name ?? 'Pessoa não encontrada'
const groupCount = computed(() => {
  const key = props.config.approvers?.group
  return key && users.value.length ? activeUsers.value.filter((u) => u.groups?.includes(key)).length : null
})
const personFields = computed(() => {
  const seen = new Set<string>()
  const out: { key: string; label: string }[] = []
  for (const f of [...(props.userFields ?? []), ...props.fields.filter((x) => x.type === 'person')]) {
    if (!seen.has(f.key)) { seen.add(f.key); out.push({ key: f.key, label: f.label }) }
  }
  return out
})

const SOURCES: { value: MultiApprovalConfig['approvers']['source']; label: string }[] = [
  { value: 'list', label: 'Lista fixa' },
  { value: 'group', label: 'Um grupo' },
  { value: 'field', label: 'Um campo' },
]
const RULES: { value: MultiApprovalConfig['rule']['type']; label: string; hint?: string }[] = [
  { value: 'all', label: 'Todos aprovam', hint: 'Uma reprovação já reprova (pode encerrar na hora).' },
  { value: 'majority', label: 'Maioria', hint: 'Decide quando um dos lados passa da metade.' },
  { value: 'first', label: 'O primeiro que responder' },
  { value: 'min', label: 'Pelo menos' },
]

function patch(change: Partial<MultiApprovalConfig>) {
  emit('update', { ...props.config, ...change })
}
function setSource(s: MultiApprovalConfig['approvers']['source']) {
  patch({ approvers: { source: s } })
}
function setApprovers(change: Partial<MultiApprovalConfig['approvers']>) {
  patch({ approvers: { ...props.config.approvers, ...change } })
}
function setRule(type: MultiApprovalConfig['rule']['type']) {
  patch({ rule: type === 'min' ? { type, min: props.config.rule?.min ?? 1 } : { type } })
}
function setMin(raw: string) {
  const n = Math.max(1, Math.min(MAX_LIST, Math.trunc(Number(raw)) || 1))
  patch({ rule: { type: 'min', min: n } })
}
function addUser(id: string) {
  if (id && chosen.value.length < MAX_LIST) setApprovers({ users: [...chosen.value, id] })
}
function removeUser(i: number) {
  setApprovers({ users: chosen.value.filter((_, idx) => idx !== i) })
}
function moveUser(i: number, delta: number) {
  const next = [...chosen.value]
  next.splice(i + delta, 0, ...next.splice(i, 1))
  setApprovers({ users: next })
}
</script>

<template>
  <div class="ma">
    <div class="tm-field">
      <label>Quem aprova <span class="tm-req">*</span></label>
      <div class="o5-seg" role="group" aria-label="De onde vêm os aprovadores">
        <button v-for="s in SOURCES" :key="s.value" type="button" :class="{ on: source === s.value }" :aria-pressed="source === s.value" :disabled="!editable" @click="setSource(s.value)">{{ s.label }}</button>
      </div>

      <div v-if="source === 'group'" style="margin-top:8px">
        <select :value="config.approvers?.group ?? ''" :disabled="!editable" aria-label="Grupo de aprovadores" @change="setApprovers({ group: ($event.target as HTMLSelectElement).value || undefined })">
          <option value="">Selecione o grupo...</option>
          <option v-for="g in groups" :key="g.key" :value="g.key">{{ g.name }}</option>
        </select>
        <div class="tm-hint">
          Cada pessoa do grupo recebe a própria tarefa.
          <template v-if="groupCount !== null">Hoje o grupo tem {{ groupCount }} {{ groupCount === 1 ? 'pessoa ativa' : 'pessoas ativas' }}.</template>
          A lista é fechada quando a solicitação chega a esta etapa.
        </div>
      </div>

      <div v-else-if="source === 'field'" style="margin-top:8px">
        <select :value="config.approvers?.field ?? ''" :disabled="!editable" aria-label="Campo com os aprovadores" @change="setApprovers({ field: ($event.target as HTMLSelectElement).value || undefined })">
          <option value="">Selecione o campo...</option>
          <option v-for="f in personFields" :key="f.key" :value="f.key">{{ f.label }}</option>
        </select>
        <div class="tm-hint">
          Cada pessoa indicada no campo recebe a própria tarefa.
          <template v-if="!personFields.length">Este fluxo ainda não tem campo de pessoa nem consulta de colaborador.</template>
        </div>
      </div>

      <div v-else style="margin-top:8px">
        <div v-if="chosen.length" class="o5-rowlist">
          <div v-for="(id, i) in chosen" :key="id" class="o5-rowitem">
            <span class="o5-order" aria-hidden="true">{{ i + 1 }}</span>
            <span class="o5-m">{{ userName(id) }}</span>
            <template v-if="editable">
              <button type="button" class="tm-btn ghost small icon" :disabled="i === 0" aria-label="Subir" @click="moveUser(i, -1)"><i class="pi pi-arrow-up" aria-hidden="true" /></button>
              <button type="button" class="tm-btn ghost small icon" :disabled="i === chosen.length - 1" aria-label="Descer" @click="moveUser(i, 1)"><i class="pi pi-arrow-down" aria-hidden="true" /></button>
              <button type="button" class="tm-btn ghost small icon" :aria-label="`Remover ${userName(id)}`" @click="removeUser(i)"><i class="pi pi-times" aria-hidden="true" /></button>
            </template>
          </div>
        </div>
        <select :value="''" :disabled="!editable || chosen.length >= MAX_LIST || usersFailed" aria-label="Adicionar aprovador" :style="chosen.length ? 'margin-top:8px' : ''" @change="addUser(($event.target as HTMLSelectElement).value)">
          <option value="">{{ chosen.length >= MAX_LIST ? `Máximo de ${MAX_LIST} aprovadores` : 'Adicionar aprovador...' }}</option>
          <option v-for="u in freeUsers" :key="u.id" :value="u.id">{{ u.name }}{{ u.area ? ` — ${u.area}` : '' }}</option>
        </select>
        <div class="tm-hint">
          <template v-if="usersFailed">Não foi possível carregar a lista de pessoas.</template>
          <template v-else>Cada pessoa da lista recebe a própria tarefa. Pessoas inativas ou sem papel para executar tarefas ficam de fora.</template>
        </div>
      </div>
    </div>

    <div class="tm-field">
      <label>Como respondem</label>
      <div class="o5-seg" role="group" aria-label="Ordem das respostas">
        <button type="button" :class="{ on: config.mode !== 'sequential' }" :aria-pressed="config.mode !== 'sequential'" :disabled="!editable" @click="patch({ mode: 'parallel' })">Ao mesmo tempo</button>
        <button type="button" :class="{ on: config.mode === 'sequential' }" :aria-pressed="config.mode === 'sequential'" :disabled="!editable" @click="patch({ mode: 'sequential' })">Um depois do outro</button>
      </div>
      <div v-if="config.mode === 'sequential'" class="tm-hint">Cada pessoa só recebe a tarefa quando a anterior responde, na ordem da lista.</div>
    </div>

    <div class="tm-field">
      <label>Quando está decidido <span class="tm-req">*</span></label>
      <div class="o4-opts">
        <label v-for="r in RULES" :key="r.value" class="o4-opt" :class="{ sel: config.rule?.type === r.value }">
          <input type="radio" name="ma-rule" :checked="config.rule?.type === r.value" :disabled="!editable" @change="setRule(r.value)" />
          <span>
            <b>{{ r.label }}
              <template v-if="r.value === 'min'">
                <input type="number" min="1" :max="MAX_LIST" :value="config.rule?.min ?? 1" :disabled="!editable || config.rule?.type !== 'min'" aria-label="Quantidade mínima de aprovações" style="width:56px;display:inline-block" @change="setMin(($event.target as HTMLInputElement).value)" />
                aprovações
              </template>
            </b>
            <small v-if="r.hint">{{ r.hint }}</small>
          </span>
        </label>
      </div>
    </div>

    <div class="tm-field o4-exec">
      <label>Opções</label>
      <label class="o4-chk">
        <input type="checkbox" :checked="!!config.rejectEndsNow" :disabled="!editable" @change="patch({ rejectEndsNow: ($event.target as HTMLInputElement).checked })" />
        <span><b>Reprovação encerra na hora</b><small>Qualquer reprovação decide «reprovado» sem esperar os demais.</small></span>
      </label>
      <label class="o4-chk">
        <input type="checkbox" :checked="config.showWho !== false" :disabled="!editable" @change="patch({ showWho: ($event.target as HTMLInputElement).checked })" />
        <span><b>Mostrar quem já respondeu</b><small>Cada aprovador vê quem respondeu, sem ver o voto antes da decisão.</small></span>
      </label>
    </div>
  </div>
</template>

<style scoped>
@import './approval.css';
</style>
