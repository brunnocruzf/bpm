<script setup lang="ts">
import { computed } from 'vue'
import type { CatalogItem } from '@/api/types'
import ExampleSeal from '@/components/tour/ExampleSeal.vue'
import PinIcon from '@/components/PinIcon.vue'
import FlowIcon from '@/components/flowIcon/FlowIcon.vue'
import StatusPill from '@/components/StatusPill.vue'
import { useSession } from '@/stores/session'
import { fmtDayNum, fmtTime } from '@/composables/format'
import DraftChip from './DraftChip.vue'
import { instancesText } from './catalogTabs'

/** Cartão de um fluxo publicado (visualização em cartões, aba Publicados e grupo Arquivados) */
const props = defineProps<{ flow: CatalogItem; pinning?: boolean; unarchiving?: boolean }>()
const emit = defineEmits<{ pin: [event: Event]; unarchive: [event: Event]; openBuilding: [] }>()
const session = useSession()
const f = computed(() => props.flow)
const deployed = computed(() => !!f.value.publishedVersion?.deployed)
const version = computed(() => f.value.publishedVersion?.version ?? f.value.latestVersion?.version ?? 1)
const canEdit = computed(() => session.can('design') || session.can('publish'))
</script>

<template>
  <article class="fc" :class="{ archived: f.archived, 'has-pin': !f.archived && !f.tourExample }" :data-flow-key="f.key">
    <button
      v-if="!f.archived && !f.tourExample" v-tooltip="f.pinned ? 'Desafixar do topo' : 'Fixar no topo'" class="flow-pin" :class="{ pinned: f.pinned }" type="button"
      :data-flow-key="f.key" :aria-pressed="!!f.pinned" :aria-label="f.pinned ? `Desafixar ${f.name} do topo` : `Fixar ${f.name} no topo`" :aria-disabled="pinning" @click="emit('pin', $event)"
    ><PinIcon /></button>
    <div class="fc-top">
      <div class="tm-flow-icon"><FlowIcon :icon="f.icon" /></div>
      <div class="flow-text">
        <div class="tm-flow-title" :title="f.name">{{ f.name }} <ExampleSeal v-if="f.tourExample" /></div>
        <div class="tm-flow-sub clamp">{{ f.description || instancesText(f) }}</div>
      </div>
    </div>
    <div class="fc-meta">
      <span v-if="f.archived" class="tm-pill neutral"><i class="pi pi-inbox" aria-hidden="true" /> Arquivado</span>
      <StatusPill v-else kind="version" :status="f.publishedVersion ? 'published' : 'draft'" />
      <span>v{{ version }}</span><span aria-hidden="true">·</span><span>{{ f.category }}</span>
      <span v-if="!f.archived && f.publishedVersion && !deployed" v-tooltip="'Aguardando confirmação do engine'" class="tm-pill amber">Implantando</span>
      <DraftChip v-if="canEdit && f.hasDraft && f.publishedVersion && !f.archived" :version="f.draftVersion" @open="emit('openBuilding')" />
    </div>
    <div class="fc-meta">Atualizado em {{ fmtDayNum(f.updatedAt) }} às {{ fmtTime(f.updatedAt) }}</div>
    <div class="acts fc-acts">
      <button v-if="f.archived && session.can('admin')" class="tm-btn small" type="button" :disabled="unarchiving" @click="emit('unarchive', $event)"><i :class="unarchiving ? 'pi pi-spinner pi-spin' : 'pi pi-undo'" aria-hidden="true" /> Desarquivar</button>
      <RouterLink v-else-if="!f.archived && f.canStart" class="tm-btn small primary" :data-tour="f.tourExample ? 'catalogo-exemplo-iniciar' : undefined" :to="{ name: 'flow-start', params: { flowKey: f.key } }"><i class="pi pi-play" /> {{ f.startDraft ? 'Continuar' : 'Iniciar' }}</RouterLink>
      <template v-if="f.publishedVersion">
        <RouterLink class="tm-btn small" :to="{ name: 'monitor', query: { flow: f.key } }">Acompanhar</RouterLink>
        <RouterLink class="tm-btn small" :to="{ name: 'flow-results', params: { flowKey: f.key } }">Respostas</RouterLink>
      </template>
      <RouterLink v-if="canEdit" v-tooltip.top="'Editar fluxo'" class="tm-btn small icon" :data-tour="f.tourExample ? 'catalogo-exemplo-abrir' : undefined" :to="{ name: 'flow-editor', params: { flowKey: f.key } }" aria-label="Editar fluxo"><i class="pi pi-pencil" /></RouterLink>
    </div>
  </article>
</template>

<style scoped>
.fc { position: relative; display: flex; flex-direction: column; gap: 10px; min-width: 0; padding: 14px; border: 1px solid var(--line); border-radius: 10px; background: #fff; }
.fc.archived { background: #fafbfc; }
.fc.archived .tm-flow-icon, .fc.archived .tm-flow-title { opacity: .72; }
.fc-top { display: flex; gap: 12px; align-items: flex-start; min-width: 0; }
.fc.has-pin .fc-top { padding-right: 30px; }
.flow-text { min-width: 0; }
.clamp { display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.fc-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; color: var(--muted); font-size: 11px; }
.acts { display: flex; gap: 6px; align-items: center; }
.fc-acts { flex-wrap: wrap; margin-top: auto; }
/* tachinha no canto superior direito: discreta, só ganha cor ao passar o mouse no cartão, ao focar ou quando o fluxo está fixado */
.flow-pin { position: absolute; top: 10px; right: 10px; width: 28px; height: 28px; display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: 7px; background: transparent; color: var(--muted-2, #8b98a7); cursor: pointer; }
.flow-pin .pin-ico { width: 15px; height: 15px; }
.flow-pin:not(.pinned) { opacity: 0; }
.fc:hover .flow-pin:not(.pinned), .flow-pin:not(.pinned):hover, .flow-pin:not(.pinned):focus-visible { opacity: 1; }
.fc:hover .flow-pin:not(.pinned) { color: #6b7a8a; }
@media (hover: none) { .flow-pin:not(.pinned) { opacity: 1; } }
.flow-pin.pinned { color: color-mix(in srgb, var(--brand-text) 78%, #fff); }
.flow-pin:hover, .flow-pin:focus-visible { background: var(--brand-soft); color: var(--brand-text); }
.flow-pin:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
.flow-pin[aria-disabled="true"] { cursor: progress; }
</style>
