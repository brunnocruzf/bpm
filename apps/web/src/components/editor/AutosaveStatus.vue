<script setup lang="ts">
/** Indicador do salvamento automático, ao lado de "Rascunho vN · Em edição por você" (tela 13). */
import { computed } from 'vue'
import { fmtTime } from '@/composables/format'

export type SaveState = { kind: 'idle' } | { kind: 'saving' } | { kind: 'saved'; at: Date } | { kind: 'error'; reason: string }

const props = defineProps<{ state: SaveState; localCount: number }>()

const view = computed(() => {
  const s = props.state
  if (s.kind === 'saving') return { tone: 'neutral', icon: null, text: 'Salvando...' }
  if (s.kind === 'error') return { tone: 'amber', icon: 'pi-exclamation-triangle', text: `Não salvou: ${s.reason}` }
  if (props.localCount) return { tone: 'amber', icon: 'pi-desktop', text: props.localCount === 1 ? '1 alteração só neste navegador' : `${props.localCount} alterações só neste navegador` }
  if (s.kind === 'saved') return { tone: 'green', icon: 'pi-check', text: `Salvo automaticamente às ${fmtTime(s.at)}` }
  return null
})
</script>

<template>
  <span class="autosave" role="status">
    <span v-if="view" class="tm-pill" :class="view.tone">
      <span v-if="!view.icon" class="tm-spinner small" aria-hidden="true" />
      <i v-else class="pi" :class="view.icon" aria-hidden="true" />
      {{ view.text }}
    </span>
  </span>
</template>

<style scoped>
.autosave { display: inline-flex; }
.tm-spinner.small { width: 10px; height: 10px; border-width: 2px; }
</style>
