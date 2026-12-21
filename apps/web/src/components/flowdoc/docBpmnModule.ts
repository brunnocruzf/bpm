/**
 * Módulo bpmn-js para Documentação de processo (N37):
 * - Tradução completa em português (sem filtrar ReplaceOptions nem marcadores).
 * - Criação dos 70 tipos de elemento (arrastar/clicar ou teclado sem arrastar).
 * - Leitura estruturada de elementos, raias, pools e caminhos de saída para o painel direito.
 * - Exportação (.bpmn, SVG e PNG via saveSVG no cliente).
 */
import {
  BPMN_TYPE_LABELS,
  DOC_PT_DICTIONARY,
  bpmnTypeLabel,
  elementCategory,
  isActivityType,
  type DocElementCategory,
  type DocPaletteEntry,
  type DocPaletteVariant,
  type DocShapeSpec,
} from './docPaletteData'

export function translateDoc(template: string, replacements?: Record<string, string>): string {
  return (DOC_PT_DICTIONARY[template] ?? template).replace(/{([^}]+)}/g, (_, key: string) => replacements?.[key] ?? `{${key}}`)
}

export const docTranslateModule = {
  translate: ['value', translateDoc],
}

/** Constrói uma forma ou participante no elementFactory do bpmn-js 18.31 a partir de DocShapeSpec. */
export function buildDocShape(modeler: any, spec: DocShapeSpec): any {
  const elementFactory = modeler.get('elementFactory')
  const bpmnFactory = modeler.get('bpmnFactory')

  if (spec.isParticipant) {
    if (spec.collapsedParticipant) {
      return elementFactory.createParticipantShape({ type: 'bpmn:Participant', isExpanded: false })
    }
    return elementFactory.createParticipantShape({ type: 'bpmn:Participant', isExpanded: true })
  }

  const attrs: Record<string, unknown> = { type: spec.bpmnType }
  if (spec.eventDefinitionType) attrs.eventDefinitionType = spec.eventDefinitionType
  if (typeof spec.isExpanded === 'boolean') attrs.isExpanded = spec.isExpanded
  if (spec.triggeredByEvent) attrs.triggeredByEvent = true

  const shape = elementFactory.createShape(attrs)
  if (spec.cancelActivity === false && shape?.businessObject) {
    if (spec.bpmnType === 'bpmn:BoundaryEvent') shape.businessObject.cancelActivity = false
    if (spec.bpmnType === 'bpmn:StartEvent') shape.businessObject.isInterrupting = false
  }
  if (spec.bpmnType === 'bpmn:SubProcess' && spec.triggeredByEvent && shape?.businessObject) {
    shape.businessObject.triggeredByEvent = true
    if (bpmnFactory && !shape.businessObject.flowElements?.length) {
      shape.businessObject.flowElements = []
    }
  }
  return shape
}

