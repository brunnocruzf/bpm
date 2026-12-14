import { describe, expect, it, vi } from 'vitest'
import * as replaceOptions from 'bpmn-js/lib/features/replace/ReplaceOptions.js'
import { ALLOWED_REPLACE, CONTEXT_PAD_TEXTS, ELEMENT_TYPES, TmsaContextPadFilter, TmsaPaletteProvider, TmsaLaneNaming, TmsaReplaceFilter, guardConnection, isInLaneHead, laneGroupKey, translate } from './editing'

describe('paleta restrita do modo Editar', () => {
  const create = { start: vi.fn() }
  const elementFactory = { createShape: vi.fn((attrs) => ({ ...attrs })) }
  const tool = (name: string) => ({ activateHand: vi.fn(), activateSelection: vi.fn(), start: vi.fn(), name })
  const palette = { registerProvider: vi.fn() }
  const provider = new TmsaPaletteProvider(palette, create, elementFactory, tool('space'), tool('lasso'), tool('hand'), tool('connect'))

  it('registra-se na paleta e oferece as 4 ferramentas e só os 7 elementos que o BPM executa, com nomes', () => {
    const registered = { registerProvider: vi.fn() }
    const own = new TmsaPaletteProvider(registered, create, elementFactory, tool('space'), tool('lasso'), tool('hand'), tool('connect'))
    expect(registered.registerProvider).toHaveBeenCalledWith(own)
    const entries = provider.getPaletteEntries()
    expect(Object.values(entries).filter((e) => e.group === 'tools').map((e) => e.label)).toEqual(['Mover a tela', 'Selecionar vários', 'Abrir espaço', 'Ligar etapas'])
    expect(Object.values(entries).filter((e) => e.group === 'create').map((e) => e.label)).toEqual(['Início', 'Tarefa humana', 'Integração', 'Decisão', 'Caminhos paralelos', 'Timer', 'Fim'])
    expect(Object.keys(entries)).toHaveLength(11)
  })

  it('cria, nesta ordem, os 7 tipos BPMN, com o timer carregando a definição de timer', () => {
    expect(ELEMENT_TYPES.map((t) => t.type)).toEqual(['bpmn:StartEvent', 'bpmn:UserTask', 'bpmn:ServiceTask', 'bpmn:ExclusiveGateway', 'bpmn:ParallelGateway', 'bpmn:IntermediateCatchEvent', 'bpmn:EndEvent'])
    const entries = provider.getPaletteEntries()
    entries['create.timer'].action.click({} as Event)
    expect(elementFactory.createShape).toHaveBeenLastCalledWith({ type: 'bpmn:IntermediateCatchEvent', eventDefinitionType: 'bpmn:TimerEventDefinition' })
    expect(create.start).toHaveBeenCalledTimes(1)
  })
})

describe('menu de contexto e troca de tipo', () => {
  const contextPad = { registerProvider: vi.fn() }
  const popupMenu = { registerProvider: vi.fn() }
  const pad = new TmsaContextPadFilter(contextPad)
  const replace = new TmsaReplaceFilter(popupMenu)
  const names = (filter: (e: Record<string, unknown>) => Record<string, unknown>, keys: string[]) => Object.keys(filter(Object.fromEntries(keys.map((k) => [k, {}]))))

  it('o menu de contexto mantém excluir, ligar, as ações de raia e anexar fim e decisão', () => {
    const keep = names(pad.getContextPadEntries(), ['replace', 'delete', 'connect', 'lane-insert-above', 'lane-divide-two', 'lane-insert-below', 'append.end-event', 'append.gateway', 'append.append-task', 'append.intermediate-event', 'append.text-annotation'])
    expect(keep).toEqual(['replace', 'delete', 'connect', 'lane-insert-above', 'lane-divide-two', 'lane-insert-below', 'append.end-event', 'append.gateway'])
    const registered = { registerProvider: vi.fn() }
    const own = new TmsaContextPadFilter(registered)
    expect(registered.registerProvider).toHaveBeenCalledWith(500, own)
  })

  it('o Fim não oferece a seta de ligar', () => {
    const keep = names(pad.getContextPadEntries({ businessObject: { $type: 'bpmn:EndEvent' } }), ['replace', 'delete', 'connect'])
    expect(keep).toEqual(['replace', 'delete'])
  })

  it('a troca de tipo oferece só os 7 elementos', () => {
    const keep = names(replace.getPopupMenuEntries(), [
      'replace-with-user-task', 'replace-with-service-task', 'replace-with-manual-task', 'replace-with-script-task', 'replace-with-call-activity',
      'replace-with-exclusive-gateway', 'replace-with-parallel-gateway', 'replace-with-inclusive-gateway', 'replace-with-event-based-gateway',
      'replace-with-none-start', 'replace-with-message-start', 'replace-with-none-end', 'replace-with-terminate-end', 'replace-with-timer-intermediate-catch', 'replace-with-signal-intermediate-catch',
    ])
    expect(replace.getPopupMenuHeaderEntries()({ 'toggle-loop': {}, 'toggle-parallel-mi': {} })).toEqual({})
    expect(keep).toEqual(['replace-with-user-task', 'replace-with-service-task', 'replace-with-exclusive-gateway', 'replace-with-parallel-gateway', 'replace-with-none-start', 'replace-with-none-end', 'replace-with-timer-intermediate-catch'])
    const registered = { registerProvider: vi.fn() }
    const own = new TmsaReplaceFilter(registered)
    expect(registered.registerProvider).toHaveBeenCalledWith('bpmn-replace', 500, own)
  })
})

