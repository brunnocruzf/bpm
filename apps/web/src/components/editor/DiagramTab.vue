<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useConfirm } from 'primevue/useconfirm'
import 'bpmn-js/dist/assets/diagram-js.css'
import 'bpmn-js/dist/assets/bpmn-js.css'
import 'bpmn-js/dist/assets/bpmn-font/css/bpmn-embedded.css'
import '../diagram/diagram.scss'
import '../diagram/diagram-view.scss'
import { api } from '@/api/http'
import { editorGesture } from '@/tour/bus'
import { hasTourInsertion } from '@/tour/editor'
import type { ValidationProblem, Version } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { useSession } from '@/stores/session'
import StatusPill from '@/components/StatusPill.vue'
import DiagramLegend from '../diagram/DiagramLegend.vue'
import DiagramPalette from '../diagram/DiagramPalette.vue'
import DiagramStage from '../diagram/DiagramStage.vue'
import DiagramToolbar from '../diagram/DiagramToolbar.vue'
import StageInspector from '../diagram/StageInspector.vue'
import LaneGroupPicker from '../diagram/LaneGroupPicker.vue'
import { LANE_PICK_EVENT, diagramEditModule, laneGroupKey } from '../diagram/editing'
import { buildStageDetails, isStructure } from '../diagram/interactions'
import type { DiagramLayoutResult } from '../diagram/layout'
import { layoutAndImport } from '../diagram/model'
import { addDiagramBadges, diagramTextRenderer, diagramThemeModule } from '../diagram/theme'
import { escHasOwner, useDiagramExpand } from '../diagram/useDiagramExpand'
import { minimapModule, useDiagramView } from '../diagram/useDiagramView'

const props = withDefaults(defineProps<{
  flowKey: string
  version: Version
  editable: boolean
  problems: ValidationProblem[]
  selectedKey: string | null
  /** Pedido para centralizar e selecionar uma etapa (clique num problema da validação com esta aba aberta). */
  focusRequest?: { key: string; n: number } | null
  /** F05 (board 04a): estado da ação "Perguntar ao agente sobre isto" na etapa selecionada; null não mostra o botão */
  agentAsk?: { visible: boolean; disabled: boolean; tip: string } | null
  /** F05 (board 06): "Apontar uma etapa" — o clique escolhe a etapa como foco do próximo pedido */
  picking?: boolean
  /** A aba está à vista. Ao deixar de estar (trocar de aba, pré-visualização do agente), o cartão ampliado reduz sozinho. */
  active?: boolean
}>(), { active: true })
const emit = defineEmits<{ select: [stageKey: string]; openForm: [stageKey: string]; imported: [version: Version]; stack: [state: { canUndo: boolean; canRedo: boolean }]; askAgent: [stageKey: string]; pickStage: [stageKey: string] }>()
const notify = useNotify()
const session = useSession()
const confirm = useConfirm()

const fileInput = ref<HTMLInputElement>()
const loading = ref(false)
const organizing = ref(false)
const layoutWarning = ref(false)
const modified = ref(false)
const mode = ref<'view' | 'edit'>('view')
const detailsKey = ref<string | null>(null)
const layout = shallowRef<DiagramLayoutResult | null>(null)
let modeler: any = null

const editing = computed(() => mode.value === 'edit')
const view = useDiagramView({ layout, editing: () => editing.value })
const { legendOn, narrow } = view
// "Editar" só é oferecido a partir de 760 px; se a janela estreitar durante a edição, o modo continua
const showModes = computed(() => props.editable && (!narrow.value || editing.value))

// ---------- Ampliar e Tela cheia ----------
// O mesmo do editor de documentação (useDiagramExpand): o cartão ocupa a janela e, já ampliado, "Tela cheia" pede a tela
// cheia da PÁGINA (a do cartão esconderia os diálogos do app, que ficam no body). O que fica fora do cartão fica inert.
const expandApi = useDiagramExpand({
  root: () => view.rootEl.value ?? null,
  resized: () => view.relayout(), // recalcula o desenho sem mudar o zoom
  // confirmação ou diálogo (inclusive o seletor de raia), sugestões da busca de etapa ou edição direta de texto: o Esc é deles
  escBusy: () => escHasOwner(view.rootEl.value ?? null),
})
const { expanded, announcement } = expandApi
watch(() => props.active, (active) => { if (!active) void expandApi.collapse() })
watch(narrow, (isNarrow) => { if (isNarrow) void expandApi.collapse() }) // a janela ficou estreita: reduz sozinho

