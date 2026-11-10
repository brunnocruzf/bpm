// @ts-nocheck
import { describe, expect, it } from 'vitest'
import { BpmnModdle } from 'bpmn-moddle'
import { calculateDiagramLayout } from './layout'
import { layoutInputFromDefinitions } from './model'
import approvalXml from './fixtures/aprovacao_frete_especial.bpmn?raw'
import for784Xml from './fixtures/for784_ocorrencia_ponto.bpmn?raw'
import homologationXml from './fixtures/homologacao_fornecedor.bpmn?raw'
import rejectedItemXml from './fixtures/item_reprovado_recebimento.bpmn?raw'

const fixtures = [
  ['aprovacao_frete_especial', approvalXml, { shapes: 4, edges: 3, overlaps: 0, crossings: 0 }],
  ['for784_ocorrencia_ponto', for784Xml, { shapes: 19, edges: 25, overlaps: 0, crossings: 7 }],
  ['homologacao_fornecedor', homologationXml, { shapes: 6, edges: 5, overlaps: 0, crossings: 0 }],
  ['item_reprovado_recebimento', rejectedItemXml, { shapes: 42, edges: 53, overlaps: 1, crossings: 16 }],
] as const

type Segment = { flow: any; x1: number; y1: number; x2: number; y2: number }

function segments(layout: any): Segment[] {
  return layout.flows.flatMap((flow: any) => flow.points.slice(1).map((point: number[], index: number) => ({
    flow,
    x1: flow.points[index][0], y1: flow.points[index][1], x2: point[0], y2: point[1],
  })))
}

function measure(layout: any) {
  const parts = segments(layout)
  let linesOverShapes = 0
  let overlaps = 0
  let crossings = 0
  const overlapPairs = new Set<string>()

  for (const segment of parts) {
    for (const shape of layout.shapes) {
      if (shape.key === segment.flow.src || shape.key === segment.flow.tgt) continue
      const x1 = shape.x + 2; const x2 = shape.x + shape.w - 2
      const y1 = shape.y + 2; const y2 = shape.y + shape.h - 2
      const hit = segment.y1 === segment.y2
        ? segment.y1 > y1 && segment.y1 < y2 && Math.max(segment.x1, segment.x2) > x1 && Math.min(segment.x1, segment.x2) < x2
        : segment.x1 > x1 && segment.x1 < x2 && Math.max(segment.y1, segment.y2) > y1 && Math.min(segment.y1, segment.y2) < y2
      if (hit) linesOverShapes++
    }
  }

  for (let i = 0; i < parts.length; i++) for (let j = i + 1; j < parts.length; j++) {
    const a = parts[i]; const b = parts[j]
    const ah = a.y1 === a.y2; const bh = b.y1 === b.y2
    let overlap = 0
    if (ah && bh && Math.abs(a.y1 - b.y1) < 3) {
      overlap = Math.min(Math.max(a.x1, a.x2), Math.max(b.x1, b.x2)) - Math.max(Math.min(a.x1, a.x2), Math.min(b.x1, b.x2))
    } else if (!ah && !bh && Math.abs(a.x1 - b.x1) < 3) {
      overlap = Math.min(Math.max(a.y1, a.y2), Math.max(b.y1, b.y2)) - Math.max(Math.min(a.y1, a.y2), Math.min(b.y1, b.y2))
    } else if (ah && !bh && b.x1 > Math.min(a.x1, a.x2) && b.x1 < Math.max(a.x1, a.x2) && a.y1 > Math.min(b.y1, b.y2) && a.y1 < Math.max(b.y1, b.y2)) crossings++
    else if (!ah && bh && a.x1 > Math.min(b.x1, b.x2) && a.x1 < Math.max(b.x1, b.x2) && b.y1 > Math.min(a.y1, a.y2) && b.y1 < Math.max(a.y1, a.y2)) crossings++

    if (overlap > 1 && a.flow.tgt !== b.flow.tgt) {
      overlaps++
      overlapPairs.add([a.flow.id, b.flow.id].sort().join('|'))
    }
  }

  return { linesOverShapes, overlaps, crossings, overlapPairs }
}

