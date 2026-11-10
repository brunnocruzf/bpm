import BpmnRenderer from 'bpmn-js/lib/draw/BpmnRenderer'
import '@fontsource-variable/inter'

export const NEGATIVE_RESULTS = new Set(['reprovado', 'cancelado', 'nao_procedente'])
let returnIds = new Set<string>()
let laneOrder = new Map<string, number>()

export function setDiagramReturnIds(ids: string[]) {
  returnIds = new Set(ids)
}

export function setDiagramLanes(ids: string[]) {
  laneOrder = new Map(ids.map((id, index) => [id, index]))
}

function resultOf(element: any) {
  const businessObject = element?.businessObject ?? element
  return businessObject?.extensionElements?.values?.find((value: any) => value.$type?.toLowerCase() === 'tmsa:end')?.result
    ?? businessObject?.$attrs?.['tmsa:end result']
    ?? businessObject?.$attrs?.['tmsa:result']
    ?? 'concluido'
}

function isTerminate(element: any) {
  const businessObject = element?.businessObject ?? element
  return (businessObject?.eventDefinitions ?? []).some((definition: any) => definition.$type === 'bpmn:TerminateEventDefinition')
}

function classForEnd(element: any, hasTerminate: boolean) {
  const result = resultOf(element)
  if (NEGATIVE_RESULTS.has(result)) return 'tm-bpmn-end-negative'
  if (result === 'concluido' && (isTerminate(element) || !hasTerminate)) return 'tm-bpmn-end-positive'
  return 'tm-bpmn-end-neutral'
}

function addConnectionClass(visual: SVGElement, connection: any, hasTerminate: boolean) {
  const flow = connection.businessObject
  if (flow?.sourceRef && flow?.targetRef) {
    const targetType = flow.targetRef.$type
    if (flow.sourceRef.$type?.endsWith('Gateway')) visual.classList.add('tm-bpmn-gateway-flow')
    if (returnIds.has(flow.id)) visual.classList.add('tm-bpmn-return')
    else if (targetType === 'bpmn:EndEvent') {
      const tone = classForEnd({ businessObject: flow.targetRef }, hasTerminate)
      if (tone === 'tm-bpmn-end-negative') visual.classList.add('tm-bpmn-negative-flow')
      if (tone === 'tm-bpmn-end-positive') visual.classList.add('tm-bpmn-positive-flow')
    }
    if (flow.sourceRef.default?.id === flow.id) {
      visual.classList.add('tm-bpmn-default-flow')
      const first = connection.waypoints?.[0]
      if (first) {
        const mark = document.createElementNS('http://www.w3.org/2000/svg', 'path')
        mark.setAttribute('class', 'tm-bpmn-default-mark')
        mark.setAttribute('d', `M ${first.x + 5} ${first.y + 5} L ${first.x + 15} ${first.y - 5}`)
        visual.appendChild(mark)
      }
    }
  }
}

// O nome da raia/pool já foi desenhado por super.drawShape(): o retângulo do cabeçalho entra logo
// depois da forma principal e antes do texto, senão a cor de fundo cobre o nome.
function insertHeadAfterShape(gfx: SVGElement, className: string, height: number) {
  const head = document.createElementNS('http://www.w3.org/2000/svg', 'rect')
  head.setAttribute('class', className)
  head.setAttribute('width', '30')
  head.setAttribute('height', String(height))
  gfx.after(head)
}

export class TmsaBpmnRenderer extends BpmnRenderer {
  constructor(config: any, eventBus: any, styles: any, pathMap: any, canvas: any, textRenderer: any) {
    super(config, eventBus, styles, pathMap, canvas, textRenderer, 2000)
  }

  drawShape(parentGfx: SVGElement, shape: any, attrs?: any) {
    const gfx = super.drawShape(parentGfx, shape, attrs)
    const businessObject = shape.businessObject
    const type = businessObject?.$type
    const all = businessObject?.$parent?.flowElements ?? []
    const hasTerminate = all.some((element: any) => element.$type === 'bpmn:EndEvent' && isTerminate({ businessObject: element }))

    if (type === 'bpmn:UserTask') parentGfx.classList.add('tm-bpmn-human')
    if (type === 'bpmn:ServiceTask') parentGfx.classList.add('tm-bpmn-service')
    if (type === 'bpmn:ExclusiveGateway' || type === 'bpmn:ParallelGateway') parentGfx.classList.add('tm-bpmn-gateway')
    if (type === 'bpmn:StartEvent') parentGfx.classList.add('tm-bpmn-start')
    if (type === 'bpmn:EndEvent') parentGfx.classList.add(classForEnd({ businessObject }, hasTerminate))
    if (type === 'bpmn:IntermediateCatchEvent') parentGfx.classList.add('tm-bpmn-timer')
    if (type === 'bpmn:Lane') {
      parentGfx.classList.add((laneOrder.get(businessObject.id) ?? 0) % 2 ? 'tm-bpmn-lane-alt' : 'tm-bpmn-lane')
      insertHeadAfterShape(gfx, 'tm-bpmn-lane-head', shape.height)
    }
    if (type === 'bpmn:Participant') {
      parentGfx.classList.add('tm-bpmn-pool')
      insertHeadAfterShape(gfx, 'tm-bpmn-pool-head', shape.height)
    }
    if (shape.type === 'label' && businessObject?.$type === 'bpmn:SequenceFlow') addConnectionClass(parentGfx, { businessObject }, hasTerminate)
    if (shape.type === 'label' && businessObject?.$type === 'bpmn:Lane') parentGfx.classList.add('tm-bpmn-lane-label')
    if (shape.type === 'label' && businessObject?.$type === 'bpmn:Participant') parentGfx.classList.add('tm-bpmn-pool-label')
    return gfx
  }

