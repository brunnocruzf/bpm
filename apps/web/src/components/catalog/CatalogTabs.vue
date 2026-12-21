<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { tabForKey, tabsFor, type CatalogTab } from './catalogTabs'
import { computed } from 'vue'

/** `canEdit` falso: sem a aba Em construção (quem não edita fluxos vê Publicados | Documentos) */
const props = withDefaults(defineProps<{ modelValue: CatalogTab; counts: Record<CatalogTab, number>; canEdit?: boolean }>(), { canEdit: true })
const emit = defineEmits<{ 'update:modelValue': [tab: CatalogTab] }>()

/** id do painel que as abas controlam (o `role="tabpanel"` mora na tela) */
const PANEL_ID = 'catalog-panel'
const buttons = ref<Partial<Record<CatalogTab, HTMLButtonElement>>>({})

const ALL_TABS: { id: CatalogTab; label: string; tone: 'pub' | 'draft' | 'doc'; hint: string }[] = [
  { id: 'publicados', label: 'Publicados', tone: 'pub', hint: 'O que já pode receber solicitações.' },
  { id: 'construcao', label: 'Em construção', tone: 'draft', hint: 'Ainda não aceitam solicitações. Cada fluxo publicado com nova versão em edição aparece aqui também.' },
  { id: 'doc', label: 'Documentos', tone: 'doc', hint: 'Documentos de processo: desenho e documentação oficial. Não recebem solicitações.' },
]
const order = computed(() => tabsFor(props.canEdit))
const TABS = computed(() => ALL_TABS.filter((t) => order.value.includes(t.id)))

function select(tab: CatalogTab) {
  if (tab !== props.modelValue) emit('update:modelValue', tab)
}
async function onKey(event: KeyboardEvent) {
  const next = tabForKey(event.key, props.modelValue, order.value)
  if (!next) return
  event.preventDefault()
  select(next)
  await nextTick()
  buttons.value[next]?.focus()
}
</script>

<template>
  <div class="x-tabs" role="tablist" aria-label="Estado dos fluxos">
    <button
      v-for="t in TABS" :id="`catalog-tab-${t.id}`" :key="t.id" :ref="(el) => { if (el) buttons[t.id] = el as HTMLButtonElement }"
      class="x-tab" :class="{ drafts: t.tone === 'draft', docs: t.tone === 'doc' }" type="button" role="tab"
      :aria-selected="modelValue === t.id" :aria-controls="PANEL_ID" :tabindex="modelValue === t.id ? 0 : -1"
      :data-tab="t.id" @click="select(t.id)" @keydown="onKey"
    >{{ t.label }} <span class="x-count" :class="t.tone" :aria-label="`${counts[t.id]} fluxo(s)`">{{ counts[t.id] }}</span></button>
    <span class="x-tabs-hint">{{ ALL_TABS.find((t) => t.id === modelValue)?.hint }}</span>
  </div>
</template>

<style scoped>
.x-tabs { display: flex; gap: 4px; margin-top: 4px; border-bottom: 1px solid var(--line); max-width: 100%; overflow-x: auto; scrollbar-width: none; }
.x-tabs::-webkit-scrollbar { display: none; }
.x-tab { display: inline-flex; align-items: center; gap: 8px; margin: 0 0 -1px; padding: 10px 16px; border: 0; border-bottom: 2px solid transparent; background: transparent; color: var(--muted); font: inherit; font-size: 13px; font-weight: 650; white-space: nowrap; flex: none; cursor: pointer; }
.x-tab[aria-selected="true"] { border-bottom-color: var(--brand); color: var(--ink); }
.x-tab.drafts[aria-selected="true"] { border-bottom-color: var(--amber); }
.x-tab:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: -2px; border-radius: 6px; }
.x-count { display: inline-grid; place-items: center; min-width: 22px; height: 20px; padding: 0 6px; border-radius: 999px; font-size: 11px; font-weight: 700; }
.x-count.pub { background: var(--green-soft); color: var(--green); }
.x-count.draft { background: var(--amber-soft); color: #8a500d; }
.x-count.doc { background: var(--blue-soft, #e6effa); color: var(--blue, #1d5fa8); }
.x-tab.docs[aria-selected="true"] { border-bottom-color: var(--blue, #1d5fa8); }
.x-tabs-hint { min-width: 0; margin: 0 0 0 auto; padding-left: 12px; align-self: center; color: var(--muted); font-size: 12px; text-align: right; }
@media (max-width: 899px) { .x-tabs-hint { display: none; } }
</style>
