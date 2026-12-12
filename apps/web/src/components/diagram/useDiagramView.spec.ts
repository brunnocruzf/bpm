import { defineComponent, h, shallowRef } from 'vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { useDiagramView } from './useDiagramView'

// o módulo do minimapa só carrega no navegador
vi.mock('diagram-js-minimap', () => ({ default: {} }))

// viewer mínimo: só o que a seleção e o destaque usam
function fakeViewer() {
  const markers = new Set<string>()
  const task = (id: string, extra: Record<string, unknown> = {}) => ({ id, businessObject: { $type: 'bpmn:UserTask' }, incoming: [], outgoing: [], ...extra })
  const a: any = task('a'); const b: any = task('b')
  const flow = { id: 'a_b', source: a, target: b }
  a.outgoing.push(flow); b.incoming.push(flow)
  const elements: Record<string, any> = { a, b, a_b: flow }
  const canvas = {
    zoom: () => 1, resized: () => {}, getSize: () => ({ width: 800, height: 600 }), viewbox: () => ({ x: 0, y: 0, width: 800, height: 600, scale: 1 }),
    addMarker: (id: string, cls: string) => markers.add(`${id}:${cls}`), removeMarker: (id: string, cls: string) => markers.delete(`${id}:${cls}`),
  }
  const services: Record<string, unknown> = {
    canvas, elementRegistry: { get: (id: string) => elements[id], getAll: () => Object.values(elements) }, eventBus: { on: () => {} }, minimap: { open: () => {}, close: () => {} },
  }
  return { viewer: { get: (name: string) => services[name] }, markers }
}

function setup() {
  window.matchMedia = (() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} })) as unknown as typeof window.matchMedia
  let view!: ReturnType<typeof useDiagramView>
  mount(defineComponent({ setup() { view = useDiagramView({ layout: shallowRef(null), editing: () => false }); return () => h('div') } }))
  const canvasEl = document.createElement('div')
  view.canvasEl.value = canvasEl
  const { viewer, markers } = fakeViewer()
  view.attach(viewer)
  return { view, canvasEl, markers }
}

describe('seleção e destaque no diagrama', () => {
  it('selecionar uma etapa marca o selo e mantém o destaque dos caminhos ao redor dela', () => {
    const { view, canvasEl, markers } = setup()
    view.select('a')
    expect(markers).toContain('a:tm-selected')
    expect(markers).toContain('b:on')
    expect(canvasEl.classList.contains('tm-focus')).toBe(true)
  })

  it('desmarcar (fechar o painel) tira o selo e o destaque', () => {
    const { view, canvasEl, markers } = setup()
    view.select('a')
    view.select(null)
    expect([...markers]).toEqual([])
    expect(view.selectedId.value).toBeNull()
    expect(canvasEl.classList.contains('tm-focus')).toBe(false)
  })

  it('a etapa marcada ao abrir a aba fica marcada, sem esmaecer o resto', () => {
    const { view, canvasEl, markers } = setup()
    view.select('a', { highlight: false })
    expect(markers).toContain('a:tm-selected')
    expect(canvasEl.classList.contains('tm-focus')).toBe(false)
    view.clearHover()
    expect(canvasEl.classList.contains('tm-focus')).toBe(false)
  })
})