const base = () => `/definitions/${props.flowKey}/versions/${props.version.version}`
const stageByElement = (elementId: string) => props.version.stages.find((s) => s.elementId === elementId)
const stageByKey = (key: string | null) => props.version.stages.find((s) => s.key === key) ?? null

const details = computed(() => {
  const stage = stageByKey(detailsKey.value)
  if (!stage) return null
  return buildStageDetails(stage, {
    stages: props.version.stages,
    userFields: props.version.userFields ?? [],
    layout: layout.value,
    groupName: session.groupName,
    serviceOperations: session.meta?.serviceOperations,
    endResults: session.meta?.endResults,
    fieldLabel: (key) => props.version.fields.find((f) => f.key === key)?.label ?? key,
  })
})

/** `restoredXml`: desenho recuperado da cópia local (entra no modo Editar como alteração não aplicada) */
/** a aba fica montada e escondida (v-show): carregar com largura 0 quebra o zoom do bpmn-js (escala não finita) */
let loadWhenVisible = false
const hidden = () => !view.canvasEl.value || view.canvasEl.value.getClientRects().length === 0

async function load(restoredXml?: string) {
  if (!view.canvasEl.value) return
  // escondida: carrega quando a aba voltar a aparecer (o desenho recuperado nunca chega aqui escondido)
  if (!restoredXml && hidden()) {
    loadWhenVisible = true
    return
  }
  loadWhenVisible = false
  loading.value = true
  detailsKey.value = null
  try {
    const xml = restoredXml ?? await api<string>(`${base()}/bpmn`, { raw: true })
    const Ctor = editing.value ? (await import('bpmn-js/lib/Modeler')).default : (await import('bpmn-js/lib/NavigatedViewer')).default
    modeler?.destroy()
    view.detach()
    modeler = new Ctor({
      container: view.canvasEl.value,
      additionalModules: [diagramThemeModule, minimapModule, ...(editing.value ? [diagramEditModule] : [])],
      textRenderer: diagramTextRenderer,
      minimap: { open: false },
    })
    let result: DiagramLayoutResult | null = null
    organizing.value = true
    try {
      // o desenho recuperado guarda as posições de quem editou: entra como está, sem reorganizar
      if (restoredXml) throw new Error('restored')
      result = await layoutAndImport(modeler, xml, `${props.flowKey}|${props.version.version}|${props.version.lockVersion}`)
      addDiagramBadges(modeler, result)
      layoutWarning.value = false
    } catch {
      if (!restoredXml) {
        console.warn('[BPMN layout] fallback', props.flowKey, props.version.version)
        layoutWarning.value = true
      }
      await modeler.importXML(xml)
    } finally {
      organizing.value = false
    }
    layout.value = result
    view.attach(modeler)
    applyMarkers()
    const selected = stageByKey(props.selectedKey)
    if (selected) view.select(selected.elementId, { highlight: false })
    wireEvents()
    modified.value = !!restoredXml
    emit('stack', { canUndo: !!restoredXml, canRedo: false })
  } catch (e) {
    notify.error(e, 'Falha ao carregar o diagrama')
  } finally {
    loading.value = false
  }
}

