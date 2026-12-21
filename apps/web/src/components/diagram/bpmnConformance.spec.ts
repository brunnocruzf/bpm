// @ts-nocheck
/**
 * Auditoria técnica interna BPMN 2.0.2 (docs/compliance/BPMN_2.0.2_AUDIT_REPORT.md). Não é certificação OMG.
 *
 * Segundo consumidor: o XML gerado pela API (fixtures capturadas do BpmnGenerator) é lido pelo bpmn-moddle
 * (metamodelo BPMN 2.0 do bpmn.io, o mesmo do modelador). Verifica leitura sem avisos (elemento desconhecido
 * no namespace BPMN, referência não resolvida), e que exportar pelo modelador ("Exportar XML" usa saveXML)
 * preserva ids, tipos, extensões Flowable/Btech e o DI.
 */
import { describe, expect, it } from 'vitest'
import { BpmnModdle } from 'bpmn-moddle'
import approvalXml from './fixtures/aprovacao_frete_especial.bpmn?raw'
import for784Xml from './fixtures/for784_ocorrencia_ponto.bpmn?raw'
import homologationXml from './fixtures/homologacao_fornecedor.bpmn?raw'
import rejectedItemXml from './fixtures/item_reprovado_recebimento.bpmn?raw'
import { SAMPLE_DOC_XML } from '@/api/flowDocSample'

const FIXTURES: Record<string, string> = {
  item_reprovado_recebimento: rejectedItemXml,
  aprovacao_frete_especial: approvalXml,
  homologacao_fornecedor: homologationXml,
  for784_ocorrencia_ponto: for784Xml,
  documentacao_exemplo: SAMPLE_DOC_XML,
}

/** id → tipo, e caixas/waypoints do DI */
function signature(elementsById: Record<string, any>) {
  const types: Record<string, string> = {}
  const di: Record<string, string> = {}
  for (const [id, el] of Object.entries(elementsById)) {
    types[id] = el.$type
    if (el.$type === 'bpmndi:BPMNShape') di[id] = `${el.bpmnElement?.id}|${el.bounds.x},${el.bounds.y},${el.bounds.width},${el.bounds.height}`
    if (el.$type === 'bpmndi:BPMNEdge') di[id] = `${el.bpmnElement?.id}|${el.waypoint.map((p) => `${p.x},${p.y}`).join(';')}`
  }
  return { types, di }
}

const count = (xml: string, needle: string) => xml.split(needle).length - 1

describe('BPMN 2.0.2 — leitura e exportação por um segundo consumidor (bpmn-moddle)', () => {
  for (const [name, xml] of Object.entries(FIXTURES)) {
    it(`${name}: lê sem avisos e com DI para todo nó e fluxo`, async () => {
      const moddle = new BpmnModdle()
      const { rootElement, warnings, elementsById } = await moddle.fromXML(xml)
      expect(warnings.map((w) => w.message)).toEqual([])
      expect(rootElement.$type).toBe('bpmn:Definitions')
      const diTargets = new Set(Object.values(elementsById).filter((e: any) => e.$type?.startsWith('bpmndi:BPMN') && e.bpmnElement).map((e: any) => e.bpmnElement.id))
      const drawable = Object.values(elementsById).filter((e: any) => /^bpmn:(.*Event|.*Task|.*Gateway|SequenceFlow|Participant|Lane)$/.test(e.$type))
      for (const el of drawable) expect(diTargets.has(el.id), `DI para ${el.id}`).toBe(true)
    })

    it(`${name}: exportar e reler preserva ids, tipos, extensões e DI`, async () => {
      const moddle = new BpmnModdle()
      const first = await moddle.fromXML(xml)
      const { xml: exported } = await moddle.toXML(first.rootElement, { format: true })
      const second = await new BpmnModdle().fromXML(exported)
      expect(second.warnings).toEqual([])
      expect(signature(second.elementsById)).toEqual(signature(first.elementsById))
      for (const needle of ['<tmsa:stage', '<tmsa:condition>', 'flowable:candidateGroups=', 'flowable:formKey=', 'conditionExpression', 'flowable:type="external-worker"', 'documentation>']) {
        expect(count(exported, needle), `${needle} preservado`).toBe(count(xml, needle))
      }
    })
  }

})
