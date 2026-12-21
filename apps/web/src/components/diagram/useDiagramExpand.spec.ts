import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { watch } from 'vue'
import { escHasOwner, markSiblingsInert, useDiagramExpand as useDiagramExpandRaw, type DiagramExpandHost } from './useDiagramExpand'

// Cada instância registra ouvintes em window e document. O spec desfaz todas ao fim de cada teste
// (dispose); sem isso uma instância de um teste antigo reagiria ao Esc e ao fullscreenchange dos seguintes.
const instances: Array<ReturnType<typeof useDiagramExpandRaw>> = []
const useDiagramExpand = (host: DiagramExpandHost) => {
  const api = useDiagramExpandRaw(host)
  instances.push(api)
  return api
}

// Máquina de estados do Ampliar/Tela cheia (Front-end 5). jsdom não tem layout nem tela cheia de
// verdade: aqui valem as transições, o Esc e suas exceções, o inert e a volta da rolagem; medidas
// de tela e o Esc da interface do navegador se confere ao vivo (ver ticket, critério 6).

const buildDom = () => {
  document.body.innerHTML = `
    <div id="app">
      <header id="topbar"><button id="top-btn">Início</button></header>
      <aside id="sidebar"></aside>
      <main id="main">
        <div class="page" id="page"><div class="host" id="host"><section id="card"></section></div></div>
      </main>
      <footer id="footer"></footer>
    </div>
    <div id="portal"><button id="portal-btn">Diálogo</button></div>
  `
}

const makeHost = (escBusy: () => boolean = () => false) => {
  const resized = vi.fn()
  const host: DiagramExpandHost = {
    root: () => document.getElementById('card'),
    resized: resized as unknown as () => void,
    escBusy,
  }
  return { host, resized }
}

const setFsElement = (el: Element | null) => {
  Object.defineProperty(document, 'fullscreenElement', { value: el, configurable: true })
}
const setFsEnabled = (on: boolean) => {
  Object.defineProperty(document, 'fullscreenEnabled', { value: on, configurable: true })
}
const fsChange = () => document.dispatchEvent(new Event('fullscreenchange'))

/** keydown de Esc na janela, com as variantes que o composable precisa ignorar */
const pressEsc = (opts: { prevented?: boolean; composing?: boolean } = {}) => {
  const e = new KeyboardEvent('keydown', { key: 'Escape', cancelable: true, bubbles: true })
  if (opts.composing) Object.defineProperty(e, 'isComposing', { value: true })
  if (opts.prevented) e.preventDefault()
  window.dispatchEvent(e)
}

const flush = () => new Promise((r) => setTimeout(r, 0))

const stubFullscreen = (opts: { enabled?: boolean } = {}) => {
  setFsElement(null)
  setFsEnabled(opts.enabled ?? true)
  document.exitFullscreen = vi.fn(() => Promise.resolve())
  document.documentElement.requestFullscreen = vi.fn(() => Promise.resolve()) as never
}

beforeEach(() => {
  buildDom()
  vi.stubGlobal('scrollTo', vi.fn())
  window.scrollTo = vi.fn() as never
  Object.defineProperty(window, 'scrollY', { value: 240, configurable: true })
  document.documentElement.style.overflow = ''
})

afterEach(() => {
  while (instances.length) instances.pop()!.dispose()
  setFsElement(null)
  const html = document.documentElement
  html.style.overflow = ''
  html.style.paddingRight = ''
  // desfaz as medidas de tela que um teste tenha forçado (jsdom não tem layout: clientWidth é sempre 0)
  delete (html as unknown as Record<string, unknown>).clientWidth
  Object.defineProperty(window, 'innerWidth', { value: 1024, configurable: true, writable: true })
})

