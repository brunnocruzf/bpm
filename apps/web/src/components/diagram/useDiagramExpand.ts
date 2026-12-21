/**
 * Máquina de estados do "Ampliar" e "Tela cheia" do cartão do diagrama. Nasceu no editor de documentação
 * (Front-end 5, N37) e também serve ao editor de fluxos executáveis (aba Diagrama BPMN). O acompanhamento
 * (BpmnViewer) segue com a "Tela cheia" própria da barra do diagrama.
 *
 * Normal → Ampliado (botão Ampliar) → Tela cheia (botão Tela cheia, que pede tela cheia da
 * PÁGINA INTEIRA, nunca do cartão — com o cartão em tela cheia os diálogos do app, que são
 * anexados ao body, ficariam escondidos). Transições de volta: Reduzir/Esc, Sair da tela
 * cheia e o próprio navegador (fullscreenchange).
 *
 * Ampliado:
 * - o cartão recebe a classe `dg-fullwin` (CSS já existente em diagram-view.scss); a classe
 *   em si fica por conta do componente, aqui está todo o resto;
 * - o espaço que o cartão ocupava é reservado no lugar e a rolagem da página é travada
 *   (`overflow: hidden` no html), para a página não mudar de altura nem de posição. Como a barra
 *   de rolagem some com o `overflow: hidden`, o layout alargaria e o texto reflui (a página
 *   encolhe e muda de lugar): a largura dela é reservada em `padding-right` enquanto ampliado;
 * - ao reduzir, o espaço reservado sai e `scrollY` volta só DEPOIS de o Vue tirar `dg-fullwin`
 *   (o cartão volta ao fluxo): antes disso a página está curta e o `scrollTo` cairia no teto;
 * - tudo fora do cartão fica `inert` até `#app` (avisos Toast e diálogos do PrimeVue são
 *   irmãos de `#app` no body e continuam usáveis);
 * - nada é gravado (sem localStorage, sessionStorage ou URL): recarregar volta ao normal.
 */
import { computed, nextTick, ref } from 'vue'

export type DiagramExpandState = 'normal' | 'expanded' | 'fullscreen'

export interface DiagramExpandHost {
  /** o cartão que recebe `dg-fullwin` (o section.dg-root da aba Diagrama) */
  root: () => HTMLElement | null
  /** recalcula o desenho sem mudar o zoom (canvas.resized()) */
  resized: () => void
  /** verdadeiro quando o Esc tem dono agora (diálogo, menu, lista de busca, edição direta do bpmn-js) */
  escBusy: () => boolean
}

const ANNOUNCE_EXPANDED = 'Editor ampliado. Esc para reduzir.'
const ANNOUNCE_COLLAPSED = 'Editor reduzido.'

/**
 * Marca como `inert` todos os irmãos de cada ancestral do cartão, até `#app` (exclusive), e
 * devolve a lista do que desfazer. Genérica de propósito: não depende da lista de blocos de
 * hoje, então continua certa quando o casco da página mudar.
 */
export function markSiblingsInert(start: HTMLElement): Array<() => void> {
  const undos: Array<() => void> = []
  let node: HTMLElement | null = start
  const app = document.getElementById('app')
  while (node && node !== app) {
    const parent = node.parentElement as HTMLElement | null
    if (!parent) break
    for (const sib of Array.from(parent.children)) {
      if (sib === node || !(sib instanceof HTMLElement) || sib.hasAttribute('inert')) continue
      sib.setAttribute('inert', '')
      undos.push(() => sib.removeAttribute('inert'))
    }
    node = parent
  }
  return undos
}

/**
 * O Esc tem dono quando algo aberto o usa para fechar. Aí o cartão não reduz: o Esc é da outra coisa.
 * - diálogo, confirmação ou menu do PrimeVue (anexados ao body, fora do cartão; a confirmação é `alertdialog`);
 * - a lista da busca do diagrama (na barra do cartão, NÃO dentro do desenho): a do editor de documentação
 *   (`.dx-search-drop`) e a lista de sugestões da busca de etapa do editor executável (`.p-autocomplete-overlay`);
 * - a edição direta de um texto do bpmn-js (dentro do desenho);
 * - a lista aberta do seletor de pessoas (`v-show`: fechada fica com display none).
 */
