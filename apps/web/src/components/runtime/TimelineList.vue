<script setup lang="ts">
import type { TimelineEvent } from '@/api/types'
import { fmtDateTime } from '@/composables/format'
import ChildCard from '@/components/callflow/ChildCard.vue'

defineProps<{ events: TimelineEvent[] }>()

const tone = (t: string) => (
  t === 'task_created' || t === 'task_processing' || t === 'task.reopened' || t === 'approval.started' || t === 'call_flow.started'
    ? 'pending'
    : t === 'task.returned'
      ? 'warn'
      : t === 'decision_table.evaluated' || t === 'call_flow.parent' || t === 'instance.migrated' || t === 'instance.migration_undone'
        ? 'info'
        : t === 'task_cancelled' || t === 'approval.vote_cancelled' || t === 'call_flow.child_cancelled' || t.startsWith('integration.failed')
          ? 'muted'
          : ''
)
</script>

<template>
  <div class="tm-timeline">
    <div v-for="(e, i) in events" :key="i" class="tm-tl-item">
      <div class="tm-tl-marker"><span class="tm-tl-dot" :class="tone(e.type)" /></div>
      <div class="tm-tl-text">
        <strong>{{ e.title }}</strong>
        <span>{{ fmtDateTime(e.at) }}<template v-if="e.detail"> · {{ e.detail }}</template></span>
        <ChildCard v-if="e.child" :child="e.child" class="tl-child" />
        <span v-if="e.parent" class="tm-tl-sub tl-origin">
          Origem:
          <RouterLink v-if="e.parent.canOpen && e.parent.id" :to="{ name: 'instance', params: { id: e.parent.id } }">{{ e.parent.number }}</RouterLink>
          <template v-else>{{ e.parent.number }}</template>
          · {{ e.parent.flowName }}
        </span>
        <span v-if="e.data?.summary" class="tm-tl-sub" style="color:var(--muted);font-size:12px;margin-top:2px">{{ e.data.summary }}</span>
      </div>
    </div>
    <div v-if="!events.length" class="tm-muted" style="font-size:12px">Sem eventos.</div>
  </div>
</template>

<style scoped>
.tl-child { margin-top: 8px; }
.tl-origin { color: var(--muted); font-size: 12px; margin-top: 2px; }
</style>
