import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import { mount, type VueWrapper } from '@vue/test-utils'
import PrimeVue from 'primevue/config'
import DiagramToolbar from './DiagramToolbar.vue'
import { useDiagramExpand, type DiagramExpand } from './useDiagramExpand'
import type { DiagramView } from './useDiagramView'

// Barra do diagrama. No editor de fluxos executáveis ela recebe `expand` e troca a "Tela cheia" do cartão por "Ampliar" e,
// já ampliado, "Tela cheia" da PÁGINA INTEIRA (a do cartão esconderia os diálogos do app, que ficam no body). Sem `expand`
// (acompanhamento) ou em tela estreita (abaixo de 760 px), vale a "Tela cheia" de sempre. `reduced` aqui só evita montar a
// busca (PrimeVue AutoComplete): os botões de ampliar não dependem dele.

const makeView = (narrow = false) => {
  const view = {
    zoomPercent: ref(100), minimapOpen: ref(false), numbersOn: ref(true), legendOn: ref(true), fullscreen: ref(false), narrow: ref(narrow), rootEl: ref<HTMLElement>(),
    zoomIn: vi.fn(), zoomOut: vi.fn(), fit: vi.fn(), toggleFullscreen: vi.fn(), toggleMinimap: vi.fn(), toggleNumbers: vi.fn(), toggleLegend: vi.fn(),
    searchItems: () => [], goTo: vi.fn(),
  }
  return view as unknown as DiagramView & typeof view
}

let wrapper: VueWrapper | null = null
let expand: DiagramExpand | null = null

const setFullscreenEnabled = (on: boolean) => Object.defineProperty(document, 'fullscreenEnabled', { value: on, configurable: true })
const setFullscreenElement = (el: Element | null) => Object.defineProperty(document, 'fullscreenElement', { value: el, configurable: true })

const build = (opts: { narrow?: boolean; withExpand?: boolean; fullscreenEnabled?: boolean; reduced?: boolean } = {}) => {
  document.body.innerHTML = '<div id="app"><section id="card"></section></div>'
  setFullscreenEnabled(opts.fullscreenEnabled ?? true)
  const view = makeView(opts.narrow ?? false)
  expand = opts.withExpand === false ? null : useDiagramExpand({ root: () => document.getElementById('card'), resized: vi.fn(), escBusy: () => false })
  wrapper = mount(DiagramToolbar, { props: { view, reduced: opts.reduced ?? true, ...(expand ? { expand } : {}) }, global: { plugins: opts.reduced === false ? [PrimeVue] : [] } })
  // sem `expand` (withExpand: false) o teste não usa o valor: o cast evita um `!` em cada uso
  return { view, expand: expand as DiagramExpand }
}

const btn = (label: string) => wrapper!.find(`button[aria-label="${label}"]`)

beforeEach(() => {
  window.scrollTo = vi.fn() as never
  document.documentElement.requestFullscreen = vi.fn(() => Promise.resolve()) as never
  document.exitFullscreen = vi.fn(() => Promise.resolve())
})

afterEach(() => {
  wrapper?.unmount()
  wrapper = null
  expand?.dispose()
  expand = null
  setFullscreenElement(null)
  document.body.innerHTML = ''
})

describe('barra do diagrama sem `expand` (acompanhamento): a "Tela cheia" do cartão de sempre', () => {
  it('mostra "Tela cheia" e não mostra "Ampliar"; o clique chama a tela cheia do painel', async () => {
    const { view } = build({ withExpand: false })
    expect(btn('Ampliar').exists()).toBe(false)
    await btn('Tela cheia').trigger('click')
    expect(view.toggleFullscreen).toHaveBeenCalledTimes(1)
  })
})

