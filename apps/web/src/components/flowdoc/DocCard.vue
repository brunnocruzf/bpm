<script setup lang="ts">
import { computed } from 'vue'
import FlowIcon from '@/components/flowIcon/FlowIcon.vue'
import PinIcon from '@/components/PinIcon.vue'
import UserAvatar from '@/components/UserAvatar.vue'
import { fmtDayNum, fmtTime } from '@/composables/format'
import DocPills from './DocPills.vue'
import { has, primaryAction, revisionText } from './docCatalog'
import type { DocItem } from './types'

const props = defineProps<{ doc: DocItem; pinning?: boolean; unarchiving?: boolean; canUnarchive?: boolean }>()
const emit = defineEmits<{ pin: [event: Event]; unarchive: [event: Event]; release: [] }>()
const action = computed(() => primaryAction(props.doc))
const archived = computed(() => has(props.doc, 'archived'))
const ownerFirst = computed(() => props.doc.owner?.name.split(' ')[0] ?? null)
const lockMine = computed(() => !!props.doc.editing?.mine)
const waits = computed(() => action.value.id === 'review')
const to = computed(() => ({
  name: 'doc-flow', params: { flowKey: props.doc.key },
  query: waits.value ? { tab: 'revisoes', estado: 'revisao' } : undefined,
}))
const openTo = computed(() => ({ name: 'doc-flow', params: { flowKey: props.doc.key } }))
const fichaTo = computed(() => ({ name: 'doc-flow', params: { flowKey: props.doc.key }, query: { dialog: 'ficha' } }))
const revisionsTo = computed(() => ({ name: 'doc-flow', params: { flowKey: props.doc.key }, query: { tab: 'revisoes' } }))
const editTo = computed(() => ({
  name: 'doc-flow',
  params: { flowKey: props.doc.key },
  query: { visao: 'rascunho', modo: 'editar' },
}))
</script>

