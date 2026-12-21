<script setup lang="ts">
/**
 * Detalhe de uma alteração do histórico da documentação (painel lateral e diálogo abaixo de 1100 px):
 * quem, quando, o que mudou (antes e depois), o que veio depois e as ações. Mesma lógica de `HistoryDetail.vue` do editor.
 */
import { computed } from 'vue'
import UserAvatar from '@/components/UserAvatar.vue'
import { composeSummary } from '@/composables/historyText'
import { fmtDayNum, fmtTime } from '@/composables/format'
import { areaPill } from './docHistory'
import type { DocHistoryDetail } from './types'

const props = defineProps<{
  detail: DocHistoryDetail
  /** esta aba está com a edição: só quem a tem desfaz ou volta */
  editable: boolean
  busy?: boolean
}>()
const emit = defineEmits<{ undo: []; restore: [] }>()

const event = computed(() => props.detail.event)
const pill = computed(() => areaPill(event.value.area))
const later = computed(() => props.detail.laterChanges ?? [])
/** Entrada de edição (assumiu, liberou, criou) é só registro: nada a desfazer nem a que voltar. */
const isRegistry = computed(() => event.value.area === 'edit')
const canUndo = computed(() => props.editable && event.value.canUndo && !event.value.undone)
</script>

<template>
  <div class="hd-body">
    <div class="hd-who">
      <UserAvatar :name="event.user.name" :size="36" />
      <div>
        <b>{{ event.user.name }}</b>
        <span class="tm-muted"> · {{ fmtDayNum(event.at) }} às {{ fmtTime(event.at) }}</span>
        <div class="hd-pill"><span class="tm-pill" :class="pill.tone">{{ pill.label }}</span></div>
      </div>
    </div>
    <p class="hd-sum">{{ composeSummary(event) }}</p>

    <div v-for="(c, idx) in detail.changes" :key="idx" class="hd-change">
      <div class="hd-field">{{ c.label }}</div>
      <div class="hd-diff">
        <div class="bef"><span>Antes</span><p>{{ c.before || '—' }}</p></div>
        <div class="aft"><span>Depois</span><p>{{ c.after || '—' }}</p></div>
      </div>
    </div>

    <div v-if="event.undone && event.undoneBy" class="tm-note info" style="margin:0">
      <i class="pi pi-info-circle" aria-hidden="true" />
      <span>Desfeita por {{ event.undoneBy.user.name }} às {{ fmtTime(event.undoneBy.at) }}. A alteração original continua registrada.</span>
    </div>

    <div v-if="!isRegistry && later.length" class="tm-note warn" style="margin:0">
      <i class="pi pi-exclamation-triangle" aria-hidden="true" />
      <span>
        Alterações posteriores nos mesmos campos: {{ later.length }}. Pode ser preciso desfazê-las antes.
        <ul class="hd-dl">
          <li v-for="l in later" :key="l.id">{{ fmtTime(l.at) }} · {{ l.user.name }} · {{ composeSummary({ summary: l.summary }) }}</li>
        </ul>
      </span>
    </div>
    <p v-if="event.cannotUndoReason && !event.undone" class="hd-hint">{{ event.cannotUndoReason }}</p>

    <template v-if="!isRegistry">
      <div class="hd-actions">
        <button type="button" class="tm-btn small" :disabled="!canUndo || busy" @click="emit('undo')">
          <i class="pi pi-undo" aria-hidden="true" /> Desfazer só esta
        </button>
        <button type="button" class="tm-btn small" :disabled="!editable || busy" @click="emit('restore')">
          <i class="pi pi-history" aria-hidden="true" /> Voltar a este ponto
        </button>
      </div>
      <p class="hd-hint">
        {{ editable
          ? 'Desfazer não apaga nada: cria uma nova entrada no histórico. Voltar a este ponto deixa o rascunho como estava logo depois desta alteração.'
          : 'Somente leitura: só quem está com a edição pode desfazer ou voltar a um ponto.' }}
      </p>
    </template>
  </div>
</template>

<style scoped>
.hd-body { display: grid; gap: 12px; font-size: 12.5px; }
.hd-who { display: flex; gap: 10px; align-items: center; }
.hd-pill { margin-top: 4px; }
.hd-sum { margin: 0; color: #22313f; font-weight: 600; line-height: 1.45; }
.hd-field { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: #5d6d7e; margin-bottom: 5px; }
.hd-diff { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
@media (max-width: 560px) { .hd-diff { grid-template-columns: 1fr; } }
.hd-diff > div { padding: 8px 10px; border-radius: 7px; border: 1px solid #e4eaf0; }
.hd-diff .bef { background: #fff7f7; border-color: #f3d5d5; }
.hd-diff .aft { background: #f2fbf6; border-color: #cdebd9; }
.hd-diff span { display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; color: #5d6d7e; margin-bottom: 3px; }
.hd-diff p { margin: 0; color: #22313f; line-height: 1.45; white-space: pre-line; overflow-wrap: anywhere; }
.hd-dl { margin: 6px 0 0; padding-left: 18px; display: grid; gap: 4px; color: #344659; }
.hd-hint { margin: 0; font-size: 11.5px; color: #5d6d7e; line-height: 1.45; }
.hd-actions { display: flex; gap: 8px; flex-wrap: wrap; padding-top: 6px; border-top: 1px solid #edf1f4; }
</style>
