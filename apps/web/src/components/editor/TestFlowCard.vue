<script setup lang="ts">
/**
 * "Fluxo testado": o mesmo desenho do acompanhamento da instância (BpmnViewer), num cartão de altura fixa e recolhível.
 * Aberto com o teste em andamento; recolhido em "Pronto para abrir" e em telas estreitas (a pessoa preenche o formulário primeiro).
 */
import { computed, ref } from 'vue'
import BpmnViewer from '@/components/runtime/BpmnViewer.vue'

const props = defineProps<{
  flowKey: string
  version: number
  xml: string
  active: string[]
  completed: string[]
  endElement: string | null
  /** nome da etapa atual, no cabeçalho */
  currentStage?: string | null
  /** o rascunho mudou depois deste teste: o desenho é o do rascunho atual */
  changedSince?: boolean
  /** recolhido por padrão (pronto para abrir) */
  startCollapsed?: boolean
}>()

const narrow = typeof window.matchMedia === 'function' && window.matchMedia('(max-width: 560px)').matches
const choice = ref<boolean | null>(null)
const open = computed(() => (choice.value !== null ? choice.value : !props.startCollapsed && !narrow))
// altura EXPLÍCITA do canvas (o BpmnViewer a aplica no próprio canvas): "100%" não resolvia e o desenho cobria o cartão seguinte
const compact = typeof window.matchMedia === 'function' && window.matchMedia('(max-width: 900px)').matches
const canvasHeight = compact ? '200px' : 'clamp(220px, 34vh, 320px)'
</script>

<template>
  <section class="tm-panel flow-card" aria-label="Fluxo testado">
    <div class="tm-panel-head">
      <div>
        <div class="tm-panel-title">Fluxo testado<template v-if="currentStage"> · etapa atual: {{ currentStage }}</template></div>
        <div class="tm-panel-caption">Azul: etapas atuais · verde: concluídas · apagadas: ainda não alcançadas<template v-if="changedSince"> · o rascunho mudou depois deste teste: o desenho é o do rascunho atual</template></div>
      </div>
      <button class="tm-btn small ghost" :aria-expanded="open" aria-controls="flow-body" @click="choice = !open"><i class="pi" :class="open ? 'pi-angle-up' : 'pi-angle-down'" aria-hidden="true" /> {{ open ? 'Recolher' : 'Mostrar o fluxo' }}</button>
    </div>
    <!-- v-if, e não v-show: ao abrir, o desenho é montado já com o tamanho certo e se ajusta ao cartão -->
    <div v-if="open" id="flow-body" class="flow-body">
      <BpmnViewer :flow-key="flowKey" :version="version" :xml="xml" :active="active" :completed="completed" :end-element="endElement" :height="canvasHeight" :auto-minimap="false" />
    </div>
  </section>
</template>

<style scoped>
.flow-card { margin-bottom: 14px; }
/* altura fixa: o formulário que a pessoa precisa preencher não é empurrado para fora da tela */
/* o cartão fecha o desenho: nada sai dele (minimapa, selo do bpmn.io e canvas ficam dentro) */
.flow-body { position: relative; padding: 10px; overflow: hidden; contain: layout paint; }
</style>