describe('regras de ligação', () => {
  const of = ($type: string) => ({ businessObject: { $type } })
  it('nada sai de um Fim', () => expect(guardConnection(of('bpmn:EndEvent'), of('bpmn:UserTask'))).toBe(false))
  it('nada chega ao Início', () => expect(guardConnection(of('bpmn:UserTask'), of('bpmn:StartEvent'))).toBe(false))
  it('o resto segue as regras do bpmn-js', () => {
    expect(guardConnection(of('bpmn:UserTask'), of('bpmn:ExclusiveGateway'))).toBeUndefined()
    expect(guardConnection(of('bpmn:StartEvent'), of('bpmn:UserTask'))).toBeUndefined()
  })
})

describe('textos do menu em português', () => {
  it('o menu de contexto não sai em inglês', () => {
    for (const text of CONTEXT_PAD_TEXTS) expect(translate(text), text).not.toBe(text)
    expect(translate('Change element')).toBe('Trocar tipo')
    expect(translate('Delete')).toBe('Excluir')
    expect(translate('Connect to other element')).toBe('Ligar a outra etapa')
  })

  it('a troca de tipo usa os nomes da paleta', () => {
    const labels = (replaceOptions as unknown as Record<string, { label: string; actionName: string }[]>)
    const offered = Object.values(labels).flat().filter((option) => ALLOWED_REPLACE.has(option.actionName))
    expect(new Set(offered.map((o) => o.actionName))).toEqual(ALLOWED_REPLACE)
    const names = ELEMENT_TYPES.map((t) => t.label)
    for (const option of offered) {
      const text = translate(option.label)
      expect(text, option.label).not.toBe(option.label)
      expect(names, option.label).toContain(text)
    }
  })

  it('texto não mapeado fica como está e as variáveis são preenchidas', () => {
    expect(translate('Texto desconhecido')).toBe('Texto desconhecido')
    expect(translate('Olá {nome}', { nome: 'Ana' })).toBe('Olá Ana')
  })
})

describe('nome da raia é um grupo cadastrado', () => {
  const groups = [{ key: 'faturamento', name: 'Faturamento' }, { key: 'qualidade', name: 'Qualidade' }]

  it('reconhece o grupo da raia pelo id, pela chave ou pelo nome, como o importador da API', () => {
    expect(laneGroupKey({ id: 'Lane_qualidade', name: 'qualquer' }, groups)).toBe('qualidade')
    expect(laneGroupKey({ id: 'Lane_x1', name: 'faturamento' }, groups)).toBe('faturamento')
    expect(laneGroupKey({ id: 'Lane_x1', name: ' QUALIDADE ' }, groups)).toBe('qualidade')
    expect(laneGroupKey({ id: 'Lane_x1', name: 'Texto livre' }, groups)).toBeNull()
    expect(laneGroupKey({ id: 'Lane_processo', name: 'Processo' }, groups)).toBeNull()
    expect(laneGroupKey({ id: 'Lane_x1', name: '' }, groups)).toBeNull()
    expect(laneGroupKey(undefined, groups)).toBeNull()
  })

  it('o clique só conta no cabeçalho da raia, com o zoom aplicado', () => {
    const box = { x: 100, width: 800 }
    expect(isInLaneHead(box, 20, 1, 140)).toBe(true) // 140 - 20 - 100 = 20
    expect(isInLaneHead(box, 20, 1, 160)).toBe(false) // 40 > 30
    expect(isInLaneHead(box, 20, 0.5, 140)).toBe(false) // 20 > 15
    expect(isInLaneHead(box, 20, 1, 110)).toBe(false) // à esquerda da raia
  })

  const setup = () => {
    const handlers: Record<string, (event: unknown) => unknown> = {}
    const eventBus = { on: vi.fn((name: string, _priority: number, fn: (event: unknown) => unknown) => { handlers[name] = fn }), fire: vi.fn() }
    const canvas = { _container: { getBoundingClientRect: () => ({ left: 20 }) }, getAbsoluteBBox: () => ({ x: 100, width: 800 }), viewbox: () => ({ scale: 1 }) }
    new TmsaLaneNaming(eventBus, canvas)
    return { handlers, eventBus }
  }
  const lane = { businessObject: { $type: 'bpmn:Lane' } }

  it('o duplo clique numa raia não abre a caixa de texto: bloqueia e pede a lista de grupos', () => {
    const { handlers, eventBus } = setup()
    expect(handlers['directEditing.activate.allowed']({ element: lane })).toBe(false)
    expect(eventBus.fire).toHaveBeenCalledWith('tmsa.lane.pick', { element: lane })
  })

  it('a edição de texto continua nas etapas e no pool', () => {
    const { handlers, eventBus } = setup()
    expect(handlers['directEditing.activate.allowed']({ element: { businessObject: { $type: 'bpmn:UserTask' } } })).toBeUndefined()
    expect(handlers['directEditing.activate.allowed']({ element: { businessObject: { $type: 'bpmn:Participant' } } })).toBeUndefined()
    expect(eventBus.fire).not.toHaveBeenCalled()
  })

  it('o clique no nome da raia abre a lista; o clique no meio dela não', () => {
    const { handlers, eventBus } = setup()
    handlers['element.click']({ element: lane, originalEvent: { clientX: 140 } })
    expect(eventBus.fire).toHaveBeenCalledTimes(1)
    handlers['element.click']({ element: lane, originalEvent: { clientX: 400 } })
    handlers['element.click']({ element: { businessObject: { $type: 'bpmn:UserTask' } }, originalEvent: { clientX: 140 } })
    expect(eventBus.fire).toHaveBeenCalledTimes(1)
  })
})
