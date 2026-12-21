/**
 * Catálogo completo da paleta BPMN 2.0 em português (bpmn-js 18.31.0).
 * Cobre os 70 tipos suportados pelo bpmn-js (ReplaceOptions / PopupEntries), 6 ligações,
 * 4 ferramentas e operações de raia. Não inclui recursos sem suporte no bpmn-js
 * (coreografia, conversação, evento múltiplo / múltiplo paralelo, DataInput/DataOutput isolados).
 */

export type GlyphSpec =
  | { t: 'event'; pos: 'start' | 'int' | 'end' | 'boundary'; m?: string; filled?: boolean; ni?: boolean }
  | { t: 'task'; m: 'user' | 'manual' | 'service' | 'send' | 'receive' | 'rule' | 'script' }
  | { t: 'task-plain' }
  | { t: 'call'; plus?: boolean }
  | { t: 'sub-collapsed' }
  | { t: 'sub-expanded' }
  | { t: 'sub-adhoc' }
  | { t: 'sub-adhoc-exp' }
  | { t: 'transaction' }
  | { t: 'sub-event' }
  | { t: 'gateway'; k: 'exclusive' | 'parallel' | 'inclusive' | 'complex' | 'event' }
  | { t: 'data-object' }
  | { t: 'data-store' }
  | { t: 'data-assoc' }
  | { t: 'pool' }
  | { t: 'pool-collapsed' }
  | { t: 'lane' }
  | { t: 'lane-above' }
  | { t: 'lane-below' }
  | { t: 'group' }
  | { t: 'annotation' }
  | { t: 'flow' }
  | { t: 'flow-cond' }
  | { t: 'flow-default' }
  | { t: 'flow-msg' }
  | { t: 'assoc' }
  | { t: 'tool-hand' }
  | { t: 'tool-lasso' }
  | { t: 'tool-space' }
  | { t: 'tool-connect' }

export interface DocShapeSpec {
  bpmnType: string
  eventDefinitionType?: string
  isExpanded?: boolean
  triggeredByEvent?: boolean
  cancelActivity?: boolean
  isBoundary?: boolean
  isParticipant?: boolean
  collapsedParticipant?: boolean
}

export interface DocPaletteVariant {
  id: string
  label: string
  sp: GlyphSpec
  shape: DocShapeSpec
}

export interface DocPaletteEntry {
  id: string
  label: string
  hint?: string
  sp: GlyphSpec
  actionKind: 'tool' | 'shape' | 'lane' | 'connection'
  toolName?: 'hand' | 'lasso' | 'space' | 'global-connect'
  laneOp?: 'divide' | 'above' | 'below'
  connKind?: 'sequence' | 'conditional' | 'default' | 'message' | 'association' | 'data-association'
  shape?: DocShapeSpec
  variants?: DocPaletteVariant[]
}

export interface DocPaletteGroup {
  title: string | null
  items: DocPaletteEntry[]
}

export interface DocPaletteCategory {
  id: string
  icon: string
  label: string
  groups: DocPaletteGroup[]
  foot?: string
}

const E = (pos: 'start' | 'int' | 'end' | 'boundary', m?: string, o: { filled?: boolean; ni?: boolean } = {}): GlyphSpec => ({
  t: 'event', pos, m, ...o,
})

const evShape = (
  bpmnType: string,
  eventDefinitionType?: string,
  extra: Partial<DocShapeSpec> = {},
): DocShapeSpec => ({
  bpmnType,
  ...(eventDefinitionType ? { eventDefinitionType } : {}),
  ...extra,
})

