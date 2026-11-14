<script setup lang="ts">
import type { TaskApproval } from '@/api/types'
import { fmtDateTime } from '@/composables/format'

defineProps<{ approval: TaskApproval }>()

const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]!.toUpperCase()).join('')
</script>

<template>
  <section class="tm-panel ma-gap" aria-label="Quem responde">
    <div class="tm-panel-head">
      <div class="tm-panel-title">Quem responde</div>
      <span class="tm-pill neutral">{{ approval.answered }} de {{ approval.total }}</span>
    </div>
    <div class="tm-panel-body">
      <div v-if="approval.roster" class="o5-votes ma-flush">
        <div v-for="p in approval.roster" :key="p.userId" class="o5-vote">
          <span class="o5-av" aria-hidden="true">{{ initials(p.name) }}</span>
          <span class="o5-m">
            <b>{{ p.isYou ? `Você — ${p.name}` : p.name }}</b>
            <small>{{ p.status === 'responded' ? (p.respondedAt ? `Respondeu em ${fmtDateTime(p.respondedAt)}` : 'Respondeu') : p.isYou ? 'Aguardando a sua resposta' : 'Aguardando' }}</small>
          </span>
          <span class="tm-pill" :class="p.status === 'responded' ? 'green' : 'amber'">{{ p.status === 'responded' ? 'Respondeu' : 'Pendente' }}</span>
        </div>
      </div>
      <div v-else class="o5-muted">Quem já respondeu não é mostrado nesta etapa.</div>
      <div class="o5-muted ma-top-sm">{{ approval.note }}</div>
    </div>
  </section>
</template>

<style scoped>
@import './approval.css';
</style>