function wireEvents() {
  const bus = modeler.get('eventBus')
  // clique: seleciona e abre os detalhes, sem sair da aba; clicando fora fecha.
  // F05 (board 06): com "Apontar uma etapa" ativo, o clique escolhe a etapa como foco e não abre os detalhes
  bus.on('element.click', (e: any) => {
    const stage = stageByElement(e.element.id)
    if (stage && props.picking && !editing.value) { view.select(e.element.id); closeDetails(); emit('pickStage', stage.key); return }
    if (stage) { view.select(e.element.id); openDetails(stage.key) } else if (isStructure(e.element)) { view.select(null); closeDetails() }
  })
  // duplo clique abre a etapa; no modo Editar fica o duplo clique do editor (nome do elemento)
  bus.on('element.dblclick', (e: any) => {
    const stage = stageByElement(e.element.id)
    if (stage && !editing.value) emit('select', stage.key)
  })
  if (editing.value) {
    const stack = modeler.get('commandStack')
    bus.on('commandStack.changed', () => {
      modified.value = stack.canUndo()
      emit('stack', { canUndo: stack.canUndo(), canRedo: stack.canRedo() })
    })
    bus.on(LANE_PICK_EVENT, ({ element }: { element: any }) => openLanePicker(element))
    // o painel fica preso à raia: mexer no zoom, na posição ou no desenho fecha
    bus.on(['canvas.viewbox.changed', 'commandStack.changed', 'shape.remove'], () => closeLanePicker())
  }
}

// ---------- nome da raia: um grupo cadastrado ----------
const lanePick = ref<{ id: string; left: number; top: number; current: string | null; used: string[] } | null>(null)
const groups = computed(() => session.meta?.groups ?? [])
const PICKER_WIDTH = 268
const PICKER_HEIGHT = 340

function openLanePicker(element: any) {
  const wrap = view.wrapEl.value
  const canvasEl = view.canvasEl.value
  if (!modeler || !wrap || !canvasEl) return
  const box = modeler.get('canvas').getAbsoluteBBox(element)
  const offset = canvasEl.getBoundingClientRect()
  const area = wrap.getBoundingClientRect()
  const used = modeler.get('elementRegistry').filter((e: any) => e.type === 'bpmn:Lane' && e.id !== element.id)
    .map((e: any) => laneGroupKey(e.businessObject, groups.value)).filter((key: string | null): key is string => !!key)
  lanePick.value = {
    id: element.id,
    left: Math.max(8, Math.min(box.x + offset.left - area.left + 36, wrap.clientWidth - PICKER_WIDTH)),
    top: Math.max(8, Math.min(box.y + offset.top - area.top + 8, wrap.clientHeight - PICKER_HEIGHT)),
    current: laneGroupKey(element.businessObject, groups.value),
    used,
  }
}
function closeLanePicker(focus = false) {
  if (!lanePick.value) return
  lanePick.value = null
  if (focus) view.canvasEl.value?.focus({ preventScroll: true })
}
function pickLaneGroup(key: string) {
  const lane = modeler?.get('elementRegistry').get(lanePick.value?.id)
  const group = groups.value.find((g) => g.key === key)
  if (lane && group && lane.businessObject?.name !== group.name) modeler.get('modeling').updateLabel(lane, group.name)
  closeLanePicker(true)
}

function applyMarkers() {
  if (!modeler) return
  const canvas = modeler.get('canvas')
  const registry = modeler.get('elementRegistry')
  const errors = new Map<string, string[]>()
  for (const s of props.version.stages) {
    if (!registry.get(s.elementId)) continue
    canvas.removeMarker(s.elementId, 'tm-error')
    const messages = props.problems.filter((p) => p.stageKey === s.key && p.severity === 'error').map((p) => p.message)
    if (messages.length) { canvas.addMarker(s.elementId, 'tm-error'); errors.set(s.elementId, messages) }
  }
  view.setErrorBadges([...errors].map(([elementId, messages]) => ({ elementId, messages })))
}

