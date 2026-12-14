<script setup lang="ts">
/** Desfazer e Refazer na ponta direita da faixa de abas: só da aba aberta, com a dica do que volta. */
import { computed } from 'vue'

const props = defineProps<{ undoLabel: string | null; redoLabel: string | null; busy?: boolean; iconOnly?: boolean }>()
const emit = defineEmits<{ undo: []; redo: [] }>()

const undoTip = computed(() => (props.undoLabel ? `Desfazer: ${props.undoLabel}` : 'Nada para desfazer nesta aba'))
const redoTip = computed(() => (props.redoLabel ? `Refazer: ${props.redoLabel}` : 'Nada para refazer nesta aba'))
</script>

<template>
  <span class="tm-btn-group" role="group" aria-label="Desfazer e refazer">
    <button class="tm-btn small" :disabled="!undoLabel || busy" :aria-label="undoTip" v-tooltip.bottom="undoTip" @click="emit('undo')">
      <i class="pi pi-undo" aria-hidden="true" /><span v-if="!iconOnly"> Desfazer</span>
    </button>
    <button class="tm-btn small" :disabled="!redoLabel || busy" :aria-label="redoTip" v-tooltip.bottom="redoTip" @click="emit('redo')">
      <i class="pi pi-undo mirrored" aria-hidden="true" /><span v-if="!iconOnly"> Refazer</span>
    </button>
  </span>
</template>

<style scoped>
.mirrored { transform: scaleX(-1); }
</style>
