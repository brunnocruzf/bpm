<script setup lang="ts">
import { computed } from 'vue'
import DiagramGlyph from './DiagramGlyph.vue'
import type { DiagramView } from './useDiagramView'

// Paleta do modo Editar: só os 7 elementos que o BPM executa e 4 ferramentas, com nomes.
const props = defineProps<{ view: DiagramView }>()
const { paletteItems, activeTool } = props.view
type Entry = (typeof paletteItems.value)[number]
const tools = computed(() => paletteItems.value.filter((e) => e.group === 'tools'))
const creates = computed(() => paletteItems.value.filter((e) => e.group === 'create'))

function press(event: MouseEvent, entry: Entry) {
  // pelo teclado não há onde soltar: o elemento entra numa posição livre da área visível
  if (event.detail === 0 && entry.group === 'create') props.view.placeElement(entry.key.replace('create.', ''))
  else entry.action.click(event)
}
function drag(event: DragEvent, entry: Entry) {
  event.preventDefault()
  entry.action.dragstart(event)
}
</script>

<template>
  <div class="dg-palette" data-tour="diagrama-paleta" role="toolbar" aria-label="Paleta do diagrama">
    <div class="pg">Ferramentas</div>
    <button v-for="entry in tools" :key="entry.key" type="button" :aria-pressed="(activeTool ?? 'hand') === entry.toolName" @click="press($event, entry)">
      <i :class="entry.icon" aria-hidden="true" />{{ entry.label }}
    </button>
    <div class="pg">Adicionar</div>
    <button v-for="entry in creates" :key="entry.key" :data-tour="entry.key === 'create.user-task' ? 'diagrama-paleta-tarefa' : undefined" type="button" draggable="true" @click="press($event, entry)" @dragstart="drag($event, entry)">
      <DiagramGlyph :kind="entry.glyph!" />{{ entry.label }}
    </button>
  </div>
</template>
