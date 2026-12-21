<script setup lang="ts">
/**
 * Aba "Diagrama BPMN" da Documentação de processo (N37).
 * - Modeler (edição, >= 760 px) ou NavigatedViewer (consulta ou < 760 px).
 * - Paleta completa em português (70 tipos) com flyout limitado para nunca cobrir `.bjs-powered-by`.
 * - Painel lateral fora do canvas (`.dg-frame` flex) em 384 px com abas fixas Fluxo | Elementos | Validação.
 * - Bolinha de indicador (sem contorno vermelho grosso na forma), minimapa com legenda, busca e zoom.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import 'bpmn-js/dist/assets/diagram-js.css'
import 'bpmn-js/dist/assets/bpmn-js.css'
import 'bpmn-js/dist/assets/bpmn-font/css/bpmn-embedded.css'
import 'diagram-js-minimap/assets/diagram-js-minimap.css'
import '../diagram/diagram.scss'
import '../diagram/diagram-view.scss'
import minimapModule from 'diagram-js-minimap'
import { diagramTextRenderer } from '../diagram/theme'
import { docThemeModule } from './docTheme'
import { useNotify } from '@/composables/notify'
import DocSummaryStrip from './DocSummaryStrip.vue'
import DocPalette from './DocPalette.vue'
import DocFlowPanel from './DocFlowPanel.vue'
import DocElementPanel from './DocElementPanel.vue'
import DocElementsListPanel from './DocElementsListPanel.vue'
import DocValidationPanel from './DocValidationPanel.vue'
import {
  docTranslateModule,
  exportDocBpmn,
  exportDocPng,
  exportDocSvg,
  readDiagramElements,
  triggerPaletteEntry,
  updateElementBpmn,
  type DiagramElementInfo,
} from './docBpmnModule'
import type { DocFocusField, DocFocusRequest } from './docFocus'
import type { DocPaletteEntry, DocPaletteVariant } from './docPaletteData'
import type { DocElement, DocItem, DocProfile, DocValidation, Finding, Orphan } from './types'
import { escHasOwner, useDiagramExpand } from '../diagram/useDiagramExpand'

type PanelKind = 'flow' | 'elements' | 'validation'

const props = withDefaults(defineProps<{
  item: DocItem
  xml: string
  profile: DocProfile
  elements: Record<string, DocElement>
  inheritedResponsible: Record<string, { laneId: string; laneName: string }>
  orphans: Orphan[]
  validation: DocValidation | null
  canEdit: boolean
  isCurrentView: boolean
  versionLabel: string
  initialPanel?: PanelKind
  initialMode?: 'view' | 'edit'
  /** a aba "Diagrama BPMN" está ativa no FlowDocView? Fora dela o cartão ampliado se reduz sozinho */
  active?: boolean
}>(), { active: true })

const emit = defineEmits<{
  xmlChanged: [xml: string]
  patchMeta: [body: { name?: string; area?: string; summary?: string | null }]
  patchProfile: [patch: Partial<DocProfile>]
  changeOwner: [ownerId: string | null]
  updateElement: [payload: { elementId: string; patch: Partial<DocElement> }]
  discardOrphan: [elementId: string]
  openSheet: [svgPreview: string | null]
  stack: [state: { canUndo: boolean; canRedo: boolean }]
  activity: []
}>()

const notify = useNotify()
const canvasEl = ref<HTMLElement>()
const sectionEl = ref<HTMLElement>()

let modeler: any = null
let xmlEmitTimer: number | undefined
/** último XML que o modelador carregou ou emitiu: evita reimportar o que acabou de sair dele */
let lastImportedXml = ''

const resolvePanel = (kind?: PanelKind): PanelKind =>
  kind === 'validation' && !props.validation ? 'flow' : (kind ?? 'flow')

const loading = ref(false)
const narrow = ref(false)
const mode = ref<'view' | 'edit'>(props.canEdit ? (props.initialMode ?? 'edit') : 'view')
const panelOpen = ref(true)
const panelKind = ref<PanelKind>(resolvePanel(props.initialPanel))
const selectedId = ref<string | null>(null)
/** Pedido de foco para o painel Fluxo. O painel o atende uma vez e avisa (`focus-done`); aqui ele volta a nulo. */
const focusField = ref<DocFocusRequest | null>(null)
let focusSeq = 0
const requestFocus = (field: string) => { focusField.value = { field, n: ++focusSeq } }
const searchQuery = ref('')
const zoomPercent = ref(100)
const minimapOpen = ref(false)
const badgesOn = ref(true)
const activeTool = ref<string | null>(null)
const diagramElements = shallowRef<DiagramElementInfo[]>([])