  drawConnection(parentGfx: SVGElement, connection: any, attrs?: any) {
    const gfx = super.drawConnection(parentGfx, connection, attrs)
    const process = connection.businessObject?.$parent
    const hasTerminate = (process?.flowElements ?? []).some((element: any) => element.$type === 'bpmn:EndEvent' && isTerminate({ businessObject: element }))
    addConnectionClass(parentGfx, connection, hasTerminate)
    return gfx
  }
}

TmsaBpmnRenderer.$inject = BpmnRenderer.$inject

export const diagramThemeModule = {
  bpmnRenderer: ['type', TmsaBpmnRenderer],
}

export const diagramTextRenderer = {
  defaultStyle: { fontFamily: 'Inter, sans-serif', fontSize: 12, fontWeight: '600', lineHeight: 1.25 },
  externalStyle: { fontFamily: 'Inter, sans-serif', fontSize: 11, fontWeight: '500', lineHeight: 1.2 },
}

export function addDiagramBadges(viewer: any, layout: any, tracking?: { activeIds?: string[]; completedIds?: string[] }) {
  const registry = viewer.get('elementRegistry')
  const canvas = viewer.get('canvas')
  const completedIds = new Set(tracking?.completedIds ?? [])
  const activeIds = new Set(tracking?.activeIds ?? [])
  const layoutIds = new Set<string>(layout.shapes.map((shape: any) => shape.key))

  if (tracking) {
    for (const id of layoutIds) {
      const element = registry.get(id)
      if (!element) continue
      if (activeIds.has(id)) canvas.addMarker(id, 'tm-active')
      else if (completedIds.has(id)) canvas.addMarker(id, 'tm-completed')
      else canvas.addMarker(id, 'tm-unreached')
    }
  }

  for (const shape of layout.shapes) {
    const element = registry.get(shape.key)
    const gfx = element && canvas.getGraphics(shape.key)
    const visual = gfx?.querySelector('.djs-visual')
    if (!element || !visual) continue

    if (shape.number) {
      const badge = document.createElementNS('http://www.w3.org/2000/svg', 'g')
      badge.setAttribute('class', 'tm-diagram-number')
      badge.setAttribute('aria-label', `Etapa ${shape.number} na lista`)
      badge.innerHTML = `<circle cx="${shape.w - 2}" cy="2" r="9"></circle><text x="${shape.w - 2}" y="5" text-anchor="middle">${shape.number}</text>`
      visual.appendChild(badge)
    }

    if (shape.sla) {
      const label = shape.sla === 1 ? '1 dia' : `${shape.sla} dias`
      const badge = document.createElementNS('http://www.w3.org/2000/svg', 'g')
      badge.setAttribute('class', 'tm-diagram-deadline')
      badge.setAttribute('aria-label', `Prazo: ${label}`)
      badge.innerHTML = `<rect x="${(shape.w - 50) / 2}" y="${shape.h - 8}" width="50" height="16" rx="8"></rect><circle cx="${(shape.w - 50) / 2 + 9}" cy="${shape.h}" r="4"></circle><path d="M ${(shape.w - 50) / 2 + 9} ${shape.h - 2} v 2 l 2 1"></path><text x="${(shape.w - 50) / 2 + 17}" y="${shape.h + 3.5}">${label}</text>`
      visual.appendChild(badge)
    }

    if (tracking) {
      if (completedIds.has(shape.key) && shape.type.includes('task')) {
        const check = document.createElementNS('http://www.w3.org/2000/svg', 'g')
        check.setAttribute('class', 'tm-diagram-completed-check')
        check.setAttribute('aria-label', 'Etapa concluída')
        check.innerHTML = `<circle cx="${shape.w - 9}" cy="${shape.h - 8}" r="9"></circle><text x="${shape.w - 9}" y="${shape.h - 4}" text-anchor="middle">✓</text>`
        visual.appendChild(check)
      }
    }
  }
}
