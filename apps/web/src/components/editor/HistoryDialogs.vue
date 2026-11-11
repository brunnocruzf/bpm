<script setup lang="ts">
/** Diálogos do histórico: confirmar desfazer (8-A), conflito ao desfazer (8-B) e voltar a este ponto (10). */
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import type { HistoryRef, RestorePreview } from '@/api/types'
import { composeSummary, whenLabel } from '@/composables/historyText'
import { fmtTime } from '@/composables/format'

const props = defineProps<{
  confirmUndo: { summary: string } | null
  conflict: { message: string; blockedBy: HistoryRef | null } | null
  restore: { at: string; summary: string; preview: RestorePreview | null; loading: boolean; error: string | null } | null
  unsavedForms: boolean
  busy: boolean
}>()
const emit = defineEmits<{ closeUndo: []; doUndo: []; closeConflict: []; seeLater: []; closeRestore: []; doRestore: [] }>()

const showAll = ref(false)
watch(() => props.restore?.at, () => { showAll.value = false })

const events = computed(() => {
  const all = props.restore?.preview?.events ?? []
  return showAll.value ? all : all.slice(0, 4)
})
const rest = computed(() => Math.max(0, (props.restore?.preview?.total ?? 0) - 4))

/** "Isto inclui 1 alteração de Maria Souza" / "3 alterações de Maria Souza e de mais 1 pessoa" */
const othersText = computed(() => {
  const p = props.restore?.preview
  if (!p || !p.othersCount) return ''
  const n = p.othersCount === 1 ? '1 alteração' : `${p.othersCount} alterações`
  const first = p.others[0]?.name ?? 'outra pessoa'
  const more = p.others.length - 1
  return `Isto inclui ${n} de ${first}${more > 0 ? ` e de mais ${more}` : ''}. Se a pessoa ainda precisar do que fez, avise antes.`
})
const title = computed(() => (props.restore ? `Voltar o rascunho ao estado de ${whenLabel(props.restore.at)}?` : ''))
const warnRestore = computed(() => !!props.restore?.preview?.othersCount)
const total = computed(() => props.restore?.preview?.total ?? 0)
const closeIf = (emitter: () => void) => (v: boolean) => { if (!v) emitter() }
</script>

<template>
  <Dialog :visible="!!confirmUndo" modal header="Desfazer esta alteração?" :style="{ width: 'min(520px, 96vw)' }" @update:visible="closeIf(() => emit('closeUndo'))($event)">
    <p style="margin:0 0 10px"><b>{{ confirmUndo?.summary }}</b></p>
    <p style="margin:0;color:#667587">O resto do rascunho não muda. A alteração original e este desfazer ficam no histórico.</p>
    <template #footer>
      <button class="tm-btn" @click="emit('closeUndo')">Cancelar</button>
      <button class="tm-btn primary" :disabled="busy" @click="emit('doUndo')"><i class="pi pi-undo" aria-hidden="true" /> Desfazer alteração</button>
    </template>
  </Dialog>

  <Dialog :visible="!!conflict" modal header="Não dá para desfazer só esta alteração" :style="{ width: 'min(520px, 96vw)' }" @update:visible="closeIf(() => emit('closeConflict'))($event)">
    <div class="tm-note warn" style="margin-top:0"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ conflict?.message }}</span></div>
    <p v-if="conflict?.blockedBy?.summary" style="margin:12px 0 0;color:#667587">
      Alteração posterior: {{ composeSummary({ summary: conflict.blockedBy.summary }) }}
      <template v-if="conflict.blockedBy.user"> ({{ conflict.blockedBy.user.name }}, {{ whenLabel(conflict.blockedBy.at) }})</template>
    </p>
    <template #footer>
      <button class="tm-btn" @click="emit('closeConflict')">Cancelar</button>
      <button v-if="conflict?.blockedBy" class="tm-btn primary" @click="emit('seeLater')"><i class="pi pi-history" aria-hidden="true" /> Ver a alteração posterior</button>
    </template>
  </Dialog>

  <Dialog :visible="!!restore" modal :header="title" :style="{ width: 'min(560px, 96vw)' }" @update:visible="closeIf(() => emit('closeRestore'))($event)">
    <template v-if="restore">
      <p style="margin:0 0 10px">O rascunho fica como estava logo depois de "{{ restore.summary }}".</p>
      <div v-if="restore.loading" class="tm-muted" role="status">Carregando o que será desfeito...</div>
      <div v-else-if="restore.error" class="tm-note err" role="alert" style="margin-top:0"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ restore.error }}</span></div>
      <template v-else-if="restore.preview">
        <div v-if="warnRestore" class="tm-note warn" style="margin:0 0 10px"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ othersText }}</span></div>
        <p v-if="total === 0" style="margin:0 0 10px">Não há alterações depois deste ponto: o rascunho já está assim.</p>
        <template v-else>
          <p style="margin:0 0 6px">{{ total === 1 ? 'Esta alteração será desfeita' : `Serão desfeitas ${total} alterações` }}:</p>
          <ul class="restore-list">
            <li v-for="e in events" :key="e.id"><b>{{ fmtTime(e.at) }}</b> <span>{{ e.user.name }} · {{ composeSummary({ summary: e.summary }) }}</span></li>
          </ul>
          <p v-if="rest > 0 && !showAll" style="margin:6px 0 0">e mais {{ rest }} {{ rest === 1 ? 'alteração' : 'alterações' }} · <button class="tm-link-btn" @click="showAll = true">Mostrar todas</button></p>
        </template>
        <p v-if="unsavedForms" style="margin:10px 0 0">Formulários que você ainda não salvou nesta sessão também serão descartados.</p>
        <p style="margin:10px 0 0;color:#667587">Nada é apagado: o histórico ganha a entrada «Voltou ao estado de {{ fmtTime(restore.at) }}». Se não era isso, depois é só voltar a outro ponto.</p>
      </template>
    </template>
    <template #footer>
      <button class="tm-btn" @click="emit('closeRestore')">Cancelar</button>
      <button class="tm-btn" :class="warnRestore ? 'warn' : 'primary'" :disabled="busy || restore?.loading || !restore?.preview || total === 0" @click="emit('doRestore')"><i class="pi pi-history" aria-hidden="true" /> Voltar a este ponto</button>
    </template>
  </Dialog>
</template>

<style scoped>
.restore-list { list-style: none; margin: 0; padding: 0; border: 1px solid var(--line); border-radius: 8px; max-height: 220px; overflow: auto; }
.restore-list li { display: flex; gap: 10px; padding: 8px 10px; border-top: 1px solid #edf1f4; font-size: 12px; }
.restore-list li:first-child { border-top: 0; }
.restore-list li span { min-width: 0; color: #526677; }
</style>
