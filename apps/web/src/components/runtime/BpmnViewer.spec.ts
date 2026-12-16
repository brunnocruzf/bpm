import { flushPromises, mount } from '@vue/test-utils'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import BpmnViewer from './BpmnViewer.vue'

// O estado do "canvas" falsificado é compartilhado: os testes conferem o que o componente mandou enquadrar.
const state = vi.hoisted(() => {
  type Viewbox = { x: number; y: number; width: number; height: number; scale: number }
  const shared = {
    current: { x: 0, y: 0, width: 800, height: 600, scale: 1 } as Viewbox,
    viewboxes: [] as Viewbox[],
    zoom: 1,
    zoomCalls: [] as unknown[],
    markers: [] as string[],
  }
  const elements: Record<string, any> = {
    a: { id: 'a', x: 100, y: 100, width: 100, height: 80, businessObject: { $type: 'bpmn:UserTask' } },
    b: { id: 'b', x: 400, y: 100, width: 100, height: 80, businessObject: { $type: 'bpmn:UserTask' } },
    a_b: { id: 'a_b', businessObject: { $type: 'bpmn:SequenceFlow' } },
  }
  class FakeViewer {
    canvas = {
      viewbox: (next?: Viewbox) => {
        if (next) {
          shared.current = { ...next, scale: 1 }
          shared.viewboxes.push(next)
        }
        return { ...shared.current }
      },
      zoom: (value?: unknown) => {
        if (typeof value === 'number') shared.zoom = value
        shared.zoomCalls.push(value)
        return shared.zoom
      },
      resized: () => {},
      addMarker: (id: string, cls: string) => shared.markers.push(`${id}:${cls}`),
      removeMarker: () => {},
      getRootElement: () => ({ children: [] }),
      getActiveLayer: () => ({ getBBox: () => ({ x: 0, y: 0, width: 1200, height: 800 }) }),
    }
    registry = { get: (id: string) => elements[id], getAll: () => Object.values(elements) }
    get(name: string) {
      if (name === 'canvas') return this.canvas
      if (name === 'elementRegistry') return this.registry
      if (name === 'eventBus') return { on: () => {} }
      if (name === 'minimap') return { open: () => {}, close: () => {} }
      return undefined
    }
    destroy() {}
    async importXML() {}
  }
  return { shared, FakeViewer }
})

vi.mock('diagram-js-minimap', () => ({ default: {} }))
vi.mock('bpmn-js/lib/NavigatedViewer', () => ({ default: state.FakeViewer }))
vi.mock('../diagram/model', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../diagram/model')>()
  return { ...actual, layoutAndImport: vi.fn(async () => null), xmlCacheKey: vi.fn(async () => 'cache') }
})

const base = { xml: '<bpmn/>', flowKey: 'demo', version: 1 }

// jsdom não tem matchMedia; o composable de visão o usa ao montar
beforeAll(() => {
  window.matchMedia = (() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} })) as unknown as typeof window.matchMedia
})

async function mountViewer(props: Record<string, unknown> = {}) {
  const wrapper = mount(BpmnViewer, { props: { ...base, ...props } })
  await flushPromises()
  await flushPromises()
  const note = wrapper.find('.tm-note.err')
  if (note.exists()) throw new Error('render falhou: ' + note.text())
  return wrapper
}

beforeEach(() => {
  state.shared.current = { x: 0, y: 0, width: 800, height: 600, scale: 1 }
  state.shared.viewboxes = []
  state.shared.zoom = 1
  state.shared.zoomCalls = []
})

describe('centrar a execução no diagrama (ticket diagrama-centralizar-etapa-ativa)', () => {
  it('ao abrir com etapa ativa, centra nela sem selecionar', async () => {
    await mountViewer({ active: ['a'] })
    // elemento a: x=100..200, y=100..180 → centro (150, 140); canvas 800×600 sem margem
    expect(state.shared.viewboxes.at(-1)).toEqual({ x: -250, y: -160, width: 800, height: 600 })
    // centralizar não seleciona: nenhum selo de seleção foi pedido
    expect(state.shared.markers.filter((m) => m.includes('tm-selected'))).toEqual([])
  })

  it('quando o conjunto ativo muda, recentra na nova etapa', async () => {
    const wrapper = await mountViewer({ active: ['a'] })
    await wrapper.setProps({ active: ['b'] })
    await flushPromises()
    // elemento b: centro (450, 140)
    expect(state.shared.viewboxes.at(-1)).toEqual({ x: 50, y: -160, width: 800, height: 600 })
  })

  it('entre polls iguais, a posição e o zoom da pessoa não mudam', async () => {
    const wrapper = await mountViewer({ active: ['a'] })
    // a pessoa dá pan: muda a viewbox no canvas corrente
    state.shared.current = { x: -5000, y: 0, width: 800, height: 600, scale: 1 }
    // novo render com o mesmo ativo (o poll traz o XML igual e um completed novo)
    await wrapper.setProps({ completed: ['z'] })
    await flushPromises()
    expect(state.shared.current).toEqual({ x: -5000, y: 0, width: 800, height: 600, scale: 1 })
    expect(state.shared.viewboxes.at(-1)).toEqual({ x: -5000, y: 0, width: 800, height: 600, scale: 1 })
  })

  it('a interação manual vale até a próxima mudança do conjunto ativo', async () => {
    const wrapper = await mountViewer({ active: ['a'] })
    state.shared.current = { x: -5000, y: 0, width: 800, height: 600, scale: 1 }
    await wrapper.setProps({ completed: ['z'] })
    await flushPromises()
    await wrapper.setProps({ active: ['b'] })
    await flushPromises()
    expect(state.shared.viewboxes.at(-1)).toEqual({ x: 50, y: -160, width: 800, height: 600 })
  })

  it('com ramos paralelos, enquadra o grupo ativo inteiro', async () => {
    await mountViewer({ active: ['a', 'b'] })
    // grupo: x=100..500, y=100..180 → zoom 1 (cabe com folga), centro (300, 140)
    expect(state.shared.zoomCalls).toContain(1)
    expect(state.shared.viewboxes.at(-1)).toEqual({ x: -100, y: -160, width: 800, height: 600 })
  })

  it('elemento ativo inexistente no registry: mantém o enquadramento, sem erro', async () => {
    await mountViewer({ active: ['zzz'] })
    expect(state.shared.viewboxes).toEqual([])
  })

  it('sem etapa ativa, mantém o fluxo inteiro como hoje', async () => {
    await mountViewer({ active: [] })
    expect(state.shared.viewboxes).toEqual([])
  })
})
