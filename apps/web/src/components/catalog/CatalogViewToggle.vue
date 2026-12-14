<script setup lang="ts">
import type { CatalogViewMode } from '@/composables/catalogView'

defineProps<{ modelValue: CatalogViewMode }>()
const emit = defineEmits<{ 'update:modelValue': [mode: CatalogViewMode] }>()

const OPTIONS: { mode: CatalogViewMode; icon: string; label: string }[] = [
  { mode: 'cartoes', icon: 'pi pi-th-large', label: 'Ver em cartões' },
  { mode: 'lista', icon: 'pi pi-list', label: 'Ver em lista' },
]
</script>

<template>
  <div class="x-view" role="group" aria-label="Visualização">
    <button
      v-for="o in OPTIONS" :key="o.mode" v-tooltip.top="o.label" class="x-view-btn" type="button"
      :aria-pressed="modelValue === o.mode" :aria-label="o.label" :data-view="o.mode" @click="emit('update:modelValue', o.mode)"
    ><i :class="o.icon" aria-hidden="true" /></button>
  </div>
</template>

<style scoped>
/* dois botões só com ícone, cantos de 8px (o mesmo raio dos botões do app); o ativo usa a cor da marca, translúcida */
.x-view { display: inline-flex; gap: 4px; }
.x-view-btn { display: grid; place-items: center; width: 28px; height: 28px; padding: 0; border: 1px solid var(--line-strong); border-radius: 8px; background: #fff; color: #344455; font-size: 12px; cursor: pointer; }
.x-view-btn:hover { background: #f4f7f9; }
.x-view-btn[aria-pressed="true"] { border-color: color-mix(in srgb, var(--brand) 55%, transparent); background: color-mix(in srgb, var(--brand) 20%, transparent); color: var(--brand-text); box-shadow: none; }
.x-view-btn:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
</style>
