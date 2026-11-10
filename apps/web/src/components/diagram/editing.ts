import RuleProvider from 'diagram-js/lib/features/rules/RuleProvider.js'
import type { GlyphKind } from './interactions'

/** Os 7 elementos que o BPM executa. A paleta, o menu de troca de tipo e o menu de contexto oferecem só estes. */
export const ELEMENT_TYPES: { id: string; type: string; label: string; glyph: GlyphKind; eventDefinitionType?: string }[] = [
  { id: 'start', type: 'bpmn:StartEvent', label: 'Início', glyph: 'start' },
  { id: 'user-task', type: 'bpmn:UserTask', label: 'Tarefa humana', glyph: 'human' },
  { id: 'service-task', type: 'bpmn:ServiceTask', label: 'Integração', glyph: 'service' },
  { id: 'exclusive-gateway', type: 'bpmn:ExclusiveGateway', label: 'Decisão', glyph: 'decision' },
  { id: 'parallel-gateway', type: 'bpmn:ParallelGateway', label: 'Caminhos paralelos', glyph: 'parallel' },
  { id: 'timer', type: 'bpmn:IntermediateCatchEvent', label: 'Timer', glyph: 'timer', eventDefinitionType: 'bpmn:TimerEventDefinition' },
  { id: 'end', type: 'bpmn:EndEvent', label: 'Fim', glyph: 'positive' },
]

export const TOOLS = [
  { key: 'hand-tool', toolName: 'hand', label: 'Mover a tela', icon: 'bpmn-icon-hand-tool' },
  { key: 'lasso-tool', toolName: 'lasso', label: 'Selecionar vários', icon: 'bpmn-icon-lasso-tool' },
  { key: 'space-tool', toolName: 'space', label: 'Abrir espaço', icon: 'bpmn-icon-space-tool' },
  { key: 'global-connect-tool', toolName: 'global-connect', label: 'Ligar etapas', icon: 'bpmn-icon-connection-multi' },
] as const

export interface PaletteItem {
  group: 'tools' | 'create'
  title: string
  label: string
  toolName?: string
  glyph?: GlyphKind
  icon?: string
  action: { click: (event: Event) => void; dragstart: (event: Event) => void }
}

/** Paleta restrita: 4 ferramentas e os 7 elementos. A paleta padrão do bpmn-js fica escondida; a tela desenha esta com nomes. */
export class TmsaPaletteProvider {
  static $inject = ['palette', 'create', 'elementFactory', 'spaceTool', 'lassoTool', 'handTool', 'globalConnect']

  private create: any
  private elementFactory: any
  private spaceTool: any
  private lassoTool: any
  private handTool: any
  private globalConnect: any

  constructor(palette: any, create: any, elementFactory: any, spaceTool: any, lassoTool: any, handTool: any, globalConnect: any) {
    this.create = create
    this.elementFactory = elementFactory
    this.spaceTool = spaceTool
    this.lassoTool = lassoTool
    this.handTool = handTool
    this.globalConnect = globalConnect
    palette.registerProvider(this)
  }

  getPaletteEntries(): Record<string, PaletteItem> {
    const entries: Record<string, PaletteItem> = {}
    const run = (fn: (event: Event) => void) => ({ click: fn, dragstart: fn })
    const tools: Record<string, (event: Event) => void> = {
      'hand-tool': (e) => this.handTool.activateHand(e),
      'lasso-tool': (e) => this.lassoTool.activateSelection(e),
      'space-tool': (e) => this.spaceTool.activateSelection(e),
      'global-connect-tool': (e) => this.globalConnect.start(e),
    }
    for (const tool of TOOLS) {
      entries[tool.key] = { group: 'tools', title: tool.label, label: tool.label, toolName: tool.toolName, icon: tool.icon, action: run(tools[tool.key]) }
    }
    for (const item of ELEMENT_TYPES) {
      entries[`create.${item.id}`] = {
        group: 'create', title: item.label, label: item.label, glyph: item.glyph,
        action: run((event) => this.create.start(event, this.createShape(item))),
      }
    }
    return entries
  }

  createShape(item: (typeof ELEMENT_TYPES)[number]) {
    return this.elementFactory.createShape({ type: item.type, ...(item.eventDefinitionType ? { eventDefinitionType: item.eventDefinitionType } : {}) })
  }
}

const ALLOWED_CONTEXT_PAD = new Set(['replace', 'delete', 'connect', 'lane-insert-above', 'lane-divide-two', 'lane-divide-three', 'lane-insert-below', 'append.end-event', 'append.gateway'])
export const ALLOWED_REPLACE = new Set(['replace-with-user-task', 'replace-with-service-task', 'replace-with-exclusive-gateway', 'replace-with-parallel-gateway', 'replace-with-none-start', 'replace-with-none-end', 'replace-with-timer-intermediate-catch'])