describe('useDiagramExpand — transições', () => {
  it('Ampliar: reserva o lugar, trava a rolagem, marca o resto de inert e anuncia; Reduzir desfaz tudo e devolve o scroll', async () => {
    const { host, resized } = makeHost()
    const api = useDiagramExpand(host)

    api.toggleExpand()
    expect(api.state.value).toBe('expanded')
    expect(api.announcement.value).toBe('Editor ampliado. Esc para reduzir.')
    expect(resized).toHaveBeenCalled()

    const ph = document.querySelector('.dx-expand-placeholder')
    expect(ph).not.toBeNull()
    expect(ph?.getAttribute('aria-hidden')).toBe('true')
    expect(ph?.parentElement).toBe(document.getElementById('host'))
    expect(document.getElementById('card')?.previousElementSibling).toBe(ph)

    expect(document.documentElement.style.overflow).toBe('hidden')
    for (const id of ['topbar', 'sidebar', 'footer']) {
      expect(document.getElementById(id)?.hasAttribute('inert')).toBe(true)
    }
    // nada fora de #app e nada no caminho do cartão fica inerte
    for (const id of ['portal', 'app', 'main', 'page', 'host', 'card']) {
      expect(document.getElementById(id)?.hasAttribute('inert')).toBe(false)
    }

    await api.toggleExpand() // Reduzir (mesmo botão)
    expect(api.state.value).toBe('normal')
    expect(api.announcement.value).toBe('Editor reduzido.')
    expect(document.querySelector('.dx-expand-placeholder')).toBeNull()
    expect(document.documentElement.style.overflow).toBe('')
    for (const id of ['topbar', 'sidebar', 'footer']) {
      expect(document.getElementById(id)?.hasAttribute('inert')).toBe(false)
    }
    expect(window.scrollTo).toHaveBeenCalledWith({ left: 0, top: 240, behavior: 'instant' })
    expect(resized).toHaveBeenCalledTimes(2)
  })

  it('Reduzir só tira o espaço reservado e devolve a rolagem depois de o Vue tirar a classe do cartão (antes disso a página está curta e o scrollTo cairia no teto)', async () => {
    const order: string[] = []
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    window.scrollTo = vi.fn(() => { order.push('scrollTo') }) as never
    // o componente liga `dg-fullwin` a `expanded`: o Vue tira a classe num watcher pós-flush
    const stop = watch(api.expanded, (on) => { if (!on) order.push('classe-removida') }, { flush: 'post' })

    await api.toggleExpand()
    stop()

    expect(order).toEqual(['classe-removida', 'scrollTo'])
    expect(document.querySelector('.dx-expand-placeholder')).toBeNull()
  })

  it('Reduzir e Ampliar no mesmo ciclo não duplica o espaço reservado nem deixa o resto liberado', async () => {
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand() // amplia
    void api.toggleExpand() // reduz (a limpeza fica para depois do ciclo do Vue)
    api.toggleExpand() // amplia de novo antes de a limpeza correr
    await flush()

    expect(api.state.value).toBe('expanded')
    expect(document.querySelectorAll('.dx-expand-placeholder').length).toBe(1)
    expect(document.documentElement.style.overflow).toBe('hidden')
    expect(document.getElementById('topbar')?.hasAttribute('inert')).toBe(true)

    await api.toggleExpand()
    expect(document.querySelector('.dx-expand-placeholder')).toBeNull()
    expect(document.documentElement.style.overflow).toBe('')
    expect(document.querySelectorAll('[inert]').length).toBe(0)
  })

  it('Ampliar pedido junto de um Reduzir espera a limpeza e, se o dispose vier antes, não amplia', async () => {
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand() // amplia
    void api.toggleExpand() // reduz: limpeza pendente
    api.toggleExpand() // pede ampliar: fica para depois da limpeza
    api.dispose() // o componente saiu antes
    await flush()

    expect(api.state.value).toBe('normal')
    expect(document.querySelector('.dx-expand-placeholder')).toBeNull()
    expect(document.documentElement.style.overflow).toBe('')
    expect(document.querySelectorAll('[inert]').length).toBe(0)
  })

  it('reserva a largura da barra de rolagem em padding-right enquanto ampliado (o layout não alarga) e devolve o que havia', async () => {
    const html = document.documentElement
    Object.defineProperty(window, 'innerWidth', { value: 1440, configurable: true })
    Object.defineProperty(html, 'clientWidth', { value: 1425, configurable: true })
    html.style.paddingRight = '4px'
    const { host } = makeHost()
    const api = useDiagramExpand(host)

    api.toggleExpand()
    expect(html.style.overflow).toBe('hidden')
    expect(html.style.paddingRight).toBe('19px') // 4 que já havia + 15 da barra

    await api.toggleExpand()
    expect(html.style.overflow).toBe('')
    expect(html.style.paddingRight).toBe('4px')
    html.style.paddingRight = ''
  })

  it('sem barra de rolagem visível (sobreposta ou página curta) não mexe no padding', async () => {
    const html = document.documentElement
    Object.defineProperty(window, 'innerWidth', { value: 1440, configurable: true })
    Object.defineProperty(html, 'clientWidth', { value: 1440, configurable: true })
    const { host } = makeHost()
    const api = useDiagramExpand(host)

    api.toggleExpand()
    expect(html.style.paddingRight).toBe('')
    await api.toggleExpand()
    expect(html.style.paddingRight).toBe('')
  })

  it('Reduzir sem estar ampliado não faz nada (sem anúncio nem recálculo)', () => {
    const { host, resized } = makeHost()
    const api = useDiagramExpand(host)
    api.collapse()
    expect(api.state.value).toBe('normal')
    expect(api.announcement.value).toBe('')
    expect(resized).not.toHaveBeenCalled()
  })

  it('Reduzir a partir da tela cheia sai da tela cheia e vai direto ao normal; o fullscreenchange depois não puxa de volta', async () => {
    stubFullscreen()
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    api.toggleFullscreen()
    setFsElement(document.documentElement)
    fsChange()
    expect(api.state.value).toBe('fullscreen')

    await api.toggleExpand() // "Reduzir (Esc)" em tela cheia
    expect(api.state.value).toBe('normal')
    expect(document.exitFullscreen).toHaveBeenCalled()

    setFsElement(null)
    fsChange()
    expect(api.state.value).toBe('normal')
  })

  it('fullscreenchange externo (navegador saiu) devolve a Ampliado e recalcula o desenho', () => {
    stubFullscreen()
    const { host, resized } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    api.toggleFullscreen()
    setFsElement(document.documentElement)
    fsChange()
    expect(api.state.value).toBe('fullscreen')

    setFsElement(null)
    fsChange()
    expect(api.state.value).toBe('expanded')
    expect(resized).toHaveBeenCalled()
  })
})