// ---------- detalhes da etapa ----------
function openDetails(stageKey: string) {
  const wasOpen = !!detailsKey.value
  detailsKey.value = stageKey
  const stage = stageByKey(stageKey)
  if (!wasOpen) view.relayout(() => view.reveal(stage?.elementId ?? null))
  else view.reveal(stage?.elementId ?? null)
}
function closeDetails() {
  if (!detailsKey.value) return
  detailsKey.value = null
  // fechar o painel também desmarca a etapa e tira o destaque; o destaque do mouse continua
  view.select(null)
  view.canvasEl.value?.focus({ preventScroll: true })
  view.relayout()
}
function onFound(elementId: string) {
  const stage = stageByElement(elementId)
  if (!stage) return
  openDetails(stage.key)
  // a lista de sugestões devolve o foco ao campo ao fechar: o foco vai para o título só depois disso
  window.setTimeout(() => document.getElementById('dg-ins-title')?.focus({ preventScroll: true }), 60)
}
function onEsc(e: KeyboardEvent) {
  if (detailsKey.value) {
    // o Esc foi do painel de detalhes: marcado como tratado, o cartão ampliado não reduz junto
    e.preventDefault()
    closeDetails()
  }
}

watch(() => props.focusRequest, (request) => {
  const stage = request ? stageByKey(request.key) : null
  if (!stage || !modeler) return
  if (view.goTo(stage.elementId)) openDetails(stage.key)
})

