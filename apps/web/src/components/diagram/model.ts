import type { DiagramLayoutInput, DiagramLayoutResult } from './layout'
import { setDiagramLanes, setDiagramReturnIds } from './theme'

const NODE_TYPES: Record<string, string> = {
  'bpmn:StartEvent': 'start',
  'bpmn:UserTask': 'user_task',
  'bpmn:ServiceTask': 'service_task',
  'bpmn:ExclusiveGateway': 'exclusive_gateway',
  'bpmn:ParallelGateway': 'parallel_gateway',
  'bpmn:IntermediateCatchEvent': 'timer',
  'bpmn:EndEvent': 'end',
}

export function layoutInputFromDefinitions(definitions: any): DiagramLayoutInput {
  const roots = definitions.rootElements ?? []
  const process = roots.find((item: any) => item.$type === 'bpmn:Process')
  if (!process) throw new Error('O XML não contém um processo BPMN.')

  const participant = roots.flatMap((item: any) => item.participants ?? [])
    .find((item: any) => item.processRef?.id === process.id)
  const laneElements = (process.laneSets ?? []).flatMap((set: any) => set.lanes ?? [])
  const lanes = laneElements.map((lane: any) => ({ key: lane.id, name: lane.name || lane.id }))
  if (!lanes.length) lanes.push({ key: '__processo', name: process.name || participant?.name || 'Processo' })

  const laneOf = new Map<string, string>()
  for (const lane of laneElements) {
    for (const node of lane.flowNodeRef ?? []) {
      const id = typeof node === 'string' ? node : node.id
      if (id) laneOf.set(id, lane.id)
    }
  }

  const flowElements = process.flowElements ?? []
  const nodes = flowElements.filter((item: any) => item.$type !== 'bpmn:SequenceFlow')
  const stages = nodes.map((node: any) => {
    const type = NODE_TYPES[node.$type]
    if (!type) throw new Error(`Tipo BPMN não suportado no layout: ${node.$type}.`)
    const attrs = node.$attrs ?? {}
    const timer = (node.eventDefinitions ?? []).some((definition: any) => definition.$type === 'bpmn:TimerEventDefinition')
    if (type === 'timer' && !timer) throw new Error(`Evento intermediário sem timer não suportado: ${node.id}.`)
    const result = node.extensionElements?.values?.find((value: any) => value.$type?.toLowerCase() === 'tmsa:end')?.result
      ?? attrs['tmsa:end result'] ?? attrs['tmsa:result'] ?? 'concluido'
    const dueDate = attrs['flowable:dueDate'] ?? attrs['flowable:due-date'] ?? ''
    const due = /^P(\d+)D$/.exec(dueDate)
    const terminate = (node.eventDefinitions ?? []).some((definition: any) => definition.$type === 'bpmn:TerminateEventDefinition')
    return {
      key: node.id,
      name: node.name || node.id,
      type,
      lane: laneOf.get(node.id) ?? lanes[0].key,
      result: type === 'end' ? result : undefined,
      terminate,
      sla: type === 'user_task' && due ? Number(due[1]) : undefined,
    }
  })

  const flows = flowElements.filter((item: any) => item.$type === 'bpmn:SequenceFlow').map((flow: any) => ({
    id: flow.id,
    src: flow.sourceRef?.id,
    tgt: flow.targetRef?.id,
    label: flow.name || null,
    default: flow.sourceRef?.default?.id === flow.id,
  }))

  if (!flows.length || stages.some((stage: any) => !stage.key || !stage.lane) || flows.some((flow: any) => !flow.src || !flow.tgt)) {
    throw new Error('O processo BPMN não possui os elementos mínimos para calcular o layout.')
  }

  return { pool: participant?.name || process.name || process.id, lanes, stages, flows }
}

function findShape(diagramElements: any[], semanticId: string) {
  return diagramElements.find((element) => element.bpmnElement?.id === semanticId && element.$type === 'bpmndi:BPMNShape')
}

function findEdge(diagramElements: any[], semanticId: string) {
  return diagramElements.find((element) => element.bpmnElement?.id === semanticId && element.$type === 'bpmndi:BPMNEdge')
}

function setBounds(moddle: any, diElement: any, box: { x: number; y: number; width: number; height: number }) {
  if (!diElement) throw new Error('O XML não contém DI para todos os elementos do processo.')
  const bounds = diElement.bounds ?? moddle.create('dc:Bounds')
  bounds.x = box.x
  bounds.y = box.y
  bounds.width = box.width
  bounds.height = box.height
  diElement.bounds = bounds
}

function setLabelBounds(moddle: any, diElement: any, box: any) {
  if (!box || !diElement) return
  const label = diElement.label ?? moddle.create('bpmndi:BPMNLabel')
  setBounds(moddle, label, box)
  diElement.label = label
}

