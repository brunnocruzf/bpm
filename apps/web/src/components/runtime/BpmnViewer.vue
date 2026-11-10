<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import 'bpmn-js/dist/assets/diagram-js.css'
import 'bpmn-js/dist/assets/bpmn-js.css'
import 'bpmn-js/dist/assets/bpmn-font/css/bpmn-embedded.css'
import '../diagram/diagram.scss'
import { addDiagramBadges, diagramTextRenderer, diagramThemeModule } from '../diagram/theme'
import { fitInitialViewport, layoutAndImport, xmlCacheKey } from '../diagram/model'

const props = withDefaults(defineProps<{ xml: string | null; active?: string[]; completed?: string[]; endElement?: string | null; height?: string; flowKey?: string; version?: number }>(), {
  active: () => [], completed: () => [], endElement: null, height: '460px', flowKey: '', version: 0,
})
const emit = defineEmits<{ select: [elementId: string] }>()

const el = ref<HTMLElement>()
const error = ref('')
const organizing = ref(false)
const layoutWarning = ref(false)
let viewer: any = null

async function render() {
  if (!el.value || !props.xml) return
  const { default: NavigatedViewer } = await import('bpmn-js/lib/NavigatedViewer')
  viewer?.destroy()
  viewer = new NavigatedViewer({ container: el.value, additionalModules: [diagramThemeModule], textRenderer: diagramTextRenderer })
  error.value = ''
  layoutWarning.value = false
  try {
    organizing.value = true
    let layout: any
    try {
      layout = await layoutAndImport(viewer, props.xml, await xmlCacheKey(props.xml))
    } catch {
      console.warn('[BPMN layout] fallback', props.flowKey, props.version)
      layoutWarning.value = true
      await viewer.importXML(props.xml)
    } finally {
      organizing.value = false
    }
    const canvas = viewer.get('canvas')
    if (layout) {
      const completed = [...new Set([...props.completed, ...(props.endElement ? [props.endElement] : [])])]
      addDiagramBadges(viewer, layout, { activeIds: props.active, completedIds: completed })
    } else {
      for (const id of props.completed) safeMark(canvas, id, 'tm-completed')
      for (const id of props.active) safeMark(canvas, id, 'tm-active')
      if (props.endElement) safeMark(canvas, props.endElement, 'tm-completed')
    }
    fitInitialViewport(canvas, layout, viewer.get('elementRegistry'))
    viewer.get('eventBus').on('element.click', (e: any) => emit('select', e.element.id))
    error.value = ''
  } catch (e: any) {
    organizing.value = false
    error.value = 'Não foi possível exibir o diagrama: ' + (e?.message ?? e)
  }
}

function safeMark(canvas: any, id: string, cls: string) {
  try { canvas.addMarker(id, cls) } catch { /* elemento inexistente nesta versão */ }
}

onMounted(render)
watch(() => [props.xml, props.active.join(','), props.completed.join(',')], render)
onBeforeUnmount(() => viewer?.destroy())
</script>

<template>
  <div class="bpmn-wrap">
    <div ref="el" class="bpmn-canvas tm-diagram-tracking" :style="{ height }" />
    <div v-if="organizing" class="bpmn-organizing" role="status" aria-live="polite">
      <span class="tm-spinner" aria-hidden="true" />
      <span>Organizando o diagrama…</span>
    </div>
    <div v-if="layoutWarning" class="tm-note warn diagram-warning">Não foi possível organizar o desenho automaticamente. Mostrando o desenho salvo no fluxo.</div>
    <div v-if="error" class="tm-note err">{{ error }}</div>
  </div>
</template>

<style scoped>
.bpmn-wrap { position: relative; }
.bpmn-canvas { background-color: #fbfcfd; background-image: radial-gradient(#dfe6eb 0.75px, transparent 0.75px); background-size: 16px 16px; border-radius: 8px; }
.bpmn-organizing { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; background: rgb(251 252 253 / 86%); color: #344659; font-size: 13px; font-weight: 600; z-index: 2; }
.diagram-warning { margin: 8px 0; }
:deep(.tm-active .djs-visual > :nth-child(1)) { stroke: #2b6cb0 !important; stroke-width: 3px !important; fill: #eaf3ff !important; }
:deep(.tm-completed .djs-visual > :nth-child(1)) { stroke: #23885b !important; fill: #e8f6ee !important; }
:deep(.tm-error .djs-visual > :nth-child(1)) { stroke: #b54545 !important; stroke-width: 2.5px !important; }
:deep(.tm-selected .djs-visual > :nth-child(1)) { stroke: var(--brand) !important; stroke-width: 3px !important; }
</style>
