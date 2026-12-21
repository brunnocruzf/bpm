<script setup lang="ts">
/** Lista estruturada (árvore por pool/raia) dos elementos do diagrama com busca e filtros. */
import { computed, ref } from 'vue'
import DocGlyph from './DocGlyph.vue'
import { glyphSpecForElement } from './docPaletteData'
import type { DiagramElementInfo } from './docBpmnModule'
import type { DocElement, DocValidation } from './types'

const props = defineProps<{
  elements: DiagramElementInfo[]
  docs: Record<string, DocElement>
  validation: DocValidation | null
  selectedId: string | null
  embedded?: boolean
}>()

const emit = defineEmits<{
  back: []
  select: [elementId: string]
}>()

const query = ref('')
const filter = ref<'all' | 'undoc' | 'warn'>('all')

const norm = (s: string) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()

const blockersById = computed(() => {
  const m = new Map<string, number>()
  for (const f of props.validation?.blockers ?? []) if (f.elementId) m.set(f.elementId, (m.get(f.elementId) ?? 0) + 1)
  return m
})
const warningsById = computed(() => {
  const m = new Map<string, number>()
  for (const f of props.validation?.warnings ?? []) if (f.elementId) m.set(f.elementId, (m.get(f.elementId) ?? 0) + 1)
  return m
})

const hasDoc = (el: DiagramElementInfo) =>
  !!((props.docs[el.id]?.description ?? el.documentation).trim() || el.text.trim())

const nonFlowCount = computed(() => props.elements.filter((e) => e.category !== 'flow').length)

const labeledFlows = computed(() =>
  props.elements.filter((e) => e.category === 'flow' && !!(e.name || e.text).trim()),
)

const filtered = computed(() => {
  const q = norm(query.value.trim())
  return props.elements.filter((el) => {
    if (el.category === 'flow') return false
    if (filter.value === 'undoc' && hasDoc(el)) return false
    if (filter.value === 'warn' && !(blockersById.value.get(el.id) || warningsById.value.get(el.id))) return false
    if (q && !norm(`${el.name} ${el.text} ${el.typeLabel} ${el.laneName ?? ''}`).includes(q)) return false
    return true
  })
})

const groups = computed(() => {
  const map = new Map<string, DiagramElementInfo[]>()
  for (const el of filtered.value) {
    const key = el.category === 'pool' || el.category === 'lane'
      ? 'Estrutura (pools e raias)'
      : el.laneName
        ? `Raia: ${el.laneName}`
        : 'Fora de raia'
    const arr = map.get(key) ?? []
    arr.push(el)
    map.set(key, arr)
  }
  return [...map.entries()]
})
</script>

<template>
  <component
    :is="embedded ? 'div' : 'aside'"
    :class="embedded ? 'dx-panel-slot' : 'dg-inspector dx-side'"
    :aria-label="embedded ? undefined : 'Lista de elementos do diagrama'"
  >
    <div class="dx-sidehead">
      <div class="ins-kind">
        <span class="ins-chip doc"><i class="pi pi-list" aria-hidden="true" /> Lista de elementos</span>
        <span class="tm-muted" style="font-size:11px">{{ nonFlowCount }} no diagrama</span>
      </div>

      <div class="dg-search dx-esearch">
        <i class="pi pi-search" aria-hidden="true" />
        <input v-model="query" type="search" placeholder="Buscar por nome ou tipo" aria-label="Buscar elemento" />
      </div>

      <div class="dx-chips-row sm" role="group" aria-label="Filtrar elementos">
        <button type="button" class="dx-chipf" :aria-pressed="filter === 'all'" @click="filter = 'all'">Todos</button>
        <button type="button" class="dx-chipf" :aria-pressed="filter === 'undoc'" @click="filter = 'undoc'">Sem documentação</button>
        <button type="button" class="dx-chipf" :aria-pressed="filter === 'warn'" @click="filter = 'warn'">Com avisos</button>
      </div>

      <div class="dx-legend">
        <span><span class="dx-st ok"><i class="pi pi-check-circle" aria-hidden="true" /></span> documentado</span>
        <template v-if="validation">
          <span><span class="dx-st bad"><i class="pi pi-exclamation-circle" aria-hidden="true" /></span> obrigatório</span>
          <span><span class="dx-st warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" /></span> aviso</span>
        </template>
        <span><span class="dx-st none"><i class="pi pi-minus-circle" aria-hidden="true" /></span> sem documentação</span>
      </div>
    </div>

    <div class="ins-body dx-eltree">
      <p v-if="!groups.length" class="el-empty">Nenhum elemento encontrado com esses filtros.</p>
      <div v-for="[groupName, list] in groups" :key="groupName" class="dx-egroup">
        <h4>{{ groupName }}</h4>
        <ul class="dx-etree">
          <li v-for="el in list" :key="el.id">
            <button
              type="button"
              class="dx-erow"
              :class="{ sel: el.id === selectedId }"
              @click="emit('select', el.id)"
            >
              <span class="g"><DocGlyph :spec="glyphSpecForElement(el.element)" /></span>
              <span class="t">
                <b :class="{ noname: !(el.name || el.text) }">{{ el.name || el.text || '(sem nome)' }}</b>
                <small>{{ el.typeLabel }}</small>
              </span>
              <span v-if="blockersById.get(el.id)" class="dx-st bad" title="Falta documentação obrigatória">
                <i class="pi pi-exclamation-circle" aria-hidden="true" />
              </span>
              <span v-else-if="warningsById.get(el.id)" class="dx-st warn" title="Aviso">
                <i class="pi pi-exclamation-triangle" aria-hidden="true" />
              </span>
              <span v-else-if="hasDoc(el)" class="dx-st ok" title="Documentado">
                <i class="pi pi-check-circle" aria-hidden="true" />
              </span>
              <span v-else class="dx-st none" title="Sem documentação">
                <i class="pi pi-minus-circle" aria-hidden="true" />
              </span>
            </button>
          </li>
        </ul>
      </div>

      <details v-if="labeledFlows.length" class="dx-flows">
        <summary><i class="pi pi-arrow-right" aria-hidden="true" /> Ligações com rótulo ({{ labeledFlows.length }})</summary>
        <ul>
          <li v-for="fl in labeledFlows" :key="fl.id">
            <button type="button" class="dx-erow" :class="{ sel: fl.id === selectedId }" @click="emit('select', fl.id)">
              <span class="g"><DocGlyph :spec="glyphSpecForElement(fl.element)" /></span>
              <span class="t">
                <b>{{ fl.name || fl.text }}</b>
                <small>{{ fl.typeLabel }}</small>
              </span>
            </button>
          </li>
        </ul>
      </details>
    </div>
  </component>
