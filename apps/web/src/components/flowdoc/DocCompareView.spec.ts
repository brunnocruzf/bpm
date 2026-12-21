import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DocCompareView from './DocCompareView.vue'
import { flowDocApi } from '@/api/flowDoc'
import type { DocDiff, DocRevision } from './types'

// O visualizador do bpmn-js não inicializa no jsdom (precisa de medidas de SVG): um falso registra o que a tela pede a ele.
const fake = vi.hoisted(() => ({ viewers: [] as { xml: string; markers: string[]; destroyed: boolean }[] }))
vi.mock('bpmn-js/lib/NavigatedViewer', () => ({
  default: class FakeViewer {
    state = { xml: '', markers: [] as string[], destroyed: false }
    constructor() { fake.viewers.push(this.state) }
    async importXML(xml: string) { this.state.xml = xml }
    get(name: string) {
      if (name === 'canvas') return { zoom: () => undefined, addMarker: (id: string, marker: string) => this.state.markers.push(`${id}:${marker}`) }
      return { get: (id: string) => ({ id }) } // elementRegistry
    }
    destroy() { this.state.destroyed = true }
  },
}))
vi.mock('../diagram/theme', () => ({ diagramTextRenderer: {}, diagramThemeModule: {} }))
vi.mock('./docBpmnModule', () => ({ docTranslateModule: {} }))
vi.mock('@/api/flowDoc', () => ({ flowDocApi: { compare: vi.fn() } }))

const rev = (number: number, status: DocRevision['status']): DocRevision => ({
  number, status, title: `Rev ${number}`, author: { id: 'u1', name: 'Carlos Lima' }, reviewer: { type: 'user', id: 'u2', name: 'Helena Rocha' },
  requestedAt: '2026-10-01T10:00:00Z', area: 'Compras', hash: `h${number}`, decision: null, supersededBy: null,
})
const revisions = [rev(2, 'current'), rev(1, 'superseded')]

const diff = (over: Partial<DocDiff> = {}): DocDiff => ({
  from: { kind: 'revision', number: 1, xml: '<base/>' },
  to: { kind: 'revision', number: 2, xml: '<comparada/>' },
  layoutOnly: false,
  elements: [
    { change: 'removed', elementId: 't3', name: 'Conferir nota', type: 'Tarefa de usuário' },
    { change: 'added', elementId: 't4', name: 'Receber material', type: 'Tarefa de usuário' },
  ],
  docs: [],
  ...over,
})

const mountView = () => mount(DocCompareView, { props: { flowKey: 'compra_doc', revisions, canSeeDraft: true, initialFrom: '1', initialTo: '2' } })

beforeEach(() => {
  vi.clearAllMocks()
  fake.viewers.length = 0
})

describe('DocCompareView: diagramas lado a lado', () => {
  it('desenha a base e a comparada depois que o resultado chega e marca o que saiu e o que entrou', async () => {
    vi.mocked(flowDocApi.compare).mockResolvedValue(diff())
    const w = mountView()
    await flushPromises()
    await vi.waitFor(() => expect(fake.viewers).toHaveLength(2))

    // os painéis existem na tela (antes eles só apareciam depois do desenho e ficavam em branco)
    expect(w.find('[aria-label="Diagrama da versão base"]').exists()).toBe(true)
    expect(w.find('[aria-label="Diagrama da versão comparada"]').exists()).toBe(true)
    expect(fake.viewers[0].xml).toBe('<base/>')
    expect(fake.viewers[1].xml).toBe('<comparada/>')
    expect(fake.viewers[0].markers).toEqual(['t3:cmp-removed'])
    expect(fake.viewers[1].markers).toEqual(['t4:cmp-added'])
  })

  it('só a última consulta vale: uma resposta velha que chega depois não troca o que está na tela', async () => {
    let releaseOld!: (d: DocDiff) => void
    vi.mocked(flowDocApi.compare)
      .mockImplementationOnce(() => new Promise<DocDiff>((resolve) => { releaseOld = resolve }))
      .mockResolvedValueOnce(diff({
        from: { kind: 'revision', number: 2, xml: '<nova-base/>' },
        to: { kind: 'draft', xml: '<novo-rascunho/>' },
        elements: [{ change: 'renamed', elementId: 'x1', name: 'Resposta nova', type: 'Tarefa de usuário', was: 'Antes' }],
      }))
    const w = mountView()
    await flushPromises()

    await w.find('#cmp-to').setValue('draft')
    await flushPromises()
    await vi.waitFor(() => expect(fake.viewers.some((v) => v.xml === '<novo-rascunho/>')).toBe(true))
    expect(w.text()).toContain('Resposta nova')

    releaseOld(diff({ elements: [{ change: 'added', elementId: 'old', name: 'Resposta velha', type: 'Tarefa de usuário' }] }))
    await flushPromises()
    expect(w.text()).toContain('Resposta nova')
    expect(w.text()).not.toContain('Resposta velha')
    expect(fake.viewers.some((v) => v.xml === '<comparada/>')).toBe(false)
  })

  it('erro do servidor aparece como aviso e a lista anterior sai da tela', async () => {
    vi.mocked(flowDocApi.compare).mockResolvedValueOnce(diff()).mockRejectedValueOnce(new Error('Escolha duas versões diferentes para comparar.'))
    const w = mountView()
    await flushPromises()
    expect(w.text()).toContain('Conferir nota')

    await w.find('#cmp-to').setValue('1')
    await flushPromises()
    expect(w.find('[role="alert"]').text()).toContain('Escolha duas versões diferentes para comparar.')
    expect(w.text()).not.toContain('Conferir nota')
  })
})