// Abaixo de 760 px é sempre só consulta
const editing = computed(() => props.canEdit && mode.value === 'edit' && !narrow.value)
const showModeSwitch = computed(() => props.canEdit && !narrow.value)
const isPortraitView = computed(() => !props.isCurrentView && props.versionLabel.startsWith('Retrato'))

const diagramCaption = computed(() => {
  if (narrow.value) {
    return 'Modo visualização (< 760 px): consulte o desenho acima e use a Lista de elementos abaixo para ler ou editar a documentação.'
  }
  if (editing.value) {
    return 'Arraste elementos da paleta, ligue os caminhos e documente cada um à direita. O rascunho salva sozinho.'
  }
  if (props.isCurrentView) {
    return 'Revisão aprovada: clique num elemento para ler a documentação dele.'
  }
  if (isPortraitView.value) {
    return 'Retrato somente leitura: clique num elemento para ler a documentação dele.'
  }
  return 'Clique num elemento para ver a documentação dele. Para desenhar, use o modo Editar (a partir de 760 px).'
})

const selectedInfo = computed(() =>
  selectedId.value ? diagramElements.value.find((e) => e.id === selectedId.value) ?? null : null,
)

const readableElements = computed(() =>
  diagramElements.value.filter((e) => e.category !== 'flow' && e.category !== 'pool' && e.category !== 'lane'),
)
const navNeighbors = computed(() => {
  if (!selectedId.value) return { prev: null, next: null }
  const list = readableElements.value
  const idx = list.findIndex((e) => e.id === selectedId.value)
  if (idx < 0) return { prev: null, next: null }
  const toRef = (e?: DiagramElementInfo) => (e ? { id: e.id, label: e.name || e.text || e.typeLabel } : null)
  return { prev: toRef(list[idx - 1]), next: toRef(list[idx + 1]) }
})

const isEmptyDiagram = computed(() => diagramElements.value.length === 0)

const activityCounts = computed(() => {
  const acts = diagramElements.value.filter((e) => e.isActivity)
  const blockerIds = new Set((props.validation?.blockers ?? []).map((b) => b.elementId).filter(Boolean))
  const done = acts.filter((a) => !blockerIds.has(a.id)).length
  return { done, total: acts.length }
})

const searchMatches = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  if (!q) return []
  return diagramElements.value
    .filter((e) => e.category !== 'flow' && `${e.name} ${e.text} ${e.typeLabel}`.toLowerCase().includes(q))
    .slice(0, 8)
})

const selectedInheritedLane = computed(() => {
  if (!selectedInfo.value) return null
  return props.inheritedResponsible[selectedInfo.value.id]?.laneName ?? selectedInfo.value.laneName ?? null
})

function safe<T>(fn: () => T): T | undefined {
  try { return fn() } catch { return undefined }
}

function refreshElements() {
  diagramElements.value = readDiagramElements(modeler)
  applyValidationOverlays()
}

function syncZoom() {
  const z = safe(() => modeler?.get('canvas').zoom())
  if (typeof z === 'number' && Number.isFinite(z)) zoomPercent.value = Math.round(z * 100)
}

function fitCanvas() {
  const canvas = safe(() => modeler?.get('canvas'))
  if (!canvas) return
  canvas.resized()
  if (diagramElements.value.length > 0) {
    safe(() => canvas.zoom('fit-viewport', 'auto'))
    const z = safe(() => canvas.zoom())
    if (typeof z === 'number' && z > 1) safe(() => canvas.zoom(1))
  } else {
    safe(() => canvas.zoom(1))
  }
  syncZoom()
}

function zoomBy(delta: number) {
  const canvas = safe(() => modeler?.get('canvas'))
  if (!canvas) return
  const next = Math.max(0.25, Math.min(2.5, (canvas.zoom() || 1) + delta))
  canvas.zoom(next)
  syncZoom()
}

function setMinimap(open: boolean) {
  const mm = safe(() => modeler?.get('minimap'))
  if (!mm) { minimapOpen.value = false; return }
  if (open) mm.open(); else mm.close()
  canvasEl.value?.classList.toggle('dg-minimap-off', !open)
  minimapOpen.value = open
}

function toggleMinimap() {
  setMinimap(!minimapOpen.value)
}

function toggleBadges() {
  badgesOn.value = !badgesOn.value
  applyValidationOverlays()
}