</template>

<style scoped>
.dx-panel-slot { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
.dx-sidehead { padding: 12px 14px; border-bottom: 1px solid #edf1f4; flex: none; }
.ins-chip.doc { background: var(--brand-soft); color: var(--brand-ink); }
.dx-esearch { position: relative; display: block; width: 100%; max-width: none; margin-top: 8px; }
.dx-esearch > i { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); font-size: 12px; color: #6b7a8a; pointer-events: none; }
.dx-esearch input { width: 100%; box-sizing: border-box; height: 30px; padding: 0 10px 0 30px; border: 1px solid #c4d1dc; border-radius: 7px; font: inherit; font-size: 12px; }
.dx-chips-row.sm { display: flex; gap: 5px; flex-wrap: wrap; padding-top: 8px; }
.dx-chipf { height: 26px; display: inline-flex; align-items: center; gap: 5px; padding: 0 10px; border: 1px solid var(--line-strong); border-radius: 999px; background: #fff; color: #48596b; font-family: inherit; font-size: 11px; font-weight: 650; cursor: pointer; }
.dx-chipf:hover { background: #f6f9fb; }
.dx-chipf[aria-pressed="true"] { background: var(--brand-soft); border-color: var(--brand-line); color: var(--brand-ink); }
.dx-legend { margin-top: 7px; display: flex; flex-wrap: wrap; gap: 6px 10px; font-size: 10.5px; color: var(--muted); align-items: center; }
.dx-legend > span { display: inline-flex; align-items: center; gap: 4px; }

.dx-eltree { padding: 10px 12px; gap: 10px; grid-auto-rows: max-content; }
.el-empty { margin: 8px 0; font-size: 12px; color: #6b7a8a; text-align: center; }
.dx-egroup h4 { margin: 0 0 6px; font-size: 10.5px; letter-spacing: .07em; text-transform: uppercase; color: #5d6d7e; font-weight: 750; }
.dx-etree, .dx-flows ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; }
.dx-erow {
  width: 100%; display: flex; align-items: center; gap: 8px; padding: 6px 8px;
  border: 1px solid transparent; border-radius: 7px; background: transparent;
  text-align: left; font: inherit; cursor: pointer; color: #26384a;
}
.dx-erow:hover { background: #f3f7fa; }
.dx-erow.sel { background: var(--brand-softer); border-color: var(--brand-line); }
.dx-erow .g { width: 22px; height: 18px; display: grid; place-items: center; flex: none; }
.dx-erow .t { flex: 1; min-width: 0; }
.dx-erow .t b { display: block; font-size: 12px; font-weight: 650; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dx-erow .t b.noname { color: var(--muted); font-style: italic; }
.dx-erow .t small { display: block; font-size: 10.5px; color: var(--muted); }
.dx-st { font-size: 12px; flex: none; }
.dx-st.ok { color: var(--green); }
.dx-st.bad { color: var(--red); }
.dx-st.warn { color: var(--amber); }
.dx-st.none { color: #9aa7b4; }
.dx-flows { border-top: 1px solid #edf1f4; padding-top: 8px; font-size: 11.5px; }
.dx-flows summary { cursor: pointer; font-weight: 650; color: #44576a; margin-bottom: 4px; display: flex; align-items: center; gap: 6px; }
</style>
