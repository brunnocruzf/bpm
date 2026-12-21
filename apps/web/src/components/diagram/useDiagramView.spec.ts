import { defineComponent, h, shallowRef } from 'vue'
import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { useDiagramView } from './useDiagramView'

// o módulo do minimapa só carrega no navegador
vi.mock('diagram-js-minimap', () => ({ default: {} }))

// viewer mínimo: só o que a seleção, o destaque e a centralização usam
type Viewbox = { x: number; y: number; width: number; height: number; scale: number }
function fakeViewer() {
  const markers = new Set<string>()
  const recorded: { viewboxes: Viewbox[]; zooms: unknown[]; resized: number } = { viewboxes: [], zooms: [], resized: 0 }
  let current: Viewbox = { x: 0, y: 0, width: 800, height: 600, scale: 1 }
  const task = (id: string, extra: Record<string, unknown> = {}) => ({ id, businessObject: { $type: 'bpmn:UserTask' }, incoming: [], outgoing: [], ...extra })
  const a: any = task('a', { x: 100, y: 100, width: 100, height: 80 }); const b: any = task('b', { x: 400, y: 100, width: 100, height: 80 })
  const flow = { id: 'a_b', source: a, target: b }
  a.outgoing.push(flow); b.incoming.push(flow)
  const elements: Record<string, any> = { a, b, a_b: flow }
  const canvas = {
    zoom: (value?: unknown) => { if (typeof value === 'number') current = { ...current, scale: value as number }; recorded.zooms.push(value); return current.scale },
    resized: () => { recorded.resized++ },
    getSize: () => ({ width: 800, height: 600 }),
    viewbox: (next?: Viewbox) => {
      if (next) { current = { ...next, scale: next.scale ?? current.scale }; recorded.viewboxes.push(next) }
      return { ...current }
    },
    addMarker: (id: string, cls: string) => markers.add(`${id}:${cls}`), removeMarker: (id: string, cls: string) => markers.delete(`${id}:${cls}`),
  }
  const services: Record<string, unknown> = {
    canvas, elementRegistry: { get: (id: string) => elements[id], getAll: () => Object.values(elements) }, eventBus: { on: () => {} }, minimap: { open: () => {}, close: () => {} },
  }
  return { viewer: { get: (name: string) => services[name] }, markers, recorded }
}

function setup() {
  window.matchMedia = (() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} })) as unknown as typeof window.matchMedia
  let view!: ReturnType<typeof useDiagramView>
  mount(defineComponent({ setup() { view = useDiagramView({ layout: shallowRef(null), editing: () => false }); return () => h('div') } }))
  const canvasEl = document.createElement('div')
  view.canvasEl.value = canvasEl
  const { viewer, markers, recorded } = fakeViewer()
  view.attach(viewer)
  return { view, canvasEl, markers, recorded }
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

describe('recarga do desenho com uma etapa aberta (salvar uma alteração da etapa)', () => {
  it('religar o viewer com a visão anterior mantém a posição e o zoom, sem voltar ao enquadramento inicial', () => {
    const { view } = setup()
    const kept = { x: 900, y: 420, width: 800, height: 600, scale: 0.75 }
    const next = fakeViewer()
    view.attach(next.viewer, { viewbox: kept })
    expect(next.recorded.viewboxes.at(-1)).toEqual(kept)
    expect((next.viewer.get('canvas') as any).viewbox()).toMatchObject({ x: 900, y: 420, scale: 0.75 })
  })
})

describe('centrar na execução (centerOnActive, sem seleção)', () => {
  it('um ativo: centra no elemento e não seleciona', () => {
    const { view, recorded } = setup()
    expect(view.centerOnActive(['a'])).toBe(true)
    // elemento a: x=100..200, y=100..180 → centro (150, 140), canvas 800×600
    expect(recorded.viewboxes.at(-1)).toEqual({ x: -250, y: -160, width: 800, height: 600 })
    expect(view.selectedId.value).toBeNull()
  })

  it('diferente do goTo: centralizar não marca seleção', () => {
    const { view } = setup()
    view.centerOnActive(['a'])
    expect(view.selectedId.value).toBeNull()
    expect(view.goTo('a')).toBe(true)
    expect(view.selectedId.value).toBe('a')
  })

  it('vários ativos (ramos paralelos): enquadra o grupo e centra no meio dele', () => {
    const { view, recorded } = setup()
    expect(view.centerOnActive(['a', 'b'])).toBe(true)
    // grupo x=100..500, y=100..180: cabe a zoom 1; centro (300, 140)
    expect(recorded.viewboxes.at(-1)).toEqual({ x: -100, y: -160, width: 800, height: 600 })
    expect(view.selectedId.value).toBeNull()
  })

  it('zoom sai do piso de 75% quando o desenho está mais afastado', () => {
    const { view, recorded } = setup()
    for (let i = 0; i < 4; i++) view.zoomOut()
    // quatro passos de 10% levam o zoom a 0,6 (abaixo do piso legível de 75%)
    expect(view.centerOnActive(['a'])).toBe(true)
    const lastZoom = recorded.zooms.filter((z) => typeof z === 'number').at(-1) as number
    expect(lastZoom).toBe(0.75)
  })

  it('elemento inexistente ou lista vazia: devolve false e mantém o enquadramento', () => {
    const { view, recorded } = setup()
    expect(view.centerOnActive(['zzz'])).toBe(false)
    expect(view.centerOnActive([])).toBe(false)
    expect(recorded.viewboxes).toEqual([])
  })
})

describe('tela cheia da página inteira (Ampliar) não é deste painel', () => {
  const setFullscreenElement = (el: Element | null) => Object.defineProperty(document, 'fullscreenElement', { value: el, configurable: true })
  const fullscreenChange = async () => { document.dispatchEvent(new Event('fullscreenchange')); await new Promise((r) => setTimeout(r, 50)) }
  afterEach(() => setFullscreenElement(null))

  it('a tela cheia da página inteira (documentElement) não reenquadra o desenho: o zoom fica como está', async () => {
    const { view, recorded } = setup()
    view.rootEl.value = document.createElement('section')
    const antes = recorded.resized
    setFullscreenElement(document.documentElement)
    await fullscreenChange()
    setFullscreenElement(null)
    await fullscreenChange()
    expect(recorded.resized).toBe(antes)
    expect(view.fullscreen.value).toBe(false)
  })

  it('a tela cheia do próprio painel (acompanhamento) continua reenquadrando ao entrar e ao sair', async () => {
    const { view, recorded } = setup()
    const root = document.createElement('section')
    view.rootEl.value = root
    const antes = recorded.resized
    setFullscreenElement(root)
    await fullscreenChange()
    expect(view.fullscreen.value).toBe(true)
    expect(recorded.resized).toBeGreaterThan(antes)
    const entrou = recorded.resized
    setFullscreenElement(null)
    await fullscreenChange()
    expect(view.fullscreen.value).toBe(false)
    expect(recorded.resized).toBeGreaterThan(entrou)
  })
})
