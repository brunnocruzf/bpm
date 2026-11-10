// @ts-nocheck
import { describe, expect, it } from 'vitest'
import { BpmnModdle } from 'bpmn-moddle'
import { applyLayoutToDefinitions, layoutInputFromDefinitions } from './model'
import { calculateDiagramLayout } from './layout'
import for784Xml from './fixtures/for784_ocorrencia_ponto.bpmn?raw'

describe('BPMN model adapter', () => {
  it('extracts semantic data and rewrites DI without changing the process', async () => {
    const moddle = new BpmnModdle()
    const { rootElement: definitions } = await moddle.fromXML(for784Xml)
    const input = layoutInputFromDefinitions(definitions)
    expect(input.stages.find((stage) => stage.key === 'aprovar_gestor')?.sla).toBe(1)
    expect(input.flows.some((flow) => flow.default)).toBe(true)
    const layout = calculateDiagramLayout(input)
    const beforeFlows = input.flows.map((flow) => flow.id)

    applyLayoutToDefinitions(definitions, moddle, layout)
    const { xml } = await moddle.toXML(definitions, { format: true })
    const { rootElement: roundTrip } = await moddle.fromXML(xml)
    const process = roundTrip.rootElements.find((item) => item.$type === 'bpmn:Process')
    const plane = roundTrip.diagrams[0].plane
    const diagrams = plane.planeElement
    const shape = diagrams.find((element) => element.bpmnElement?.id === 'aprovar_gestor')
    const flow = diagrams.find((element) => element.bpmnElement?.id === beforeFlows[0])

    expect(process.flowElements.filter((element) => element.$type === 'bpmn:SequenceFlow').map((element) => element.id)).toEqual(beforeFlows)
    expect(shape.bounds.width).toBe(140)
    expect(shape.bounds.height).toBe(72)
    expect(flow.waypoint.length).toBeGreaterThanOrEqual(2)
    expect(diagrams.some((element) => element.$type === 'bpmndi:BPMNShape' && element.bpmnElement?.$type === 'bpmn:Lane')).toBe(true)
  })
})
