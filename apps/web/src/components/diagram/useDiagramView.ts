import { onBeforeUnmount, onMounted, ref, shallowRef, type Ref } from 'vue'
import minimapModule from 'diagram-js-minimap'
import 'diagram-js-minimap/assets/diagram-js-minimap.css'
import { fitInitialViewport } from './model'
import type { DiagramLayoutResult } from './layout'
import type { PaletteItem } from './editing'
import { ELEMENT_TYPES } from './editing'
import { PALETTE_MARGIN, READABLE_ZOOM, STEP_ZOOM, clampZoom, findFreeSpot, glyphFor, isStructure, relatedIds, revealViewbox, type GlyphKind } from './interactions'

export { minimapModule }

// A última interação foi pelo teclado? Só então o anel de foco do título do painel aparece: o Chrome trata o
// foco por script como "visível" mesmo depois de um clique no canvas (o diagrama cancela o mousedown).
let keyboardModality = false
let modalityTracked = false
export function trackInputModality() {
  if (modalityTracked || typeof window === 'undefined') return
  modalityTracked = true
  window.addEventListener('keydown', () => { keyboardModality = true }, true)
  window.addEventListener('pointerdown', () => { keyboardModality = false }, true)
}
export const lastInputWasKeyboard = () => keyboardModality

export const NARROW_QUERY = '(max-width: 759px)'

export interface LanePin { key: string; name: string; top: number; height: number }
export interface SearchItem { key: string; name: string; number: number; glyph: GlyphKind }
export interface ErrorBadgeItem { elementId: string; messages: string[] }

/**
 * Comportamento comum do diagrama no editor e no acompanhamento: zoom, enquadrar, minimapa, números, tela cheia,
 * destaque de caminhos, seleção, rolagem até a etapa, raias fixas e selos de erro.
 */
