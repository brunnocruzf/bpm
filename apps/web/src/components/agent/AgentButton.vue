<script setup lang="ts">
/** Botão "Agente" do editor (board 09), como FAB no canto inferior direito. O estado vem da API; sem permissão ou em demonstração ele não existe. */
import { ref } from 'vue'
import type { AgentButtonState } from '@/composables/aiAgent'

const props = withDefaults(defineProps<{ state: AgentButtonState; open: boolean; preparing?: boolean }>(), { preparing: false })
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
    v-if="state.visible" ref="el" data-tour="agente-botao" class="ag-fab" :class="{ on: open, nudge: !open && !state.disabled }" type="button" :aria-pressed="state.disabled ? undefined : open"
    :aria-disabled="state.disabled ? 'true' : undefined" :aria-expanded="state.disabled ? undefined : open" aria-label="Agente" :aria-describedby="state.tip ? 'ag-btn-tip' : undefined"
    v-tooltip.left="state.tip || 'Abre o assistente de IA deste fluxo'" @click="click"
  >
    <i class="pi pi-sparkles" aria-hidden="true" /><span>Agente de IA</span>
    <span v-if="preparing && !open" class="ag-dot" role="status" aria-label="Agente preparando uma proposta" />
    <span v-if="state.limit" class="ag-badge">limite</span>
    <span v-if="state.tip" id="ag-btn-tip" class="tm-sr-only">{{ state.tip }}</span>
  </button>
</template>

<style>
/* reserva o espaço do botão flutuante no fim da página, para ele não cobrir o último painel */
body:has(.ag-fab) { padding-bottom: 84px; }
</style>

<style scoped>
/* FAB compacto no canto inferior direito, com um pulso suave que convida o clique */
.ag-fab {
  position: fixed; right: max(16px, env(safe-area-inset-right, 0px)); bottom: max(16px, env(safe-area-inset-bottom, 0px)); z-index: 20;
  display: inline-flex; align-items: center; gap: 8px; height: 52px; padding: 0 22px;
  border: 0; border-radius: 26px; background: var(--brand); color: var(--surface); font: inherit; font-size: 15px; font-weight: 700; cursor: pointer;
  box-shadow: 0 8px 20px rgba(8, 107, 119, 0.35);
  transition: transform 0.18s ease, box-shadow 0.18s ease;
}
.ag-fab i { font-size: 18px; }
.ag-fab:hover { transform: translateY(-3px) scale(1.04); box-shadow: 0 14px 28px rgba(8, 107, 119, 0.45), 0 0 0 6px rgba(8, 107, 119, 0.15); }
.ag-fab:focus-visible { outline: 3px solid var(--brand-soft); outline-offset: 2px; }
.ag-fab.on { background: var(--brand-text); }
.ag-fab[aria-disabled='true'] { opacity: 0.6; cursor: not-allowed; }
.ag-fab.nudge { animation: ag-pulse 2.4s ease-out infinite; }
.ag-fab.nudge:hover { animation: none; }
@keyframes ag-pulse {
  0% { box-shadow: 0 8px 20px rgba(8, 107, 119, 0.35), 0 0 0 0 rgba(8, 107, 119, 0.4); }
  70% { box-shadow: 0 8px 20px rgba(8, 107, 119, 0.35), 0 0 0 14px rgba(8, 107, 119, 0); }
  100% { box-shadow: 0 8px 20px rgba(8, 107, 119, 0.35), 0 0 0 0 rgba(8, 107, 119, 0); }
}
@media (prefers-reduced-motion: reduce) { .ag-fab.nudge { animation: none; } }
@media (max-width: 420px) { .ag-fab { right: max(12px, env(safe-area-inset-right, 0px)); bottom: max(12px, env(safe-area-inset-bottom, 0px)); height: 48px; padding: 0 18px; } }
.ag-badge { display: inline-grid; place-items: center; min-width: 18px; height: 18px; padding: 0 5px; margin-left: 2px; border-radius: 99px; background: #fdecec; color: #a3262a; font-size: 10.5px; font-weight: 700; }
.ag-dot { width: 10px; height: 10px; border-radius: 50%; background: #ffd166; border: 2px solid var(--surface); margin-left: 2px; flex: none; }
</style>
