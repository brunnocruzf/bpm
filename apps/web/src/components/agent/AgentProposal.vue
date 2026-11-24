<script setup lang="ts">
/** Lista de mudanças de uma proposta (board 14): numeradas, com caixa de seleção por item e "Ver no diagrama/formulário". */
import { computed } from 'vue'
import type { AiConversation } from '@/api/types'
import { CHANGE_TAG, itemHeading, previewTarget } from '@/composables/aiAgent'

const props = defineProps<{
  conversation: AiConversation
  selected: string[]
  /** proposta já aplicada: só mostra o que entrou e o que ficou de fora */
  applied?: boolean
  /** desatualizada, desfeita ou sem edição: ninguém marca nem aplica */
  locked?: boolean
  focusId?: string | null
  /** a aplicação foi desfeita: o título deixa de dizer "aplicadas" */
  undone?: boolean
}>()
const emit = defineEmits<{ toggle: [itemId: string, on: boolean]; show: [itemId: string] }>()
const all = computed(() => props.conversation.proposal?.items ?? [])
/** mudanças (numeradas, com caixa) e observações (notas do agente: nada a aplicar) */
const items = computed(() => all.value.map((it, i) => ({ it, n: i + 1 })).filter((x) => x.it.type !== 'text'))
const notes = computed(() => all.value.filter((it) => it.type === 'text'))
const done = computed(() => new Set((props.conversation.applied?.itemIds ?? []).filter((id) => items.value.some((x) => x.it.id === id))))
const title = computed(() => {
  const n = items.value.length
  if (props.undone) return `Proposta · ${n} ${n === 1 ? 'mudança desfeita' : 'mudanças desfeitas'}`
  if (props.applied) return `Proposta · ${done.value.size} de ${n} ${n === 1 ? 'mudança aplicada' : 'mudanças aplicadas'}`
  return `Proposta · ${n} ${n === 1 ? 'mudança' : 'mudanças'}`
})
const count = computed(() => props.selected.length)
</script>

<template>
  <section class="ag-prop" :aria-label="title">
    <div class="ag-prop-head">
      <span>{{ title }}</span><span class="sp" />
      <span v-if="!applied" class="ag-sel" role="status">{{ count }} {{ count === 1 ? 'selecionada' : 'selecionadas' }}</span>
    </div>
    <ol class="ag-list">
      <li v-for="{ it, n } in items" :key="it.id" class="ag-chg" :class="{ sel: !applied && selected.includes(it.id), focus: focusId === it.id, skipped: applied && !done.has(it.id) }">
        <input
          v-if="!applied" :id="`ag-${conversation.id}-${it.id}`" type="checkbox" :checked="selected.includes(it.id)" :disabled="locked"
          :aria-label="`Aplicar a mudança ${n}: ${itemHeading(it)} ${it.label}`" @change="emit('toggle', it.id, ($event.target as HTMLInputElement).checked)"
        />
        <i v-else-if="done.has(it.id)" class="pi pi-check-circle ag-done" aria-hidden="true" />
        <i v-else class="pi pi-minus-circle ag-skip" aria-hidden="true" />
        <span class="ag-n" aria-hidden="true">{{ n }}</span>
        <div class="t">
          <label :for="applied ? undefined : `ag-${conversation.id}-${it.id}`">
            <span class="ag-tag" :class="CHANGE_TAG[it.change].cls">{{ itemHeading(it) }}</span><b>{{ it.label }}</b>
          </label>
          <small>{{ it.description }}</small>
          <small v-if="it.pending?.length" class="ag-pend"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span><b>Fica pendente depois de aplicar:</b> {{ it.pending.join(' ') }}</span></small>
          <small v-if="applied && !done.has(it.id)" class="ag-out">Não aplicada: a pessoa não selecionou.</small>
        </div>
        <button v-if="!applied && previewTarget(it)" class="tm-link-btn go" type="button" :aria-label="`${previewTarget(it) === 'form' ? 'Ver no formulário' : 'Ver no diagrama'}: mudança ${n}, ${it.label}`" @click="emit('show', it.id)">
          {{ previewTarget(it) === 'form' ? 'Ver no formulário' : 'Ver no diagrama' }}
        </button>
      </li>
    </ol>
    <ul v-if="notes.length" class="ag-notes" aria-label="Observações do agente"><li v-for="nt in notes" :key="nt.id"><i class="pi pi-info-circle" aria-hidden="true" /><span><b>{{ nt.label }}.</b> {{ nt.description }}</span></li></ul>
    <slot />
  </section>
</template>

<style scoped>
.ag-prop { border: 1px solid var(--line); border-radius: 12px; background: #fff; overflow: hidden; }
.ag-prop-head { display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: #f4f7f9; border-bottom: 1px solid var(--line); font-size: 12px; font-weight: 700; color: #344455; }
.ag-prop-head .sp { flex: 1; }
.ag-sel { padding: 2px 8px; border-radius: 99px; font-size: 11px; font-weight: 700; background: #eef2f5; color: #43566a; }
.ag-list { list-style: none; margin: 0; padding: 0; }
.ag-chg { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border-bottom: 1px solid #edf1f4; }
.ag-chg:last-child { border-bottom: 0; }
.ag-chg input { margin-top: 3px; width: 16px; height: 16px; accent-color: var(--brand); flex: none; }
.ag-chg .t { min-width: 0; flex: 1; font-size: 12.5px; line-height: 1.45; color: #1d2b3a; }
.ag-chg .t small { display: block; color: #5f6f80; font-size: 11px; margin-top: 2px; }
.ag-chg .t label { cursor: pointer; }
.ag-chg.sel { background: var(--brand-softer); }
.ag-chg.focus { box-shadow: inset 3px 0 0 var(--brand); }
.ag-chg.skipped { opacity: 0.7; }
.ag-chg .go { margin-left: auto; font-size: 11px; white-space: nowrap; align-self: center; }
.ag-n { display: inline-grid; place-items: center; width: 18px; height: 18px; border-radius: 50%; background: #e6ecf1; color: #43566a; font-size: 10.5px; font-weight: 700; flex: none; margin-top: 1px; }
.ag-tag { display: inline-block; padding: 1px 7px; border-radius: 99px; font-size: 10.5px; font-weight: 700; letter-spacing: 0.02em; margin-right: 6px; vertical-align: 1px; }
.ag-tag.new { background: #e1f4e8; color: #17653a; }
.ag-tag.chg { background: #fff1d6; color: #7a5200; }
.ag-tag.del { background: #fde4e4; color: #9a1f24; }
.ag-notes { list-style: none; margin: 0; padding: 10px 12px; border-top: 1px solid #edf1f4; background: #f4f7f9; display: grid; gap: 6px; }
.ag-notes li { display: flex; gap: 8px; font-size: 12px; line-height: 1.45; color: #344455; }
.ag-notes i { margin-top: 2px; color: #5f6f80; }
.ag-done { color: #1f8a4c; margin-top: 2px; }
.ag-skip { color: #82909c; margin-top: 2px; }
.ag-out { font-style: italic; }
.ag-chg .t small.ag-pend { display: flex; gap: 6px; align-items: flex-start; margin-top: 6px; padding: 6px 8px; border-radius: 8px; background: #fff6e6; border: 1px solid #f0d49a; color: #5b4310; font-size: 11px; line-height: 1.4; }
.ag-pend i { margin-top: 1px; flex: none; }
</style>
