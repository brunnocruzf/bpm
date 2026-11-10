<script setup lang="ts">
import type { DiagramView } from './useDiagramView'

// Moldura do diagrama: canvas, faixa de raias fixas e, ao lado do canvas, o painel de detalhes.
// O canvas termina onde o painel começa; assim o minimapa e a marca d'água do bpmn.io nunca ficam cobertos.
const props = defineProps<{ view: DiagramView; height?: string; tracking?: boolean }>()
const { pins, pinsVisible } = props.view
</script>

<template>
  <div class="dg-frame">
    <div :ref="(el) => (view.wrapEl.value = el as HTMLElement)" class="dg-stage-wrap">
      <div v-if="pinsVisible" class="dg-lanepins" aria-hidden="true">
        <div v-for="pin in pins" :key="pin.key" class="dg-lanepin" :style="{ top: pin.top + 'px', height: pin.height + 'px' }"><span :title="pin.name">{{ pin.name }}</span></div>
      </div>
      <div :ref="(el) => (view.canvasEl.value = el as HTMLElement)" class="dg-canvas bpmn-canvas" :class="{ 'tm-diagram-tracking': tracking }" tabindex="0" aria-label="Diagrama do processo" :style="height ? { height } : undefined" />
      <slot name="overlay" />
      <slot name="busy" />
    </div>
    <slot name="inspector" />
  </div>
</template>
