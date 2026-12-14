<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { HistoryEntry } from '@/api/types'
import { fmtDayNum, fmtTime } from '@/composables/format'
import SubmissionDetailContent from './SubmissionDetailContent.vue'

const props = defineProps<{ entries: HistoryEntry[]; printable?: boolean }>()
const emit = defineEmits<{ print: [stageKey: string] }>()
const when = (iso: string) => `${fmtDayNum(iso)} ${fmtTime(iso)}`

// `?? []`: uma API anterior ao contrato não manda history; a tela não pode cair por isso
const ordered = computed(() => [...(props.entries ?? [])].sort((a, b) => Date.parse(a.createdAt) - Date.parse(b.createdAt)))
// só o preenchimento mais recente começa aberto; entradas do sistema não têm o que abrir
const latestFormId = computed(() => ordered.value.filter((e) => e.kind === 'form').at(-1)?.id ?? null)
const open = ref(new Set<string>())
watch(latestFormId, (id) => { open.value = new Set(id ? [id] : []) }, { immediate: true })

const isOpen = (entry: HistoryEntry) => entry.kind === 'form' && open.value.has(entry.id)
function toggle(entry: HistoryEntry) {
  const next = new Set(open.value)
  if (next.has(entry.id)) next.delete(entry.id)
  else next.add(entry.id)
  open.value = next
}
</script>

<template>
  <section v-if="ordered.length" class="stage-history" aria-labelledby="stage-history-title">
    <h2 id="stage-history-title" class="stage-history-title">Histórico de etapas</h2>
    <article v-for="entry in ordered" :key="entry.id" class="tm-panel stage-history-entry" :class="{ system: entry.kind === 'system' }">
      <div v-if="entry.kind === 'form'" class="stage-history-head" :class="{ open: isOpen(entry) }">
        <button :id="`stage-history-${entry.id}`" class="stage-history-toggle" :aria-expanded="isOpen(entry)" :aria-controls="`stage-history-body-${entry.id}`" @click="toggle(entry)">
          <i class="pi" :class="isOpen(entry) ? 'pi-chevron-down' : 'pi-chevron-right'" aria-hidden="true" />
          <span>
            <strong>{{ entry.stageName }}</strong>
            <span class="stage-history-caption">Preenchido por {{ entry.authorName }} em {{ when(entry.createdAt) }}<template v-if="entry.revision !== null"> · revisão {{ entry.revision }}</template></span>
          </span>
        </button>
        <button v-if="printable" class="tm-link-btn" @click="emit('print', entry.stageKey)"><i class="pi pi-print" aria-hidden="true" /> Imprimir etapa</button>
      </div>
      <div v-else class="stage-history-system">
        <i class="pi pi-cog" aria-hidden="true" />
        <span><strong>{{ entry.stageName }}</strong><span class="stage-history-caption">{{ entry.authorName }} · {{ when(entry.createdAt) }}</span></span>
      </div>
      <div v-if="isOpen(entry)" :id="`stage-history-body-${entry.id}`" class="stage-history-body" role="region" :aria-labelledby="`stage-history-${entry.id}`">
        <SubmissionDetailContent :entry="entry" :show-header="false" />
      </div>
    </article>
  </section>
</template>

<style scoped>
.stage-history { display: grid; gap: 10px; margin-bottom: 14px; }
.stage-history-title { margin: 0; color: #2c3e50; font-size: 13px; font-weight: 750; }
.stage-history-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 0 14px 0 0; background: #fafcfd; border-radius: 10px; }
.stage-history-head.open { border-bottom: 1px solid #edf1f4; border-radius: 10px 10px 0 0; }
.stage-history-toggle, .stage-history-system { flex: 1; min-width: 0; display: flex; align-items: center; gap: 10px; padding: 11px 14px; border: 0; background: transparent; color: #2c3e50; text-align: left; font-size: 12px; }
.stage-history-toggle { cursor: pointer; border-radius: 10px; }
.stage-history-toggle:focus-visible { outline: 2px solid var(--brand); outline-offset: -2px; }
.stage-history-toggle strong, .stage-history-system strong { font-weight: 750; }
.stage-history-toggle .pi, .stage-history-system .pi { color: #8794a1; font-size: 12px; }
.stage-history-caption { display: block; margin-top: 3px; color: #667788; font-size: 12px; font-weight: 400; }
.stage-history-body { padding: 14px; }
.stage-history-system { color: #344659; }
/* mesmo campo dos dados copiados ("Dados da abertura"): rótulo em negrito, valor em caixa cinza */
.stage-history-body :deep(.formio-component label), .stage-history-body :deep(.col-form-label) { font-weight: 700; }
</style>