// ---------- exportar, importar, aplicar ----------
async function exportXml() {
  const xml = (await modeler.saveXML({ format: true })).xml
  const blob = new Blob([xml], { type: 'application/xml' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = `${props.flowKey}-v${props.version.version}.bpmn`
  a.click()
  URL.revokeObjectURL(a.href)
}

async function importXml(xml: string) {
  try {
    const before = props.version
    const res = await api<{ summary: { created: string[]; removed: string[]; updated: number }; version: Version }>(`${base()}/bpmn/import`, { method: 'POST', body: { xml } })
    // aplicado: nada mais pendente, então a versão nova recarrega o desenho (o watch da lockVersion pula quem tem pendência)
    modified.value = false
    emit('imported', res.version)
    if (hasTourInsertion(before, res.version)) {
      editorGesture(props.flowKey, 'diagram-applied')
    }
    const s = res.summary
    notify.success(`Diagrama aplicado: ${s.updated} etapa(s) atualizada(s), ${s.created.length} criada(s), ${s.removed.length} removida(s). Formulários foram preservados pelo ID BPMN.`)
  } catch (e) {
    notify.error(e, 'BPMN não aceito')
  }
}

async function applyEdits() {
  const { xml } = await modeler.saveXML({ format: true })
  await importXml(xml)
}

async function onFile(ev: Event) {
  const file = (ev.target as HTMLInputElement).files?.[0]
  if (!file) return
  await importXml(await file.text())
  ;(ev.target as HTMLInputElement).value = ''
}

// ---------- modo Editar ----------
// A confirmação é um diálogo na página: fora da tela cheia ela ficaria escondida.
async function confirmDiscard(): Promise<boolean> {
  if (document.fullscreenElement) await document.exitFullscreen()
  return new Promise((resolve) => {
    confirm.require({
      header: 'Descartar alterações',
      message: 'As mudanças feitas no desenho serão perdidas.',
      icon: 'pi pi-exclamation-triangle',
      acceptLabel: 'Descartar', rejectLabel: 'Continuar editando', acceptClass: 'p-button-danger',
      accept: () => resolve(true),
      reject: () => resolve(false),
      onHide: () => resolve(false),
    })
  })
}

async function setMode(next: 'view' | 'edit') {
  if (next === mode.value) return
  if (editing.value && modified.value && !(await confirmDiscard())) return
  mode.value = next
  await load()
}

async function discard() {
  if (modified.value && !(await confirmDiscard())) return
  await load()
}

onMounted(load)
watch(() => [props.version.lockVersion, props.version.version], (now, before) => {
  // outra mudança salva no rascunho (formulário, etapa) não pode apagar o desenho em edição ainda não aplicado
  if (editing.value && modified.value && now[1] === before?.[1]) return
  void load()
})
watch(() => props.editable, (can) => { if (!can) mode.value = 'view'; void load() })
watch(() => [props.problems, props.version.stages], applyMarkers, { deep: true })
watch(() => props.selectedKey, (key) => { const s = stageByKey(key); if (s && modeler && !detailsKey.value) view.select(s.elementId, { highlight: false }) })
onBeforeUnmount(() => { expandApi.dispose(); modeler?.destroy() })

// Desfazer/Refazer do que ainda não foi aplicado ao rascunho (a pilha de comandos do bpmn.io); o par fica na faixa de abas do editor
defineExpose({
  undo: () => modeler?.get('commandStack').undo(),
  redo: () => modeler?.get('commandStack').redo(),
  /** a aba voltou a aparecer: faz a carga adiada ou só recalcula o tamanho */
  resized: () => (loadWhenVisible ? void load() : modeler?.get('canvas').resized()),
  /** XML do desenho em edição (para a cópia local); nulo fora do modo Editar */
  getXml: async (): Promise<string | null> => (modeler && editing.value ? (await modeler.saveXML({ format: true })).xml : null),
  /** recoloca um desenho recuperado no modo Editar, sem ir ao servidor */
  restore: async (xml: string) => {
    // espera a carga inicial terminar, senão ela sobrescreveria o desenho recuperado
    while (loading.value) await new Promise((r) => setTimeout(r, 50))
    mode.value = 'edit'
    await nextTick()
    await load(xml)
  },
})
</script>

<template>
  <section :ref="(el) => (view.rootEl.value = el as HTMLElement)" class="tm-panel dg-root" :class="{ 'dg-fullwin': expanded }" data-tour="diagrama-area" @keydown.esc="onEsc">
    <!-- anúncio para leitores de tela: "Editor ampliado / reduzido" -->
    <span class="tm-sr-only" role="status">{{ announcement }}</span>
    <div class="tm-panel-head">
      <div>
        <!-- o nome do fluxo sobe para o cabeçalho do cartão só ampliado (.dg-fs-name) -->
        <div class="tm-panel-title"><span class="dg-fs-name">{{ version.catalog.name }}<span class="dx-fs-sep" aria-hidden="true"> · </span></span>Diagrama BPMN 2.0 · v{{ version.version }} <StatusPill kind="version" :status="version.status" /></div>
        <div class="tm-panel-caption">
          <template v-if="editing">Arraste etapas, ligue caminhos e aplique ao rascunho. Só entram os elementos que o BPM executa.</template>
          <template v-else-if="picking">Selecione uma etapa para perguntar sobre ela.</template>
          <template v-else>Desenhado automaticamente a partir das etapas, com uma raia por grupo. Passe o mouse numa etapa para destacar os caminhos; clique para ver os detalhes.</template>
        </div>
      </div>
      <div class="tm-actions">
        <!-- Desfazer/Refazer, salvamento e trava, emprestados do cabeçalho da página; só ampliado -->
        <template v-if="expanded"><slot name="expanded-bar" /></template>
        <div v-if="showModes" class="dg-modes" role="group" aria-label="Modo do diagrama">
          <button type="button" :aria-pressed="!editing" @click="setMode('view')"><i class="pi pi-eye" aria-hidden="true" /> Visualizar</button>
          <button type="button" :aria-pressed="editing" @click="setMode('edit')"><i class="pi pi-pencil" aria-hidden="true" /> Editar</button>
        </div>
        <button class="tm-btn small dg-export" type="button" aria-label="Exportar XML" title="Exportar XML" @click="exportXml"><i class="pi pi-download" aria-hidden="true" /><span class="lbl">Exportar XML</span></button>
      </div>
    </div>
    <div v-if="editing" class="dg-editbar" role="status">
      <i class="pi pi-pencil" aria-hidden="true" />
      <span><strong>Editando o desenho do rascunho v{{ version.version }}.</strong> Nada muda no fluxo até você aplicar. Ao aplicar, o BPM confere os elementos e reorganiza o diagrama.</span>
      <div class="tm-actions">
        <button class="tm-btn small" type="button" @click="discard"><i class="pi pi-undo" aria-hidden="true" /> Descartar alterações</button>
        <button class="tm-btn small" type="button" @click="fileInput?.click()"><i class="pi pi-upload" aria-hidden="true" /> Importar arquivo</button>
        <button class="tm-btn small primary" type="button" :disabled="!modified" @click="applyEdits"><i class="pi pi-check" aria-hidden="true" /> Aplicar edições ao rascunho</button>
        <input ref="fileInput" type="file" accept=".bpmn,.xml" hidden @change="onFile" />
      </div>
    </div>
    <DiagramToolbar :view="view" :expand="expandApi" @found="onFound" />
    <DiagramStage :view="view">
      <template #overlay>
        <DiagramPalette v-if="editing" :view="view" />
        <LaneGroupPicker v-if="editing && lanePick" :key="lanePick.id" :groups="groups" :current="lanePick.current" :used="lanePick.used" :left="lanePick.left" :top="lanePick.top" @pick="pickLaneGroup" @close="closeLanePicker" />
      </template>
      <template #busy>
        <div v-if="organizing" class="bpmn-organizing" role="status" aria-live="polite">
          <span class="tm-spinner" aria-hidden="true" />
          <span>Organizando o diagrama…</span>
        </div>
      </template>
      <template #inspector>
        <StageInspector v-if="details" :details="details" :ask="agentAsk" @close="closeDetails" @open-stage="emit('select', details.key)" @open-form="emit('openForm', details.key)" @ask-agent="emit('askAgent', details.key)" />
      </template>
    </DiagramStage>
    <div v-if="layoutWarning" class="tm-note warn diagram-warning">
      Não foi possível organizar o desenho automaticamente. Mostrando o desenho salvo no fluxo.
    </div>
    <DiagramLegend v-show="legendOn" />
    <div class="tm-note dg-narrow-note" style="margin:0 14px 14px">
      <i class="pi pi-info-circle" aria-hidden="true" />
      <span>Em telas estreitas o diagrama é só para consulta. A edição do desenho aparece a partir de 760 px.</span>
    </div>
  </section>
</template>

<style scoped>
/* ---------- Ampliado (.dg-fullwin): só aqui, nada muda no modo normal ---------- */
/* A legenda de ajuda do cabeçalho sai do cartão para dar altura ao desenho. A faixa "Editando o desenho…" FICA: ela tem
   Descartar alterações, Importar arquivo e Aplicar edições ao rascunho. */
.dg-root.dg-fullwin .tm-panel-caption { display: none; }
.dg-root.dg-fullwin .tm-panel-title { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
/* A legenda vira uma faixa de UMA linha (o desenho ganha altura): letra e ícones menores e itens que não quebram. O título
   "Legenda" fica só para leitor de tela (o botão "Legenda" da barra já diz o que é). Em janela estreita demais para os 14
   itens (cabem a partir de uns 1900 px) a lista rola para o lado em vez de quebrar. */
.dg-root.dg-fullwin :deep(.tm-diagram-legend) { padding: 5px 14px; }
.dg-root.dg-fullwin :deep(.tm-diagram-legend h3) { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0; }
.dg-root.dg-fullwin :deep(.tm-diagram-legend ul) { flex-wrap: nowrap; gap: 0 12px; overflow-x: auto; scrollbar-width: thin; }
.dg-root.dg-fullwin :deep(.tm-diagram-legend li) { flex: 0 0 auto; gap: 4px; min-height: 22px; font-size: 11px; white-space: nowrap; }
.dg-root.dg-fullwin :deep(.tm-legend-icon) { width: 22px; height: 16px; }
/* Nome do fluxo: 15 px, peso 750. Em janelas estreitas vai numa linha acima do título, sem " · " sobrando. */
.dg-fs-name { font-size: 15px; font-weight: 750; color: #22313f; }
@media (max-width: 899px) {
  .dg-root.dg-fullwin .dg-fs-name { display: block; width: 100%; }
  .dg-root.dg-fullwin .dx-fs-sep { display: none; }
}

.bpmn-organizing { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; background: rgb(251 252 253 / 86%); color: #344659; font-size: 13px; font-weight: 600; z-index: 60; }
.diagram-warning { margin: 0 14px 10px; }
:deep(.tm-error .djs-visual > :nth-child(1)) { stroke: #b54545 !important; stroke-width: 2.5px !important; }
:deep(.tm-selected .djs-visual > :nth-child(1)) { stroke: var(--brand) !important; stroke-width: 3px !important; fill: var(--brand-softer) !important; }
</style>
