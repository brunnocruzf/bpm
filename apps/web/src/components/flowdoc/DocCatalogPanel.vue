<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import FlowIcon from '@/components/flowIcon/FlowIcon.vue'
import PinIcon from '@/components/PinIcon.vue'
import UserAvatar from '@/components/UserAvatar.vue'
import { fmtDayNum, fmtTime } from '@/composables/format'
import DocCard from './DocCard.vue'
import DocPills from './DocPills.vue'
import { filterBySituation, has, pinnedFirst, primaryAction, revisionText, SITUATIONS, type DocSituation } from './docCatalog'
import type { DocCounts, DocItem } from './types'

/**
 * Aba "Documentação de processo" do catálogo (N37). Só apresentação: a lista, os contadores e as permissões vêm do
 * servidor (`/doc-flows`). Documento nunca mostra Iniciar, Acompanhar, Respostas nem contagem de solicitações.
 */
const props = defineProps<{
  items: DocItem[]
  counts: DocCounts
  loading: boolean
  view: 'lista' | 'cartoes'
  canCreate: boolean
  canUnarchive: boolean
  filtered: boolean
  pinning: Set<string>
  unarchiving: Set<string>
}>()
const situation = defineModel<DocSituation>('situation', { required: true })
const emit = defineEmits<{ pin: [doc: DocItem, event: Event]; unarchive: [doc: DocItem, event: Event]; release: [doc: DocItem]; create: []; clear: [] }>()

/** quem só lê o vigente não escolhe situação */
const canSeeDraft = computed(() => props.items.some((d) => d.permissions.canSeeDraft))
const shown = computed(() => filterBySituation(props.items, situation.value))
const ordered = computed(() => {
  const active = pinnedFirst(shown.value.filter((d) => !has(d, 'archived')))
  return [...active, ...shown.value.filter((d) => has(d, 'archived'))]
})
const hasPinned = computed(() => ordered.value.some((d) => d.pinned))
/** o título de bloco só abre o primeiro item de cada bloco, e só há blocos quando existe fixado ou arquivado */
const sectionStart = (d: DocItem, i: number): 'pinned' | 'rest' | 'archived' | null => {
  const prev = ordered.value[i - 1]
  if (has(d, 'archived')) return !prev || !has(prev, 'archived') ? 'archived' : null
  if (!hasPinned.value) return null
  if (d.pinned) return i === 0 ? 'pinned' : null
  return prev?.pinned ? 'rest' : null
}
const countFor = (s: DocSituation) => (s === 'all' ? props.counts.all : props.counts[s])
const empty = computed(() => !props.loading && !shown.value.length)

// abaixo de 1280 px as colunas Área e Dono viram linhas dentro da célula do documento (mesma regra do catálogo dos fluxos)
const wideQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(min-width: 1280px)') : null
const wide = ref(wideQuery?.matches ?? true)
const onWide = (e: MediaQueryListEvent) => { wide.value = e.matches }
wideQuery?.addEventListener('change', onWide)
onBeforeUnmount(() => wideQuery?.removeEventListener('change', onWide))
</script>