function applyValidationOverlays() {
  const overlays = safe(() => modeler?.get('overlays'))
  const registry = safe(() => modeler?.get('elementRegistry'))
  if (!overlays || !registry) return

  overlays.remove({ type: 'doc-val-badge' })
  if (!badgesOn.value || !props.validation) return

  const byEl = new Map<string, { severity: 'bad' | 'warn'; msgs: string[] }>()
  for (const b of props.validation.blockers) {
    if (!b.elementId) continue
    const cur = byEl.get(b.elementId) ?? { severity: 'bad', msgs: [] }
    cur.severity = 'bad'
    cur.msgs.push(b.message)
    byEl.set(b.elementId, cur)
  }
  for (const w of props.validation.warnings) {
    if (!w.elementId || w.code === 'doc_orphan') continue
    const cur = byEl.get(w.elementId) ?? { severity: 'warn', msgs: [] }
    cur.msgs.push(w.message)
    byEl.set(w.elementId, cur)
  }

  for (const [id, info] of byEl) {
    if (!registry.get(id)) continue
    const badge = document.createElement('span')
    badge.className = info.severity === 'bad' ? 'dg-err-badge' : 'dg-warn-badge'
    // bloqueio e aviso não podem se distinguir só pela cor: o bloqueio leva "×", o aviso "!"
    badge.textContent = info.severity === 'bad' ? '×' : '!'
    badge.title = info.msgs.join('\n')
    badge.setAttribute('aria-label', info.msgs.join('; '))
    safe(() => overlays.add(id, 'doc-val-badge', { position: { top: -8, right: 8 }, html: badge, scale: false }))
  }
}

function selectElement(id: string | null, center = false) {
  const canvas = safe(() => modeler?.get('canvas'))
  const registry = safe(() => modeler?.get('elementRegistry'))
  if (selectedId.value && canvas) safe(() => canvas.removeMarker(selectedId.value!, 'tm-selected'))

  const target = id ? registry?.get(id) : null
  selectedId.value = target ? id : null
  if (selectedId.value && canvas) {
    safe(() => canvas.addMarker(selectedId.value!, 'tm-selected'))
    panelOpen.value = true
    if (center && target && typeof target.x === 'number') {
      const vb = canvas.viewbox()
      canvas.viewbox({
        x: target.x + (target.width ?? 0) / 2 - vb.width / 2,
        y: target.y + (target.height ?? 0) / 2 - vb.height / 2,
        width: vb.width,
        height: vb.height,
      })
    }
  }
}

async function mountModeler() {
  if (!canvasEl.value) return
  loading.value = true
  try {
    modeler?.destroy()
    modeler = null
    const Ctor = editing.value
      ? (await import('bpmn-js/lib/Modeler')).default
      : (await import('bpmn-js/lib/NavigatedViewer')).default

    modeler = new Ctor({
      container: canvasEl.value,
      additionalModules: [docThemeModule, minimapModule, docTranslateModule],
      textRenderer: diagramTextRenderer,
      minimap: { open: false },
    })

    canvasEl.value.classList.toggle('dg-stock-palette-off', editing.value)

    await modeler.importXML(props.xml)
    lastImportedXml = props.xml

    const mm = canvasEl.value.querySelector('.djs-minimap')
    if (mm && !mm.querySelector('.mm-cap')) {
      const cap = document.createElement('div')
      cap.className = 'mm-cap'
      cap.innerHTML = '<span>Visão geral</span><span>arraste para navegar</span>'
      mm.appendChild(cap)
    }

    const bus = modeler.get('eventBus')
    bus.on('canvas.viewbox.changed', syncZoom)
    bus.on('tool-manager.update', (e: any) => { activeTool.value = e.tool ?? null })
    bus.on('element.click', (e: any) => {
      const el = e.element
      const type = el?.businessObject?.$type
      if (!type || type === 'bpmn:Process' || type === 'bpmn:Collaboration') {
        selectElement(null)
        return
      }
      selectElement(el.id)
    })
    // A seleção também muda sem clique no elemento: criar pela paleta (inclusive pelo teclado), laço, apagar, Esc.
    // O painel acompanha: um elemento selecionado abre o painel dele; nenhum volta à documentação do fluxo.
    bus.on('selection.changed', (e: any) => {
      const sel: any[] = e.newSelection ?? []
      if (sel.length > 1) return
      const type = sel[0]?.businessObject?.$type
      if (!sel.length || !type || type === 'bpmn:Process' || type === 'bpmn:Collaboration') selectElement(null)
      else selectElement(sel[0].id)
    })

    if (editing.value) {
      const stack = modeler.get('commandStack')
      bus.on('commandStack.changed', () => {
        emit('activity')
        emit('stack', { canUndo: stack.canUndo(), canRedo: stack.canRedo() })
        refreshElements()
        scheduleXmlEmit()
      })
    } else {
      emit('stack', { canUndo: false, canRedo: false })
    }

    refreshElements()
    await nextTick()
    fitCanvas()
    setMinimap(false)
  } catch (e) {
    notify.error(e, 'Falha ao carregar o diagrama BPMN')
  } finally {
    loading.value = false
  }
}