export const DOC_PALETTE: DocPaletteCategory[] = [
  {
    id: 'tools',
    icon: 'pi-arrows-alt',
    label: 'Ferramentas',
    groups: [
      {
        title: null,
        items: [
          { id: 'hand', label: 'Mover a área', hint: 'Arrastar a tela', sp: { t: 'tool-hand' }, actionKind: 'tool', toolName: 'hand' },
          { id: 'lasso', label: 'Selecionar vários', hint: 'Laço de seleção', sp: { t: 'tool-lasso' }, actionKind: 'tool', toolName: 'lasso' },
          { id: 'space', label: 'Abrir ou fechar espaço', hint: 'Afasta ou aproxima elementos', sp: { t: 'tool-space' }, actionKind: 'tool', toolName: 'space' },
          { id: 'connect', label: 'Ligar elementos', hint: 'Conexão global', sp: { t: 'tool-connect' }, actionKind: 'tool', toolName: 'global-connect' },
        ],
      },
    ],
  },
  {
    id: 'part',
    icon: 'pi-table',
    label: 'Participantes e artefatos',
    groups: [
      {
        title: null,
        items: [
          { id: 'pool', label: 'Pool (expandido)', sp: { t: 'pool' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:Participant', isParticipant: true, isExpanded: true } },
          { id: 'pool-c', label: 'Pool recolhido (caixa-preta)', sp: { t: 'pool-collapsed' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:Participant', isParticipant: true, collapsedParticipant: true } },
          { id: 'lane', label: 'Raia (dividir)', hint: 'Divide a raia ou pool selecionado', sp: { t: 'lane' }, actionKind: 'lane', laneOp: 'divide' },
          { id: 'lane-a', label: 'Raia: inserir acima', hint: 'Insere acima da raia selecionada', sp: { t: 'lane-above' }, actionKind: 'lane', laneOp: 'above' },
          { id: 'lane-b', label: 'Raia: inserir abaixo', hint: 'Insere abaixo da raia selecionada', sp: { t: 'lane-below' }, actionKind: 'lane', laneOp: 'below' },
          { id: 'group', label: 'Grupo', sp: { t: 'group' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:Group' } },
          { id: 'annot', label: 'Anotação de texto', sp: { t: 'annotation' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:TextAnnotation' } },
        ],
      },
    ],
  },
  {
    id: 'act',
    icon: 'pi-th-large',
    label: 'Atividades',
    groups: [
      {
        title: 'Tarefas',
        items: [
          { id: 'task', label: 'Tarefa', sp: { t: 'task-plain' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:Task' } },
          { id: 'task-user', label: 'Tarefa de usuário', sp: { t: 'task', m: 'user' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:UserTask' } },
          { id: 'task-manual', label: 'Tarefa manual', sp: { t: 'task', m: 'manual' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:ManualTask' } },
          { id: 'task-service', label: 'Tarefa de serviço', sp: { t: 'task', m: 'service' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:ServiceTask' } },
          { id: 'task-send', label: 'Tarefa de envio', sp: { t: 'task', m: 'send' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:SendTask' } },
          { id: 'task-receive', label: 'Tarefa de recebimento', sp: { t: 'task', m: 'receive' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:ReceiveTask' } },
          { id: 'task-rule', label: 'Tarefa de regra de negócio', sp: { t: 'task', m: 'rule' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:BusinessRuleTask' } },
          { id: 'task-script', label: 'Tarefa de script', sp: { t: 'task', m: 'script' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:ScriptTask' } },
          { id: 'call', label: 'Atividade chamada', hint: 'Chama um processo reutilizável', sp: { t: 'call' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:CallActivity' } },
        ],
      },
      {
        title: 'Subprocessos',
        items: [
          { id: 'sub-c', label: 'Subprocesso recolhido', hint: 'Abre o plano interno (drilldown)', sp: { t: 'sub-collapsed' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:SubProcess', isExpanded: false } },
          { id: 'sub-e', label: 'Subprocesso expandido', sp: { t: 'sub-expanded' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:SubProcess', isExpanded: true } },
          { id: 'sub-ah-c', label: 'Subprocesso ad hoc (recolhido)', sp: { t: 'sub-adhoc' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:AdHocSubProcess', isExpanded: false } },
          { id: 'sub-ah-e', label: 'Subprocesso ad hoc (expandido)', sp: { t: 'sub-adhoc-exp' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:AdHocSubProcess', isExpanded: true } },
          { id: 'trans', label: 'Transação', sp: { t: 'transaction' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:Transaction', isExpanded: true } },
          { id: 'sub-ev', label: 'Subprocesso de evento', sp: { t: 'sub-event' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:SubProcess', triggeredByEvent: true, isExpanded: true } },
        ],
      },
    ],
    foot: 'Marcadores de laço, multi-instância (paralela ou sequencial) e compensação ficam no menu de contexto do elemento.',
  },
  {
    id: 'ev',
    icon: 'pi-circle',
    label: 'Eventos',
    groups: [
      {
        title: 'Início',
        items: [
          { id: 'ev-s', label: 'Início simples', sp: E('start'), actionKind: 'shape', shape: evShape('bpmn:StartEvent') },
          { id: 'ev-sm', label: 'Início por mensagem', sp: E('start', 'message'), actionKind: 'shape', shape: evShape('bpmn:StartEvent', 'bpmn:MessageEventDefinition') },
          { id: 'ev-st', label: 'Início por temporizador', sp: E('start', 'timer'), actionKind: 'shape', shape: evShape('bpmn:StartEvent', 'bpmn:TimerEventDefinition') },
          { id: 'ev-sc', label: 'Início condicional', sp: E('start', 'conditional'), actionKind: 'shape', shape: evShape('bpmn:StartEvent', 'bpmn:ConditionalEventDefinition') },
          { id: 'ev-ss', label: 'Início por sinal', sp: E('start', 'signal'), actionKind: 'shape', shape: evShape('bpmn:StartEvent', 'bpmn:SignalEventDefinition') },
          { id: 'ev-se', label: 'Início por erro', hint: 'Só em subprocesso de evento', sp: E('start', 'error'), actionKind: 'shape', shape: evShape('bpmn:StartEvent', 'bpmn:ErrorEventDefinition') },
          { id: 'ev-sx', label: 'Início por escalonamento', hint: 'Só em subprocesso de evento', sp: E('start', 'escalation'), actionKind: 'shape', shape: evShape('bpmn:StartEvent', 'bpmn:EscalationEventDefinition') },
          { id: 'ev-sk', label: 'Início por compensação', hint: 'Só em subprocesso de evento', sp: E('start', 'compensation'), actionKind: 'shape', shape: evShape('bpmn:StartEvent', 'bpmn:CompensateEventDefinition') },
          {
            id: 'ev-ni',
            label: 'Variantes não interruptivas',
            hint: 'Mensagem, temporizador, condicional, sinal, escalonamento',
            sp: E('start', 'message', { ni: true }),
            actionKind: 'shape',
            shape: evShape('bpmn:StartEvent', 'bpmn:MessageEventDefinition', { cancelActivity: false }),
            variants: [
              { id: 'ev-ni-msg', label: 'Mensagem (não interruptivo)', sp: E('start', 'message', { ni: true }), shape: evShape('bpmn:StartEvent', 'bpmn:MessageEventDefinition', { cancelActivity: false }) },
              { id: 'ev-ni-timer', label: 'Temporizador (não interruptivo)', sp: E('start', 'timer', { ni: true }), shape: evShape('bpmn:StartEvent', 'bpmn:TimerEventDefinition', { cancelActivity: false }) },
              { id: 'ev-ni-cond', label: 'Condicional (não interruptivo)', sp: E('start', 'conditional', { ni: true }), shape: evShape('bpmn:StartEvent', 'bpmn:ConditionalEventDefinition', { cancelActivity: false }) },
              { id: 'ev-ni-sig', label: 'Sinal (não interruptivo)', sp: E('start', 'signal', { ni: true }), shape: evShape('bpmn:StartEvent', 'bpmn:SignalEventDefinition', { cancelActivity: false }) },
              { id: 'ev-ni-esc', label: 'Escalonamento (não interruptivo)', sp: E('start', 'escalation', { ni: true }), shape: evShape('bpmn:StartEvent', 'bpmn:EscalationEventDefinition', { cancelActivity: false }) },
            ],
          },
        ],
      },
      {
        title: 'Intermediário · captura',
        items: [
          { id: 'ev-cm', label: 'Captura de mensagem', sp: E('int', 'message'), actionKind: 'shape', shape: evShape('bpmn:IntermediateCatchEvent', 'bpmn:MessageEventDefinition') },
          { id: 'ev-ct', label: 'Captura de temporizador', sp: E('int', 'timer'), actionKind: 'shape', shape: evShape('bpmn:IntermediateCatchEvent', 'bpmn:TimerEventDefinition') },
          { id: 'ev-cc', label: 'Captura condicional', sp: E('int', 'conditional'), actionKind: 'shape', shape: evShape('bpmn:IntermediateCatchEvent', 'bpmn:ConditionalEventDefinition') },
          { id: 'ev-cl', label: 'Captura de link', sp: E('int', 'link'), actionKind: 'shape', shape: evShape('bpmn:IntermediateCatchEvent', 'bpmn:LinkEventDefinition') },
          { id: 'ev-cs', label: 'Captura de sinal', sp: E('int', 'signal'), actionKind: 'shape', shape: evShape('bpmn:IntermediateCatchEvent', 'bpmn:SignalEventDefinition') },
        ],
      },
      {
        title: 'Intermediário · disparo',
        items: [
          { id: 'ev-t', label: 'Disparo simples', sp: E('int'), actionKind: 'shape', shape: evShape('bpmn:IntermediateThrowEvent') },
          { id: 'ev-tm', label: 'Disparo de mensagem', sp: E('int', 'message', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:IntermediateThrowEvent', 'bpmn:MessageEventDefinition') },
          { id: 'ev-tx', label: 'Disparo de escalonamento', sp: E('int', 'escalation', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:IntermediateThrowEvent', 'bpmn:EscalationEventDefinition') },
          { id: 'ev-tl', label: 'Disparo de link', sp: E('int', 'link', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:IntermediateThrowEvent', 'bpmn:LinkEventDefinition') },
          { id: 'ev-tk', label: 'Disparo de compensação', sp: E('int', 'compensation', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:IntermediateThrowEvent', 'bpmn:CompensateEventDefinition') },
          { id: 'ev-ts', label: 'Disparo de sinal', sp: E('int', 'signal', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:IntermediateThrowEvent', 'bpmn:SignalEventDefinition') },
        ],
      },
      {
        title: 'Borda (anexado a atividade)',
        items: [
          { id: 'ev-bn', label: 'Borda simples', hint: 'Sem gatilho definido', sp: E('boundary'), actionKind: 'shape', shape: evShape('bpmn:BoundaryEvent', undefined, { isBoundary: true }) },
          { id: 'ev-bm', label: 'Borda de mensagem', sp: E('boundary', 'message'), actionKind: 'shape', shape: evShape('bpmn:BoundaryEvent', 'bpmn:MessageEventDefinition', { isBoundary: true }) },
          { id: 'ev-bt', label: 'Borda de temporizador', sp: E('boundary', 'timer'), actionKind: 'shape', shape: evShape('bpmn:BoundaryEvent', 'bpmn:TimerEventDefinition', { isBoundary: true }) },
          { id: 'ev-bx', label: 'Borda de escalonamento', sp: E('boundary', 'escalation'), actionKind: 'shape', shape: evShape('bpmn:BoundaryEvent', 'bpmn:EscalationEventDefinition', { isBoundary: true }) },
          { id: 'ev-bc', label: 'Borda condicional', sp: E('boundary', 'conditional'), actionKind: 'shape', shape: evShape('bpmn:BoundaryEvent', 'bpmn:ConditionalEventDefinition', { isBoundary: true }) },
          { id: 'ev-be', label: 'Borda de erro', sp: E('boundary', 'error'), actionKind: 'shape', shape: evShape('bpmn:BoundaryEvent', 'bpmn:ErrorEventDefinition', { isBoundary: true }) },
          { id: 'ev-bk', label: 'Borda de cancelamento', hint: 'Só em transação', sp: E('boundary', 'cancel'), actionKind: 'shape', shape: evShape('bpmn:BoundaryEvent', 'bpmn:CancelEventDefinition', { isBoundary: true }) },
          { id: 'ev-bs', label: 'Borda de sinal', sp: E('boundary', 'signal'), actionKind: 'shape', shape: evShape('bpmn:BoundaryEvent', 'bpmn:SignalEventDefinition', { isBoundary: true }) },
          { id: 'ev-bp', label: 'Borda de compensação', sp: E('boundary', 'compensation'), actionKind: 'shape', shape: evShape('bpmn:BoundaryEvent', 'bpmn:CompensateEventDefinition', { isBoundary: true }) },
          {
            id: 'ev-bni',
            label: 'Variantes não interruptivas',
            hint: 'Mensagem, temporizador, escalonamento, condicional, sinal',
            sp: E('boundary', 'timer', { ni: true }),
            actionKind: 'shape',
            shape: evShape('bpmn:BoundaryEvent', 'bpmn:TimerEventDefinition', { isBoundary: true, cancelActivity: false }),
            variants: [
              { id: 'ev-bni-msg', label: 'Borda de mensagem (não interruptivo)', sp: E('boundary', 'message', { ni: true }), shape: evShape('bpmn:BoundaryEvent', 'bpmn:MessageEventDefinition', { isBoundary: true, cancelActivity: false }) },
              { id: 'ev-bni-timer', label: 'Borda de temporizador (não interruptivo)', sp: E('boundary', 'timer', { ni: true }), shape: evShape('bpmn:BoundaryEvent', 'bpmn:TimerEventDefinition', { isBoundary: true, cancelActivity: false }) },
              { id: 'ev-bni-esc', label: 'Borda de escalonamento (não interruptivo)', sp: E('boundary', 'escalation', { ni: true }), shape: evShape('bpmn:BoundaryEvent', 'bpmn:EscalationEventDefinition', { isBoundary: true, cancelActivity: false }) },
              { id: 'ev-bni-cond', label: 'Borda condicional (não interruptivo)', sp: E('boundary', 'conditional', { ni: true }), shape: evShape('bpmn:BoundaryEvent', 'bpmn:ConditionalEventDefinition', { isBoundary: true, cancelActivity: false }) },
              { id: 'ev-bni-sig', label: 'Borda de sinal (não interruptivo)', sp: E('boundary', 'signal', { ni: true }), shape: evShape('bpmn:BoundaryEvent', 'bpmn:SignalEventDefinition', { isBoundary: true, cancelActivity: false }) },
            ],
          },
        ],
      },
      {
        title: 'Fim',
        items: [
          { id: 'ev-e', label: 'Fim simples', sp: E('end'), actionKind: 'shape', shape: evShape('bpmn:EndEvent') },
          { id: 'ev-em', label: 'Fim por mensagem', sp: E('end', 'message', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:EndEvent', 'bpmn:MessageEventDefinition') },
          { id: 'ev-ex', label: 'Fim por escalonamento', sp: E('end', 'escalation', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:EndEvent', 'bpmn:EscalationEventDefinition') },
          { id: 'ev-ee', label: 'Fim por erro', sp: E('end', 'error', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:EndEvent', 'bpmn:ErrorEventDefinition') },
          { id: 'ev-ek', label: 'Fim por cancelamento', sp: E('end', 'cancel', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:EndEvent', 'bpmn:CancelEventDefinition') },
          { id: 'ev-ec', label: 'Fim por compensação', sp: E('end', 'compensation', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:EndEvent', 'bpmn:CompensateEventDefinition') },
          { id: 'ev-es', label: 'Fim por sinal', sp: E('end', 'signal', { filled: true }), actionKind: 'shape', shape: evShape('bpmn:EndEvent', 'bpmn:SignalEventDefinition') },
          { id: 'ev-et', label: 'Término', hint: 'Encerra todo o processo', sp: E('end', 'terminate'), actionKind: 'shape', shape: evShape('bpmn:EndEvent', 'bpmn:TerminateEventDefinition') },
        ],
      },
    ],
  },
  {
    id: 'gw',
    icon: 'pi-stop',
    label: 'Gateways',
    groups: [
      {
        title: null,
        items: [
          { id: 'gw-x', label: 'Gateway exclusivo', sp: { t: 'gateway', k: 'exclusive' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:ExclusiveGateway' } },
          { id: 'gw-p', label: 'Gateway paralelo', sp: { t: 'gateway', k: 'parallel' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:ParallelGateway' } },
          { id: 'gw-i', label: 'Gateway inclusivo', sp: { t: 'gateway', k: 'inclusive' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:InclusiveGateway' } },
          { id: 'gw-c', label: 'Gateway complexo', sp: { t: 'gateway', k: 'complex' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:ComplexGateway' } },
          { id: 'gw-e', label: 'Gateway baseado em eventos', sp: { t: 'gateway', k: 'event' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:EventBasedGateway' } },
        ],
      },
    ],
  },
  {
    id: 'data',
    icon: 'pi-database',
    label: 'Dados e ligações',
    groups: [
      {
        title: 'Dados',
        items: [
          { id: 'do', label: 'Objeto de dados', sp: { t: 'data-object' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:DataObjectReference' } },
          { id: 'ds', label: 'Depósito de dados', sp: { t: 'data-store' }, actionKind: 'shape', shape: { bpmnType: 'bpmn:DataStoreReference' } },
          { id: 'da', label: 'Associação de dados', hint: 'Ligue um dado a uma atividade', sp: { t: 'data-assoc' }, actionKind: 'connection', connKind: 'data-association' },
        ],
      },
      {
        title: 'Ligações',
        items: [
          { id: 'sf', label: 'Fluxo de sequência', sp: { t: 'flow' }, actionKind: 'connection', connKind: 'sequence' },
          { id: 'sf-c', label: 'Fluxo condicional', sp: { t: 'flow-cond' }, actionKind: 'connection', connKind: 'conditional' },
          { id: 'sf-d', label: 'Fluxo padrão', sp: { t: 'flow-default' }, actionKind: 'connection', connKind: 'default' },
          { id: 'mf', label: 'Fluxo de mensagem', sp: { t: 'flow-msg' }, actionKind: 'connection', connKind: 'message' },
          { id: 'as', label: 'Associação', sp: { t: 'assoc' }, actionKind: 'connection', connKind: 'association' },
        ],
      },
    ],
  },
]

export const NOT_SUPPORTED = [
  'Coreografia',
  'Conversação',
  'Evento múltiplo e múltiplo paralelo',
  'DataInput e DataOutput isolados',
]

/** Lista achatada de todos os itens de criação (útil para busca e testes). */
export function allPaletteEntries(): DocPaletteEntry[] {
  return DOC_PALETTE.flatMap((c) => c.groups.flatMap((g) => g.items))
}

/**
 * Artefatos que a paleta oferece, mas que não entram nos 70 tipos do menu de troca do bpmn-js 18.31
 * (README do protótipo: 15 atividades + 5 gateways + 13 inícios + 11 intermediários + 14 de borda + 8 fins + 2 dados + 2 pools).
 */
export const ARTIFACT_TYPES: ReadonlySet<string> = new Set(['bpmn:Group', 'bpmn:TextAnnotation'])

/** Conta os tipos BPMN do menu de troca (70), incluindo as 10 variantes não interruptivas e sem Grupo nem Anotação. */
export function countSupportedTypes(): number {
  let n = 0
  for (const item of allPaletteEntries()) {
    if (item.actionKind !== 'shape') continue
    if (item.variants?.length) n += item.variants.length
    else if (!item.shape || !ARTIFACT_TYPES.has(item.shape.bpmnType)) n += 1
  }
  return n
}

export type DocElementCategory = 'activity' | 'event' | 'gateway' | 'flow' | 'data' | 'annotation' | 'pool' | 'lane' | 'group'

const ACTIVITY_TYPES = new Set([
  'bpmn:Task', 'bpmn:UserTask', 'bpmn:ManualTask', 'bpmn:ServiceTask', 'bpmn:SendTask',
  'bpmn:ReceiveTask', 'bpmn:BusinessRuleTask', 'bpmn:ScriptTask', 'bpmn:CallActivity',
  'bpmn:SubProcess', 'bpmn:AdHocSubProcess', 'bpmn:Transaction',
])

const EVENT_TYPES = new Set([
  'bpmn:StartEvent', 'bpmn:EndEvent', 'bpmn:IntermediateCatchEvent',
  'bpmn:IntermediateThrowEvent', 'bpmn:BoundaryEvent',
])

const GATEWAY_TYPES = new Set([
  'bpmn:ExclusiveGateway', 'bpmn:ParallelGateway', 'bpmn:InclusiveGateway',
  'bpmn:ComplexGateway', 'bpmn:EventBasedGateway',
])

const FLOW_TYPES = new Set([
  'bpmn:SequenceFlow', 'bpmn:MessageFlow', 'bpmn:Association',
  'bpmn:DataInputAssociation', 'bpmn:DataOutputAssociation',
])

const DATA_TYPES = new Set(['bpmn:DataObjectReference', 'bpmn:DataStoreReference', 'bpmn:DataObject'])

export const isActivityType = (type?: string | null) => !!type && ACTIVITY_TYPES.has(type)
export const isSubprocessOrCall = (type?: string | null) =>
  type === 'bpmn:SubProcess' || type === 'bpmn:AdHocSubProcess' || type === 'bpmn:Transaction' || type === 'bpmn:CallActivity'

export function elementCategory(type?: string | null): DocElementCategory {
  if (!type) return 'activity'
  if (ACTIVITY_TYPES.has(type)) return 'activity'
  if (EVENT_TYPES.has(type)) return 'event'
  if (GATEWAY_TYPES.has(type)) return 'gateway'
  if (FLOW_TYPES.has(type)) return 'flow'
  if (DATA_TYPES.has(type)) return 'data'
  if (type === 'bpmn:TextAnnotation') return 'annotation'
  if (type === 'bpmn:Participant') return 'pool'
  if (type === 'bpmn:Lane') return 'lane'
  if (type === 'bpmn:Group') return 'group'
  return 'activity'
}

export const BPMN_TYPE_LABELS: Record<string, string> = {
  'bpmn:Task': 'Tarefa',
  'bpmn:UserTask': 'Tarefa de usuário',
  'bpmn:ManualTask': 'Tarefa manual',
  'bpmn:ServiceTask': 'Tarefa de serviço',
  'bpmn:SendTask': 'Tarefa de envio',
  'bpmn:ReceiveTask': 'Tarefa de recebimento',
  'bpmn:BusinessRuleTask': 'Tarefa de regra de negócio',
  'bpmn:ScriptTask': 'Tarefa de script',
  'bpmn:CallActivity': 'Atividade chamada',
  'bpmn:SubProcess': 'Subprocesso',
  'bpmn:AdHocSubProcess': 'Subprocesso ad hoc',
  'bpmn:Transaction': 'Transação',
  'bpmn:StartEvent': 'Evento de início',
  'bpmn:EndEvent': 'Evento de fim',
  'bpmn:IntermediateCatchEvent': 'Evento intermediário (captura)',
  'bpmn:IntermediateThrowEvent': 'Evento intermediário (disparo)',
  'bpmn:BoundaryEvent': 'Evento de borda',
  'bpmn:ExclusiveGateway': 'Gateway exclusivo',
  'bpmn:ParallelGateway': 'Gateway paralelo',
  'bpmn:InclusiveGateway': 'Gateway inclusivo',
  'bpmn:ComplexGateway': 'Gateway complexo',
  'bpmn:EventBasedGateway': 'Gateway baseado em eventos',
  'bpmn:DataObjectReference': 'Objeto de dados',
  'bpmn:DataStoreReference': 'Depósito de dados',
  'bpmn:SequenceFlow': 'Fluxo de sequência',
  'bpmn:MessageFlow': 'Fluxo de mensagem',
  'bpmn:Association': 'Associação',
  'bpmn:DataInputAssociation': 'Associação de dados',
  'bpmn:DataOutputAssociation': 'Associação de dados',
  'bpmn:Participant': 'Pool',
  'bpmn:Lane': 'Raia',
  'bpmn:Group': 'Grupo',
  'bpmn:TextAnnotation': 'Anotação de texto',
}

export function bpmnTypeLabel(type?: string | null, bo?: any): string {
  if (!type) return 'Elemento'
  if (type === 'bpmn:SubProcess' && bo?.triggeredByEvent) return 'Subprocesso de evento'
  if (type === 'bpmn:Participant' && !bo?.processRef) return 'Pool recolhido'
  return BPMN_TYPE_LABELS[type] ?? type.replace(/^bpmn:/, '')
}

export function glyphSpecForElement(el: any): GlyphSpec {
  const bo = el?.businessObject ?? el
  const type: string = bo?.$type ?? el?.type ?? ''
  const evDef: string | undefined = bo?.eventDefinitions?.[0]?.$type
  const markerMap: Record<string, string> = {
    'bpmn:MessageEventDefinition': 'message',
    'bpmn:TimerEventDefinition': 'timer',
    'bpmn:ConditionalEventDefinition': 'conditional',
    'bpmn:LinkEventDefinition': 'link',
    'bpmn:SignalEventDefinition': 'signal',
    'bpmn:ErrorEventDefinition': 'error',
    'bpmn:EscalationEventDefinition': 'escalation',
    'bpmn:CompensateEventDefinition': 'compensation',
    'bpmn:CancelEventDefinition': 'cancel',
    'bpmn:TerminateEventDefinition': 'terminate',
  }
  const m = evDef ? markerMap[evDef] : undefined
  switch (type) {
    case 'bpmn:Task': return { t: 'task-plain' }
    case 'bpmn:UserTask': return { t: 'task', m: 'user' }
    case 'bpmn:ManualTask': return { t: 'task', m: 'manual' }
    case 'bpmn:ServiceTask': return { t: 'task', m: 'service' }
    case 'bpmn:SendTask': return { t: 'task', m: 'send' }
    case 'bpmn:ReceiveTask': return { t: 'task', m: 'receive' }
    case 'bpmn:BusinessRuleTask': return { t: 'task', m: 'rule' }
    case 'bpmn:ScriptTask': return { t: 'task', m: 'script' }
    case 'bpmn:CallActivity': return { t: 'call' }
    case 'bpmn:SubProcess': return bo?.triggeredByEvent ? { t: 'sub-event' } : { t: 'sub-collapsed' }
    case 'bpmn:AdHocSubProcess': return { t: 'sub-adhoc' }
    case 'bpmn:Transaction': return { t: 'transaction' }
    case 'bpmn:StartEvent': return E('start', m, { ni: bo?.isInterrupting === false })
    case 'bpmn:IntermediateCatchEvent': return E('int', m)
    case 'bpmn:IntermediateThrowEvent': return E('int', m, { filled: !!m })
    case 'bpmn:BoundaryEvent': return E('boundary', m, { ni: bo?.cancelActivity === false })
    case 'bpmn:EndEvent': return E('end', m, { filled: !!m && m !== 'terminate' })
    case 'bpmn:ExclusiveGateway': return { t: 'gateway', k: 'exclusive' }
    case 'bpmn:ParallelGateway': return { t: 'gateway', k: 'parallel' }
    case 'bpmn:InclusiveGateway': return { t: 'gateway', k: 'inclusive' }
    case 'bpmn:ComplexGateway': return { t: 'gateway', k: 'complex' }
    case 'bpmn:EventBasedGateway': return { t: 'gateway', k: 'event' }
    case 'bpmn:DataObjectReference': return { t: 'data-object' }
    case 'bpmn:DataStoreReference': return { t: 'data-store' }
    case 'bpmn:Participant': return bo?.processRef ? { t: 'pool' } : { t: 'pool-collapsed' }
    case 'bpmn:Lane': return { t: 'lane' }
    case 'bpmn:Group': return { t: 'group' }
    case 'bpmn:TextAnnotation': return { t: 'annotation' }
    case 'bpmn:MessageFlow': return { t: 'flow-msg' }
    case 'bpmn:Association': return { t: 'assoc' }
    case 'bpmn:DataInputAssociation':
    case 'bpmn:DataOutputAssociation': return { t: 'data-assoc' }
    default: return { t: 'flow' }
  }
}

/** Dicionário em português para menu de contexto, menu de troca e marcadores do bpmn-js 18.31. */
export const DOC_PT_DICTIONARY: Record<string, string> = {
  'Change element': 'Trocar tipo',
  'Change type': 'Trocar tipo',
  'Delete': 'Excluir',
  'Remove': 'Excluir',
  'Connect to other element': 'Ligar a outro elemento',
  'Connect using Sequence/MessageFlow or Association': 'Ligar elementos',
  'Connect using Association': 'Ligar com associação',
  'Connect using DataInputAssociation': 'Ligar com associação de dados',
  'Append end event': 'Acrescentar evento de fim',
  'Append gateway': 'Acrescentar gateway',
  'Append task': 'Acrescentar tarefa',
  'Append intermediate/boundary event': 'Acrescentar evento intermediário',
  'Append text annotation': 'Acrescentar anotação de texto',
  'Add lane above': 'Adicionar raia acima',
  'Add lane below': 'Adicionar raia abaixo',
  'Divide into two lanes': 'Dividir em duas raias',
  'Divide into three lanes': 'Dividir em três raias',
  'Add text annotation': 'Adicionar anotação de texto',
  'Task': 'Tarefa',
  'User task': 'Tarefa de usuário',
  'Manual task': 'Tarefa manual',
  'Service task': 'Tarefa de serviço',
  'Send task': 'Tarefa de envio',
  'Receive task': 'Tarefa de recebimento',
  'Business rule task': 'Tarefa de regra de negócio',
  'Script task': 'Tarefa de script',
  'Call activity': 'Atividade chamada',
  'Sub-process (collapsed)': 'Subprocesso recolhido',
  'Sub-process (expanded)': 'Subprocesso expandido',
  'Ad-hoc sub-process (collapsed)': 'Subprocesso ad hoc (recolhido)',
  'Ad-hoc sub-process (expanded)': 'Subprocesso ad hoc (expandido)',
  'Transaction': 'Transação',
  'Event sub-process': 'Subprocesso de evento',
  'Exclusive gateway': 'Gateway exclusivo',
  'Parallel gateway': 'Gateway paralelo',
  'Inclusive gateway': 'Gateway inclusivo',
  'Complex gateway': 'Gateway complexo',
  'Event-based gateway': 'Gateway baseado em eventos',
  'Start event': 'Início simples',
  'End event': 'Fim simples',
  'Intermediate throw event': 'Disparo simples',
  'Message start event': 'Início por mensagem',
  'Timer start event': 'Início por temporizador',
  'Conditional start event': 'Início condicional',
  'Signal start event': 'Início por sinal',
  'Error start event': 'Início por erro',
  'Escalation start event': 'Início por escalonamento',
  'Compensation start event': 'Início por compensação',
  'Message intermediate catch event': 'Captura de mensagem',
  'Timer intermediate catch event': 'Captura de temporizador',
  'Conditional intermediate catch event': 'Captura condicional',
  'Link intermediate catch event': 'Captura de link',
  'Signal intermediate catch event': 'Captura de sinal',
  'Message intermediate throw event': 'Disparo de mensagem',
  'Escalation intermediate throw event': 'Disparo de escalonamento',
  'Link intermediate throw event': 'Disparo de link',
  'Compensation intermediate throw event': 'Disparo de compensação',
  'Signal intermediate throw event': 'Disparo de sinal',
  'Message end event': 'Fim por mensagem',
  'Escalation end event': 'Fim por escalonamento',
  'Error end event': 'Fim por erro',
  'Cancel end event': 'Fim por cancelamento',
  'Compensation end event': 'Fim por compensação',
  'Signal end event': 'Fim por sinal',
  'Terminate end event': 'Término',
  'Parallel multi-instance': 'Multi-instância paralela',
  'Sequential multi-instance': 'Multi-instância sequencial',
  'Loop': 'Laço (repetição)',
  'Ad-hoc': 'Ad hoc',
  'Compensation': 'Compensação',
  'Sequence flow': 'Fluxo de sequência',
  'Default flow': 'Fluxo padrão',
  'Conditional flow': 'Fluxo condicional',
  'Empty pool/participant': 'Pool recolhido (caixa-preta)',
  'Expanded pool/participant': 'Pool expandido',
  'Collection': 'Coleção',
}