describe('useDiagramExpand — tela cheia', () => {
  it('Tela cheia pede a tela cheia da página inteira (documentElement), nunca do cartão', () => {
    stubFullscreen()
    const req = document.documentElement.requestFullscreen as unknown as ReturnType<typeof vi.fn>
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    api.toggleFullscreen()
    expect(req).toHaveBeenCalledTimes(1)
    expect(api.state.value).toBe('expanded') // o estado vira com o fullscreenchange
  })

  it('requestFullscreen recusado: continua Ampliado, sem erro nem aviso', async () => {
    stubFullscreen()
    document.documentElement.requestFullscreen = vi.fn(() => Promise.reject(new Error('negado'))) as never
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    api.toggleFullscreen()
    await flush()
    expect(api.state.value).toBe('expanded')
    expect(api.announcement.value).toBe('Editor ampliado. Esc para reduzir.')
  })

  it('sem fullscreenEnabled o botão Tela cheia não existe e o clique não pede nada', () => {
    stubFullscreen({ enabled: false })
    const req = document.documentElement.requestFullscreen as unknown as ReturnType<typeof vi.fn>
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    expect(api.fsBtn.value).toBeNull()
    api.toggleExpand()
    api.toggleFullscreen()
    expect(req).not.toHaveBeenCalled()
    expect(api.state.value).toBe('expanded')
  })
})

describe('useDiagramExpand — Esc', () => {
  it('Esc reduz no Ampliado e devolve o anúncio de redução', async () => {
    const { host, resized } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    pressEsc()
    expect(api.state.value).toBe('normal')
    expect(api.announcement.value).toBe('Editor reduzido.')
    await flush() // o DOM se desfaz depois do ciclo do Vue e recalcula o desenho
    expect(resized).toHaveBeenCalledTimes(2)
    expect(document.querySelector('.dx-expand-placeholder')).toBeNull()
  })

  it('Esc já tratado (defaultPrevented) ou durante composição de texto não reduz', () => {
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()

    pressEsc({ prevented: true })
    expect(api.state.value).toBe('expanded')
    pressEsc({ composing: true })
    expect(api.state.value).toBe('expanded')

    pressEsc()
    expect(api.state.value).toBe('normal')
  })

  it('com diálogo, menu, lista da busca ou edição direta aberta (escBusy) o Esc é da outra coisa e o cartão segue ampliado', () => {
    let busy = true
    const { host } = makeHost(() => busy)
    const api = useDiagramExpand(host)
    api.toggleExpand()

    pressEsc()
    expect(api.state.value).toBe('expanded')

    busy = false // o diálogo fechou: o próximo Esc é do cartão
    pressEsc()
    expect(api.state.value).toBe('normal')
  })

  it('em tela cheia o Esc é do navegador: a página não o trata', () => {
    stubFullscreen()
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    api.toggleFullscreen()
    setFsElement(document.documentElement)
    fsChange()
    expect(api.state.value).toBe('fullscreen')

    pressEsc()
    expect(api.state.value).toBe('fullscreen')
    expect(document.exitFullscreen).not.toHaveBeenCalled()
  })

  it('no estado normal o Esc não faz nada (nem anuncia nem recalcula)', () => {
    const { host, resized } = makeHost()
    const api = useDiagramExpand(host)
    pressEsc()
    expect(api.state.value).toBe('normal')
    expect(api.announcement.value).toBe('')
    expect(resized).not.toHaveBeenCalled()
  })

  it('depois do dispose o Esc e o fullscreenchange não chegam mais à instância', () => {
    stubFullscreen()
    const { host, resized } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    api.dispose()
    const calls = resized.mock.calls.length

    pressEsc()
    setFsElement(document.documentElement)
    fsChange()
    expect(api.state.value).toBe('normal')
    expect(resized.mock.calls.length).toBe(calls)
  })
})

