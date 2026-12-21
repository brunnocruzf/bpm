<script setup lang="ts">
/**
 * Escolha de uma pessoa com busca por nome (GET /directory/people). Um select com todos não serve: o designer não tem
 * acesso a /admin/users e uma organização grande não cabe numa lista. Padrão combobox: setas, Enter e Esc.
 */
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { searchPeople, type PersonOption } from './usePeople'

export interface PickedPerson { id: string; name: string; type?: 'user' | 'group' }

const props = withDefaults(defineProps<{
  modelValue: PickedPerson | null
  inputId: string
  disabled?: boolean
  placeholder?: string
  /** Inclui grupos na busca (revisores). Quem escolhe recebe `type` para saber o que veio. */
  groups?: boolean
  /** Já escolhidos, no formato `user:<id>` / `group:<id>`: não voltam na lista (para "adicionar" sem repetir). */
  exclude?: string[]
  /** Mostra "Remover" ao lado da pessoa escolhida. Campos obrigatórios (dono do processo) desligam, para não limpar sem querer. */
  clearable?: boolean
}>(), { clearable: true })
const emit = defineEmits<{ 'update:modelValue': [value: PickedPerson | null] }>()

const query = ref('')
const open = ref(false)
const loading = ref(false)
const failed = ref(false)
const results = ref<PersonOption[]>([])
const active = ref(-1)
const changing = ref(false)
const listId = `${props.inputId}-list`
let timer: number | undefined
let seq = 0

const showInput = computed(() => !props.modelValue || changing.value)
const status = computed(() => {
  if (loading.value) return 'Buscando…'
  if (failed.value) return 'Não foi possível buscar agora.'
  const n = results.value.length
  // com grupos a lista mistura pessoas e grupos: "pessoas encontradas" mentiria para o leitor de tela
  if (props.groups) return `${n} ${n === 1 ? 'resultado encontrado' : 'resultados encontrados'}`
  return `${n} ${n === 1 ? 'pessoa encontrada' : 'pessoas encontradas'}`
})

async function run() {
  const mine = ++seq
  loading.value = true
  failed.value = false
  try {
    const found = (await searchPeople(query.value, { groups: props.groups })).filter((p) => !props.exclude?.includes(`${p.type}:${p.id}`))
    if (mine !== seq) return
    results.value = found
    active.value = found.length ? 0 : -1
  } catch {
    if (mine !== seq) return
    results.value = []
    failed.value = true
  } finally {
    if (mine === seq) loading.value = false
  }
}
function schedule() {
  window.clearTimeout(timer)
  timer = window.setTimeout(() => void run(), 250)
}
function onFocus() {
  open.value = true
  if (!results.value.length) void run()
}
function onInput() {
  open.value = true
  schedule()
}
function choose(p: PersonOption) {
  emit('update:modelValue', { id: p.id, name: p.name, type: p.type })
  query.value = ''
  open.value = false
  changing.value = false
  results.value = []
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'ArrowDown') {
    e.preventDefault()
    open.value = true
    active.value = Math.min(results.value.length - 1, active.value + 1)
  } else if (e.key === 'ArrowUp') {
    e.preventDefault()
    active.value = Math.max(0, active.value - 1)
  } else if (e.key === 'Enter') {
    if (open.value && results.value[active.value]) {
      e.preventDefault()
      choose(results.value[active.value])
    }
  } else if (e.key === 'Escape') {
    if (open.value) {
      e.preventDefault()
      e.stopPropagation()
      open.value = false
    } else if (changing.value) {
      // marca o Esc como tratado: no cartão do diagrama ampliado o mesmo Esc reduziria o cartão
      e.preventDefault()
      changing.value = false
    }
  }
}
function startChange() {
  changing.value = true
  query.value = ''
  results.value = []
  void nextTick(() => document.getElementById(props.inputId)?.focus())
}
function clear() {
  emit('update:modelValue', null)
  changing.value = false
}
onBeforeUnmount(() => window.clearTimeout(timer))
</script>

<template>
  <div class="pp">
    <div v-if="!showInput" class="pp-chosen">
      <span class="pp-name">{{ modelValue!.name }}</span>
      <!-- o id deriva do `inputId`: com pessoa escolhida não há campo, então o pedido de foco do painel cai neste botão -->
      <button :id="`${inputId}-change`" type="button" class="tm-link-btn" :disabled="disabled" @click="startChange">Trocar</button>
      <button v-if="clearable" type="button" class="tm-link-btn" :disabled="disabled" @click="clear">Remover</button>
    </div>
    <div v-else class="pp-box">
      <input
        :id="inputId"
        v-model="query"
        type="text"
        role="combobox"
        autocomplete="off"
        aria-autocomplete="list"
        maxlength="80"
        :aria-expanded="open"
        :aria-controls="listId"
        :aria-activedescendant="open && active >= 0 ? `${listId}-${active}` : undefined"
        :disabled="disabled"
        :placeholder="placeholder ?? (groups ? 'Buscar pessoa ou grupo pelo nome…' : 'Buscar pessoa pelo nome…')"
        @focus="onFocus"
        @input="onInput"
        @keydown="onKey"
        @blur="open = false"
      />
      <span class="tm-sr-only" role="status">{{ open ? status : '' }}</span>
      <ul v-show="open" :id="listId" class="pp-list" role="listbox" :aria-label="groups ? 'Pessoas e grupos' : 'Pessoas'">
        <li v-if="loading && !results.length" class="pp-note" role="presentation">Buscando…</li>
        <li v-else-if="failed" class="pp-note err" role="presentation">Não foi possível buscar agora. Tente de novo.</li>
        <li v-else-if="!results.length" class="pp-note" role="presentation">{{ groups ? 'Nenhuma pessoa ou grupo encontrado.' : 'Ninguém encontrado.' }}</li>
        <li
          v-for="(p, i) in results"
          :id="`${listId}-${i}`"
          :key="`${p.type}:${p.id}`"
          role="option"
          :aria-selected="i === active"
          :class="{ on: i === active }"
          @mousedown.prevent="choose(p)"
          @mousemove="active = i"
        >
          <b>{{ p.name }}</b><small v-if="p.type === 'group'" class="pp-tag"> · grupo</small><small v-else-if="p.area"> · {{ p.area }}</small>
        </li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.pp { position: relative; min-width: 0; }
.pp-chosen { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; min-height: 38px; padding: 6px 10px; border: 1px solid var(--line); border-radius: 8px; background: var(--surface); }
.pp-name { font-weight: 650; overflow-wrap: anywhere; }
.pp-box { position: relative; }
.pp-list { position: absolute; z-index: 30; left: 0; right: 0; top: calc(100% + 4px); margin: 0; padding: 4px; list-style: none; max-height: 240px; overflow: auto; background: var(--surface); border: 1px solid var(--line); border-radius: 8px; box-shadow: 0 8px 22px rgba(25, 46, 68, .14); }
.pp-list li[role='option'] { padding: 8px 10px; border-radius: 6px; cursor: pointer; font-size: 13px; }
.pp-list li.on { background: var(--brand-softer); }
.pp-list small { color: var(--muted); }
.pp-note { padding: 8px 10px; font-size: 12px; color: var(--muted); }
.pp-note.err { color: var(--red); }
</style>