describe('barra do diagrama com `expand` (editor de fluxos executáveis)', () => {
  it('normal: só "Ampliar" (rótulo, aria-label e title iguais); não há "Tela cheia", nem a nova nem a do cartão', () => {
    build()
    const ampliar = btn('Ampliar')
    expect(ampliar.exists()).toBe(true)
    expect(ampliar.attributes('title')).toBe('Ampliar')
    expect(ampliar.find('.lbl').text()).toBe('Ampliar')
    expect(btn('Tela cheia').exists()).toBe(false)
    expect(btn('Sair da tela cheia (Esc)').exists()).toBe(false)
  })

  it('o clique em "Ampliar" amplia sem tocar na tela cheia do cartão; o MESMO botão vira "Reduzir (Esc)"', async () => {
    const { view, expand } = build()
    const antes = btn('Ampliar').element
    await btn('Ampliar').trigger('click')
    expect(expand.state.value).toBe('expanded')
    expect(view.toggleFullscreen).not.toHaveBeenCalled()
    const reduzir = btn('Reduzir (Esc)')
    expect(reduzir.exists()).toBe(true)
    expect(reduzir.element).toBe(antes) // o foco do teclado continua nele
    expect(reduzir.attributes('title')).toBe('Reduzir (Esc)')
    expect(btn('Ampliar').exists()).toBe(false)
  })

  it('ampliado: aparece "Tela cheia", que pede a tela cheia da PÁGINA (documentElement), nunca do cartão', async () => {
    build()
    await btn('Ampliar').trigger('click')
    const tela = btn('Tela cheia')
    expect(tela.exists()).toBe(true)
    await tela.trigger('click')
    expect(document.documentElement.requestFullscreen).toHaveBeenCalledTimes(1)
  })

  it('em tela cheia o botão vira "Sair da tela cheia (Esc)" e "Reduzir (Esc)" segue ao lado', async () => {
    const { expand } = build()
    await btn('Ampliar').trigger('click')
    await btn('Tela cheia').trigger('click')
    setFullscreenElement(document.documentElement)
    document.dispatchEvent(new Event('fullscreenchange'))
    await nextTick()
    expect(expand.state.value).toBe('fullscreen')
    expect(btn('Sair da tela cheia (Esc)').exists()).toBe(true)
    expect(btn('Reduzir (Esc)').exists()).toBe(true)
    await btn('Sair da tela cheia (Esc)').trigger('click')
    expect(document.exitFullscreen).toHaveBeenCalled()
  })

  it('sem fullscreenEnabled o botão "Tela cheia" não existe, mesmo ampliado', async () => {
    build({ fullscreenEnabled: false })
    await btn('Ampliar').trigger('click')
    expect(btn('Reduzir (Esc)').exists()).toBe(true)
    expect(btn('Tela cheia').exists()).toBe(false)
  })

  it('em tela estreita (abaixo de 760 px) não há "Ampliar": fica a "Tela cheia" do cartão, como antes', async () => {
    const { view } = build({ narrow: true })
    expect(btn('Ampliar').exists()).toBe(false)
    await btn('Tela cheia').trigger('click')
    expect(view.toggleFullscreen).toHaveBeenCalledTimes(1)
  })
})

describe('Esc com o foco na busca de etapa (PrimeVue AutoComplete trata o Esc sempre, até sem lista)', () => {
  const searchInput = () => wrapper!.find('.dg-search input')
  const esc = () => searchInput().trigger('keydown', { key: 'Escape' })

  it('ampliado e sem lista aberta, o Esc reduz o cartão (senão o segundo Esc nunca faria nada)', async () => {
    const { expand } = build({ reduced: false })
    await btn('Ampliar').trigger('click')
    expect(expand.state.value).toBe('expanded')
    await esc()
    expect(expand.state.value).toBe('normal')
  })

  it('com a lista de sugestões aberta o Esc é só dela: o cartão continua ampliado', async () => {
    const { expand } = build({ reduced: false })
    await btn('Ampliar').trigger('click')
    wrapper!.find('.dg-search').element.insertAdjacentHTML('beforeend', '<div class="p-autocomplete-overlay"><ul role="listbox"></ul></div>')
    await esc()
    expect(expand.state.value).toBe('expanded')
  })

  it('no estado normal o Esc na busca não faz nada com o cartão', async () => {
    const { expand } = build({ reduced: false })
    await esc()
    expect(expand.state.value).toBe('normal')
  })

  it('em tela cheia o Esc é do navegador: a busca não reduz', async () => {
    const { expand } = build({ reduced: false })
    await btn('Ampliar').trigger('click')
    await btn('Tela cheia').trigger('click')
    setFullscreenElement(document.documentElement)
    document.dispatchEvent(new Event('fullscreenchange'))
    await nextTick()
    expect(expand.state.value).toBe('fullscreen')
    await esc()
    expect(expand.state.value).toBe('fullscreen')
  })
})