/** Encontra o ponto livre mais próximo dentro do viewport atual (ou anexa evento de borda a uma atividade). */
function findPlacementTarget(modeler: any, spec: DocShapeSpec, shape: any): { position: { x: number; y: number }; parent: any; attach?: boolean } {
  const canvas = modeler.get('canvas')
  const registry = modeler.get('elementRegistry')
  const selection = modeler.get('selection')
  const root = canvas.getRootElement()
  const vb = canvas.viewbox()

  if (spec.isBoundary) {
    const selected = selection.get()?.[0]
    const host = (selected && isActivityType(selected.businessObject?.$type))
      ? selected
      : registry.filter((el: any) => isActivityType(el.businessObject?.$type) && el.type !== 'label')[0]
    if (host) {
      return {
        position: { x: host.x + host.width, y: host.y + host.height },
        parent: host,
        attach: true,
      }
    }
  }

  if (spec.isParticipant) {
    const participants = registry.filter((el: any) => el.businessObject?.$type === 'bpmn:Participant' && el.type !== 'label')
    const bottom = participants.length ? Math.max(...participants.map((p: any) => p.y + p.height)) + 40 : 60
    return { position: { x: 40 + (shape.width ?? 600) / 2, y: bottom + (shape.height ?? 160) / 2 }, parent: root }
  }

  const pool = root.children?.find((child: any) => child.businessObject?.$type === 'bpmn:Participant' && child.businessObject?.processRef)
  const parent = pool ?? root

  const cx = Math.max((parent.x ?? 0) + 120, vb.x + vb.width * 0.48)
  const cy = Math.max((parent.y ?? 0) + 90, vb.y + vb.height * 0.45)

  const blockers = registry.filter(
    (el: any) => el !== root && el !== pool && !el.waypoints && el.type !== 'label' && !['bpmn:Lane', 'bpmn:Participant'].includes(el.businessObject?.$type),
  )

  const w = shape.width ?? 100
  const h = shape.height ?? 80
  for (let step = 0; step < 24; step++) {
    const dx = (step % 6) * 56
    const dy = Math.floor(step / 6) * 56
    const px = Math.round(cx + dx)
    const py = Math.round(cy + dy)
    const overlaps = blockers.some(
      (b: any) => Math.abs((b.x + b.width / 2) - px) < (b.width + w) / 2 + 12 && Math.abs((b.y + b.height / 2) - py) < (b.height + h) / 2 + 12,
    )
    if (!overlaps) return { position: { x: px, y: py }, parent }
  }
  return { position: { x: Math.round(cx + 30), y: Math.round(cy + 30) }, parent }
}

/**
 * Executa um item da paleta com ponteiro (arrastar/clicar) ou teclado (sem arrastar).
 * Retorna mensagem informativa opcional (por ex., se operação de raia precisa de seleção).
 */
export function triggerPaletteEntry(
  modeler: any,
  entry: DocPaletteEntry,
  opts: { event?: Event; keyboard?: boolean; variant?: DocPaletteVariant } = {},
): string | null {
  if (!modeler) return null
  const ev = opts.event

  if (entry.actionKind === 'tool') {
    const fakeEv = ev ?? new MouseEvent('click')
    if (entry.toolName === 'hand') modeler.get('handTool').activateHand(fakeEv)
    else if (entry.toolName === 'lasso') modeler.get('lassoTool').activateSelection(fakeEv)
    else if (entry.toolName === 'space') modeler.get('spaceTool').activateSelection(fakeEv)
    else if (entry.toolName === 'global-connect') modeler.get('globalConnect').start(fakeEv)
    return null
  }

  if (entry.actionKind === 'connection') {
    const fakeEv = ev ?? new MouseEvent('click')
    modeler.get('globalConnect').start(fakeEv)
    if (entry.connKind === 'conditional') return 'Ligue dois elementos e use o menu de contexto (chave inglesa) para marcar como Fluxo condicional.'
    if (entry.connKind === 'default') return 'Ligue dois elementos e use o menu de contexto (chave inglesa) para marcar como Fluxo padrão.'
    return null
  }

  if (entry.actionKind === 'lane') {
    const selection = modeler.get('selection').get()
    const modeling = modeler.get('modeling')
    const registry = modeler.get('elementRegistry')
    const target = selection.find((el: any) => ['bpmn:Lane', 'bpmn:Participant'].includes(el.businessObject?.$type))
      ?? registry.filter((el: any) => el.businessObject?.$type === 'bpmn:Lane' && el.type !== 'label')[0]
      ?? registry.filter((el: any) => el.businessObject?.$type === 'bpmn:Participant' && el.businessObject?.processRef && el.type !== 'label')[0]
    if (!target) return 'Adicione primeiro um Pool (expandido) para criar ou dividir raias.'
    if (entry.laneOp === 'divide') modeling.splitLane(target, 2)
    else if (entry.laneOp === 'above') modeling.addLane(target, 'top')
    else if (entry.laneOp === 'below') modeling.addLane(target, 'bottom')
    return null
  }

  const spec = opts.variant?.shape ?? entry.shape
  if (!spec) return null

  const shape = buildDocShape(modeler, spec)
  if (!opts.keyboard && ev) {
    modeler.get('create').start(ev, shape)
    return null
  }

  // Inclusão pelo teclado (ou clique direto sem arrastar): posiciona automaticamente no canvas
  const { position, parent, attach } = findPlacementTarget(modeler, spec, shape)
  const modeling = modeler.get('modeling')
  const created = attach
    ? modeling.createShape(shape, position, parent, { attach: true })
    : modeling.createShape(shape, position, parent)
  modeler.get('selection').select(created)
  return null
}

