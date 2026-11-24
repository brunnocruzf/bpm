<script setup lang="ts">
/** Botão "Agente" do editor (board 09). O estado vem da API; sem permissão ou em demonstração ele não existe. */
import { ref } from 'vue'
import type { AgentButtonState } from '@/composables/aiAgent'

const props = defineProps<{ state: AgentButtonState; open: boolean }>()
const emit = defineEmits<{ toggle: []; settings: [] }>()
const el = ref<HTMLButtonElement | null>(null)
function click() {
  // desabilitado de verdade só para o servidor: aqui o botão segue focável para a dica ser lida
  if (props.state.disabled) { if (props.state.toSettings) emit('settings'); return }
  emit('toggle')
}
defineExpose({ focus: () => el.value?.focus() })
</script>

<template>
  <button
    v-if="state.visible" ref="el" class="tm-btn ag-open" :class="{ on: open }" type="button" :aria-pressed="state.disabled ? undefined : open"
    :aria-disabled="state.disabled ? 'true' : undefined" :aria-expanded="state.disabled ? undefined : open" aria-label="Agente" :aria-describedby="state.tip ? 'ag-btn-tip' : undefined"
    v-tooltip.bottom="state.tip || null" @click="click"
  >
    <i class="pi pi-sparkles" aria-hidden="true" /><span class="bar-text">Agente</span>
    <span v-if="state.limit" class="ag-badge">limite</span>
    <span v-if="state.tip" id="ag-btn-tip" class="tm-sr-only">{{ state.tip }}</span>
  </button>
</template>

<style scoped>
.ag-open { gap: 7px; }
.ag-open.on { background: var(--brand-soft); border-color: var(--brand); color: var(--brand-text); }
.ag-open[aria-disabled='true'] { opacity: 0.6; cursor: not-allowed; }
.ag-badge { display: inline-grid; place-items: center; min-width: 18px; height: 18px; padding: 0 5px; margin-left: 2px; border-radius: 99px; background: #fdecec; color: #a3262a; font-size: 10.5px; font-weight: 700; }
</style>
