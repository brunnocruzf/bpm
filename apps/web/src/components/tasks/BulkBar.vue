<script setup lang="ts">
import { computed } from 'vue'
import type { TaskSummary } from '@/api/types'
import { BULK_LIMIT, eligibility, type BulkAction } from '@/composables/bulkTasks'

/** M12: barra de ações em lote da caixa de tarefas. Cada botão mostra quantas das selecionadas são elegíveis. */
const props = defineProps<{ selected: TaskSummary[]; busy?: boolean }>()
const emit = defineEmits<{ run: [BulkAction]; clear: [] }>()

const state = computed(() => eligibility(props.selected))
const overLimit = computed(() => props.selected.length > BULK_LIMIT)
const count = (n: number) => (n ? ` (${n})` : '')
</script>

<template>
  <div class="bulk" role="region" aria-label="Ações em lote">
    <b>{{ selected.length }} {{ selected.length === 1 ? 'selecionada' : 'selecionadas' }}</b>
    <span class="bulk-limit">de até {{ BULK_LIMIT }} por vez</span>
    <span class="bulk-sp" />
    <button class="tm-btn small" type="button" :disabled="busy || overLimit || !state.claim.length" @click="emit('run', 'claim')"><i class="pi pi-user-plus" aria-hidden="true" /> Assumir{{ count(state.claim.length) }}</button>
    <button class="tm-btn small" type="button" :disabled="busy || overLimit || !state.release.length" @click="emit('run', 'release')"><i class="pi pi-user-minus" aria-hidden="true" /> Liberar{{ count(state.release.length) }}</button>
    <button v-if="selected.some((t) => t.canReassign)" class="tm-btn small" type="button" :disabled="busy || overLimit || !state.reassign.length" @click="emit('run', 'reassign')"><i class="pi pi-users" aria-hidden="true" /> Reatribuir…{{ count(state.reassign.length) }}</button>
    <button class="tm-btn small" type="button" :disabled="busy || overLimit || !state.complete.length" @click="emit('run', 'complete')"><i class="pi pi-check-circle" aria-hidden="true" /> Concluir…{{ count(state.complete.length) }}</button>
    <button class="tm-btn small ghost" type="button" :disabled="busy" @click="emit('clear')">Limpar seleção</button>
  </div>
  <div v-if="overLimit" class="bulk-hint" role="status">
    <i class="pi pi-info-circle" aria-hidden="true" />
    <span>Selecione no máximo {{ BULK_LIMIT }} tarefas por vez.</span>
  </div>
  <div v-else-if="state.hints.length" class="bulk-hint" role="status">
    <i class="pi pi-info-circle" aria-hidden="true" />
    <span><template v-for="(h, i) in state.hints" :key="h.action"><template v-if="i"> </template><b>{{ h.label }}</b> está desligado: {{ h.text }}</template></span>
  </div>
</template>

<style scoped>
.bulk { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 10px 14px; margin: 0 0 10px; border: 1px solid var(--brand-line, #f3c6b0); background: var(--brand-soft, #fff6f1); border-radius: 10px; font-size: 13px; }
.bulk b { font-weight: 760; }
.bulk-sp { flex: 1; }
.bulk-limit { font-size: 12px; color: var(--muted, #53677a); }
.bulk-hint { display: flex; gap: 8px; align-items: flex-start; font-size: 12px; color: var(--muted, #53677a); margin: -4px 0 10px; }
.bulk-hint i { margin-top: 2px; }
</style>
