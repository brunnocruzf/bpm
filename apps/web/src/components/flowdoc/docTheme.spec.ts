import { afterEach, describe, expect, it, vi } from 'vitest'
import BpmnRenderer from 'bpmn-js/lib/draw/BpmnRenderer'
import { setDiagramReturnIds, TmsaBpmnRenderer } from '../diagram/theme'
import { DOC_CONNECTION_CLASSES, DOC_TASK_CLASSES, TmsaDocBpmnRenderer, docConnectionClass, docThemeModule } from './docTheme'

// Front-end 6 (N37): cores por tipo de tarefa e das ligações como no protótipo, só no editor de documentação.
// jsdom não desenha o SVG de verdade: aqui vale a tabela de classes (as cores estão em diagram.scss, sob `.dg-doc`, e
// foram conferidas ao vivo, medindo o estilo calculado de cada tipo).

const SVG_NS = 'http://www.w3.org/2000/svg'
const newGfx = () => document.createElementNS(SVG_NS, 'g')

type RendererClass = typeof TmsaBpmnRenderer

function drawShape(Renderer: RendererClass, shape: any, gfx: SVGElement = newGfx()) {
  vi.spyOn(BpmnRenderer.prototype, 'drawShape').mockImplementation(function (parentGfx: SVGElement) {
    const rect = document.createElementNS(SVG_NS, 'rect')
    parentGfx.appendChild(rect)
    return rect
  })
  const renderer = Object.create(Renderer.prototype)
  renderer.drawShape(gfx, shape)
  return gfx
}

function drawConnection(Renderer: RendererClass, connection: any, gfx: SVGElement = newGfx()) {
  vi.spyOn(BpmnRenderer.prototype, 'drawConnection').mockImplementation(function (parentGfx: SVGElement) {
    const path = document.createElementNS(SVG_NS, 'path')
    parentGfx.appendChild(path)
    return path
  })
  const renderer = Object.create(Renderer.prototype)
  renderer.drawConnection(gfx, connection)
  return gfx
}

const task = (type: string, extra: Record<string, unknown> = {}) => ({
  type: 'shape',
  businessObject: { $type: type, id: 'x', $parent: { flowElements: [] } },
  ...extra,
})

const flow = (type: string, source = 'bpmn:Task', target = 'bpmn:Task', targetExtra: Record<string, unknown> = {}, id = 'f1') => ({
  businessObject: { $type: type, id, sourceRef: { $type: source }, targetRef: { $type: target, ...targetExtra }, $parent: { flowElements: [] } },
  waypoints: [],
})

const classesOf = (gfx: SVGElement) => [...gfx.classList].sort()

afterEach(() => {
  vi.restoreAllMocks()
  setDiagramReturnIds([])
})

describe('tipos de tarefa → família de cor (editor de documentação)', () => {
  // tabela do ticket: os oito tipos novos
  it.each([
    // Pessoa (azul): a classe do tema compartilhado, reaproveitada
    ['bpmn:ManualTask', ['tm-bpmn-human', 'tm-bpmn-type-manual']],
    // Sistema (violeta)
    ['bpmn:ScriptTask', ['tm-bpmn-service', 'tm-bpmn-type-script']],
    ['bpmn:BusinessRuleTask', ['tm-bpmn-service', 'tm-bpmn-type-rule']],
    // Neutra
    ['bpmn:Task', ['tm-bpmn-task-neutral', 'tm-bpmn-type-task']],
    ['bpmn:SendTask', ['tm-bpmn-task-neutral', 'tm-bpmn-type-send']],
    ['bpmn:ReceiveTask', ['tm-bpmn-task-neutral', 'tm-bpmn-type-receive']],
    ['bpmn:SubProcess', ['tm-bpmn-task-neutral', 'tm-bpmn-type-subprocess']],
    ['bpmn:Transaction', ['tm-bpmn-task-neutral', 'tm-bpmn-type-transaction']],
    ['bpmn:AdHocSubProcess', ['tm-bpmn-task-neutral', 'tm-bpmn-type-adhoc']],
    ['bpmn:CallActivity', ['tm-bpmn-task-neutral', 'tm-bpmn-type-call']],
  ])('%s recebe a família certa', (type, expected) => {
    // recolhido: o subprocesso expandido tem a classe a mais (teste abaixo)
    const gfx = drawShape(TmsaDocBpmnRenderer, task(type, { collapsed: true }))
    expect(classesOf(gfx)).toEqual([...expected].sort())
  })

  it('a tabela cobre exatamente os oito tipos novos mais a tarefa genérica e os subprocessos do ticket (nada fora dela ganha família)', () => {
    expect(Object.keys(DOC_TASK_CLASSES).sort()).toEqual([
      'bpmn:AdHocSubProcess', 'bpmn:BusinessRuleTask', 'bpmn:CallActivity', 'bpmn:ManualTask', 'bpmn:ReceiveTask',
      'bpmn:ScriptTask', 'bpmn:SendTask', 'bpmn:SubProcess', 'bpmn:Task', 'bpmn:Transaction',
    ])
  })

  it('UserTask e ServiceTask continuam como estão: o tema compartilhado dá a classe, o do documento não acrescenta nada', () => {
    expect(classesOf(drawShape(TmsaDocBpmnRenderer, task('bpmn:UserTask')))).toEqual(['tm-bpmn-human'])
    expect(classesOf(drawShape(TmsaDocBpmnRenderer, task('bpmn:ServiceTask')))).toEqual(['tm-bpmn-service'])
  })

  it('eventos, gateways e raias não ganham família de tarefa', () => {
    for (const type of ['bpmn:StartEvent', 'bpmn:ExclusiveGateway', 'bpmn:ParallelGateway', 'bpmn:DataObjectReference', 'bpmn:TextAnnotation']) {
      const classes = classesOf(drawShape(TmsaDocBpmnRenderer, task(type)))
      expect(classes.filter((c) => c === 'tm-bpmn-task-neutral' || c.startsWith('tm-bpmn-type-'))).toEqual([])
    }
  })

  it('o rótulo de uma forma não ganha a família da tarefa', () => {
    const gfx = drawShape(TmsaDocBpmnRenderer, { type: 'label', businessObject: { $type: 'bpmn:Task', id: 'x', $parent: { flowElements: [] } } })
    expect(classesOf(gfx)).toEqual([])
  })
})

