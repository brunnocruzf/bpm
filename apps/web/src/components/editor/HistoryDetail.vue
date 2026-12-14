<script setup lang="ts">
/** Painel de detalhe de uma alteração do histórico (tela 7): o que mudou, antes e depois, e as ações. */
import { computed } from 'vue'
import type { HistoryDetail } from '@/api/types'
import { AREA_LABEL, composeSummary, whenLabel } from '@/composables/historyText'
import { fmtTime } from '@/composables/format'

const props = defineProps<{
  detail: HistoryDetail | null
  loading: boolean
  error: string | null
  /** versão em rascunho: só nela existem Desfazer e Voltar */
  canChange: boolean
  /** esta aba está com a edição */
  editable: boolean
  busy?: boolean
}>()
const emit = defineEmits<{ undo: []; restore: []; retry: [] }>()

const event = computed(() => props.detail?.event ?? null)
const area = computed(() => AREA_LABEL[event.value?.area ?? ''] ?? AREA_LABEL.edit)
// o título é o que mudou ("Rótulo do campo NF"); `targetLabel` é o alvo ("a etapa ...") e não serve de título
const title = computed(() => props.detail?.changes[0]?.label || (event.value ? composeSummary(event.value) : ''))
const later = computed(() => props.detail?.laterChanges ?? [])
const context = computed(() => {
  const c = props.detail?.context
  const parts = [c?.stageName ? `Etapa ${c.stageName}` : '', c?.formTitle ? `formulário "${c.formTitle}"` : ''].filter(Boolean)
  return parts.join(' · ')
})
const canUndo = computed(() => props.editable && !!event.value?.canUndo && !event.value?.undone && event.value?.area !== 'edit')
</script>

<template>
  <div class="hd" :aria-busy="loading">
    <div v-if="loading" class="hd-skel" role="status"><span class="tm-sr-only">Carregando a alteração</span><i /><i /><i /></div>
    <div v-else-if="error" class="tm-note err" role="alert" style="margin:0"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ error }}</span><span class="tm-actions"><button class="tm-btn small" @click="emit('retry')">Tentar de novo</button></span></div>
    <div v-else-if="!event" class="tm-empty"><strong>Selecione uma alteração</strong>Os detalhes aparecem aqui.</div>
    <template v-else>
      <div class="hd-head">
        <div>
          <h2>{{ title }}</h2>
          <p class="tm-muted">{{ event.user.name }} · {{ whenLabel(event.at) }}</p>
        </div>
        <span class="hd-pills"><span class="tm-pill" :class="area.tone"><i v-if="event.area === 'agent'" class="pi pi-sparkles" aria-hidden="true" /> {{ area.label }}</span><span v-if="event.origin === 'agent'" class="tm-pill neutral">via agente</span></span>
      </div>
      <dl v-if="event.origin === 'agent' && event.agent" class="hd-agent">
        <dt>Quem aplicou</dt><dd>{{ event.user.name }} (autoria da alteração, para a separação entre autor e publicador)</dd>
        <dt>Pedido</dt><dd>“{{ event.agent.requestSummary }}” <span class="tm-muted">(a auditoria guarda só o resumo; o texto completo fica na conversa de quem pediu)</span></dd>
        <dt>{{ event.agent.itemCount === 1 ? 'Mudança' : 'Mudanças' }}</dt><dd><ul><li v-for="t in event.agent.itemTitles" :key="t">{{ t }}</li></ul></dd>
        <template v-if="event.agent.skippedItems?.length">
          <dt>Ficou de fora</dt>
          <dd><ul><li v-for="s in event.agent.skippedItems" :key="s.number">Item {{ s.number }} ({{ s.title }}): {{ s.reason === 'not_selected' ? 'a pessoa não selecionou' : s.reason }}</li></ul></dd>
        </template>
      </dl>
      <p v-if="context" class="hd-context">{{ context }}</p>

      <table v-if="detail?.changes.length" class="hd-table">
        <thead><tr><th>O que mudou</th><th>Antes</th><th>Depois</th></tr></thead>
        <tbody>
          <tr v-for="(c, i) in detail.changes" :key="i">
            <td>{{ c.label }}</td>
            <td class="before">{{ c.before ?? '—' }}</td>
            <td class="after">{{ c.after ?? '—' }}</td>
          </tr>
        </tbody>
      </table>

      <div v-if="canChange && event.area !== 'edit'" class="tm-note" :class="{ warn: later.length }">
        <i class="pi" :class="later.length ? 'pi-exclamation-triangle' : 'pi-info-circle'" aria-hidden="true" />
        <span v-if="!later.length">Mudanças posteriores nesse campo: nenhuma. Dá para desfazer só esta alteração.</span>
        <span v-else>Mudanças posteriores nesse campo: {{ later.length }}. Pode ser preciso desfazê-las antes.
          <ul class="hd-later"><li v-for="l in later" :key="l.id">{{ fmtTime(l.at) }} · {{ l.user.name }} · {{ composeSummary({ summary: l.summary }) }}</li></ul>
        </span>
      </div>
      <p v-if="event.cannotUndoReason && !event.undone" class="tm-muted hd-small">{{ event.cannotUndoReason }}</p>
      <p v-if="canChange" class="tm-muted hd-small">Desfazer não apaga nada: cria uma nova entrada no histórico e a alteração original continua registrada. Uma alteração já desfeita aparece riscada, e o desfazer pode ser desfeito na entrada dele.</p>

      <template v-if="canChange && event.area !== 'edit'">
        <div class="hd-actions">
          <button class="tm-btn" :disabled="!editable || busy" @click="emit('restore')"><i class="pi pi-history" aria-hidden="true" /> Voltar o rascunho a este ponto</button>
          <button class="tm-btn primary" :disabled="!canUndo || busy" @click="emit('undo')"><i class="pi pi-undo" aria-hidden="true" /> Desfazer esta alteração</button>
        </div>
        <p class="tm-muted hd-small">{{ editable ? 'Voltar a este ponto deixa o rascunho como estava logo depois desta alteração.' : 'Só quem está com a edição pode desfazer ou voltar.' }}</p>
      </template>
    </template>
  </div>