describe('escHasOwner — de quem é o Esc', () => {
  // O cartão real tem a barra (busca, zoom, botões) e o desenho como irmãos: a lista da busca NÃO fica dentro do desenho.
  const buildCard = () => {
    document.getElementById('card')!.innerHTML = '<div class="dg-toolbar"><div class="dg-search"></div></div><div class="dg-canvas"></div>'
  }
  const toolbar = () => document.querySelector('#card .dg-search')!
  const canvas = () => document.querySelector('#card .dg-canvas')!
  const card = () => document.getElementById('card')

  it('nada aberto: o Esc é do cartão', () => {
    buildCard()
    expect(escHasOwner(card())).toBe(false)
    expect(escHasOwner(null)).toBe(false)
  })

  it('diálogo ou menu do PrimeVue, anexados ao body fora do cartão', () => {
    buildCard()
    document.body.insertAdjacentHTML('beforeend', '<div id="dlg" role="dialog"></div>')
    expect(escHasOwner(card())).toBe(true)
    document.getElementById('dlg')!.remove()
    expect(escHasOwner(card())).toBe(false)
    document.body.insertAdjacentHTML('beforeend', '<ul id="mnu" role="menu"></ul>')
    expect(escHasOwner(card())).toBe(true)
  })

  it('a confirmação do PrimeVue (alertdialog, por exemplo "Descartar alterações") também é dona do Esc', () => {
    buildCard()
    document.body.insertAdjacentHTML('beforeend', '<div id="cfm" role="alertdialog"></div>')
    expect(escHasOwner(card())).toBe(true)
    document.getElementById('cfm')!.remove()
    expect(escHasOwner(card())).toBe(false)
  })

  it('a lista de sugestões da busca de etapa do editor executável (PrimeVue AutoComplete, dentro do cartão) conta; fora do cartão não', () => {
    buildCard()
    toolbar().insertAdjacentHTML('beforeend', '<div class="p-autocomplete-overlay"><ul role="listbox"><li>Etapa 1</li></ul></div>')
    expect(escHasOwner(card())).toBe(true)
    toolbar().querySelector('.p-autocomplete-overlay')!.remove()
    document.body.insertAdjacentHTML('beforeend', '<div class="p-autocomplete-overlay"></div>')
    expect(escHasOwner(card())).toBe(false)
  })

  it('a lista da busca do diagrama fica na barra do cartão, fora do desenho, e mesmo assim conta (era o defeito: só se olhava dentro do desenho)', () => {
    buildCard()
    toolbar().insertAdjacentHTML('beforeend', '<ul class="dx-search-drop" role="listbox"><li>t2</li></ul>')
    expect(escHasOwner(card())).toBe(true)
    // e uma lista da busca fora deste cartão não é dele
    toolbar().querySelector('.dx-search-drop')!.remove()
    document.body.insertAdjacentHTML('beforeend', '<ul class="dx-search-drop"></ul>')
    expect(escHasOwner(card())).toBe(false)
  })

  it('edição direta de um texto do bpmn-js, dentro do desenho', () => {
    buildCard()
    canvas().insertAdjacentHTML('beforeend', '<div class="djs-direct-editing-parent"></div>')
    expect(escHasOwner(card())).toBe(true)
  })

  it('a lista do seletor de pessoas só conta aberta: fechada (v-show) fica com display none', () => {
    buildCard()
    document.body.insertAdjacentHTML('beforeend', '<ul class="pp-list" style="display: none;"></ul>')
    expect(escHasOwner(card())).toBe(false)
    document.body.insertAdjacentHTML('beforeend', '<ul class="pp-list"></ul>')
    expect(escHasOwner(card())).toBe(true)
  })
})

