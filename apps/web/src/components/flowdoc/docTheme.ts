import BpmnRenderer from 'bpmn-js/lib/draw/BpmnRenderer'
import { TmsaBpmnRenderer } from '../diagram/theme'

/**
 * Tema do diagrama do editor de documentação (Front-end 6, N37): cor por tipo de tarefa e ligações em cinza-azulado,
 * como no protótipo (protótipo de design da hmg, docs/design/documentacao-de-fluxos/assets/doc.js — fora da demo: FAM, NEUTRAL e o traço das ligações).
 *
 * O tema compartilhado (`../diagram/theme.ts`) só dá cor à tarefa de usuário (azul) e à de serviço (violeta); o resto
 * cai no traço preto do bpmn-js. Este renderer só ACRESCENTA classes, e só o editor de documentação o registra: o
 * editor de fluxos executáveis, o acompanhamento e a Comparação de revisões seguem com o tema compartilhado. As
 * cores em si estão em `diagram.scss`, sob `.dg-doc` (a classe do cartão do editor de documentação).
 *
 * Famílias (a cor vem das classes que já existem; a neutra é nova):
 *  - Pessoa (azul), `tm-bpmn-human`: UserTask (já era) e ManualTask;
 *  - Sistema (violeta), `tm-bpmn-service`: ServiceTask (já era), ScriptTask e BusinessRuleTask;
 *  - Neutra, `tm-bpmn-task-neutral`: Task, SendTask, ReceiveTask, SubProcess, Transaction, AdHocSubProcess e CallActivity.
 * A classe `tm-bpmn-type-*` diz qual é o tipo, porque o ícone de cada um é desenhado de um jeito (preenchido, de linha,
 * em dois traços) e o CSS precisa acertar cada um.
 */
export const DOC_TASK_CLASSES: Record<string, string[]> = {
  'bpmn:ManualTask': ['tm-bpmn-human', 'tm-bpmn-type-manual'],
  'bpmn:ScriptTask': ['tm-bpmn-service', 'tm-bpmn-type-script'],
  'bpmn:BusinessRuleTask': ['tm-bpmn-service', 'tm-bpmn-type-rule'],
  'bpmn:Task': ['tm-bpmn-task-neutral', 'tm-bpmn-type-task'],
  'bpmn:SendTask': ['tm-bpmn-task-neutral', 'tm-bpmn-type-send'],
  'bpmn:ReceiveTask': ['tm-bpmn-task-neutral', 'tm-bpmn-type-receive'],
  'bpmn:SubProcess': ['tm-bpmn-task-neutral', 'tm-bpmn-type-subprocess'],
  'bpmn:Transaction': ['tm-bpmn-task-neutral', 'tm-bpmn-type-transaction'],
  'bpmn:AdHocSubProcess': ['tm-bpmn-task-neutral', 'tm-bpmn-type-adhoc'],
  'bpmn:CallActivity': ['tm-bpmn-task-neutral', 'tm-bpmn-type-call'],
}

/** Subprocessos que podem estar expandidos (o expandido tem fundo quase branco, o recolhido é branco). */
const EXPANDABLE = new Set(['bpmn:SubProcess', 'bpmn:Transaction', 'bpmn:AdHocSubProcess'])

/** Ligações cuja cor já é uma exceção do tema (retorno, fim negativo, fim concluído): ficam como estão. */
const EXCEPTION_FLOWS = ['tm-bpmn-return', 'tm-bpmn-negative-flow', 'tm-bpmn-positive-flow']

export const DOC_CONNECTION_CLASSES = {
  flow: 'tm-bpmn-doc-flow',
  message: 'tm-bpmn-doc-message',
  association: 'tm-bpmn-doc-assoc',
} as const

const ASSOCIATIONS = new Set(['bpmn:Association', 'bpmn:DataInputAssociation', 'bpmn:DataOutputAssociation'])

/** Classe de ligação do editor de documentação para um tipo BPMN (e se a ligação já tem cor de exceção). */
export function docConnectionClass(type: string | undefined, classList: { contains(name: string): boolean }): string | null {
  if (type === 'bpmn:SequenceFlow') return EXCEPTION_FLOWS.some((name) => classList.contains(name)) ? null : DOC_CONNECTION_CLASSES.flow
  if (type === 'bpmn:MessageFlow') return DOC_CONNECTION_CLASSES.message
  if (type && ASSOCIATIONS.has(type)) return DOC_CONNECTION_CLASSES.association
  return null
}

export class TmsaDocBpmnRenderer extends TmsaBpmnRenderer {
  drawShape(parentGfx: SVGElement, shape: any, attrs?: any) {
    const gfx = super.drawShape(parentGfx, shape, attrs)
    // rótulos de forma e de ligação não ganham a família: só a forma da tarefa
    if (shape?.type === 'label') return gfx
    const type: string | undefined = shape?.businessObject?.$type
    for (const name of (type && DOC_TASK_CLASSES[type]) || []) parentGfx.classList.add(name)
    // o bpmn-js reaproveita o grupo ao redesenhar: recolher ou expandir um subprocesso troca esta classe (o tipo, não)
    parentGfx.classList.toggle('tm-bpmn-sub-expanded', !!type && EXPANDABLE.has(type) && shape.collapsed !== true)
    return gfx
  }

  drawConnection(parentGfx: SVGElement, connection: any, attrs?: any) {
    const gfx = super.drawConnection(parentGfx, connection, attrs)
    const mine = Object.values(DOC_CONNECTION_CLASSES) as string[]
    const wanted = docConnectionClass(connection?.businessObject?.$type, parentGfx.classList)
    for (const name of mine) parentGfx.classList.toggle(name, name === wanted)
    return gfx
  }
}

TmsaDocBpmnRenderer.$inject = BpmnRenderer.$inject

/** Módulo do bpmn-js do editor de documentação: no lugar do `diagramThemeModule` compartilhado. */
export const docThemeModule = {
  bpmnRenderer: ['type', TmsaDocBpmnRenderer],
}