function labelCollisions(layout: any) {
  const labels = [
    ...layout.shapes.filter((shape: any) => shape.label).map((shape: any) => ({ ...shape.label, id: shape.key })),
    ...layout.flows.filter((flow: any) => flow.labelBox).map((flow: any) => ({ ...flow.labelBox, id: flow.id })),
  ]
  let shapeHits = 0
  let labelHits = 0
  const intersects = (label: any, shape: any) => {
    if (shape.type !== 'exclusive_gateway' && shape.type !== 'parallel_gateway') {
      return label.x < shape.x + shape.w && label.x + label.width > shape.x && label.y < shape.y + shape.h && label.y + label.height > shape.y
    }
    const radius = shape.w / 2 + 3
    const inDiamond = (x: number, y: number) => Math.abs(x - shape.cx) + Math.abs(y - shape.cy) < radius
    const corners = [[label.x, label.y], [label.x + label.width, label.y], [label.x, label.y + label.height], [label.x + label.width, label.y + label.height]]
    if (corners.some(([x, y]) => inDiamond(x, y))) return true
    const vertices = [[shape.cx, shape.cy - radius], [shape.cx + radius, shape.cy], [shape.cx, shape.cy + radius], [shape.cx - radius, shape.cy]]
    if (vertices.some(([x, y]) => x > label.x && x < label.x + label.width && y > label.y && y < label.y + label.height)) return true
    for (let index = 0; index < vertices.length; index++) {
      const [ax, ay] = vertices[index]
      const [bx, by] = vertices[(index + 1) % vertices.length]
      for (let step = 1; step < 10; step++) {
        const ratio = step / 10
        const x = ax + (bx - ax) * ratio
        const y = ay + (by - ay) * ratio
        if (x > label.x && x < label.x + label.width && y > label.y && y < label.y + label.height) return true
      }
    }
    return false
  }
  for (const label of labels) {
    for (const shape of layout.shapes) {
      if (intersects(label, shape)) shapeHits++
    }
  }
  for (let i = 0; i < labels.length; i++) for (let j = i + 1; j < labels.length; j++) {
    if (labels[i].x < labels[j].x + labels[j].width && labels[i].x + labels[i].width > labels[j].x && labels[i].y < labels[j].y + labels[j].height && labels[i].y + labels[i].height > labels[j].y) labelHits++
  }
  return { shapeHits, labelHits }
}

async function layoutFromXml(xml: string) {
  const moddle = new BpmnModdle()
  const { rootElement } = await moddle.fromXML(xml)
  return calculateDiagramLayout(layoutInputFromDefinitions(rootElement))
}

describe('BPMN diagram layout', () => {
  it.each(fixtures)('%s meets the approved geometry limits', async (_name, xml, expected) => {
    const layout = await layoutFromXml(xml)
    const metrics = measure(layout)
    expect(layout.shapes).toHaveLength(expected.shapes)
    expect(layout.flows).toHaveLength(expected.edges)
    expect(metrics.linesOverShapes).toBe(0)
    expect(metrics.overlaps).toBe(expected.overlaps)
    expect(metrics.crossings).toBeLessThanOrEqual(expected.crossings)
    expect(labelCollisions(layout)).toMatchObject({ shapeHits: 0, labelHits: 0 })

    if (_name === 'item_reprovado_recebimento') {
      const pair = [...metrics.overlapPairs][0].split('|')
      const shared = layout.flows.filter((flow: any) => pair.includes(flow.id))
      expect(shared).toHaveLength(2)
      expect(shared[0].src).toBe(shared[1].src)
      expect(layout.flows.filter((flow: any) => flow.src === shared[0].src)).toHaveLength(4)
    }

    if (_name === 'for784_ocorrencia_ponto') {
      const returns = layout.flows.filter((flow: any) => flow.ret)
      expect(returns).toHaveLength(3)
      expect(layout.shapes.find((shape: any) => shape.key === 'fim_reprovado')?.result).toBe('reprovado')
      expect(layout.shapes.find((shape: any) => shape.key === 'aprovar_gestor')?.sla).toBe(1)
      expect(layout.shapes.find((shape: any) => shape.name === 'Aprovar Registro de Ponto — Gestor').x)
        .toBeLessThan(layout.shapes.find((shape: any) => shape.name === 'Aprovar Registro de Ponto — RH').x)
    }
  })

  it('returns the same result for identical XML and fixed trials', async () => {
    const first = await layoutFromXml(for784Xml)
    const second = await layoutFromXml(for784Xml)
    expect(JSON.stringify(first)).toBe(JSON.stringify(second))
  })
})
