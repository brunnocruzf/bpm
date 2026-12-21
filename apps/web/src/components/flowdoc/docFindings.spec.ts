import { describe, expect, it } from 'vitest'
import { mockValidate } from '@/api/flowDocMockValidator'
import { findingText, findingTypeLabel } from './docFindings'
import type { DocProfile, Finding } from './types'

const finding = (over: Partial<Finding>): Finding => ({
  code: 'activity_description_missing', message: 'Descrição obrigatória', elementId: 'Task_1', elementName: null, elementType: null, field: null, ...over,
})

describe('Texto dos achados da validação (N37, pedido do Designer)', () => {
  it('com nome: mensagem · “nome”', () => {
    expect(findingText(finding({ elementName: 'Aprovar compra', elementType: 'userTask', elementTypeLabel: 'Tarefa de usuário' }))).toBe('Descrição obrigatória · “Aprovar compra”')
  })

  it('sem nome: mensagem · rótulo do tipo (o do servidor, ou o que a tela já conhece)', () => {
    const unnamed = { code: 'element_unnamed', message: 'Elemento sem nome', elementId: 'End_1', elementName: null }
    expect(findingText(finding({ ...unnamed, elementType: 'endEvent', elementTypeLabel: 'Evento de fim' }))).toBe('Elemento sem nome · Evento de fim')
    // API antiga ou simulação: sem elementTypeLabel, usa o mapa da tela, com ou sem prefixo bpmn:
    expect(findingText(finding({ ...unnamed, elementType: 'endEvent' }))).toBe('Elemento sem nome · Evento de fim')
    expect(findingText(finding({ ...unnamed, elementType: 'bpmn:IntermediateCatchEvent' }))).toBe('Elemento sem nome · Evento intermediário (captura)')
    expect(findingText(finding({ ...unnamed, elementType: 'intermediateThrowEvent' }))).toBe('Elemento sem nome · Evento intermediário (disparo)')
  })

  it('nome só com espaços conta como sem nome; tipo desconhecido nunca vaza o identificador', () => {
    expect(findingText(finding({ elementName: '   ', elementType: 'userTask' }))).toBe('Descrição obrigatória · Tarefa de usuário')
    expect(findingText(finding({ elementName: null, elementType: 'algoNovoDoBpmnJs' }))).toBe('Descrição obrigatória')
    expect(findingTypeLabel({ elementType: 'algoNovoDoBpmnJs' })).toBeNull()
  })

  it('sem elemento: só a mensagem', () => {
    expect(findingText(finding({ code: 'scope_missing', message: 'Escopo obrigatório', elementId: null }))).toBe('Escopo obrigatório')
  })

  it('saída de decisão sem rótulo: o servidor manda "Origem → Destino" como nome', () => {
    expect(findingText(finding({ code: 'gateway_exit_unlabeled', message: 'Saída da decisão sem rótulo', elementId: 'F3', elementName: 'Valor acima de R$ 10 mil? → Aprovar compra', elementType: 'sequenceFlow' })))
      .toBe('Saída da decisão sem rótulo · “Valor acima de R$ 10 mil? → Aprovar compra”')
  })
})