function scheduleXmlEmit() {
  window.clearTimeout(xmlEmitTimer)
  xmlEmitTimer = window.setTimeout(async () => {
    if (!modeler || !editing.value) return
    try {
      const { xml } = await modeler.saveXML({ format: true })
      if (xml && xml !== lastImportedXml) {
        lastImportedXml = xml
        emit('xmlChanged', xml)
      }
    } catch { /* ignora erro transitório */ }
  }, 450)
}

function onPaletteTrigger(payload: { entry: DocPaletteEntry; event?: Event; keyboard?: boolean; variant?: DocPaletteVariant }) {
  if (!modeler || !editing.value) return
  emit('activity')
  const tip = triggerPaletteEntry(modeler, payload.entry, {
    event: payload.event,
    keyboard: payload.keyboard,
    variant: payload.variant,
  })
  if (tip) notify.info(tip)
}

function onUpdateElementBpmn(patch: { name?: string; text?: string; documentation?: string }) {
  if (!modeler || !editing.value || !selectedId.value) return
  updateElementBpmn(modeler, selectedId.value, patch)
  refreshElements()
}

function onUpdateElementDoc(patch: Partial<DocElement>) {
  if (!selectedId.value) return
  emit('updateElement', { elementId: selectedId.value, patch })
}

function onSearchPick(id: string) {
  searchQuery.value = ''
  selectElement(id, true)
}

/** Campo do painel do elemento que cada achado pede para corrigir. */
const ELEMENT_FIELD_ID: Record<string, string> = { description: 'dx-el-desc', responsible: 'dx-el-resp', criterion: 'dx-el-crit', name: 'dx-el-name' }

function jumpToFinding(finding: Finding) {
  if (finding.elementId && finding.code !== 'doc_orphan') {
    selectElement(finding.elementId, true)
    // o foco vai ao campo a corrigir (ou ao título do painel quando não há campo): teclado e leitor de tela chegam junto
    const fieldId = finding.field ? ELEMENT_FIELD_ID[finding.field] : undefined
    void nextTick().then(() => window.setTimeout(() => {
      ;(fieldId ? document.getElementById(fieldId) : null)?.scrollIntoView?.({ block: 'center' })
      ;((fieldId ? document.getElementById(fieldId) : null) ?? document.getElementById('dx-el-title'))?.focus()
    }, 60))
    return
  }
  selectElement(null)
  panelKind.value = 'flow'
  panelOpen.value = true
  if (finding.field) requestFocus(finding.field)
}

/**
 * A faixa de resumo leva ao painel Fluxo, já no campo pedido. Os campos só são editáveis no modo Editar, então
 * Visualizar passa para Editar. Abrir e focar não escreve nada no rascunho.
 */
function openFlowPanelAt(field?: DocFocusField) {
  if (props.canEdit && mode.value === 'view') mode.value = 'edit'
  selectElement(null)
  panelKind.value = 'flow'
  panelOpen.value = true
  if (field) requestFocus(field)
}

async function openSheet() {
  let svg: string | null = null
  if (modeler && !isEmptyDiagram.value) {
    try { svg = (await modeler.saveSVG()).svg } catch { svg = null }
  }
  emit('openSheet', svg)
}

// ---------- Ampliar e Tela cheia (Front-end 5) ----------
const expandApi = useDiagramExpand({
  root: () => sectionEl.value ?? null,
  // rAF: roda depois de a classe dg-fullwin chegar ao DOM, com o tamanho novo (o zoom fica como está)
  resized: () => requestAnimationFrame(() => safe(() => modeler?.get('canvas').resized())),
  // diálogo, menu, lista da busca, seletor de pessoas ou edição direta de texto: o Esc é deles, não do cartão
  escBusy: () => escHasOwner(sectionEl.value ?? null),
})
const { expanded, announcement, expandBtn, fsBtn } = expandApi

let mq: MediaQueryList | null = null
const onNarrow = (e: MediaQueryListEvent) => {
  narrow.value = e.matches
  if (narrow.value) {
    panelOpen.value = true
    void expandApi.collapse() // a janela ficou estreita: reduz sozinho
  }
}