export function escHasOwner(card: HTMLElement | null, doc: Document = document): boolean {
  if (doc.querySelector('[role="dialog"], [role="alertdialog"], [role="menu"]')) return true
  if (card?.querySelector('.dx-search-drop, .p-autocomplete-overlay, .djs-direct-editing-parent')) return true
  return Array.from(doc.querySelectorAll<HTMLElement>('.pp-list')).some((l) => l.style.display !== 'none')
}

export function useDiagramExpand(host: DiagramExpandHost) {
  const state = ref<DiagramExpandState>('normal')
  const fsSupported = ref(typeof document !== 'undefined' && document.fullscreenEnabled === true)
  /** região role="status" (visualmente oculta) dentro do cartão, para leitores de tela */
  const announcement = ref('')

  const expanded = computed(() => state.value !== 'normal')

  /** Botão único dos três estados: só mudam texto, ícone e ação — o foco do teclado continua nele. */
  const expandBtn = computed(() =>
    state.value === 'normal'
      ? { label: 'Ampliar', icon: 'pi-arrow-up-right-and-arrow-down-left-from-center' }
      : { label: 'Reduzir (Esc)', icon: 'pi-arrow-down-left-and-arrow-up-right-to-center' },
  )

  /** "Tela cheia" só no Ampliado e só se o navegador permite tela cheia da página. */
  const fsBtn = computed(() => {
    if (!fsSupported.value) return null
    if (state.value === 'expanded') return { label: 'Tela cheia', icon: 'pi-window-maximize' }
    if (state.value === 'fullscreen') return { label: 'Sair da tela cheia (Esc)', icon: 'pi-window-minimize' }
    return null
  })

  let placeholder: HTMLDivElement | null = null
  let undoInert: Array<() => void> = []
  let savedScrollY = 0
  let savedHtmlOverflow = ''
  let savedHtmlPaddingRight = ''
  /** há uma limpeza do DOM esperando o Vue tirar a classe do cartão (ver collapse) */
  let cleanupPending = false
  let disposed = false

  function expand() {
    if (state.value !== 'normal' || disposed) return
    // Um Reduzir do mesmo ciclo ainda não terminou: o cartão continua fora do fluxo (position: fixed, janela inteira)
    // e não dá para medir o lugar que ele ocupa. Amplie depois da limpeza (a fila do nextTick mantém a ordem).
    if (cleanupPending) {
      void nextTick().then(expand)
      return
    }
    const root = host.root()
    if (!root) return

    // o cartão sai do fluxo (position: fixed): reserve no lugar o espaço que ele ocupava
    const rect = root.getBoundingClientRect()
    const cs = window.getComputedStyle(root)
    const ph = document.createElement('div')
    ph.className = 'dx-expand-placeholder'
    ph.setAttribute('aria-hidden', 'true')
    // altura exata, sem arredondar: o cartão costuma medir frações (749,3 px) e a página cresceria ou encolheria 1 px
    ph.style.height = `${Math.max(0, rect.height)}px`
    const mt = parseFloat(cs.marginTop) || 0
    const mb = parseFloat(cs.marginBottom) || 0
    if (mt || mb) ph.style.margin = `${mt}px 0 ${mb}px`
    root.parentElement?.insertBefore(ph, root)
    placeholder = ph

    // trave a rolagem da página e guarde onde estávamos, para voltar exato ao reduzir
    const html = document.documentElement
    savedScrollY = window.scrollY
    savedHtmlOverflow = html.style.overflow
    savedHtmlPaddingRight = html.style.paddingRight
    // Sem a barra de rolagem (que some com overflow:hidden) o layout alarga e o texto reflui: a página
    // encolhe e muda de lugar. Reserve a largura dela. Barra sobreposta (celular, macOS) mede 0.
    const scrollbar = html.clientWidth > 0 ? Math.max(0, window.innerWidth - html.clientWidth) : 0
    if (scrollbar > 0) {
      const padRight = parseFloat(window.getComputedStyle(html).paddingRight) || 0
      html.style.paddingRight = `${padRight + scrollbar}px`
    }
    html.style.overflow = 'hidden'

    undoInert = markSiblingsInert(root)

    state.value = 'expanded'
    announcement.value = ANNOUNCE_EXPANDED
    host.resized()
  }

  /**
   * Desfaz o que `expand` fez no DOM. `restoreScroll` é falso só no dispose (a página está saindo e
   * a nova rota decide a rolagem).
   */
  function finishCollapse(restoreScroll: boolean) {
    if (!cleanupPending) return
    cleanupPending = false
    for (const undo of undoInert) {
      try { undo() } catch { /* o nó já saiu da árvore */ }
    }
    undoInert = []
    placeholder?.parentElement?.removeChild(placeholder)
    placeholder = null
    const html = document.documentElement
    html.style.overflow = savedHtmlOverflow
    html.style.paddingRight = savedHtmlPaddingRight
    savedHtmlOverflow = ''
    savedHtmlPaddingRight = ''
    if (restoreScroll) window.scrollTo({ left: 0, top: savedScrollY, behavior: 'instant' })
    savedScrollY = 0
    host.resized()
  }

  /**
   * Reduz. O estado e o anúncio mudam já; o DOM (espaço reservado, overflow, inert, rolagem) só depois
   * de o Vue tirar a classe `dg-fullwin` do cartão, no próximo ciclo: até lá o cartão ainda está fora
   * do fluxo, a página está curta e o `scrollTo` cairia no teto. Devolve a promessa da limpeza.
   */
  function collapse(): Promise<void> {
    if (state.value === 'normal') return Promise.resolve()
    // Reduzir a partir da tela cheia sai da tela cheia também (a página inteira está nela)
    if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {})

    state.value = 'normal'
    announcement.value = ANNOUNCE_COLLAPSED
    cleanupPending = true
    return nextTick().then(() => finishCollapse(true))
  }

  function toggleExpand(): Promise<void> {
    if (state.value === 'normal') {
      expand()
      return Promise.resolve()
    }
    return collapse()
  }

  /** Tela cheia da página inteira (documentElement), nunca do cartão. Recusada: continua Ampliado. */
  function toggleFullscreen() {
    if (state.value === 'expanded') {
      fsSupported.value = document.fullscreenEnabled === true
      if (!fsSupported.value) return
      const el = document.documentElement
      if (typeof el.requestFullscreen !== 'function') return
      el.requestFullscreen().catch(() => { /* o navegador recusou: segue Ampliado, sem erro nem aviso */ })
    } else if (state.value === 'fullscreen') {
      document.exitFullscreen?.().catch(() => {})
    }
  }

  const onFullscreenChange = () => {
    fsSupported.value = document.fullscreenEnabled === true
    const active = document.fullscreenElement != null
    if (active && state.value === 'expanded') {
      state.value = 'fullscreen'
      host.resized()
    } else if (!active && state.value === 'fullscreen') {
      // o navegador saiu da tela cheia (Esc, F11 ou outro caminho): volta a Ampliado
      state.value = 'expanded'
      host.resized()
    }
  }

  const onKeydown = (e: KeyboardEvent) => {
    if (e.key !== 'Escape' || e.defaultPrevented || e.isComposing) return
    if (state.value !== 'expanded') return // em tela cheia o Esc é do navegador
    if (host.escBusy()) return
    void collapse()
  }

  window.addEventListener('keydown', onKeydown)
  document.addEventListener('fullscreenchange', onFullscreenChange)

  /**
   * Limpeza total e síncrona (desmontar, trocar de rota): classe, espaço reservado, overflow, inert, tela cheia
   * e ouvintes. A rolagem não é devolvida: a página está saindo e a nova rota decide onde ficar.
   */
  function dispose() {
    disposed = true
    window.removeEventListener('keydown', onKeydown)
    document.removeEventListener('fullscreenchange', onFullscreenChange)
    if (state.value !== 'normal') {
      if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {})
      state.value = 'normal'
      announcement.value = ANNOUNCE_COLLAPSED
      cleanupPending = true
    }
    finishCollapse(false)
  }

  return { state, expanded, fsSupported, announcement, expandBtn, fsBtn, toggleExpand, toggleFullscreen, collapse, dispose }
}

export type DiagramExpand = ReturnType<typeof useDiagramExpand>