<template>
  <article class="fc" :class="{ archived, 'has-pin': !archived }" :data-doc-key="doc.key">
    <button
      v-if="!archived" v-tooltip="doc.pinned ? 'Desafixar do topo' : 'Fixar no topo'" class="flow-pin" :class="{ pinned: doc.pinned }" type="button"
      :aria-pressed="doc.pinned" :aria-label="doc.pinned ? `Desafixar ${doc.name} do topo` : `Fixar ${doc.name} no topo`" :aria-disabled="pinning" @click="emit('pin', $event)"
    ><PinIcon /></button>
    <div class="fc-top">
      <div class="tm-flow-icon"><FlowIcon :icon="doc.icon" /></div>
      <div class="flow-text">
        <div class="tm-flow-title" :title="doc.name">{{ doc.name }}</div>
        <div class="tm-flow-sub clamp"><code v-if="doc.code" class="dc-code">{{ doc.code }}</code><template v-if="doc.code && doc.summary"> — </template>{{ doc.summary }}</div>
      </div>
    </div>
    <div class="fc-meta">
      <DocPills :doc="doc" />
      <span v-if="waits" class="tm-pill amber"><i class="pi pi-clock" aria-hidden="true" /> Aguarda sua decisão</span>
      <span aria-hidden="true">·</span>
      <span>{{ doc.area }}</span>
    </div>
    <div class="fc-meta">
      <template v-if="doc.owner"><UserAvatar :name="doc.owner.name" :size="20" /><span>Dono: <b class="dc-owner">{{ ownerFirst }}</b></span></template>
      <span v-else class="dc-none">Sem dono definido</span>
      <span aria-hidden="true">·</span><span>{{ revisionText(doc) }}</span>
    </div>
    <div v-if="doc.editing" class="fc-meta">
      <span class="tm-pill editor-pill" :class="lockMine ? 'brand' : 'amber'"><i class="pi pi-lock" aria-hidden="true" /><span>Em edição por {{ lockMine ? 'você' : doc.editing.user.name }}</span></span>
      <button v-if="lockMine" class="tm-link-btn" type="button" :aria-label="`Liberar a edição de ${doc.name}`" @click="emit('release')">Liberar</button>
    </div>
    <div class="fc-meta">Atualizado em {{ fmtDayNum(doc.updatedAt) }} às {{ fmtTime(doc.updatedAt) }}</div>
    <div class="acts fc-acts">
      <template v-if="archived">
        <button v-if="canUnarchive" class="tm-btn small" type="button" :disabled="unarchiving" @click="emit('unarchive', $event)">
          <i :class="unarchiving ? 'pi pi-spinner pi-spin' : 'pi pi-undo'" aria-hidden="true" /> Desarquivar
        </button>
        <RouterLink class="tm-btn small" :to="openTo" :data-doc-action="action.id">
          <i class="pi pi-book" aria-hidden="true" /> Abrir
        </RouterLink>
      </template>
      <template v-else-if="waits">
        <RouterLink class="tm-btn small primary" :to="to" :data-doc-action="action.id">
          <i :class="['pi', action.icon]" aria-hidden="true" /> {{ action.label }}
        </RouterLink>
        <RouterLink class="tm-btn small" :to="openTo">Abrir</RouterLink>
        <RouterLink class="tm-btn small" :to="fichaTo">Ficha</RouterLink>
      </template>
      <template v-else-if="lockMine">
        <RouterLink class="tm-btn small primary" :to="to" :data-doc-action="action.id">
          <i :class="['pi', action.icon]" aria-hidden="true" /> {{ action.label }}
        </RouterLink>
        <RouterLink class="tm-btn small" :to="fichaTo">Ficha</RouterLink>
        <RouterLink v-if="doc.current" class="tm-btn small" :to="revisionsTo">Revisões</RouterLink>
      </template>
      <template v-else>
        <RouterLink class="tm-btn small primary" :to="to" :data-doc-action="action.id">
          <i :class="['pi', action.icon]" aria-hidden="true" /> {{ action.label }}
        </RouterLink>
        <RouterLink class="tm-btn small" :to="fichaTo">Ficha</RouterLink>
        <RouterLink v-if="doc.current" class="tm-btn small" :to="revisionsTo">Revisões</RouterLink>
        <RouterLink
          v-if="doc.permissions.canEdit"
          v-tooltip.top="'Editar documentação'"
          class="tm-btn small icon"
          :to="editTo"
          aria-label="Editar documentação"
          title="Editar documentação"
        >
          <i class="pi pi-pencil" aria-hidden="true" />
        </RouterLink>
      </template>
    </div>
  </article>
</template>

<style scoped>
.fc { position: relative; display: flex; flex-direction: column; gap: 10px; min-width: 0; padding: 14px; border: 1px solid var(--line); border-radius: 10px; background: var(--surface); }
.fc.archived { background: #fafbfc; }
.fc.archived .tm-flow-icon, .fc.archived .tm-flow-title { opacity: .72; }
.fc-top { display: flex; gap: 12px; align-items: flex-start; min-width: 0; }
.fc.has-pin .fc-top { padding-right: 30px; }
.flow-text { min-width: 0; }
.clamp { display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.fc-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; color: var(--muted); font-size: 11px; }
.acts { display: flex; gap: 6px; align-items: center; }
.fc-acts { flex-wrap: wrap; margin-top: auto; }
.dc-code { font-size: 11px; color: var(--ink); background: var(--surface-soft); padding: 0 4px; border-radius: 4px; }
.dc-owner { color: #2b3e50; }
.dc-none { font-style: italic; }
.flow-pin { position: absolute; top: 10px; right: 10px; width: 28px; height: 28px; display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: 8px; background: transparent; color: #8b98a7; cursor: pointer; }
.flow-pin :deep(.pin-ico) { width: 15px; height: 15px; }
.flow-pin:not(.pinned) { opacity: 0; }
.fc:hover .flow-pin:not(.pinned), .flow-pin:not(.pinned):hover, .flow-pin:not(.pinned):focus-visible { opacity: 1; }
@media (hover: none) { .flow-pin:not(.pinned) { opacity: 1; } }
.flow-pin.pinned { color: color-mix(in srgb, var(--brand-text) 78%, #fff); }
.flow-pin:hover, .flow-pin:focus-visible { background: var(--brand-soft); color: var(--brand-text); }
.flow-pin:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
</style>