onMounted(() => {
  mq = typeof window.matchMedia === 'function' ? window.matchMedia('(max-width: 759px)') : null
  narrow.value = mq?.matches ?? false
  mq?.addEventListener('change', onNarrow)
  void mountModeler()
})

onBeforeUnmount(() => {
  expandApi.dispose()
  window.clearTimeout(xmlEmitTimer)
  mq?.removeEventListener('change', onNarrow)
  modeler?.destroy()
})

watch(editing, () => { void mountModeler() })
watch(() => props.canEdit, (can) => { mode.value = can ? (props.initialMode ?? 'edit') : 'view' })
watch(() => props.initialMode, (m) => { if (m && props.canEdit) mode.value = m })
watch(() => props.initialPanel, (k) => {
  if (!k) return
  selectElement(null)
  panelKind.value = resolvePanel(k)
  panelOpen.value = true
})
watch(() => props.xml, async (next) => {
  if (!next || next === lastImportedXml) return
  lastImportedXml = next
  if (modeler) {
    try {
      await modeler.importXML(next)
      refreshElements()
      fitCanvas()
    } catch {
      await mountModeler()
    }
  }
})
watch(() => props.validation, (val) => {
  if (!val && panelKind.value === 'validation') panelKind.value = 'flow'
  applyValidationOverlays()
}, { deep: true })
watch(panelOpen, () => { requestAnimationFrame(() => safe(() => modeler?.get('canvas').resized())) })
// a aba deixou de ser "Diagrama BPMN" ou outro documento foi aberto: reduz e limpa
watch(() => props.active, (a) => { if (!a) void expandApi.collapse() })
watch(() => props.item.key, () => expandApi.collapse())

defineExpose({
  undo: () => safe(() => modeler?.get('commandStack').undo()),
  redo: () => safe(() => modeler?.get('commandStack').redo()),
  getXml: async (): Promise<string | null> => (modeler ? (await modeler.saveXML({ format: true })).xml : null),
  getSvg: async (): Promise<string | null> => (modeler && !isEmptyDiagram.value ? (await modeler.saveSVG()).svg : null),
  getElements: () => diagramElements.value,
  exportBpmn: async (filename: string) => { if (modeler) await exportDocBpmn(modeler, filename) },
  exportSvg: async (filename: string) => { if (modeler) await exportDocSvg(modeler, filename) },
  exportPng: async (filename: string) => { if (modeler) await exportDocPng(modeler, filename) },
  openPanel: (kind: PanelKind) => { selectElement(null); panelKind.value = resolvePanel(kind); panelOpen.value = true },
  jumpToFinding,
  /** o diagrama está mesmo editável (permissão, trava, modo Editar e tela larga): a barra de rascunho só faz sentido assim */
  editing,
})
</script>