describe('useDiagramExpand — rótulos e ícones', () => {
  it('o mesmo botão muda de Ampliar para Reduzir (Esc); Tela cheia só existe no Ampliado', () => {
    stubFullscreen()
    const { host } = makeHost()
    const api = useDiagramExpand(host)

    expect(api.expandBtn.value).toEqual({ label: 'Ampliar', icon: 'pi-arrow-up-right-and-arrow-down-left-from-center' })
    expect(api.fsBtn.value).toBeNull() // "Tela cheia" só existe no Ampliado

    api.toggleExpand()
    expect(api.expandBtn.value).toEqual({ label: 'Reduzir (Esc)', icon: 'pi-arrow-down-left-and-arrow-up-right-to-center' })
    expect(api.fsBtn.value).toEqual({ label: 'Tela cheia', icon: 'pi-window-maximize' })

    api.toggleFullscreen()
    setFsElement(document.documentElement)
    fsChange()
    expect(api.expandBtn.value.label).toBe('Reduzir (Esc)')
    expect(api.fsBtn.value).toEqual({ label: 'Sair da tela cheia (Esc)', icon: 'pi-window-minimize' })
  })

  it('Sair da tela cheia chama document.exitFullscreen e espera o fullscreenchange', () => {
    stubFullscreen()
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    api.toggleFullscreen()
    setFsElement(document.documentElement)
    fsChange()
    api.toggleFullscreen()
    expect(document.exitFullscreen).toHaveBeenCalled()
    expect(api.state.value).toBe('fullscreen') // só muda com o evento do navegador
    setFsElement(null)
    fsChange()
    expect(api.state.value).toBe('expanded')
  })
})

describe('useDiagramExpand — limpeza e nada gravado', () => {
  it('dispose limpa tudo e pode ser chamado de novo', () => {
    stubFullscreen()
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    api.toggleFullscreen()
    setFsElement(document.documentElement)
    fsChange()

    api.dispose()
    expect(api.state.value).toBe('normal')
    expect(document.documentElement.style.overflow).toBe('')
    expect(document.querySelector('.dx-expand-placeholder')).toBeNull()
    expect(document.getElementById('topbar')?.hasAttribute('inert')).toBe(false)
    expect(document.exitFullscreen).toHaveBeenCalled()
    // a página está saindo: quem decide a rolagem é a nova rota
    expect(window.scrollTo).not.toHaveBeenCalled()
    expect(() => api.dispose()).not.toThrow()
  })

  it('nada é gravado em localStorage, sessionStorage nem na URL', () => {
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    const urlBefore = window.location.href
    api.toggleExpand()
    api.toggleFullscreen()
    setFsElement(document.documentElement)
    fsChange()
    api.dispose()
    expect(window.localStorage.length).toBe(0)
    expect(window.sessionStorage.length).toBe(0)
    expect(window.location.href).toBe(urlBefore)
  })
})

describe('useDiagramExpand — inert, direto', () => {
  it('quem já era inert continua inert depois de desfazer; quem não era volta ao normal', async () => {
    const footer = document.getElementById('footer')!
    footer.setAttribute('inert', '')
    const { host } = makeHost()
    const api = useDiagramExpand(host)
    api.toggleExpand()
    await api.toggleExpand() // amplia e reduz: desfaz o inert de quem não era
    expect(document.getElementById('topbar')?.hasAttribute('inert')).toBe(false)
    expect(footer.hasAttribute('inert')).toBe(true)
  })

  it('markSiblingsInert marca os irmãos de cada ancestral até #app, poupa o caminho do cartão e o que está fora de #app, e desfaz só o que marcou', () => {
    const card = document.getElementById('card')!
    const extra = document.createElement('div')
    extra.id = 'extra-sibling'
    card.parentElement!.appendChild(extra) // irmão do cartão, dentro do mesmo contêiner

    const undos = markSiblingsInert(card)

    for (const id of ['extra-sibling', 'topbar', 'sidebar', 'footer']) {
      expect(document.getElementById(id)?.hasAttribute('inert')).toBe(true)
    }
    for (const id of ['card', 'host', 'page', 'main', 'app', 'portal']) {
      expect(document.getElementById(id)?.hasAttribute('inert')).toBe(false)
    }
    expect(undos.length).toBe(4)

    undos.forEach((u) => u())
    expect(document.querySelectorAll('[inert]').length).toBe(0)
  })

  it('markSiblingsInert não falha com um cartão solto fora de #app', () => {
    document.body.innerHTML = '<section id="loose"></section><p id="other"></p>'
    const undos = markSiblingsInert(document.getElementById('loose')!)
    // sem #app a subida vai até o html: os irmãos do cartão e do body ficam inertes, e o que desfaz funciona
    expect(() => undos.forEach((u) => u())).not.toThrow()
    expect(document.querySelectorAll('[inert]').length).toBe(0)
  })
})