describe('Validador simulado = textos e campos do servidor (FlowDocValidator)', () => {
  const profile = (over: Partial<DocProfile> = {}): DocProfile => ({
    objective: '', scope: '', trigger: '', outputs: '', involvedAreas: [], systems: [], rules: '', kpis: '', risks: [], glossary: [], related: [],
    executableKey: null, mapping: null, code: null, nextReviewOn: null, tags: [], ...over,
  })
  const XML = `<?xml version="1.0" encoding="UTF-8"?>
<bpmn:definitions xmlns:bpmn="http://www.omg.org/spec/BPMN/20100524/MODEL" id="D" targetNamespace="x">
  <bpmn:process id="P" isExecutable="false">
    <bpmn:startEvent id="Start_1"><bpmn:outgoing>F1</bpmn:outgoing></bpmn:startEvent>
    <bpmn:userTask id="Task_1" name="Conferir pedido"><bpmn:incoming>F1</bpmn:incoming><bpmn:outgoing>F2</bpmn:outgoing></bpmn:userTask>
    <bpmn:userTask id="Task_2"><bpmn:incoming>F3</bpmn:incoming></bpmn:userTask>
    <bpmn:exclusiveGateway id="Gw_1" name="Valor alto?"><bpmn:incoming>F2</bpmn:incoming><bpmn:outgoing>F3</bpmn:outgoing><bpmn:outgoing>F4</bpmn:outgoing></bpmn:exclusiveGateway>
    <bpmn:endEvent id="End_1"><bpmn:incoming>F4</bpmn:incoming></bpmn:endEvent>
    <bpmn:task id="Solta" name="Solta"/>
    <bpmn:sequenceFlow id="F1" sourceRef="Start_1" targetRef="Task_1"/>
    <bpmn:sequenceFlow id="F2" sourceRef="Task_1" targetRef="Gw_1"/>
    <bpmn:sequenceFlow id="F3" sourceRef="Gw_1" targetRef="Task_2"/>
    <bpmn:sequenceFlow id="F4" sourceRef="Gw_1" targetRef="End_1" name="Não"/>
  </bpmn:process>
</bpmn:definitions>`

  it('bloqueios do fluxo: mensagens da API, sem nome embutido', () => {
    const v = mockValidate(XML, profile(), {}, false, [])
    expect(v.blockers.filter((b) => !b.elementId).map((b) => [b.code, b.message])).toEqual([
      ['objective_missing', 'Objetivo do processo obrigatório'],
      ['scope_missing', 'Escopo obrigatório'],
      ['owner_missing', 'Dono do processo obrigatório'],
    ])
    // duas atividades sem descrição viram duas linhas diferentes, cada uma com o nome (ou o tipo) do elemento
    const desc = v.blockers.filter((b) => b.code === 'activity_description_missing')
    expect(desc.map((b) => b.message)).toEqual(['Descrição obrigatória', 'Descrição obrigatória', 'Descrição obrigatória'])
    expect(desc.map(findingText)).toEqual([
      'Descrição obrigatória · “Conferir pedido”',
      'Descrição obrigatória · Tarefa de usuário',
      'Descrição obrigatória · “Solta”',
    ])
  })

  it('avisos: Elemento sem nome / sem ligação, critério e saída sem rótulo (com Origem → Destino)', () => {
    const v = mockValidate(XML, profile({ objective: 'x', scope: 'y' }), {}, true, [{ elementId: 'Old_1', name: 'Conferir boleto', type: 'userTask', removedAt: '2026-12-18T10:00:00Z', element: {} }])
    const byCode = (c: string) => v.warnings.filter((w) => w.code === c)
    // ordem do XML: início, tarefa, fim. Os três têm a mesma mensagem e ainda assim linhas diferentes na tela.
    expect(byCode('element_unnamed').map(findingText)).toEqual([
      'Elemento sem nome · Evento de início',
      'Elemento sem nome · Tarefa de usuário',
      'Elemento sem nome · Evento de fim',
    ])
    expect(byCode('node_unlinked').map(findingText)).toEqual(['Elemento sem ligação · “Solta”'])
    expect(byCode('gateway_criterion_missing').map(findingText)).toEqual(['Critério da decisão não informado · “Valor alto?”'])
    // a saída sem rótulo não tem nome próprio: "Origem → Destino", com o rótulo do tipo na ponta sem nome
    expect(byCode('gateway_exit_unlabeled').map(findingText)).toEqual(['Saída da decisão sem rótulo · “Valor alto? → Tarefa de usuário”'])
    expect(byCode('doc_orphan').map(findingText)).toEqual(['Documentação sem elemento · “Conferir boleto”'])
    // nenhum texto antigo
    const all = [...v.blockers, ...v.warnings].map((f) => f.message).join('|')
    for (const old of ['não preenchido', 'Atividade sem nome', 'Gateway sem nome', 'sem ligações', 'Saída sem rótulo']) expect(all).not.toContain(old)
  })
})