/** Dados de um elemento lido do diagrama ativo. */
export interface DiagramElementInfo {
  id: string
  bpmnType: string
  typeLabel: string
  category: DocElementCategory
  name: string
  text: string
  documentation: string
  laneId: string | null
  laneName: string | null
  poolId: string | null
  poolName: string | null
  collapsedPool: boolean
  isGateway: boolean
  isEvent: boolean
  isActivity: boolean
  isSubprocessOrCall: boolean
  outgoing: { flowId: string; label: string; targetId: string; targetName: string; isDefault: boolean; isConditional: boolean }[]
  sourceName?: string
  targetName?: string
  x: number
  y: number
  element: any
}

export function readDiagramElements(modeler: any): DiagramElementInfo[] {
  if (!modeler) return []
  const registry = modeler.get('elementRegistry')
  if (!registry) return []

  const laneByNode = new Map<string, { id: string; name: string }>()
  const pools: { id: string; name: string; processId?: string }[] = []

  for (const el of registry.getAll()) {
    if (el.type === 'label') continue
    const bo = el.businessObject
    if (!bo?.$type) continue
    if (bo.$type === 'bpmn:Lane') {
      const refs = bo.flowNodeRef ?? []
      for (const r of refs) {
        if (r?.id) laneByNode.set(r.id, { id: bo.id, name: bo.name || 'Raia sem nome' })
      }
    }
    if (bo.$type === 'bpmn:Participant') {
      pools.push({ id: bo.id, name: bo.name || 'Pool sem nome', processId: bo.processRef?.id })
    }
  }

  const primaryPool = pools.find((p) => p.processId) ?? pools[0] ?? null
  const out: DiagramElementInfo[] = []

  for (const el of registry.getAll()) {
    if (el.type === 'label') continue
    const bo = el.businessObject
    const type: string | undefined = bo?.$type
    if (!type || type === 'bpmn:Process' || type === 'bpmn:Collaboration' || type === 'bpmn:Definitions') continue
    if (!BPMN_TYPE_LABELS[type] && !type.startsWith('bpmn:')) continue

    const cat = elementCategory(type)
    const lane = laneByNode.get(bo.id) ?? null
    const docText = bo.documentation?.[0]?.text ?? ''
    const outgoing = (bo.outgoing ?? []).map((flow: any) => ({
      flowId: flow.id,
      label: flow.name ?? '',
      targetId: flow.targetRef?.id ?? '',
      targetName: flow.targetRef?.name || bpmnTypeLabel(flow.targetRef?.$type, flow.targetRef),
      isDefault: bo.default?.id === flow.id,
      isConditional: !!flow.conditionExpression,
    }))

    out.push({
      id: bo.id,
      bpmnType: type,
      typeLabel: bpmnTypeLabel(type, bo),
      category: cat,
      name: bo.name ?? '',
      text: bo.text ?? '',
      documentation: docText,
      laneId: lane?.id ?? null,
      laneName: lane?.name ?? null,
      poolId: primaryPool?.id ?? null,
      poolName: primaryPool?.name ?? null,
      collapsedPool: type === 'bpmn:Participant' && !bo.processRef,
      isGateway: cat === 'gateway',
      isEvent: cat === 'event',
      isActivity: cat === 'activity',
      isSubprocessOrCall: type === 'bpmn:SubProcess' || type === 'bpmn:AdHocSubProcess' || type === 'bpmn:Transaction' || type === 'bpmn:CallActivity',
      outgoing,
      sourceName: bo.sourceRef ? (bo.sourceRef.name || bpmnTypeLabel(bo.sourceRef.$type, bo.sourceRef)) : undefined,
      targetName: bo.targetRef ? (bo.targetRef.name || bpmnTypeLabel(bo.targetRef.$type, bo.targetRef)) : undefined,
      x: el.x ?? 0,
      y: el.y ?? 0,
      element: el,
    })
  }

  // Ordem de leitura: da esquerda para a direita e de cima para baixo
  out.sort((a, b) => (Math.abs(a.x - b.x) > 40 ? a.x - b.x : a.y - b.y))
  return out
}

