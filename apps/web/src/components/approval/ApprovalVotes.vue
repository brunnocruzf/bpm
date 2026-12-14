<script setup lang="ts">
import { computed } from 'vue'
import type { InstanceApproval } from '@/api/types'
import { fmtDateTime } from '@/composables/format'

const props = defineProps<{ round: InstanceApproval }>()

const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]!.toUpperCase()).join('')
const pct = (n: number) => `${props.round.total ? Math.round((n / props.round.total) * 100) : 0}%`

// Antes da decisão só se sabe quantos responderam (o voto é oculto); depois, aprovações e reprovações.
const meter = computed(() => {
  const r = props.round
  if (r.decided && r.approvals !== null && r.rejections !== null) {
    return { aria: `${r.approvals} aprovação(ões), ${r.rejections} reprovação(ões) de ${r.total}`, parts: [{ cls: 'y', n: r.approvals }, { cls: 'n', n: r.rejections }] }
  }
  return { aria: `${r.answered} de ${r.total} responderam`, parts: [{ cls: 'p', n: r.answered }] }
})

function pill(v: NonNullable<InstanceApproval['voters']>[number]) {
  if (v.status === 'cancelled') return { cls: 'neutral', text: 'Cancelada' }
  if (v.status === 'pending') return { cls: 'amber', text: 'Pendente' }
  if (v.vote === 'approve') return { cls: 'green', text: 'Aprovou' }
  if (v.vote === 'reject') return { cls: 'red', text: 'Reprovou' }
  return { cls: 'green', text: 'Respondeu' }
}
function detail(v: NonNullable<InstanceApproval['voters']>[number]) {
  if (v.status === 'cancelled') return `${v.respondedAt ? `Tarefa cancelada em ${fmtDateTime(v.respondedAt)}` : 'Tarefa cancelada'}${v.cancelReason ? ` · ${v.cancelReason}` : ''}`
  if (v.status === 'pending') return 'Aguardando'
  return fmtDateTime(v.respondedAt)
}
</script>

<template>
  <section class="tm-panel ma-gap" :aria-label="`${round.stageName} · votos`">
    <div class="tm-panel-head">
      <div>
        <div class="tm-panel-title">{{ round.stageName }} · votos</div>
        <div class="tm-panel-caption">{{ round.ruleLabel }}<template v-if="round.summary"> · {{ round.summary }}</template></div>
      </div>
      <span v-if="round.decided" class="tm-pill" :class="round.result === 'aprovado' ? 'green' : 'red'">{{ round.result === 'aprovado' ? 'Aprovada' : 'Reprovada' }}</span>
      <span v-else class="tm-pill amber">{{ round.answered }} de {{ round.total }} responderam</span>
    </div>
    <div class="tm-panel-body">
      <div class="o5-meter" role="img" :aria-label="meter.aria">
        <i v-for="p in meter.parts" :key="p.cls" :class="p.cls" :style="{ width: pct(p.n) }" />
      </div>
      <div v-if="round.voters" class="o5-votes ma-top">
        <div v-for="v in round.voters" :key="v.userId + v.position" class="o5-vote" :class="{ cancel: v.status === 'cancelled' }">
          <span class="o5-av" aria-hidden="true">{{ initials(v.name) }}</span>
          <span class="o5-m">
            <b>{{ v.name }}</b>
            <small>{{ detail(v) }}<template v-if="v.justification"> · «{{ v.justification }}»</template></small>
          </span>
          <span class="tm-pill" :class="pill(v).cls">{{ pill(v).text }}</span>
        </div>
      </div>
      <div v-else class="o5-muted ma-top">Esta etapa não mostra quem já respondeu.</div>
      <div v-if="!round.decided" class="o5-muted ma-top-sm">O voto de cada pessoa só aparece depois da decisão.</div>
    </div>
  </section>
</template>

<style scoped>
@import './approval.css';
.o5-meter .p { background: var(--muted); }
</style>