<template>
  <div class="dcp" data-doc-panel>
    <div v-if="canSeeDraft" class="dx-chips-row" role="group" aria-label="Situação do documento">
      <button v-for="s in SITUATIONS" :key="s.id" class="dx-chipf" type="button" :aria-pressed="situation === s.id" :data-situation="s.id" @click="situation = s.id">{{ s.label }}<span>{{ countFor(s.id) }}</span></button>
      <span class="dx-chip-hint"><i class="pi pi-info-circle" aria-hidden="true" /> Um documento vigente com revisão em andamento aparece em <b>Vigentes</b> e em <b>Em revisão</b>.</span>
    </div>

    <p v-if="loading" class="tm-empty cards-empty">Carregando...</p>
    <div v-else-if="empty && !filtered" class="tm-empty cards-empty">
      <strong>Nenhuma documentação de processo ainda</strong>
      {{ canCreate ? 'Registre o desenho oficial de um processo, com dono, revisão e aprovação.' : 'Quando houver documentos vigentes, eles aparecem aqui.' }}
      <div v-if="canCreate" class="tm-actions"><button class="tm-btn primary" type="button" @click="emit('create')"><i class="pi pi-plus" aria-hidden="true" /> Nova documentação</button></div>
    </div>
    <div v-else-if="empty" class="tm-empty cards-empty">
      <strong>Nenhum documento encontrado</strong>
      Ajuste a busca ou os filtros para ver mais resultados.
      <div class="tm-actions"><button class="tm-btn" type="button" @click="emit('clear')"><i class="pi pi-filter-slash" aria-hidden="true" /> Limpar filtros</button></div>
    </div>

    <template v-else>
      <!-- lista: tabela a partir de 1100 px; abaixo, os mesmos cartões -->
      <div v-if="view === 'lista'" class="tm-table-wrap dcp-table">
        <table class="tm-table catalog-table">
          <colgroup v-if="wide"><col><col style="width:100px"><col style="width:170px"><col style="width:100px"><col style="width:100px"><col style="width:84px"><col style="width:230px"></colgroup>
          <colgroup v-else><col><col style="width:170px"><col style="width:120px"><col style="width:84px"><col style="width:230px"></colgroup>
          <thead><tr><th>Documento</th><th v-if="wide">Área</th><th>Situação</th><th>Revisão vigente</th><th v-if="wide">Dono</th><th>Atualizado</th><th>Ações</th></tr></thead>
          <tbody>
            <tr v-for="d in ordered" :key="d.key" :class="{ 'flow-archived': has(d, 'archived') }" :data-doc-key="d.key">
              <td>
                <div class="tm-flow-cell">
                  <button v-if="!has(d, 'archived')" class="flow-pin" :class="{ pinned: d.pinned }" type="button" :aria-pressed="d.pinned" :aria-label="d.pinned ? `Desafixar ${d.name} do topo` : `Fixar ${d.name} no topo`" @click="emit('pin', d, $event)"><PinIcon /></button>
                  <span v-else class="flow-pin-spacer" aria-hidden="true" />
                  <div class="tm-flow-icon"><FlowIcon :icon="d.icon" /></div>
                  <div class="flow-text">
                    <div class="tm-flow-title ell" :title="d.name">{{ d.name }}</div>
                    <div class="tm-flow-sub ell"><code v-if="d.code">{{ d.code }}</code><template v-if="d.code && d.summary"> · </template>{{ d.summary }}</div>
                    <!-- abaixo de 1280 px as colunas Área e Dono viram uma linha da célula, como no catálogo dos fluxos executáveis -->
                    <div v-if="!wide" class="tm-flow-sub ell">{{ d.area }}<template v-if="d.owner"> · Dono: {{ d.owner.name.split(' ')[0] }}</template></div>
                  </div>
                </div>
              </td>
              <td v-if="wide" class="ell">{{ d.area }}</td>
              <td>
                <div class="stack">
                  <DocPills :doc="d" />
                  <span v-if="d.permissions.canApprove && d.pending" class="tm-pill amber"><i class="pi pi-clock" aria-hidden="true" /> Aguarda sua decisão</span>
                  <span v-if="d.editing" class="tm-pill editor-pill" :class="d.editing.mine ? 'brand' : 'amber'"><i class="pi pi-lock" aria-hidden="true" /><span class="ell">Em edição por {{ d.editing.mine ? 'você' : d.editing.user.name }}</span></span>
                  <button v-if="d.editing?.mine" class="tm-link-btn" type="button" :aria-label="`Liberar a edição de ${d.name}`" @click="emit('release', d)">Liberar</button>
                </div>
              </td>
              <td><template v-if="d.current"><b>Rev. {{ d.current.number }}</b><div class="tm-muted" style="font-size:11px">{{ revisionText(d).split('· ')[1].replace('aprovada em ', '') }}</div></template><span v-else class="tm-muted">—</span></td>
              <td v-if="wide"><div v-if="d.owner" class="who"><UserAvatar :name="d.owner.name" :size="26" /><div class="who-text"><b>{{ d.owner.name.split(' ')[0] }}</b></div></div><span v-else class="tm-muted">—</span></td>
              <td><div class="nowrap">{{ fmtDayNum(d.updatedAt) }}</div><div class="tm-muted" style="font-size:11px">{{ fmtTime(d.updatedAt) }}</div></td>
              <td>
                <div class="acts" style="flex-wrap:nowrap">
                  <template v-if="has(d, 'archived')">
                    <button v-if="canUnarchive" class="tm-btn small" type="button" :disabled="unarchiving.has(d.key)" @click="emit('unarchive', d, $event)"><i class="pi pi-undo" aria-hidden="true" /> Desarquivar</button>
                    <RouterLink class="tm-btn small" :to="{ name: 'doc-flow', params: { flowKey: d.key } }" :data-doc-action="primaryAction(d).id"><i class="pi pi-book" aria-hidden="true" /> Abrir</RouterLink>
                  </template>
                  <template v-else-if="primaryAction(d).id === 'review'">
                    <RouterLink class="tm-btn small primary" :to="{ name: 'doc-flow', params: { flowKey: d.key }, query: { tab: 'revisoes', estado: 'revisao' } }" :data-doc-action="primaryAction(d).id"><i :class="['pi', primaryAction(d).icon]" aria-hidden="true" /> {{ primaryAction(d).label }}</RouterLink>
                    <RouterLink class="tm-btn small" :to="{ name: 'doc-flow', params: { flowKey: d.key } }">Abrir</RouterLink>
                    <RouterLink class="tm-btn small" :to="{ name: 'doc-flow', params: { flowKey: d.key }, query: { dialog: 'ficha' } }">Ficha</RouterLink>
                  </template>
                  <template v-else-if="d.editing?.mine">
                    <RouterLink class="tm-btn small primary" :to="{ name: 'doc-flow', params: { flowKey: d.key } }" :data-doc-action="primaryAction(d).id"><i :class="['pi', primaryAction(d).icon]" aria-hidden="true" /> {{ primaryAction(d).label }}</RouterLink>
                    <RouterLink class="tm-btn small" :to="{ name: 'doc-flow', params: { flowKey: d.key }, query: { dialog: 'ficha' } }">Ficha</RouterLink>
                    <RouterLink v-if="d.current" class="tm-btn small" :to="{ name: 'doc-flow', params: { flowKey: d.key }, query: { tab: 'revisoes' } }">Revisões</RouterLink>
                  </template>
                  <template v-else>
                    <RouterLink class="tm-btn small primary" :to="{ name: 'doc-flow', params: { flowKey: d.key } }" :data-doc-action="primaryAction(d).id"><i :class="['pi', primaryAction(d).icon]" aria-hidden="true" /> {{ primaryAction(d).label }}</RouterLink>
                    <RouterLink class="tm-btn small" :to="{ name: 'doc-flow', params: { flowKey: d.key }, query: { dialog: 'ficha' } }">Ficha</RouterLink>
                    <RouterLink v-if="d.current" class="tm-btn small" :to="{ name: 'doc-flow', params: { flowKey: d.key }, query: { tab: 'revisoes' } }">Revisões</RouterLink>
                    <RouterLink
                      v-if="d.permissions.canEdit"
                      v-tooltip.top="'Editar documentação'"
                      class="tm-btn small icon"
                      :to="{ name: 'doc-flow', params: { flowKey: d.key }, query: { visao: 'rascunho', modo: 'editar' } }"
                      aria-label="Editar documentação"
                      title="Editar documentação"
                    ><i class="pi pi-pencil" aria-hidden="true" /></RouterLink>
                  </template>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="cards3" :class="{ 'dcp-fallback': view === 'lista' }">
        <template v-for="(d, i) in ordered" :key="d.key">
          <h2 v-if="view !== 'lista' && sectionStart(d, i) === 'pinned'" class="cards-group"><PinIcon /> Fixados por você</h2>
          <h2 v-else-if="view !== 'lista' && sectionStart(d, i) === 'rest'" class="cards-group"><i class="pi pi-list" aria-hidden="true" /> Todos os documentos</h2>
          <h2 v-else-if="view !== 'lista' && sectionStart(d, i) === 'archived'" class="cards-group"><i class="pi pi-inbox" aria-hidden="true" /> Arquivados</h2>
          <DocCard :doc="d" :pinning="pinning.has(d.key)" :unarchiving="unarchiving.has(d.key)" :can-unarchive="canUnarchive" @pin="emit('pin', d, $event)" @unarchive="emit('unarchive', d, $event)" @release="emit('release', d)" />
        </template>
      </div>
    </template>

    <p v-if="!canSeeDraft && !loading" class="tm-note info" role="note"><i class="pi pi-eye" aria-hidden="true" /><span><b>Você vê a revisão vigente de cada documento.</b> Rascunhos e revisões em análise aparecem só para quem edita, revisa ou audita.</span></p>
    <p class="tm-note"><i class="pi pi-info-circle" aria-hidden="true" /><span><strong>Como funciona:</strong> Documentação de processo é o desenho e a descrição oficial de um processo de trabalho: objetivo, dono, diagrama e detalhamento de cada elemento. Ela <b>não gera solicitações, tarefas nem implantação</b>. Use <b>Abrir</b> para ler a revisão vigente.</span></p>
  </div>