const only = (allowed: Set<string>) => (entries: Record<string, any>) => Object.fromEntries(Object.entries(entries).filter(([key]) => allowed.has(key)))

/** Menu de contexto: troca de tipo só entre os 7; além deles ficam excluir, ligar e as ações de raia. */
export class TmsaContextPadFilter {
  static $inject = ['contextPad']
  constructor(contextPad: any) { contextPad.registerProvider(500, this) }
  // nada sai de um Fim: o Fim não oferece a seta de ligar
  getContextPadEntries(element?: { businessObject?: { $type?: string } }) {
    return only(element?.businessObject?.$type === 'bpmn:EndEvent' ? new Set([...ALLOWED_CONTEXT_PAD].filter((key) => key !== 'connect')) : ALLOWED_CONTEXT_PAD)
  }
  getMultiElementContextPadEntries() { return only(new Set(['delete'])) }
}

export class TmsaReplaceFilter {
  static $inject = ['popupMenu']
  constructor(popupMenu: any) { popupMenu.registerProvider('bpmn-replace', 500, this) }
  getPopupMenuEntries() { return only(ALLOWED_REPLACE) }
  // sem as opções de repetição (múltiplas instâncias e laço) do cabeçalho do menu
  getPopupMenuHeaderEntries() { return (_entries?: Record<string, unknown>) => ({}) }
}

type Ends = { businessObject?: { $type?: string } } | undefined
const typeOf = (el: Ends) => el?.businessObject?.$type

/** Nada sai de um Fim e nada chega ao Início. Devolve `false` para bloquear e `undefined` para seguir as regras do bpmn-js. */
export const guardConnection = (source: Ends, target: Ends) => (typeOf(source) === 'bpmn:EndEvent' || typeOf(target) === 'bpmn:StartEvent' ? false : undefined)

export class TmsaEditRules extends RuleProvider {
  static $inject = ['eventBus']
  constructor(eventBus: any) { super(eventBus) }
  init() {
    this.addRule('connection.create', 3000, (context: any) => guardConnection(context.source, context.target))
    this.addRule('connection.reconnect', 3000, (context: any) => guardConnection(context.source ?? context.newSource, context.target ?? context.newTarget))
  }
}

// ---------- textos em português (o bpmn-js traz tudo em inglês) ----------

/** Dicionário mínimo do menu de contexto e do menu de troca de tipo; o que não está aqui fica como o bpmn-js entrega. */
export const PT_DICTIONARY: Record<string, string> = {
  'Change element': 'Trocar tipo',
  'Delete': 'Excluir',
  'Remove': 'Excluir',
  'Connect to other element': 'Ligar a outra etapa',
  'Append end event': 'Acrescentar Fim',
  'Append gateway': 'Acrescentar Decisão',
  'Add lane above': 'Adicionar raia acima',
  'Add lane below': 'Adicionar raia abaixo',
  'Divide into two lanes': 'Dividir em duas raias',
  'Divide into three lanes': 'Dividir em três raias',
  'User task': 'Tarefa humana',
  'Service task': 'Integração',
  'Exclusive gateway': 'Decisão',
  'Parallel gateway': 'Caminhos paralelos',
  'Start event': 'Início',
  'End event': 'Fim',
  'Timer intermediate catch event': 'Timer',
}

/** Serviço `translate` do bpmn-js: traduz pelo dicionário e preenche `{variavel}`. */
export function translate(template: string, replacements?: Record<string, string>): string {
  return (PT_DICTIONARY[template] ?? template).replace(/{([^}]+)}/g, (_, key: string) => replacements?.[key] ?? `{${key}}`)
}

export const translateModule = { translate: ['value', translate] }

/** Textos do menu de contexto que a tela oferece (os que passam pelo filtro). */
export const CONTEXT_PAD_TEXTS = ['Change element', 'Delete', 'Connect to other element', 'Append end event', 'Append gateway', 'Add lane above', 'Add lane below', 'Divide into two lanes', 'Divide into three lanes']

export const diagramEditModule = {
  ...translateModule,
  __init__: ['paletteProvider', 'tmsaRules', 'tmsaContextPadFilter', 'tmsaReplaceFilter'],
  paletteProvider: ['type', TmsaPaletteProvider],
  tmsaRules: ['type', TmsaEditRules],
  tmsaContextPadFilter: ['type', TmsaContextPadFilter],
  tmsaReplaceFilter: ['type', TmsaReplaceFilter],
}