<template>
  <div class="dx-diag-root">
    <DocSummaryStrip
      :item="item"
      :profile="profile"
      :validation="validation"
      :activity-counts="activityCounts"
      :can-edit="canEdit && !narrow"
      @open-flow-panel="openFlowPanelAt"
      @open-validation="() => { if (validation) { selectElement(null); panelKind = 'validation'; panelOpen = true } }"
      @open-sheet="openSheet"
    />

    <!-- `dg-doc`: as cores por tipo de tarefa e das ligações do protótipo (Front-end 6) valem só sob esta classe -->
    <section ref="sectionEl" class="tm-panel dg-root dg-doc" :class="{ 'dg-fullwin': expanded }">
      <!-- anúncio para leitores de tela: "Editor ampliado / reduzido" (Front-end 5) -->
      <span class="tm-sr-only" role="status">{{ announcement }}</span>
      <div class="tm-panel-head">
        <div>
          <div class="tm-panel-title">
            <!-- o nome do documento sobe para o cabeçalho do cartão só no modo ampliado (.dg-fs-name) -->
            <span class="dg-fs-name">{{ item.name }}<span class="dx-fs-sep" aria-hidden="true"> · </span></span>
            <template v-if="isCurrentView">
              Diagrama BPMN 2.0 · Rev. {{ item.current?.number ?? '' }} (vigente)
              <span class="tm-pill green">Vigente</span>
            </template>
            <template v-else-if="isPortraitView">
              Diagrama BPMN 2.0 · {{ versionLabel }}
              <span class="tm-pill neutral">Retrato</span>
            </template>
            <template v-else>
              Diagrama BPMN 2.0 · {{ item.current ? `rascunho sobre Rev. ${item.current.number}` : 'rascunho' }}
              <span class="tm-pill amber">Rascunho</span>
            </template>
          </div>
          <div class="tm-panel-caption">{{ diagramCaption }}</div>
        </div>
        <div class="tm-actions">
          <!-- Desfazer/Refazer, salvamento e trava, emprestados do cabeçalho da página; só no ampliado -->
          <template v-if="expanded"><slot name="expanded-bar" /></template>
          <div v-if="showModeSwitch" class="dg-modes edit-only" role="group" aria-label="Modo do diagrama">
            <button type="button" :aria-pressed="!editing" @click="mode = 'view'">
              <i class="pi pi-eye" aria-hidden="true" /> Visualizar
            </button>
            <button type="button" :aria-pressed="editing" @click="mode = 'edit'">
              <i class="pi pi-pencil" aria-hidden="true" /> Editar
            </button>
          </div>
        </div>
      </div>

      <div v-if="editing" class="dg-editbar edit-only" role="status">
        <i class="pi pi-pencil" aria-hidden="true" />
        <span><strong>Editando o rascunho.</strong> As alterações salvam sozinhas e entram no Histórico. Nada vira revisão até você fechar uma.</span>
      </div>

      <div class="dg-toolbar">
        <div class="dg-search">
          <i class="pi pi-search" aria-hidden="true" />
          <input
            v-model="searchQuery"
            type="search"
            class="dx-search-in"
            placeholder="Buscar elemento no diagrama"
            aria-label="Buscar elemento no diagrama"
          />
          <ul v-if="searchMatches.length" class="dx-search-drop" role="listbox">
            <li v-for="m in searchMatches" :key="m.id">
              <button type="button" @click="onSearchPick(m.id)">
                <b>{{ m.name || m.text || 'Sem nome' }}</b>
                <small>{{ m.typeLabel }}</small>
              </button>
            </li>
          </ul>
        </div>

        <span class="dg-sep" aria-hidden="true" />

        <div class="dg-zoom" role="group" aria-label="Zoom do diagrama">
          <button type="button" aria-label="Diminuir zoom" title="Diminuir zoom" @click="zoomBy(-0.15)">
            <i class="pi pi-minus" aria-hidden="true" />
          </button>
          <span>{{ zoomPercent }}%</span>
          <button type="button" aria-label="Aumentar zoom" title="Aumentar zoom" @click="zoomBy(0.15)">
            <i class="pi pi-plus" aria-hidden="true" />
          </button>
          <button type="button" aria-label="Ajustar à tela" title="Ajustar à tela" @click="fitCanvas">
            <i class="pi pi-arrows-alt" aria-hidden="true" />
          </button>
        </div>

        <!-- Ampliar/Reduzir: o MESMO botão nos três estados (o foco do teclado continua nele) -->
        <button
          v-if="!narrow"
          type="button"
          class="dg-toggle"
          :aria-label="expandBtn.label"
          :title="expandBtn.label"
          @click="expandApi.toggleExpand"
        >
          <i class="pi" :class="expandBtn.icon" aria-hidden="true" /><span class="lbl">{{ expandBtn.label }}</span>
        </button>

        <!-- Tela cheia da página inteira, só no Ampliado e só se o navegador permite -->
        <button
          v-if="!narrow && fsBtn"
          type="button"
          class="dg-toggle"
          :aria-label="fsBtn.label"
          :title="fsBtn.label"
          @click="expandApi.toggleFullscreen"
        >
          <i class="pi" :class="fsBtn.icon" aria-hidden="true" /><span class="lbl">{{ fsBtn.label }}</span>
        </button>

        <button type="button" class="dg-toggle dg-minimap-btn" :aria-pressed="minimapOpen" @click="toggleMinimap">
          <i class="pi pi-map" aria-hidden="true" /><span class="lbl">Minimapa</span>
        </button>

        <button type="button" class="dg-toggle" :aria-pressed="badgesOn" @click="toggleBadges">
          <i class="pi pi-flag" aria-hidden="true" /><span class="lbl">Indicadores</span>
        </button>

        <button
          v-if="!narrow"
          type="button"
          class="dg-toggle toggle-dock"
          :aria-pressed="panelOpen"
          aria-label="Painel do documento"
          @click="panelOpen = !panelOpen"
        >
          <i class="pi pi-file-edit" aria-hidden="true" /><span class="lbl">Painel do documento</span>
        </button>

        <button
          type="button"
          class="dg-toggle"
          :aria-pressed="(panelOpen || narrow) && panelKind === 'elements' && !selectedInfo"
          @click="() => { selectElement(null); panelKind = 'elements'; panelOpen = true }"
        >
          <i class="pi pi-list" aria-hidden="true" /><span class="lbl">Lista de elementos</span>
        </button>
      </div>

      <div class="dg-frame" :class="{ 'dock-open': panelOpen || narrow }">
        <div class="dg-stage-wrap" :class="{ 'has-pal': editing }">
          <div ref="canvasEl" class="dg-canvas bpmn-canvas" tabindex="0" aria-label="Diagrama BPMN do processo" />

          <DocPalette
            v-if="editing"
            :active-tool="activeTool"
            @trigger="onPaletteTrigger"
          />

          <div v-if="!loading && isEmptyDiagram" class="dx-empty-canvas" role="status">
            <i class="pi pi-sitemap" aria-hidden="true" />
            <strong>Diagrama em branco</strong>
            <p v-if="editing">Escolha um elemento na paleta à esquerda para começar o desenho.</p>
            <p v-else>Este documento ainda não possui elementos desenhados no diagrama.</p>
          </div>
        </div>

        <aside v-if="panelOpen || narrow" class="dg-inspector dx-side" aria-label="Painel de documentação">
          <div
            v-if="!selectedInfo"
            class="dx-ptabs"
            :class="{ two: !validation }"
            role="tablist"
            aria-label="Painel do documento"
          >
            <button type="button" role="tab" :aria-selected="panelKind === 'flow'" @click="panelKind = 'flow'">
              <i class="pi pi-file-edit" aria-hidden="true" /> Fluxo
            </button>
            <button type="button" role="tab" :aria-selected="panelKind === 'elements'" @click="panelKind = 'elements'">
              <i class="pi pi-list" aria-hidden="true" /> Elementos
            </button>
            <button
              v-if="validation"
              type="button"
              role="tab"
              :aria-selected="panelKind === 'validation'"
              @click="panelKind = 'validation'"
            >
              <i class="pi pi-check-square" aria-hidden="true" /> Validação
              <span v-if="validation.blockers.length" class="tm-tab-count red">{{ validation.blockers.length }}</span>
              <span v-else-if="validation.warnings.length" class="tm-tab-count">{{ validation.warnings.length }}</span>
            </button>
          </div>

          <DocElementPanel
            v-if="selectedInfo"
            embedded
            :info="selectedInfo"
            :doc="elements[selectedInfo.id] ?? {}"
            :inherited-lane-name="selectedInheritedLane"
            :validation="validation"
            :editable="editing"
            :prev-element="navNeighbors.prev"
            :next-element="navNeighbors.next"
            :flow-key="item.key"
            @back="selectElement(null)"
            @select="(id) => selectElement(id, true)"
            @update-bpmn="onUpdateElementBpmn"
            @update-element="onUpdateElementDoc"
          />

          <DocElementsListPanel
            v-else-if="panelKind === 'elements'"
            embedded
            :elements="diagramElements"
            :docs="elements"
            :validation="validation"
            :selected-id="selectedId"
            @back="panelKind = 'flow'"
            @select="(id) => selectElement(id, true)"
          />

          <!-- sem validação (leitor, vigente, retrato) não há o que validar: o painel não existe, nem por link direto -->
          <DocValidationPanel
            v-else-if="panelKind === 'validation' && validation"
            embedded
            :validation="validation"
            :orphans="orphans"
            :editable="editing"
            @back="panelKind = 'flow'"
            @jump="jumpToFinding"
            @discard-orphan="(id) => emit('discardOrphan', id)"
          />

          <DocFlowPanel
            v-else
            embedded
            :item="item"
            :profile="profile"
            :validation="validation"
            :editable="editing"
            :is-current-view="isCurrentView"
            :element-count="diagramElements.length"
            :activity-counts="activityCounts"
            :focus-field="focusField"
            @patch-meta="(b) => emit('patchMeta', b)"
            @patch-profile="(p) => emit('patchProfile', p)"
            @change-owner="(id) => emit('changeOwner', id)"
            @open-elements="panelKind = 'elements'"
            @open-validation="panelKind = 'validation'"
            @open-sheet="openSheet"
            @focus-done="focusField = null"
          />
        </aside>
      </div>

      <div class="tm-note dg-narrow-note" style="margin:0 14px 14px">
        <i class="pi pi-info-circle" aria-hidden="true" />
        <span>Em telas estreitas o diagrama é só para consulta. A edição do desenho aparece a partir de 760 px. Use a <b>Lista de elementos</b> para navegar e ler a documentação.</span>
      </div>
    </section>
  </div>