export function applyLayoutToDefinitions(definitions: any, moddle: any, layout: DiagramLayoutResult) {
  const diagram = definitions.diagrams?.[0]
  const plane = diagram?.plane
  if (!plane) throw new Error('O XML não contém um plano BPMN DI.')
  const diagramElements = plane.planeElement ?? []

  const participant = definitions.rootElements.flatMap((item: any) => item.participants ?? [])
    .find((item: any) => item.name === layout.pool)
  const participantShape = participant && findShape(diagramElements, participant.id)
  if (participantShape) setBounds(moddle, participantShape, { x: 0, y: 0, width: layout.width, height: layout.height })

  for (const lane of layout.lanes) {
    const shape = findShape(diagramElements, lane.key)
    if (shape) {
      setBounds(moddle, shape, { x: 30, y: lane.y, width: layout.width - 30, height: lane.height })
      setLabelBounds(moddle, shape, { x: 0, y: lane.y, width: 30, height: lane.height })
    }
  }

  if (participantShape) setLabelBounds(moddle, participantShape, { x: 0, y: 0, width: 30, height: layout.height })

  for (const shapeLayout of layout.shapes) {
    const shape = findShape(diagramElements, shapeLayout.key)
    setBounds(moddle, shape, { x: shapeLayout.x, y: shapeLayout.y, width: shapeLayout.w, height: shapeLayout.h })
    if (shapeLayout.type === 'exclusive_gateway' || shapeLayout.type === 'parallel_gateway' || shapeLayout.type === 'start' || shapeLayout.type === 'end' || shapeLayout.type === 'timer') {
      setLabelBounds(moddle, shape, shapeLayout.label && {
        x: shapeLayout.label.x, y: shapeLayout.label.y, width: shapeLayout.label.width, height: shapeLayout.label.height,
      })
    }
  }

  for (const flow of layout.flows) {
    const edge = findEdge(diagramElements, flow.id)
    if (!edge) throw new Error(`O XML não contém DI para o caminho ${flow.id}.`)
    edge.waypoint = flow.points.map((point: number[]) => moddle.create('dc:Point', { x: point[0], y: point[1] }))
    setLabelBounds(moddle, edge, flow.labelBox && {
      x: flow.labelBox.x, y: flow.labelBox.y, width: flow.labelBox.width, height: flow.labelBox.height,
    })
  }

  return definitions
}

const cache = new Map<string, DiagramLayoutResult>()

export async function layoutAndImport(modeler: any, xml: string, cacheKey: string): Promise<DiagramLayoutResult> {
  const moddle = modeler.get('moddle')
  const { rootElement: definitions } = await moddle.fromXML(xml)
  let layout = cache.get(cacheKey)
  if (!layout) {
    const input = layoutInputFromDefinitions(definitions)
    layout = await calculateInWorker(input)
    cache.set(cacheKey, layout)
    if (cache.size > 30) {
      const oldest = cache.keys().next().value
      if (oldest) cache.delete(oldest)
    }
  }
  applyLayoutToDefinitions(definitions, moddle, layout)
  setDiagramReturnIds(layout.flows.filter((flow: any) => flow.ret).map((flow: any) => flow.id))
  setDiagramLanes(layout.lanes.map((lane: any) => lane.key))
  await modeler.importDefinitions(definitions)
  return layout
}

/**
 * Enquadra o desenho com piso de 75% de zoom (início visível).
 * `insetLeft` reserva uma margem à esquerda,
 * usada no modo Editar para a paleta não cobrir o começo do fluxo.
 */
export function fitInitialViewport(canvas: any, layout?: DiagramLayoutResult | null, registry?: any, insetLeft = 0) {
  if (insetLeft > 0) return fitWithLeftInset(canvas, layout, registry, insetLeft)
  canvas.zoom('fit-viewport')
  if (canvas.zoom() >= 0.75) return canvas.zoom()

  const size = canvas.getSize()
  const start = layout?.shapes.find((shape: any) => shape.type === 'start')
  const startElement = start ? registry?.get(start.key) : registry?.getAll().find((element: any) => element.businessObject?.$type === 'bpmn:StartEvent')
  // Keep the first event to the right of the open modeler palette.
  const x = (start?.x ?? startElement?.x ?? 170) - 170
  const y = Math.min(0, (start?.y ?? startElement?.y ?? 0) - 24)
  canvas.viewbox({ x, y, width: size.width / 0.75, height: size.height / 0.75 })
  return canvas.zoom()
}

function fitWithLeftInset(canvas: any, layout: DiagramLayoutResult | null | undefined, registry: any, insetLeft: number) {
  const size = canvas.getSize()
  const pool = registry?.getAll().find((element: any) => element.businessObject?.$type === 'bpmn:Participant')
  const bbox = pool ? { x: pool.x, y: pool.y, width: pool.width, height: pool.height } : canvas.getActiveLayer().getBBox()
  const zoom = Math.max(0.75, Math.min(1, (size.width - insetLeft - 24) / bbox.width, (size.height - 24) / bbox.height))
  const start = layout?.shapes.find((shape: any) => shape.type === 'start')
  canvas.viewbox({ x: bbox.x - insetLeft / zoom, y: Math.min(bbox.y - 12 / zoom, (start?.y ?? 0) - 24), width: size.width / zoom, height: size.height / zoom })
  return canvas.zoom()
}

function calculateInWorker(input: DiagramLayoutInput): Promise<DiagramLayoutResult> {
  return new Promise((resolve, reject) => {
    const worker = new Worker(new URL('./layout.worker.ts', import.meta.url), { type: 'module' })
    const timeout = window.setTimeout(() => {
      worker.terminate()
      reject(new Error('Cálculo excedeu 5 segundos.'))
    }, 5000)
    worker.onmessage = (event: MessageEvent) => {
      window.clearTimeout(timeout)
      worker.terminate()
      if (event.data?.error) reject(new Error(event.data.error))
      else resolve(event.data.layout)
    }
    worker.onerror = (event) => {
      window.clearTimeout(timeout)
      worker.terminate()
      reject(new Error(event.message || 'Falha no worker de layout.'))
    }
    worker.postMessage({ input })
  })
}

export async function xmlCacheKey(xml: string): Promise<string> {
  const bytes = new TextEncoder().encode(xml)
  if (globalThis.crypto?.subtle) {
    const digest = await globalThis.crypto.subtle.digest('SHA-256', bytes)
    return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join('')
  }
  let hash = 2166136261
  for (const byte of bytes) hash = Math.imul(hash ^ byte, 16777619)
  return (hash >>> 0).toString(16)
}