describe('subprocesso expandido', () => {
  it.each(['bpmn:SubProcess', 'bpmn:Transaction', 'bpmn:AdHocSubProcess'])('%s expandido ganha tm-bpmn-sub-expanded (fundo quase branco); recolhido não', (type) => {
    expect(classesOf(drawShape(TmsaDocBpmnRenderer, task(type, { collapsed: false })))).toContain('tm-bpmn-sub-expanded')
    expect(classesOf(drawShape(TmsaDocBpmnRenderer, task(type, { collapsed: true })))).not.toContain('tm-bpmn-sub-expanded')
    // sem a propriedade (o bpmn-js só marca `collapsed` quando recolhido): é expandido
    expect(classesOf(drawShape(TmsaDocBpmnRenderer, task(type)))).toContain('tm-bpmn-sub-expanded')
  })

  it('a atividade chamada e as tarefas nunca são "expandidas"', () => {
    for (const type of ['bpmn:CallActivity', 'bpmn:Task', 'bpmn:SendTask', 'bpmn:UserTask']) {
      expect(classesOf(drawShape(TmsaDocBpmnRenderer, task(type)))).not.toContain('tm-bpmn-sub-expanded')
    }
  })

  it('ao recolher e expandir o mesmo grupo (o bpmn-js reaproveita o grupo ao redesenhar) a classe acompanha', () => {
    const gfx = newGfx()
    drawShape(TmsaDocBpmnRenderer, task('bpmn:SubProcess', { collapsed: false }), gfx)
    expect(gfx.classList.contains('tm-bpmn-sub-expanded')).toBe(true)
    drawShape(TmsaDocBpmnRenderer, task('bpmn:SubProcess', { collapsed: true }), gfx)
    expect(gfx.classList.contains('tm-bpmn-sub-expanded')).toBe(false)
    drawShape(TmsaDocBpmnRenderer, task('bpmn:SubProcess', { collapsed: false }), gfx)
    expect(gfx.classList.contains('tm-bpmn-sub-expanded')).toBe(true)
  })
})

describe('o tema compartilhado NÃO muda (editor executável, acompanhamento e Comparação de revisões)', () => {
  it('os tipos novos não ganham nenhuma classe de família no TmsaBpmnRenderer', () => {
    for (const type of Object.keys(DOC_TASK_CLASSES)) {
      const classes = classesOf(drawShape(TmsaBpmnRenderer, task(type)))
      expect(classes, type).toEqual([])
    }
  })

  it('UserTask e ServiceTask seguem com as classes de sempre no tema compartilhado', () => {
    expect(classesOf(drawShape(TmsaBpmnRenderer, task('bpmn:UserTask')))).toEqual(['tm-bpmn-human'])
    expect(classesOf(drawShape(TmsaBpmnRenderer, task('bpmn:ServiceTask')))).toEqual(['tm-bpmn-service'])
  })

  it('as ligações também não ganham as classes do editor de documentação', () => {
    for (const type of ['bpmn:SequenceFlow', 'bpmn:MessageFlow', 'bpmn:Association', 'bpmn:DataOutputAssociation']) {
      const classes = classesOf(drawConnection(TmsaBpmnRenderer, flow(type)))
      expect(classes.filter((c) => c.startsWith('tm-bpmn-doc-')), type).toEqual([])
    }
  })
})