export function useDiagramView(options: { layout: Ref<DiagramLayoutResult | null>; editing: () => boolean; /** abre o minimapa sozinho quando o desenho não cabe (padrão: sim) */ autoMinimap?: boolean }) {
  trackInputModality()
  const canvasEl = ref<HTMLElement>()
  const wrapEl = ref<HTMLElement>()
  const rootEl = ref<HTMLElement>()

  const zoomPercent = ref(100)
  const minimapOpen = ref(false)
  const numbersOn = ref(true)
  const legendOn = ref(true)
  const fullscreen = ref(false)
  const narrow = ref(false)
  const pins = ref<LanePin[]>([])
  const pinsVisible = ref(false)
  const selectedId = ref<string | null>(null)
  // só uma seleção feita pela pessoa (clique, busca) mantém o destaque dos caminhos; a etapa marcada ao abrir a aba não
  let highlightSelection = false
  const activeTool = ref<string | null>(null)
  const paletteItems = shallowRef<(PaletteItem & { key: string })[]>([])

  let viewer: any = null
  let focusIds = new Set<string>()
  let fullwin = false
  let tip: HTMLElement | null = null
  let pinFrame = 0
  let mediaQuery: MediaQueryList | null = null

  const canvas = () => viewer?.get('canvas')
  const registry = () => viewer?.get('elementRegistry')
  const safe = <T>(fn: () => T): T | undefined => { try { return fn() } catch { return undefined } }

  // ---------- ligação ao viewer ----------
  /** `keep.viewbox`: recarga do mesmo desenho (salvar uma etapa) — volta à posição e ao zoom de antes em vez de reenquadrar */
  function attach(v: any, keep: { viewbox?: { x: number; y: number; width: number; height: number; scale?: number } } = {}) {
    detach()
    viewer = v
    const bus = v.get('eventBus')
    bus.on('canvas.viewbox.changed', sync)
    bus.on('element.hover', (e: any) => {
      if (!e.gfx || !e.element || e.element.labelTargetRef || isStructure(e.element)) return
      applyFocus(new Set([...selectionFocus(), ...relatedIds(e.element)]))
    })
    bus.on('element.out', () => applyFocus(selectionFocus()))
    bus.on('tool-manager.update', (e: any) => { activeTool.value = e.tool ?? null })
    if (options.editing()) {
      canvasEl.value?.classList.add('dg-stock-palette-off')
      paletteItems.value = Object.entries(v.get('paletteProvider').getPaletteEntries()).map(([key, entry]) => ({ key, ...(entry as PaletteItem) }))
    } else {
      canvasEl.value?.classList.remove('dg-stock-palette-off')
      paletteItems.value = []
    }
    selectedId.value = null
    highlightSelection = false
    focusIds = new Set()
    canvasEl.value?.classList.remove('tm-focus')
    if (keep.viewbox) { canvas().resized(); canvas().viewbox(keep.viewbox); sync() } else fit()
    setMinimap(options.autoMinimap !== false && !narrow.value && canvas().zoom() < 1)
  }

  function detach() {
    viewer = null
    pins.value = []
    pinsVisible.value = false
    tip?.remove()
    tip = null
  }

  // ---------- zoom e enquadramento ----------
  function sync() {
    const c = canvas()
    if (!c) return
    const zoom = safe(() => c.zoom())
    if (zoom) zoomPercent.value = Math.round(zoom * 100)
    if (!pinFrame) pinFrame = requestAnimationFrame(() => { pinFrame = 0; updatePins() })
  }
  function fit() {
    const c = canvas()
    if (!c) return
    c.resized()
    fitInitialViewport(c, options.layout.value, registry(), options.editing() ? PALETTE_MARGIN : 0)
    sync()
  }
  function zoomBy(step: number) {
    canvas()?.zoom(clampZoom(canvas().zoom() + step))
    sync()
  }
  const zoomIn = () => zoomBy(STEP_ZOOM)
  const zoomOut = () => zoomBy(-STEP_ZOOM)

  // ---------- liga e desliga ----------
  function ensureMinimapCaption() {
    const map = canvasEl.value?.querySelector('.djs-minimap')
    if (map && !map.querySelector('.mm-cap')) {
      const caption = document.createElement('div')
      caption.className = 'mm-cap'
      caption.innerHTML = '<span>Visão geral</span><span>arraste para navegar</span>'
      map.appendChild(caption)
    }
  }
  function setMinimap(open: boolean) {
    const minimap = safe(() => viewer.get('minimap'))
    if (!minimap) { minimapOpen.value = false; return }
    if (open) minimap.open(); else minimap.close()
    canvasEl.value?.classList.toggle('dg-minimap-off', !open)
    minimapOpen.value = open
    if (open) ensureMinimapCaption()
  }
  const toggleMinimap = () => setMinimap(!minimapOpen.value)
  function toggleNumbers() {
    numbersOn.value = !numbersOn.value
    canvasEl.value?.classList.toggle('dg-numbers-off', !numbersOn.value)
  }
  const toggleLegend = () => { legendOn.value = !legendOn.value }

  // ---------- tela cheia ----------
  const afterFullscreen = () => requestAnimationFrame(() => { fit(); reveal(selectedId.value) })
  async function toggleFullscreen() {
    const root = rootEl.value
    if (!root) return
    if (document.fullscreenElement) { await document.exitFullscreen(); return }
    if (fullwin) { exitFullwin(); return }
    try {
      await root.requestFullscreen()
    } catch {
      // o navegador não permitiu: o painel ocupa a janela inteira
      fullwin = true
      root.classList.add('dg-fullwin')
      fullscreen.value = true
      afterFullscreen()
    }
  }
  function exitFullwin() {
    fullwin = false
    rootEl.value?.classList.remove('dg-fullwin')
    fullscreen.value = false
    afterFullscreen()
  }
  const onFullscreenChange = () => {
    // Tela cheia da PÁGINA INTEIRA (Ampliar → Tela cheia, de useDiagramExpand) não é deste painel: reenquadrar aqui
    // mudaria o zoom. Só reage quando o painel é o elemento em tela cheia ou acabou de deixar de ser.
    if (!fullscreen.value && document.fullscreenElement !== rootEl.value) return
    fullscreen.value = !!document.fullscreenElement && document.fullscreenElement === rootEl.value
    afterFullscreen()
  }
  const onKeydown = (e: KeyboardEvent) => { if (e.key === 'Escape' && fullwin && !document.fullscreenElement) exitFullwin() }

  // ---------- destaque de caminhos e seleção ----------
  function applyFocus(ids: Set<string>) {
    const c = canvas()
    if (!c) return
    for (const id of focusIds) if (!ids.has(id)) safe(() => c.removeMarker(id, 'on'))
    for (const id of ids) safe(() => c.addMarker(id, 'on'))
    focusIds = ids
    canvasEl.value?.classList.toggle('tm-focus', ids.size > 0)
  }
  function selectionFocus(): Set<string> {
    const element = highlightSelection && selectedId.value ? registry()?.get(selectedId.value) : null
    return element ? relatedIds(element) : new Set()
  }
  /** Seleciona (ou desmarca) uma etapa: marca o selo, e o destaque dos caminhos acompanha a seleção. */
  function select(elementId: string | null, options: { highlight?: boolean } = {}) {
    highlightSelection = options.highlight ?? true
    const c = canvas()
    if (!c) return
    if (selectedId.value) safe(() => c.removeMarker(selectedId.value, 'tm-selected'))
    selectedId.value = elementId && registry().get(elementId) ? elementId : null
    if (selectedId.value) c.addMarker(selectedId.value, 'tm-selected')
    applyFocus(selectionFocus())
  }
  const clearHover = () => applyFocus(selectionFocus())

  // ---------- rolagem até a etapa ----------
  const visibleInset = () => (options.editing() ? PALETTE_MARGIN : pinsVisible.value ? 26 : 0)
  /** Rola o canvas, sem mudar o zoom, até a etapa aparecer inteira fora do painel, da paleta e da faixa de raias. */
  function reveal(elementId: string | null) {
    const c = canvas()
    const element = elementId ? registry()?.get(elementId) : null
    if (!c || !element) return
    const vb = c.viewbox()
    const next = revealViewbox(vb, element, { leftInset: visibleInset() })
    if (next) c.viewbox({ ...next, width: vb.width, height: vb.height })
  }
  /** Centraliza a etapa (zoom de no mínimo 75%) e a seleciona. */
  function goTo(elementId: string) {
    const c = canvas()
    const element = registry()?.get(elementId)
    if (!c || !element) return false
    if (c.zoom() < READABLE_ZOOM) c.zoom(READABLE_ZOOM)
    centerPoint(c, element.x + element.width / 2, element.y + element.height / 2)
    select(elementId)
    sync()
    return true
  }
  /** O tamanho do canvas mudou (painel abriu ou fechou, tela cheia): recalcula sem mexer no zoom. */
  function relayout(after?: () => void) {
    requestAnimationFrame(() => { canvas()?.resized(); after?.(); sync() })
  }

  // ---------- acompanhamento: centrar na execução ----------
  /** Posiciona a viewbox com o ponto (x, y) no centro da área visível, após a margem do painel/raias. */
  function centerPoint(c: any, x: number, y: number) {
    const vb = c.viewbox()
    const inset = visibleInset() / vb.scale
    c.viewbox({ x: x - inset - (vb.width - inset) / 2, y: y - vb.height / 2, width: vb.width, height: vb.height })
  }
  /** Centra o desenho no conjunto de etapas ativas, sem selecionar nada (o acompanhamento não usa painel).
   *  Um ativo: centro do elemento, em zoom de no mínimo 75%. Vários (ramos paralelos): enquadra o grupo,
   *  saindo do zoom atual só o necessário para caber com folga. Sem ativo no desenho: devolve false e mantém. */
  function centerOnActive(ids: string[]) {
    const c = canvas()
    if (!c || ids.length === 0) return false
    const elements = ids.map((id) => safe(() => registry()?.get(id))).filter(Boolean)
    if (elements.length === 0) return false
    const before = c.viewbox()
    const beforeInset = visibleInset() / before.scale
    if (elements.length === 1) {
      const element = elements[0]
      if (c.zoom() < READABLE_ZOOM) c.zoom(READABLE_ZOOM)
      centerPoint(c, element.x + element.width / 2, element.y + element.height / 2)
    } else {
      const left = Math.min(...elements.map((e: any) => e.x))
      const top = Math.min(...elements.map((e: any) => e.y))
      const right = Math.max(...elements.map((e: any) => e.x + e.width))
      const bottom = Math.max(...elements.map((e: any) => e.y + e.height))
      const usableWidth = before.width - beforeInset
      // menor zoom que mostra o grupo com folga, sem exceder 100% (clampZoom aplica o piso de 25%)
      const zoom = clampZoom(Math.min((usableWidth / (right - left + 80)), (before.height / (bottom - top + 80)), 1))
      c.zoom(zoom)
      centerPoint(c, (left + right) / 2, (top + bottom) / 2)
    }
    sync()
    return true
  }

  // ---------- raias fixas ----------
  function updatePins() {
    const layout = options.layout.value
    const c = canvas()
    if (!c || !layout || !wrapEl.value || !canvasEl.value) { pinsVisible.value = false; pins.value = []; return }
    const vb = c.viewbox()
    // a faixa aparece quando o cabeçalho das raias (0..60) sai da tela
    pinsVisible.value = vb.x > 60
    wrapEl.value.classList.toggle('has-pins', pinsVisible.value)
    if (!pinsVisible.value) { pins.value = []; return }
    const wrap = wrapEl.value.getBoundingClientRect()
    const area = canvasEl.value.getBoundingClientRect()
    pins.value = layout.lanes.filter((lane) => registry().get(lane.key)).flatMap((lane) => {
      const start = (lane.y - vb.y) * vb.scale + (area.top - wrap.top)
      // só a parte da raia que aparece na área visível
      const top = Math.max(0, start)
      const bottom = Math.min(wrap.height, start + lane.height * vb.scale)
      return bottom - top > 4 ? [{ key: lane.key, name: lane.name, top, height: bottom - top }] : []
    })
  }

  // ---------- selos de erro (overlay) com dica ao passar o mouse ou focar ----------
  function setErrorBadges(items: ErrorBadgeItem[]) {
    const overlays = safe(() => viewer.get('overlays'))
    if (!overlays || !wrapEl.value) return
    overlays.remove({ type: 'tm-error-badge' })
    for (const item of items) {
      if (!registry().get(item.elementId)) continue
      const badge = document.createElement('span')
      badge.className = 'dg-err-badge'
      badge.tabIndex = 0
      badge.setAttribute('role', 'img')
      badge.setAttribute('aria-label', `Erro de validação: ${item.messages.join(' ')}`)
      badge.textContent = '!'
      const show = () => showTip(badge, item.messages)
      const hide = () => { if (tip) tip.hidden = true }
      badge.addEventListener('mouseenter', show)
      badge.addEventListener('focus', show)
      badge.addEventListener('mouseleave', hide)
      badge.addEventListener('blur', hide)
      overlays.add(item.elementId, 'tm-error-badge', { position: { top: -10, left: -10 }, html: badge, scale: false })
    }
  }
  function showTip(anchor: HTMLElement, messages: string[]) {
    const wrap = wrapEl.value
    if (!wrap) return
    if (!tip) {
      tip = document.createElement('div')
      tip.className = 'dg-err-tip'
      tip.setAttribute('role', 'tooltip')
      wrap.appendChild(tip)
    }
    tip.replaceChildren()
    const title = document.createElement('strong')
    title.textContent = 'Erro de validação'
    tip.appendChild(title)
    for (const message of messages) { tip.appendChild(document.createElement('br')); tip.appendChild(document.createTextNode(message)) }
    const a = anchor.getBoundingClientRect()
    const w = wrap.getBoundingClientRect()
    tip.style.left = `${Math.max(4, Math.min(a.right - w.left + 8, w.width - 310))}px`
    tip.style.top = `${Math.max(4, a.top - w.top - 6)}px`
    tip.hidden = false
  }

  // ---------- inclusão pelo teclado: coloca o elemento numa posição livre da área visível ----------
  function placeElement(id: string) {
    const item = ELEMENT_TYPES.find((entry) => entry.id === id)
    if (!viewer || !item) return
    const reg = registry()
    const shape = viewer.get('elementFactory').createShape({ type: item.type, ...(item.eventDefinitionType ? { eventDefinitionType: item.eventDefinitionType } : {}) })
    // com pool, o pai semântico é o participante (processo), não a colaboração
    const root = canvas().getRootElement()
    const pool = root.children?.find((child: any) => child.businessObject?.$type === 'bpmn:Participant') ?? root
    const kind = (el: any) => el.businessObject?.$type
    const spot = findFreeSpot({
      viewbox: canvas().viewbox(),
      leftInset: PALETTE_MARGIN,
      pool,
      lanes: reg.filter((el: any) => kind(el) === 'bpmn:Lane'),
      blockers: reg.filter((el: any) => el !== pool && !el.waypoints && el.parent && !['bpmn:Lane', 'bpmn:Participant'].includes(kind(el))),
      connections: reg.filter((el: any) => el.waypoints).map((el: any) => el.waypoints),
      width: shape.width,
      height: shape.height,
    })
    const created = viewer.get('modeling').createShape(shape, spot, pool)
    viewer.get('selection').select(created)
  }

  // ---------- busca ----------
  function searchItems(): SearchItem[] {
    const layout = options.layout.value
    if (!layout) return []
    const hasTerminate = layout.shapes.some((shape) => shape.type === 'end' && shape.terminate)
    return layout.shapes.filter((shape) => shape.number).map((shape) => ({ key: shape.key, name: shape.name, number: shape.number as number, glyph: glyphFor(shape.type, shape, hasTerminate) }))
  }

  onMounted(() => {
    mediaQuery = window.matchMedia(NARROW_QUERY)
    narrow.value = mediaQuery.matches
    mediaQuery.addEventListener('change', onNarrowChange)
    document.addEventListener('fullscreenchange', onFullscreenChange)
    window.addEventListener('keydown', onKeydown)
  })
  function onNarrowChange(e: MediaQueryListEvent) {
    narrow.value = e.matches
    relayout()
  }
  onBeforeUnmount(() => {
    mediaQuery?.removeEventListener('change', onNarrowChange)
    document.removeEventListener('fullscreenchange', onFullscreenChange)
    window.removeEventListener('keydown', onKeydown)
    if (document.fullscreenElement && document.fullscreenElement === rootEl.value) void document.exitFullscreen()
    cancelAnimationFrame(pinFrame)
    detach()
  })

  return {
    canvasEl, wrapEl, rootEl,
    zoomPercent, minimapOpen, numbersOn, legendOn, fullscreen, narrow, pins, pinsVisible, selectedId, activeTool, paletteItems,
    attach, detach, fit, zoomIn, zoomOut, toggleMinimap, toggleNumbers, toggleLegend, toggleFullscreen,
    select, goTo, reveal, relayout, centerOnActive, clearHover, setErrorBadges, placeElement, searchItems,
  }
}

export type DiagramView = ReturnType<typeof useDiagramView>
