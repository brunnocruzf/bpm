<script setup lang="ts">
import { computed } from 'vue'
import type { CallChild } from '@/api/types'
import StatusPill from '@/components/StatusPill.vue'
import { fmtDateTime } from '@/composables/format'

const props = defineProps<{ child: CallChild; lockedText?: string | null }>()

// currentStages vem do servidor como nomes ou como objetos com o nome
const stages = computed(() => props.child.currentStages
  .map((s) => (typeof s === 'string' ? s : String((s as { name?: string; stageName?: string; label?: string })?.name ?? (s as { stageName?: string })?.stageName ?? (s as { label?: string })?.label ?? '')))
  .filter(Boolean))
const sent = computed(() => (props.child.sentData ?? []).map((d) => d.label).join(', '))
</script>

<template>
  <div class="o5-child">
    <div class="o5-linkrow">
      <i class="pi" :class="child.canOpen ? 'pi-sitemap' : 'pi-lock'" aria-hidden="true" />
      <RouterLink v-if="child.canOpen && child.id" :to="{ name: 'instance', params: { id: child.id } }">{{ child.number }} · {{ child.flowName }}</RouterLink>
      <b v-else>{{ child.number }} · {{ child.flowName }}</b>
      <StatusPill :status="child.status" />
      <span v-if="child.resultLabel" class="tm-pill brand">{{ child.resultLabel }}</span>
    </div>
    <small v-if="stages.length">Etapa atual: {{ stages.join(', ') }}<template v-if="child.startedAt"> · aberta em {{ fmtDateTime(child.startedAt) }}</template></small>
    <small v-else-if="child.endedAt">Encerrada em {{ fmtDateTime(child.endedAt) }}</small>
    <small v-if="sent">Dados enviados: {{ sent }}</small>
    <small v-if="lockedText && !child.canOpen">{{ lockedText }}</small>
  </div>
</template>

<style scoped>
@import './callFlow.css';
</style>