</template>

<style scoped>
.dx-chips-row { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin: 12px 0 4px; }
.dx-chipf {
  height: 28px; display: inline-flex; align-items: center; gap: 6px; padding: 0 10px;
  border: 1px solid var(--line-strong); border-radius: 999px; background: #fff;
  color: #48596b; font: inherit; font-size: 11.5px; font-weight: 650; cursor: pointer;
}
.dx-chipf:hover { background: #f6f9fb; }
.dx-chipf span {
  display: inline-grid; place-items: center; min-width: 18px; height: 17px; padding: 0 5px;
  border-radius: 999px; background: #eef2f5; color: #5b6d7e; font-size: 10.5px; font-weight: 700;
}
.dx-chipf[aria-pressed="true"] { border-color: var(--brand-line); background: var(--brand-soft); color: var(--brand-ink); }
.dx-chipf[aria-pressed="true"] span { background: #fff; color: var(--brand-ink); }
.dx-chipf:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
.dx-chip-hint { margin-left: auto; color: var(--muted); font-size: 11px; display: inline-flex; align-items: center; gap: 5px; }
@media (max-width: 980px) { .dx-chip-hint { flex-basis: 100%; margin-left: 0; } }
.catalog-table { table-layout: fixed; width: 100%; min-width: 0; }
.catalog-table td { overflow: hidden; min-width: 0; }
.catalog-table .flow-archived td { background: #fafbfc; }
.tm-flow-cell { display: flex; align-items: center; gap: 8px; min-width: 0; }
.flow-text { min-width: 0; }
.flow-pin, .flow-pin-spacer { flex: none; width: 28px; height: 28px; }
.flow-pin { display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: 8px; background: transparent; color: #8b98a7; cursor: pointer; }
.flow-pin :deep(.pin-ico) { width: 15px; height: 15px; }
.flow-pin:not(.pinned) { opacity: 0; }
tr:hover .flow-pin:not(.pinned), .flow-pin:not(.pinned):focus-visible { opacity: 1; }
.flow-pin.pinned { color: color-mix(in srgb, var(--brand-text) 78%, #fff); }
.flow-pin:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
.ell { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.stack { display: flex; flex-direction: column; gap: 5px; align-items: flex-start; min-width: 0; max-width: 100%; }
.who { display: flex; gap: 8px; align-items: center; min-width: 0; }
.who b { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #2c3e50; font-size: 12px; }
.nowrap { white-space: nowrap; }
.acts { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
.cards3 { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(340px, 100%), 1fr)); gap: 14px; margin-top: 16px; }
.cards-group { grid-column: 1 / -1; display: flex; align-items: center; gap: 6px; margin: 0 0 -4px; color: #43566a; font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
.cards-group i, .cards-group :deep(.pin-ico) { font-size: 12px; width: 14px; height: 14px; }
.dcp-table { display: none; margin-top: 16px; }
.dcp-fallback { display: grid; }
@media (min-width: 1100px) {
  .dcp-table { display: block; }
  .dcp-fallback { display: none; }
}
.tm-note { margin-top: 16px; }
</style>
