<script setup lang="ts">
import { computed } from 'vue'
import type { AiProposalItem } from '@/api/types'
import { propDiffs } from './proposalModel'
import StageConfigPreview from './StageConfigPreview.vue'

/**
 * Detalhes de uma etapa da proposta. No cartão da conversa (`card`) a frase do servidor (`item.description`) já traz a operação
 * e a espera: cada informação aparece uma vez. No painel abaixo do diagrama não há essa frase, então o painel mostra tudo.
 */
const props = defineProps<{ item: AiProposalItem; card?: boolean }>()
const p = computed(() => props.item.preview)
const diffs = computed(() => propDiffs(props.item).filter(d => d.prop === 'sla'))
const reminder = computed(() => {
  const after = p.value.after
  return after && !Array.isArray(after) && 'sla' in after ? after.sla?.reminders?.text : null
})
const norm = (t: string) => t.trim().replace(/[.\s]+$/, '').toLowerCase()
const said = (t: string | null | undefined) => !!t && norm(props.item.description ?? '').includes(norm(t))
const operation = computed(() => {
  if (p.value.kind !== 'service_task' || !p.value.config || !('operation' in p.value.config)) return null
  return { label: p.value.config.operation?.label ?? null }
})
const showOperation = computed(() => {
  if (!operation.value) return false
  if (!props.card) return true
  return operation.value.label !== null && !said(operation.value.label)
})
const showTimer = computed(() => !!p.value.config?.timer && (!props.card || !said(p.value.config.timer.text)))
</script>

<template>
  <div v-if="item.type === 'stage'" class="stage-details">
    <p v-if="showOperation && operation" :class="{ none: operation.label === null }"><i class="pi pi-cog" aria-hidden="true" /> {{ operation.label ?? 'Integração não escolhida' }}</p>
    <p v-if="showTimer && p.config?.timer"><i class="pi pi-clock" aria-hidden="true" /> {{ p.config.timer.text }}</p>
    <p v-if="!card && p.description">{{ p.description }}</p>
    <dl v-if="diffs.length" aria-label="Antes e depois do prazo">
      <template v-for="d in diffs" :key="d.prop"><dt>Antes</dt><dd>{{ d.before }}</dd><dt>Depois</dt><dd>{{ d.after }}</dd></template>
    </dl>
    <p v-if="reminder && !(card && said(reminder))">{{ reminder }}</p>
    <!-- B14: subprocesso, e-mail da etapa, devolução e aprovação por várias pessoas -->
    <StageConfigPreview :item="item" :card="card" />
  </div>
</template>

<style scoped>
.stage-details { color: #43566a; font-size: 12px; overflow-wrap: anywhere; }
p { margin: 4px 0 0; white-space: pre-line; }
p.none { color: #7a5200; font-weight: 700; }
dl { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 2px 10px; margin: 6px 0 0; }
dt { font-weight: 600; } dd { margin: 0; }
</style>