</template>

<style scoped>
.dg-root { overflow: hidden; }
.tm-panel-title { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }

/* ---------- Ampliado (.dg-fullwin, Front-end 5): só aqui, nada muda no modo normal ---------- */
/* A legenda e a faixa "Editando o rascunho…" saem do cartão para dar altura ao desenho. */
.dg-root.dg-fullwin .tm-panel-caption { display: none; }
.dg-root.dg-fullwin .dg-editbar { display: none; }
/* O cabeçalho não quebra em linhas de blocos: o título (à esquerda) e as ações (à direita, que quebram por dentro em
   duas linhas) dividem a mesma linha e encolhem juntos. Com `flex-wrap: wrap` as ações iam inteiras para uma
   terceira linha: 119 px a 820 px de largura, em vez dos ~101 do ticket, e o desenho perdia 18 px de altura. */

/* Nome do documento: 15 px, peso 750. Em janelas estreitas vai numa linha acima do título, sem " · " sobrando. */
.dg-fs-name { font-size: 15px; font-weight: 750; color: #22313f; }
@media (max-width: 899px) {
  .dg-root.dg-fullwin .dg-fs-name { display: block; width: 100%; }
  .dg-root.dg-fullwin .dx-fs-sep { display: none; }
}

.dg-search .dx-search-in {
  width: 100%; box-sizing: border-box; height: 30px; padding: 0 10px 0 30px;
  border: 1px solid #c4d1dc; border-radius: 7px; font: inherit; font-size: 12px; color: #283b4d; background: #fff;
}
.dg-search .dx-search-in:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
.dx-search-drop { position: absolute; left: 0; right: 0; top: 34px; z-index: 80; list-style: none; margin: 0; padding: 4px; background: #fff; border: 1px solid #c4d1dc; border-radius: 8px; box-shadow: 0 8px 22px rgba(25, 46, 68, .15); }
.dx-search-drop button { width: 100%; display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 6px 8px; border: 0; border-radius: 6px; background: transparent; font: inherit; font-size: 12px; text-align: left; cursor: pointer; }
.dx-search-drop button:hover { background: #eef3f6; }
.dx-search-drop small { color: #6b7a8a; font-size: 10.5px; }

.dg-stage-wrap.has-pal .dg-canvas { padding-left: 84px; box-sizing: border-box; }

.dx-empty-canvas { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); text-align: center; max-width: 300px; padding: 18px 20px; border: 1px dashed #c4d1dc; border-radius: 10px; background: rgba(255, 255, 255, .92); color: #44566a; font-size: 12.5px; pointer-events: none; }
.dx-empty-canvas i { display: block; font-size: 24px; color: #7d8d9c; margin-bottom: 6px; }
.dx-empty-canvas strong { display: block; color: #22313f; margin-bottom: 4px; }
.dx-empty-canvas p { margin: 0; line-height: 1.45; }

.dg-inspector.dx-side { flex: 0 0 384px; width: 384px; }
@media (min-width: 760px) and (max-width: 1099px) {
  .dg-inspector.dx-side { flex: 0 0 308px; width: 308px; }
}
@media (max-width: 759px) {
  .dg-canvas { height: 280px; min-height: 250px; }
  .dg-inspector.dx-side { flex: 0 0 auto; width: auto; contain: none; max-height: none; }
  .dg-inspector.dx-side :deep(.ins-body) { overflow: visible; max-height: none; }
}

.dx-ptabs {
  display: grid; grid-template-columns: repeat(3, 1fr);
  border-bottom: 1px solid var(--line); background: #fafcfd; flex: none;
}
.dx-ptabs.two { grid-template-columns: repeat(2, 1fr); }
.dx-ptabs button {
  height: 38px; border: 0; border-bottom: 2px solid transparent; background: none;
  color: #657687; font: inherit; font-size: 11.5px; font-weight: 700; cursor: pointer;
  display: inline-flex; align-items: center; justify-content: center; gap: 5px;
}
.dx-ptabs button[aria-selected="true"] { color: var(--brand-text); border-bottom-color: var(--brand); background: #fff; }
.tm-tab-count.red { background: var(--red-soft); color: var(--red); }

:deep(.dg-warn-badge) { width: 20px; height: 20px; border-radius: 50%; background: #a86513; border: 1.5px solid #fff; color: #fff; font: 800 11px/17px Inter, sans-serif; text-align: center; cursor: default; box-sizing: border-box; display: inline-block; }
:deep(.tm-selected .djs-visual > :nth-child(1)) { stroke: var(--brand) !important; stroke-width: 3px !important; }
</style>