/** Atualiza nome ou texto (TextAnnotation) ou bpmn:documentation diretamente no modeler. */
export function updateElementBpmn(
  modeler: any,
  elementId: string,
  patch: { name?: string; text?: string; documentation?: string },
): boolean {
  if (!modeler) return false
  const el = modeler.get('elementRegistry')?.get(elementId)
  if (!el) return false
  const modeling = modeler.get('modeling')
  const bpmnFactory = modeler.get('bpmnFactory')
  if (!modeling) return false

  if (patch.name !== undefined && el.businessObject?.$type !== 'bpmn:TextAnnotation') {
    modeling.updateLabel(el, patch.name)
  }
  if (patch.text !== undefined && el.businessObject?.$type === 'bpmn:TextAnnotation') {
    modeling.updateProperties(el, { text: patch.text })
  }
  if (patch.documentation !== undefined && bpmnFactory) {
    const trimmed = patch.documentation.trim()
    const docs = trimmed ? [bpmnFactory.create('bpmn:Documentation', { text: patch.documentation })] : []
    modeling.updateProperties(el, { documentation: docs })
  }
  return true
}

// ---------- Exportações no cliente (.bpmn, SVG, PNG) ----------

function downloadBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}

export async function exportDocBpmn(modeler: any, filename: string) {
  const { xml } = await modeler.saveXML({ format: true })
  downloadBlob(new Blob([xml], { type: 'application/xml' }), filename)
}

export async function exportDocSvg(modeler: any, filename: string) {
  const { svg } = await modeler.saveSVG()
  downloadBlob(new Blob([svg], { type: 'image/svg+xml;charset=utf-8' }), filename)
}

export async function exportDocPng(modeler: any, filename: string) {
  const { svg } = await modeler.saveSVG()
  const svgBlob = new Blob([svg], { type: 'image/svg+xml;charset=utf-8' })
  const url = URL.createObjectURL(svgBlob)
  try {
    const img = await new Promise<HTMLImageElement>((resolve, reject) => {
      const i = new Image()
      i.onload = () => resolve(i)
      i.onerror = () => reject(new Error('Falha ao converter SVG em imagem PNG.'))
      i.src = url
    })
    const scale = 2
    const w = Math.max(300, img.naturalWidth || 1200)
    const h = Math.max(200, img.naturalHeight || 700)
    const canvas = document.createElement('canvas')
    canvas.width = w * scale
    canvas.height = h * scale
    const ctx = canvas.getContext('2d')
    if (!ctx) throw new Error('Contexto 2D indisponível.')
    ctx.fillStyle = '#ffffff'
    ctx.fillRect(0, 0, canvas.width, canvas.height)
    ctx.scale(scale, scale)
    ctx.drawImage(img, 0, 0, w, h)
    const blob = await new Promise<Blob>((resolve, reject) => {
      canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('Falha ao gerar PNG.'))), 'image/png')
    })
    downloadBlob(blob, filename)
  } finally {
    URL.revokeObjectURL(url)
  }
}