</template>

<style scoped>
.hd { padding: 16px; font-size: 12px; color: #344455; }
.hd-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
.hd-head h2 { margin: 0; font-size: 15px; color: #253648; }
.hd-head p { margin: 4px 0 0; }
.hd-context { margin: 10px 0; color: #526677; }
.hd-table { width: 100%; border-collapse: collapse; margin: 12px 0; font-size: 12px; }
.hd-table th { text-align: left; padding: 8px 10px; color: #788696; background: #fafcfd; font-size: 10px; letter-spacing: 0.08em; text-transform: uppercase; }
.hd-table td { padding: 9px 10px; border-top: 1px solid #edf1f4; vertical-align: top; overflow-wrap: anywhere; }
.hd-table td.before { background: var(--red-soft); }
.hd-table td.after { background: var(--green-soft); }
.hd-later { margin: 6px 0 0; padding-left: 16px; }
.hd-small { margin: 10px 0 0; line-height: 1.5; }
.hd-pills { display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end; }
.hd-agent { display: grid; grid-template-columns: 110px 1fr; gap: 6px 12px; font-size: 12px; color: #344455; margin: 10px 0 0; }
.hd-agent dt { color: #53677a; }
.hd-agent dd { margin: 0; }
.hd-agent ul { margin: 0; padding-left: 16px; }
.hd-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
.hd-skel i { display: block; height: 14px; margin: 10px 0; border-radius: 6px; background: #eef2f5; }
.hd-skel i:nth-child(2) { width: 70%; }
.hd-skel i:nth-child(3) { width: 45%; }
@media (prefers-reduced-motion: no-preference) { .hd-skel i { animation: hd-pulse 1.2s ease-in-out infinite; } }
@keyframes hd-pulse { 50% { opacity: 0.45; } }
</style>
