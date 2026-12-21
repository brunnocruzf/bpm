import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import {
  ARTIFACT_TYPES,
  DOC_PALETTE,
  NOT_SUPPORTED,
  allPaletteEntries,
  bpmnTypeLabel,
  countSupportedTypes,
  elementCategory,
  glyphSpecForElement,
  isActivityType,
  isSubprocessOrCall,
} from './docPaletteData'
import { buildDocShape, translateDoc, triggerPaletteEntry } from './docBpmnModule'
import DocPalette from './DocPalette.vue'

describe('Paleta BPMN completa em português (N37 FE1)', () => {
  it('oferece os 70 tipos BPMN suportados (incluindo variantes não interruptivas) e lista os 4 recursos sem suporte', () => {
    expect(countSupportedTypes()).toBe(70)
    expect(NOT_SUPPORTED).toEqual([
      'Coreografia',
      'Conversação',
      'Evento múltiplo e múltiplo paralelo',
      'DataInput e DataOutput isolados',
    ])

    // 4 ferramentas + 6 ligações + 3 operações de raia + 2 artefatos (Grupo e Anotação) fora dos 70 tipos
    const entries = allPaletteEntries()
    expect(entries.filter((e) => e.actionKind === 'tool')).toHaveLength(4)
    expect(entries.filter((e) => e.actionKind === 'connection')).toHaveLength(6)
    expect(entries.filter((e) => e.actionKind === 'lane')).toHaveLength(3)
    expect(entries.filter((e) => e.shape && ARTIFACT_TYPES.has(e.shape.bpmnType)).map((e) => e.shape!.bpmnType).sort())
      .toEqual(['bpmn:Group', 'bpmn:TextAnnotation'])
  })

  it('traduz textos do bpmn-js para português com suporte a placeholders', () => {
    expect(translateDoc('Change element')).toBe('Trocar tipo')
    expect(translateDoc('User task')).toBe('Tarefa de usuário')
    expect(translateDoc('Exclusive gateway')).toBe('Gateway exclusivo')
    expect(translateDoc('Parallel multi-instance')).toBe('Multi-instância paralela')
    expect(translateDoc('Abrir {item}', { item: 'raia' })).toBe('Abrir raia')
  })

  it('classifica categorias, atividades, subprocessos e rótulos BPMN corretamente', () => {
    expect(elementCategory('bpmn:UserTask')).toBe('activity')
    expect(elementCategory('bpmn:BoundaryEvent')).toBe('event')
    expect(elementCategory('bpmn:InclusiveGateway')).toBe('gateway')
    expect(elementCategory('bpmn:DataStoreReference')).toBe('data')
    expect(elementCategory('bpmn:TextAnnotation')).toBe('annotation')
    expect(elementCategory('bpmn:Participant')).toBe('pool')
    expect(elementCategory('bpmn:Lane')).toBe('lane')
    expect(elementCategory('bpmn:Group')).toBe('group')
    expect(elementCategory('bpmn:MessageFlow')).toBe('flow')

    expect(isActivityType('bpmn:ServiceTask')).toBe(true)
    expect(isActivityType('bpmn:ExclusiveGateway')).toBe(false)
    expect(isSubprocessOrCall('bpmn:CallActivity')).toBe(true)
    expect(isSubprocessOrCall('bpmn:SubProcess')).toBe(true)
    expect(isSubprocessOrCall('bpmn:Task')).toBe(false)

    expect(bpmnTypeLabel('bpmn:SubProcess', { triggeredByEvent: true })).toBe('Subprocesso de evento')
    expect(bpmnTypeLabel('bpmn:Participant', { processRef: null })).toBe('Pool recolhido')
    expect(glyphSpecForElement({ businessObject: { $type: 'bpmn:BoundaryEvent', cancelActivity: false, eventDefinitions: [{ $type: 'bpmn:TimerEventDefinition' }] } }))
      .toEqual({ t: 'event', pos: 'boundary', m: 'timer', ni: true })
  })

  it('buildDocShape e triggerPaletteEntry criam formas de cada grupo (teclado e ponteiro) e anexam borda à atividade', () => {
    const createdShapes: any[] = []
    const createStart = vi.fn()
    const select = vi.fn()
    const splitLane = vi.fn()
    const addLane = vi.fn()
    const activateHand = vi.fn()
    const startConnect = vi.fn()

    const existingTask = { id: 'T1', x: 100, y: 100, width: 100, height: 80, businessObject: { $type: 'bpmn:UserTask' } }
    const existingPool = { id: 'P1', x: 20, y: 20, width: 600, height: 220, businessObject: { $type: 'bpmn:Participant', processRef: { id: 'Proc1' } } }
    const root = { id: 'Collab', children: [existingPool], businessObject: { $type: 'bpmn:Collaboration' } }

    const modeler = {
      get(name: string) {
        if (name === 'elementFactory') {
          return {
            createParticipantShape: (opts: any) => ({ ...opts, width: 600, height: opts.isExpanded ? 200 : 60, businessObject: { $type: 'bpmn:Participant' } }),
            createShape: (opts: any) => ({ ...opts, width: 100, height: 80, businessObject: { $type: opts.type } }),
          }
        }
        if (name === 'bpmnFactory') return {}
        if (name === 'canvas') return { getRootElement: () => root, viewbox: () => ({ x: 0, y: 0, width: 900, height: 500 }) }
        if (name === 'elementRegistry') {
          const all = [existingPool, existingTask]
          return { filter: (fn: (el: any) => boolean) => all.filter(fn) }
        }
        if (name === 'selection') return { get: () => [existingTask], select }
        if (name === 'create') return { start: createStart }
        if (name === 'modeling') {
          return {
            createShape: (shape: any, pos: any, parent: any, opts?: any) => {
              const res = { shape, pos, parent, opts }
              createdShapes.push(res)
              return res
            },
            splitLane,
            addLane,
          }
        }
        if (name === 'handTool') return { activateHand }
        if (name === 'globalConnect') return { start: startConnect }
        return {}
      },
    }

    // 1. Forma não-interruptiva de borda pelo teclado -> anexa na atividade selecionada com cancelActivity=false
    const bniEntry = allPaletteEntries().find((e) => e.id === 'ev-bni')!
    const timerVar = bniEntry.variants!.find((v) => v.id === 'ev-bni-timer')!
    const built = buildDocShape(modeler, timerVar.shape)
    expect(built.businessObject.cancelActivity).toBe(false)

    triggerPaletteEntry(modeler, bniEntry, { keyboard: true, variant: timerVar })
    expect(createdShapes).toHaveLength(1)
    expect(createdShapes[0].parent).toBe(existingTask)
    expect(createdShapes[0].opts).toEqual({ attach: true })
    expect(select).toHaveBeenCalled()

    // 2. Arrastar/clicar com ponteiro chama create.start
    const taskEntry = allPaletteEntries().find((e) => e.id === 'task-user')!
    triggerPaletteEntry(modeler, taskEntry, { event: new MouseEvent('pointerdown') })
    expect(createStart).toHaveBeenCalledTimes(1)

    // 3. Ferramenta e ligação
    triggerPaletteEntry(modeler, allPaletteEntries().find((e) => e.id === 'hand')!)
    expect(activateHand).toHaveBeenCalledTimes(1)
    const tip = triggerPaletteEntry(modeler, allPaletteEntries().find((e) => e.id === 'sf-c')!)
    expect(startConnect).toHaveBeenCalledTimes(1)
    expect(tip).toContain('Fluxo condicional')

    // 4. Operações de raia
    triggerPaletteEntry(modeler, allPaletteEntries().find((e) => e.id === 'lane')!)
    expect(splitLane).toHaveBeenCalledWith(existingPool, 2)
    triggerPaletteEntry(modeler, allPaletteEntries().find((e) => e.id === 'lane-b')!)
    expect(addLane).toHaveBeenCalledWith(existingPool, 'bottom')
  })

  it('DocPalette abre categoria com contagem, busca no botão Buscar, lista Limites sem jargão e aciona item por teclado (Enter)', async () => {
    const w = mount(DocPalette, { props: { activeTool: null } })
    const catBtns = w.findAll('.pal-cat')
    // 6 categorias + Buscar + Limites
    expect(catBtns).toHaveLength(DOC_PALETTE.length + 2)

    // Abre Eventos e mostra contagem no cabeçalho
    const evBtn = catBtns.find((b) => b.attributes('aria-label') === 'Eventos')!
    await evBtn.trigger('click')
    expect(w.find('.pal-fly').exists()).toBe(true)
    expect(w.find('.pal-n').text()).toBe('38')
    expect(w.text()).toContain('Início por temporizador')

    // Abre Buscar no rodapé da coluna e filtra entre categorias
    const searchBtn = catBtns.find((b) => b.attributes('aria-label') === 'Buscar elemento')!
    await searchBtn.trigger('click')
    await w.find('.pal-search input').setValue('Depósito de dados')
    const items = w.findAll('.pal-item')
    expect(items).toHaveLength(1)
    expect(items[0].text()).toContain('Depósito de dados')

    // Enter insere pelo teclado e fecha flyout
    await items[0].trigger('keydown.enter')
    const emitted = w.emitted('trigger')
    expect(emitted).toHaveLength(1)
    expect((emitted![0][0] as any).keyboard).toBe(true)
    expect((emitted![0][0] as any).entry.id).toBe('ds')
    expect(w.find('.pal-fly').exists()).toBe(false)

    // Limites mostra "O que não está na paleta" com os 4 itens e sem jargão técnico
    const limitsBtn = catBtns.find((b) => b.attributes('aria-label') === 'O que não está na paleta')!
    await limitsBtn.trigger('click')
    expect(w.text()).toContain('O que não está na paleta')
    expect(w.text()).not.toContain('bpmn-js')
    expect(w.text()).not.toContain('F4')
    for (const ns of NOT_SUPPORTED) expect(w.text()).toContain(ns)
  })
})
