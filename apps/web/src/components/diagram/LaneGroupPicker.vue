<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import type { LaneGroup } from './editing'

// Lista de grupos cadastrados para dar nome a uma raia no modo Editar: o nome de uma raia é sempre um grupo do sistema.
const props = defineProps<{
  groups: LaneGroup[]
  /** chave do grupo que a raia já representa */
  current: string | null
  /** grupos que já têm outra raia no desenho (um grupo só tem uma raia) */
  used: string[]
  left: number
  top: number
}>()
/** `close(true)`: fechou pelo teclado, e o foco volta ao diagrama */
const emit = defineEmits<{ pick: [key: string]; close: [byKeyboard: boolean] }>()

const root = ref<HTMLElement>()
const search = ref('')
const input = ref<HTMLInputElement>()
const normalize = (text: string) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
const items = computed(() => {
  const term = normalize(search.value.trim())
  return [...props.groups]
    .filter((g) => !term || normalize(g.name).includes(term) || normalize(g.key).includes(term))
    .sort((a, b) => a.name.localeCompare(b.name, 'pt-BR'))
    .map((g) => ({ ...g, taken: props.used.includes(g.key) && g.key !== props.current }))
})

function choose(item: { key: string; taken: boolean }) {
  if (!item.taken) emit('pick', item.key)
}
function chooseFirst() {
  const first = items.value.find((i) => !i.taken)
  if (first) choose(first)
}
function move(event: KeyboardEvent, step: number) {
  const buttons = [...(root.value?.querySelectorAll<HTMLButtonElement>('.lgp-list button:not([aria-disabled="true"])') ?? [])]
  if (!buttons.length) return
  event.preventDefault()
  const at = buttons.indexOf(document.activeElement as HTMLButtonElement)
  const next = at < 0 ? (step > 0 ? 0 : buttons.length - 1) : (at + step + buttons.length) % buttons.length
  buttons[next].focus()
}
function outside(event: PointerEvent) {
  if (root.value && !root.value.contains(event.target as Node)) emit('close', false)
}

onMounted(async () => {
  await nextTick()
  input.value?.focus({ preventScroll: true })
  document.addEventListener('pointerdown', outside, true)
})
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside, true))
</script>

<template>
  <div ref="root" class="lgp" role="dialog" aria-label="Escolher o grupo da raia" :style="{ left: left + 'px', top: top + 'px' }" @keydown.esc.stop.prevent="emit('close', true)" @keydown.down="move($event, 1)" @keydown.up="move($event, -1)">
    <div class="lgp-title">Grupo desta raia</div>
    <input ref="input" v-model="search" class="lgp-search" type="search" autocomplete="off" placeholder="Buscar grupo" aria-label="Buscar grupo" @keydown.enter.prevent="chooseFirst" />
    <ul class="lgp-list">
      <li v-for="item in items" :key="item.key">
        <button type="button" :aria-disabled="item.taken" :aria-current="item.key === current ? 'true' : undefined" :title="item.taken ? 'Este grupo já tem uma raia no desenho' : undefined" @click="choose(item)">
          <i :class="item.key === current ? 'pi pi-check' : ''" aria-hidden="true" />
          <span class="lgp-name">{{ item.name }}</span>
          <span v-if="item.taken" class="lgp-note">já tem raia</span>
        </button>
      </li>
    </ul>
    <div v-if="!groups.length" class="lgp-empty">Nenhum grupo cadastrado no sistema.</div>
    <div v-else-if="!items.length" class="lgp-empty">Nenhum grupo encontrado.</div>
    <div class="lgp-hint">As etapas da raia passam a ser deste grupo ao aplicar.</div>
  </div>
</template>

<style scoped>
.lgp { position: absolute; z-index: 58; width: 260px; max-width: calc(100% - 16px); box-sizing: border-box; padding: 8px; background: #fff; border: 1px solid #c4d1dc; border-radius: 10px; box-shadow: 0 6px 18px rgba(25, 46, 68, .14); display: grid; gap: 6px; }
.lgp-title { padding: 2px 4px; font-size: 10px; letter-spacing: .09em; text-transform: uppercase; color: #5d6d7e; font-weight: 750; }
.lgp-search { height: 32px; padding: 0 10px; border: 1px solid #c4d1dc; border-radius: 6px; font: inherit; font-size: 13px; color: #2d4153; }
.lgp-search:focus-visible, .lgp-list button:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
.lgp-list { list-style: none; margin: 0; padding: 0; max-height: 220px; overflow-y: auto; display: grid; gap: 1px; }
.lgp-list button { width: 100%; display: flex; align-items: center; gap: 8px; min-height: 32px; padding: 0 8px; border: 0; border-radius: 6px; background: transparent; color: #2d4153; font: inherit; font-size: 13px; text-align: left; cursor: pointer; }
.lgp-list button:hover { background: #eef3f6; }
.lgp-list button[aria-current="true"] { background: var(--brand-softer, #eef3f6); font-weight: 650; }
.lgp-list button[aria-disabled="true"] { color: #6b7b8c; cursor: not-allowed; }
.lgp-list button[aria-disabled="true"]:hover { background: transparent; }
.lgp-list i { flex: 0 0 14px; width: 14px; font-size: 12px; color: var(--brand); }
.lgp-name { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lgp-note { flex: 0 0 auto; font-size: 11px; color: #6b7b8c; }
.lgp-empty { padding: 6px 4px; font-size: 12px; color: #5d6d7e; }
.lgp-hint { padding: 2px 4px 0; font-size: 11px; color: #6b7b8c; border-top: 1px solid #e3eaf0; padding-top: 6px; }
</style>
