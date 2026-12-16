<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import 'bpmn-js/dist/assets/diagram-js.css'
import 'bpmn-js/dist/assets/bpmn-js.css'
import 'bpmn-js/dist/assets/bpmn-font/css/bpmn-embedded.css'
import '../diagram/diagram.scss'
import '../diagram/diagram-view.scss'
import DiagramStage from '../diagram/DiagramStage.vue'
import DiagramToolbar from '../diagram/DiagramToolbar.vue'
import type { DiagramLayoutResult } from '../diagram/layout'
import { layoutAndImport, xmlCacheKey } from '../diagram/model'
import { addDiagramBadges, diagramTextRenderer, diagramThemeModule } from '../diagram/theme'
import { minimapModule, useDiagramView } from '../diagram/useDiagramView'

const props = withDefaults(defineProps<{ xml: string | null; active?: string[]; completed?: string[]; endElement?: string | null; height?: string; flowKey?: string; version?: number; /** minimapa aberto sozinho quando o desenho não cabe */ autoMinimap?: boolean }>(), {
  active: () => [], completed: () => [], endElement: null, height: '460px', flowKey: '', version: 0, autoMinimap: true,
})
const emit = defineEmits<{ select: [elementId: string] }>()

const error = ref('')
const organizing = ref(false)
const layoutWarning = ref(false)
const layout = shallowRef<DiagramLayoutResult | null>(null)
let viewer: any = null

// Acompanhamento: barra reduzida (zoom, Ajustar, Tela cheia e Minimapa) e destaque ao passar o mouse; sem painel de detalhes.
const view = useDiagramView({ layout, editing: () => false, autoMinimap: props.autoMinimap })

// Posição e zoom da pessoa sobrevivem a uma atualização do mesmo desenho (etapa avançou); só um desenho novo reenquadra.
let renderedXml: string | null = null
// o conjunto de etapas ativas já centrado: mudou → centra de novo; igual → mantém a viewbox da pessoa
let centeredActive = ''

async function render() {
  if (!view.canvasEl.value || !props.xml) return
  const { default: NavigatedViewer } = await import('bpmn-js/lib/NavigatedViewer')
  const keptViewbox = viewer && renderedXml === props.xml ? safeViewbox(viewer) : null
  const activeKey = props.active.join(',')
  viewer?.destroy()
  view.detach()
  viewer = new NavigatedViewer({ container: view.canvasEl.value, additionalModules: [diagramThemeModule, minimapModule], textRenderer: diagramTextRenderer, minimap: { open: false } })
  error.value = ''
  layoutWarning.value = false
  try {
    organizing.value = true
    let result: DiagramLayoutResult | null = null
    try {
      result = await layoutAndImport(viewer, props.xml, await xmlCacheKey(props.xml))
    } catch {
      console.warn('[BPMN layout] fallback', props.flowKey, props.version)
      layoutWarning.value = true
      await viewer.importXML(props.xml)
    } finally {
      organizing.value = false
    }
    const canvas = viewer.get('canvas')
    if (result) {
      const completed = [...new Set([...props.completed, ...(props.endElement ? [props.endElement] : [])])]
      addDiagramBadges(viewer, result, { activeIds: props.active, completedIds: completed })
    } else {
      for (const id of props.completed) safeMark(canvas, id, 'tm-completed')
      for (const id of props.active) safeMark(canvas, id, 'tm-active')
      if (props.endElement) safeMark(canvas, props.endElement, 'tm-completed')
    }
    layout.value = result
    view.attach(viewer)
    if (keptViewbox) { try { canvas.viewbox(keptViewbox) } catch { /* mantém o enquadramento inicial */ } }
    // decisão por mudança do conjunto ativo, não do XML: abriu com ativo, ou o conjunto mudou → centra na execução;
    // igual ou sem ativo → mantém o enquadramento (fluxo inteiro na abertura, posição da pessoa entre polls)
    const shouldCenter = props.active.length > 0 && (keptViewbox === null || centeredActive !== activeKey)
    if (shouldCenter) view.centerOnActive(props.active)
    centeredActive = activeKey
    renderedXml = props.xml
    viewer.get('eventBus').on('element.click', (e: any) => emit('select', e.element.id))
    error.value = ''
  } catch (e: any) {
    organizing.value = false
    error.value = 'Não foi possível exibir o diagrama: ' + (e?.message ?? e)
  }
}

function safeViewbox(v: any) {
  try { return v.get('canvas').viewbox() } catch { return null }
}

function safeMark(canvas: any, id: string, cls: string) {
  try { canvas.addMarker(id, cls) } catch { /* elemento inexistente nesta versão */ }
}

onMounted(render)
// chave em texto: um getter que devolvia array novo disparava a cada recarga (polling de 15 s) mesmo sem mudança
watch(() => [props.xml, props.active.join(','), props.completed.join(',')].join('\u0001'), render)
onBeforeUnmount(() => viewer?.destroy())
</script>

<template>
  <div :ref="(el) => (view.rootEl.value = el as HTMLElement)" class="bpmn-wrap dg-root">
    <DiagramToolbar :view="view" reduced />
    <DiagramStage :view="view" :height="height" tracking>
      <template #busy>
        <div v-if="organizing" class="bpmn-organizing" role="status" aria-live="polite">
          <span class="tm-spinner" aria-hidden="true" />
          <span>Organizando o diagrama…</span>
        </div>
      </template>
    </DiagramStage>
    <div v-if="layoutWarning" class="tm-note warn diagram-warning">Não foi possível organizar o desenho automaticamente. Mostrando o desenho salvo no fluxo.</div>
    <div v-if="error" class="tm-note err">{{ error }}</div>
  </div>
</template>

<style scoped>
.bpmn-wrap { position: relative; }
.bpmn-organizing { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; background: rgb(251 252 253 / 86%); color: #344659; font-size: 13px; font-weight: 600; z-index: 60; }
.diagram-warning { margin: 8px 0; }
:deep(.tm-error .djs-visual > :nth-child(1)) { stroke: #b54545 !important; stroke-width: 2.5px !important; }
</style>
