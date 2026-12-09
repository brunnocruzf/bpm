<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useAreaAdmin } from './useAreaAdmin'

/** Menu "⋯" de uma área: Renomear (secundário) e Excluir (vermelho). Na última área, Excluir fica desabilitado, com o motivo escrito. */
const areaAdmin = useAreaAdmin()
const root = ref<HTMLElement | null>(null)
const style = ref<Record<string, string>>({})
const target = computed(() => areaAdmin.menu)
const lastArea = computed(() => (target.value ? areaAdmin.isLast(target.value.area) : false))
const items = () => Array.from(root.value?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]') ?? [])

function place() {
  const m = target.value
  if (!m) return
  const r = m.anchor.getBoundingClientRect()
  const width = 236
  const margin = 8
  // ao lado do botão; sem espaço à direita (tela estreita) o menu abre sobre a lista, alinhado à margem
  let left = r.right + 6
  if (left + width > window.innerWidth - margin) left = Math.max(margin, window.innerWidth - width - margin)
  const height = root.value?.offsetHeight ?? 120
  let top = r.top
  if (top + height > window.innerHeight - margin) top = Math.max(margin, window.innerHeight - height - margin)
  style.value = { left: `${left}px`, top: `${top}px` }
}

watch(target, async (m) => {
  if (!m) { off(); return }
  await nextTick()
  place()
  items()[0]?.focus()
  document.addEventListener('pointerdown', onOutside, true)
  window.addEventListener('resize', place)
  window.addEventListener('scroll', onScroll, true)
})

function off() {
  document.removeEventListener('pointerdown', onOutside, true)
  window.removeEventListener('resize', place)
  window.removeEventListener('scroll', onScroll, true)
}
function onScroll() { close() }
function close(restoreFocus = false) { areaAdmin.closeMenu(restoreFocus) }
function onOutside(e: Event) {
  const t = e.target as Node
  if (root.value?.contains(t) || target.value?.anchor.contains(t)) return
  close()
}
function move(step: number) {
  const list = items()
  if (!list.length) return
  const at = list.indexOf(document.activeElement as HTMLButtonElement)
  list[(at + step + list.length) % list.length].focus()
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape') { e.preventDefault(); close(true) }
  else if (e.key === 'ArrowDown') { e.preventDefault(); move(1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1) }
  else if (e.key === 'Home') { e.preventDefault(); items()[0]?.focus() }
  else if (e.key === 'End') { e.preventDefault(); items().at(-1)?.focus() }
  else if (e.key === 'Tab') close()
}
onBeforeUnmount(off)
</script>

<template>
  <div v-if="target" ref="root" class="ar-menu" role="menu" :aria-label="`Opções da área ${target.area}`" :style="style" @keydown="onKey">
    <button type="button" role="menuitem" class="second" @click="areaAdmin.openRename(target.area)"><i class="pi pi-pencil" aria-hidden="true" /> Renomear área…</button>
    <div class="sep" role="separator" />
    <button v-if="!lastArea" type="button" role="menuitem" class="danger" @click="areaAdmin.openDelete(target.area)"><i class="pi pi-trash" aria-hidden="true" /> Excluir área…</button>
    <template v-else>
      <button type="button" role="menuitem" class="danger" aria-disabled="true" aria-describedby="ar-why-last" @click.prevent><i class="pi pi-trash" aria-hidden="true" /> Excluir área…</button>
      <div id="ar-why-last" class="why">Mantenha ao menos uma área. Crie outra para poder excluir esta.</div>
    </template>
  </div>
</template>
