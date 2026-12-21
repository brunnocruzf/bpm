<script setup lang="ts">
import type { DocItem } from './types'
import { situationPills } from './docCatalog'

/** Pílula de situação do documento (ícone e texto, nunca só cor) e os chips extras de quem lê o rascunho. */
const props = defineProps<{ doc: DocItem }>()
const pills = () => situationPills(props.doc)
</script>

<template>
  <span class="dp" :data-doc-pills="doc.key">
    <span class="tm-pill" :class="pills().main.tone"><i v-if="pills().main.icon" :class="['pi', pills().main.icon]" aria-hidden="true" />{{ pills().main.icon ? ' ' : '● ' }}{{ pills().main.text }}</span>
    <span v-if="doc.current && !doc.archivedAt" class="dp-rev">Rev. {{ doc.current.number }}</span>
    <span v-for="e in pills().extras" :key="e.text" class="tm-pill" :class="e.tone"><i v-if="e.icon" :class="['pi', e.icon]" aria-hidden="true" /> {{ e.text }}</span>
  </span>
</template>

<style scoped>
.dp { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 4px 6px; min-width: 0; }
.dp-rev { color: var(--muted); font-size: 11px; font-weight: 600; }
</style>
