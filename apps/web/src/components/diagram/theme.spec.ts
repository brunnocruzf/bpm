import { afterEach, describe, expect, it, vi } from 'vitest'
import BpmnRenderer from 'bpmn-js/lib/draw/BpmnRenderer'
import { contrastRatio } from '../../composables/contrast'
import { TmsaBpmnRenderer } from './theme'

const SVG_NS = 'http://www.w3.org/2000/svg'

// Imita o bpmn-js: a forma principal e, em seguida, o nome da raia/pool, nessa ordem.
function drawLikeBpmnJs(parentGfx: SVGElement) {
  const shape = document.createElementNS(SVG_NS, 'rect')
  shape.setAttribute('class', 'main-shape')
  parentGfx.appendChild(shape)
  const label = document.createElementNS(SVG_NS, 'text')
  label.setAttribute('class', 'lane-name')
  parentGfx.appendChild(label)
  return shape
}

describe('cabeçalho de raia e pool', () => {
  afterEach(() => vi.restoreAllMocks())

  it.each([
    ['bpmn:Lane', 'tm-bpmn-lane-head'],
    ['bpmn:Participant', 'tm-bpmn-pool-head'],
  ])('%s: o retângulo vem depois da forma e antes do nome, para não cobri-lo', (type, headClass) => {
    vi.spyOn(BpmnRenderer.prototype, 'drawShape').mockImplementation(function (parentGfx: SVGElement) {
      return drawLikeBpmnJs(parentGfx)
    })
    const renderer = Object.create(TmsaBpmnRenderer.prototype)
    const parentGfx = document.createElementNS(SVG_NS, 'g')

    renderer.drawShape(parentGfx, { height: 164, businessObject: { $type: type, id: 'raia', $parent: { flowElements: [] } } })

    const order = [...parentGfx.children].map((child) => child.getAttribute('class'))
    expect(order).toEqual(['main-shape', headClass, 'lane-name'])
  })
})

// Cores do tema do diagrama (diagram.scss), critério do ticket 1:
// rótulos e textos >= 4,5:1 sobre branco; linhas, bordas e ícones >= 3:1.
const textColors: Record<string, string> = {
  'rótulo padrão de caminho': '#33465a',
  'nome de raia/pool': '#344659',
  'rótulo de retorno': '#87500f',
  'rótulo de caminho negativo': '#9b3636',
  'rótulo de caminho positivo': '#1b6b47',
  'texto do nº da etapa': '#3a4c5e',
  'texto do selo de prazo': '#4a5c6e',
  'legenda do acompanhamento': '#526477',
  'selo ✓ de concluída': '#1b6b47',
}

const lineColors: Record<string, string> = {
  'borda/ícone de tarefa humana': '#2b6cb0',
  'borda/ícone de integração': '#6b4bc4',
  'borda de decisão': '#586a7c',
  'marca de decisão': '#33434f',
  'borda de início/fim concluído': '#23885b',
  'borda de fim negativo e caminho negativo': '#b54545',
  'borda de fim de ramo e ícone de prazo': '#6b7c8c',
  'borda/ícone de timer': '#0b7285',
  'linha de retorno': '#a86513',
  'caminho comum e marca de caminho padrão': '#7d8d9c',
  'borda de tipos no acompanhamento': '#7d8d9c',
  'círculo do nº da etapa': '#7d8d9c',
}

describe('contraste do tema do diagrama', () => {
  it.each(Object.entries(textColors))('texto %s atinge 4,5:1 sobre branco', (_name, color) => {
    expect(contrastRatio(color, '#ffffff')).toBeGreaterThanOrEqual(4.5)
  })

  it.each(Object.entries(lineColors))('linha/borda/ícone %s atinge 3:1 sobre branco', (_name, color) => {
    expect(contrastRatio(color, '#ffffff')).toBeGreaterThanOrEqual(3)
  })
})
