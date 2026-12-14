<script setup lang="ts">
import { computed } from 'vue'
import Dialog from 'primevue/dialog'
import { downloadText, resultCsv, resultWords, type BulkAction, type BulkItemResult } from '@/composables/bulkTasks'

/** M12: resultado do lote, uma linha por item com ícone e texto (não só cor). A falha de um não desfaz os outros. */
const props = defineProps<{ visible: boolean; action: BulkAction; results: BulkItemResult[]; decision?: 'approve' | 'reject' }>()
const emit = defineEmits<{ 'update:visible': [boolean] }>()

const words = computed(() => resultWords(props.action, props.results, props.decision))

function download() {
  downloadText(`resumo-lote-${new Date().toISOString().slice(0, 10)}.csv`, resultCsv(props.results))
}
</script>

<template>
  <Dialog :visible="visible" modal :header="words.title" :style="{ width: 'min(520px, 96vw)' }" @update:visible="emit('update:visible', $event)">
    <div class="sum">
      <div class="sum-i ok"><b>{{ words.done }}</b><span>{{ words.doneCount }}</span></div>
      <div v-if="words.failed" class="sum-i fail"><b>{{ words.failed }}</b><span>{{ words.failedCount }}</span></div>
    </div>
    <ul class="list" aria-label="Resultado por solicitação">
      <li v-for="r in results" :key="r.taskId" class="li" :class="r.ok ? 'ok' : 'fail'">
        <i :class="r.ok ? 'pi pi-check-circle ic-ok' : 'pi pi-times-circle ic-fail'" aria-hidden="true" />
        <span class="id">{{ r.number }}</span>
        <span class="m">
          <template v-if="r.ok">{{ r.message || words.okText }}</template>
          <template v-else><b>{{ words.itemFailed }}</b> {{ r.message }}<small>Nada foi alterado nesta solicitação.</small></template>
        </span>
      </li>
    </ul>
    <p class="muted">Cada item foi processado e registrado sozinho; a falha de um não desfaz os outros. Se você repetir o lote por engano, nada é feito duas vezes.</p>
    <div class="tm-actions" style="justify-content:flex-end;margin-top:18px">
      <button class="tm-btn" type="button" @click="download"><i class="pi pi-download" aria-hidden="true" /> Baixar o resumo (CSV)</button>
      <button class="tm-btn primary" type="button" @click="emit('update:visible', false)">Fechar</button>
    </div>
  </Dialog>
</template>

<style scoped>
.sum { display: flex; gap: 10px; flex-wrap: wrap; margin: 0 0 12px; }
.sum-i { flex: 1; min-width: 140px; border: 1px solid var(--line, #e3e9ef); border-radius: 10px; padding: 10px 12px; }
.sum-i b { display: block; font-size: 22px; letter-spacing: -.02em; }
.sum-i span { font-size: 12px; color: var(--muted, #53677a); }
.sum-i.ok { background: #f6fbf7; border-color: #cfe8d6; }
.sum-i.fail { background: #fff5f4; border-color: #f0c9c5; }
.list { list-style: none; margin: 6px 0 8px; padding: 0; border: 1px solid var(--line, #e3e9ef); border-radius: 10px; overflow: hidden; max-height: 40vh; overflow-y: auto; }
.li { display: flex; gap: 10px; align-items: flex-start; padding: 9px 12px; border-top: 1px solid #edf1f4; font-size: 13px; }
.li:first-child { border-top: 0; }
.li.ok { background: #f6fbf7; }
.li.fail { background: #fff5f4; }
.li small { display: block; font-size: 12px; color: var(--muted, #53677a); line-height: 1.45; margin-top: 2px; }
.id { min-width: 108px; font-weight: 700; }
.m { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.ic-ok { color: #1d7a3f; margin-top: 2px; }
.ic-fail { color: #b3261e; margin-top: 2px; }
.muted { color: var(--muted, #53677a); font-size: 12px; line-height: 1.45; }
@media (max-width: 480px) { .id { min-width: 0; } .li { flex-wrap: wrap; } }
</style>