describe('ligações do editor de documentação', () => {
  it('sequência comum: classe de ligação cinza', () => {
    expect(classesOf(drawConnection(TmsaDocBpmnRenderer, flow('bpmn:SequenceFlow')))).toEqual(['tm-bpmn-doc-flow'])
  })

  it('sequência que sai de gateway (condicional ou padrão) também é cinza', () => {
    const classes = classesOf(drawConnection(TmsaDocBpmnRenderer, flow('bpmn:SequenceFlow', 'bpmn:ExclusiveGateway')))
    expect(classes).toContain('tm-bpmn-doc-flow')
    expect(classes).toContain('tm-bpmn-gateway-flow')
  })

  it('mensagem e associações têm as suas classes (traço e tracejado próprios)', () => {
    expect(classesOf(drawConnection(TmsaDocBpmnRenderer, flow('bpmn:MessageFlow')))).toEqual(['tm-bpmn-doc-message'])
    for (const type of ['bpmn:Association', 'bpmn:DataInputAssociation', 'bpmn:DataOutputAssociation']) {
      expect(classesOf(drawConnection(TmsaDocBpmnRenderer, flow(type))), type).toEqual(['tm-bpmn-doc-assoc'])
    }
  })

  it('as exceções do tema ganham do cinza e ficam como estão: retorno, fim negativo e fim concluído', () => {
    // retorno (ids vindos do fluxo executável)
    setDiagramReturnIds(['ret'])
    const ret = classesOf(drawConnection(TmsaDocBpmnRenderer, flow('bpmn:SequenceFlow', 'bpmn:Task', 'bpmn:Task', {}, 'ret')))
    expect(ret).toContain('tm-bpmn-return')
    expect(ret).not.toContain('tm-bpmn-doc-flow')
    setDiagramReturnIds([])
    // fim negativo
    const negative = classesOf(drawConnection(TmsaDocBpmnRenderer, flow('bpmn:SequenceFlow', 'bpmn:Task', 'bpmn:EndEvent', { $attrs: { 'tmsa:result': 'reprovado' } })))
    expect(negative).toContain('tm-bpmn-negative-flow')
    expect(negative).not.toContain('tm-bpmn-doc-flow')
    // fim concluído (o resultado padrão de um fim é "concluído")
    const positive = classesOf(drawConnection(TmsaDocBpmnRenderer, flow('bpmn:SequenceFlow', 'bpmn:Task', 'bpmn:EndEvent')))
    expect(positive).toContain('tm-bpmn-positive-flow')
    expect(positive).not.toContain('tm-bpmn-doc-flow')
  })

  it('ao redesenhar o mesmo grupo, a classe acompanha o destino: religar a um fim tira o cinza', () => {
    const gfx = newGfx()
    drawConnection(TmsaDocBpmnRenderer, flow('bpmn:SequenceFlow'), gfx)
    expect(gfx.classList.contains('tm-bpmn-doc-flow')).toBe(true)
    drawConnection(TmsaDocBpmnRenderer, flow('bpmn:SequenceFlow', 'bpmn:Task', 'bpmn:EndEvent'), gfx)
    expect(gfx.classList.contains('tm-bpmn-doc-flow')).toBe(false)
    expect(gfx.classList.contains('tm-bpmn-positive-flow')).toBe(true)
  })

  it('docConnectionClass: tipos que não são ligação do diagrama não ganham classe', () => {
    const none = { contains: () => false }
    expect(docConnectionClass('bpmn:SequenceFlow', none)).toBe(DOC_CONNECTION_CLASSES.flow)
    expect(docConnectionClass('bpmn:MessageFlow', none)).toBe(DOC_CONNECTION_CLASSES.message)
    expect(docConnectionClass('bpmn:Association', none)).toBe(DOC_CONNECTION_CLASSES.association)
    expect(docConnectionClass('bpmn:Task', none)).toBeNull()
    expect(docConnectionClass(undefined, none)).toBeNull()
  })
})

describe('módulo do bpmn-js do editor de documentação', () => {
  it('registra o renderer do documento no lugar do compartilhado, com a mesma injeção de dependências', () => {
    expect(docThemeModule.bpmnRenderer).toEqual(['type', TmsaDocBpmnRenderer])
    expect(TmsaDocBpmnRenderer.$inject).toEqual(BpmnRenderer.$inject)
    expect(TmsaDocBpmnRenderer.prototype).toBeInstanceOf(TmsaBpmnRenderer)
  })
})
