/**
 * Motor do Tour guiado (N30, D4: componente próprio). Máquina de estados sobre um roteiro tipado:
 * localiza o alvo pelo `data-tour`, espera o gesto da pessoa (o tour nunca clica por ela), grava o ponto a cada passo
 * e retoma de onde parou. Quem autoriza continua sendo o servidor; aqui só se esconde o que a pessoa não abre.
 */
import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import type { Router } from 'vue-router'
import { auth } from '@/auth'
import { canOpen } from '@/permissions'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'
import { agentApi } from '@/composables/aiAgent'
import { PARTS, partById } from './script'
import { EDITOR_GESTURE, OPEN_MENU, REFRESH, tourBus } from './bus'
import { tourApi } from './tourApi'
import type { Gesture, PartId, TourState, TourStep } from './types'

export type DialogKey = 'offer' | 'welcome1' | 'welcome2' | 'preparing' | 'parts' | 'partEnd' | 'pause' | 'impossible' | 'narrow'
export type PartStatus = 'soon' | 'locked' | 'agent_off' | 'not_started' | 'in_progress' | 'completed'

const LOCATE_MS = 6000
const OBSERVE_MS = 30000
const SLOW_LOCATE_MS = 30000
const POLL_MS = 100

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms))
export const reducedMotion = () => typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches
export const isNarrow = () => typeof window.matchMedia === 'function' && window.matchMedia('(max-width: 759px)').matches

function visible(el: Element | null): el is HTMLElement {
  return !!el && (el as HTMLElement).getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden'
}
export function findTarget(step: Pick<TourStep, 'target'>): HTMLElement | null {
  const names = Array.isArray(step.target) ? step.target : step.target ? [step.target] : []
  for (const n of names) {
    const el = document.querySelector(`[data-tour="${n}"]`)
    if (visible(el)) return el
  }
  return null
}

export const useTour = defineStore('tour', () => {
  const session = useSession()
  const notify = useNotify()

  const server = ref<TourState | null>(null)
  const dialog = ref<DialogKey | null>(null)
  const stripOpen = ref(false)
  const partId = ref<PartId | null>(null)
  const steps = ref<TourStep[]>([])
  const index = ref(0)
  const running = ref(false)
  const phase = ref<'locating' | 'waiting' | 'missing' | 'active' | 'observing' | 'slow'>('locating')
  /** nome do grupo da tarefa do exemplo, lido da tela (nunca fixo no roteiro) */
  const groupName = ref('')
  const target = ref<HTMLElement | null>(null)
  const readOnly = ref(false)
  const skipped = ref<string[]>([])
  const observingSince = ref(0)
  const prepare = ref<{ created: boolean; published: boolean; ready: boolean; failed: string }>({ created: false, published: false, ready: false, failed: '' })
  const pendingPart = ref<PartId | null>(null)
  const busy = ref(false)
  const confirmRemove = ref(false)
  /** o agente de IA está ligado para esta pessoa? (null = ainda não perguntado: a parte aparece e o passo se explica sozinho) */
  const agentOn = ref<boolean | null>(null)
  async function loadAgent() {
    if (!canDesign.value) return
    try {
      const a = await agentApi.availabilityGlobal()
      agentOn.value = !(a.reason === 'organization_disabled' || a.reason === 'forbidden')
    } catch { /* sem resposta: não esconde a parte */ }
  }
  let initialized = false
  /** o roteador entra pelo AppShell (attach): o motor não importa o módulo do roteador */
  let router: Router = null as unknown as Router
  const attach = (r: Router) => { router = r }
  let token = 0
  let disarmers: (() => void)[] = []

  // ---------- contexto ----------
  /** modo seguro, sessão SuperAdmin ou manutenção: o tour não abre */
  const eligible = computed(() => !session.me?.safeMode && !auth.superAdminSession())
  const canDesign = computed(() => session.can('design'))
  const canAdmin = computed(() => session.can('admin'))
  const canSeeRoute = (name: string) => {
    try { return canOpen(session.can, router.resolve({ name })) } catch { return false }
  }
  const stepAllowed = (s: TourStep) => {
    if (s.can && !s.can.some((p) => session.can(p))) return false
    if (s.routes && !s.routes.some(canSeeRoute)) return false
    if (s.withoutRoutes && s.withoutRoutes.some(canSeeRoute)) return false
    return true
  }
  /** passos da parte para esta pessoa (D6: só o que o perfil abre) */
  const stepsFor = (id: PartId): TourStep[] => {
    const p = partById(id)
    if (p?.needsAdmin && !canAdmin.value) return []
    return (p?.steps ?? []).filter(stepAllowed)
  }

  // ---------- leitura ----------
  const part = computed(() => (partId.value ? partById(partId.value) ?? null : null))
  /** Partes que editam o exemplo no editor (1: desenhar; 3: agente de IA): os alvos genéricos do editor só valem no fluxo do exemplo. */
  const editorPart = computed(() => partId.value === 1 || partId.value === 3)
  const step = computed<TourStep | null>(() => steps.value[index.value] ?? null)
  const total = computed(() => steps.value.length)
  const number = computed(() => index.value + 1)
  const pct = computed(() => (total.value ? Math.round((index.value / total.value) * 100) : 0))
  const active = computed(() => running.value && dialog.value === null)
  const example = computed(() => server.value?.example ?? null)
  /** O cartão "Exemplo do tour" só aparece no Catálogo com uma parte em execução; pausar, sair, concluir ou dispensar o esconde (o exemplo continua no servidor). */
  const exampleVisible = computed(() => running.value && dialog.value !== 'pause' && server.value?.state !== 'dismissed' && example.value?.status === 'ready')

  function partStatus(id: PartId): PartStatus {
    const p = partById(id)
    if (!p) return 'soon'
    // quem não desenha vê o motivo (perfil) antes do "em breve"
    if (p.needsDesign && !canDesign.value) return 'locked'
    if (p.needsAdmin && !canAdmin.value) return 'locked'
    if (p.soon) return 'soon'
    if (p.needsAgent && agentOn.value === false) return 'agent_off'
    if (server.value?.completedParts.includes(id)) return 'completed'
    if (server.value?.part === id && server.value.step) return 'in_progress'
    return 'not_started'
  }
  /** "passo X de Y" de uma parte em andamento, contado no roteiro desta pessoa */
  function resumeInfo(id: PartId): { n: number; total: number; pct: number } | null {
    const list = stepsFor(id)
    const at = list.findIndex((s) => s.id === server.value?.step)
    if (!list.length || at < 0) return null
    return { n: at + 1, total: list.length, pct: Math.round((at / list.length) * 100) }
  }
  const resume = computed(() => {
    const id = server.value?.part
    if (!id || (id !== 1 && id !== 2 && id !== 3 && id !== 4) || partStatus(id) !== 'in_progress') return null
    const info = resumeInfo(id)
    return info ? { part: id as PartId, ...info } : null
  })

  // ---------- servidor ----------
  async function refresh() {
    try { server.value = await tourApi.state() } catch { /* sem rede: o tour só não aparece */ }
  }
  /** Chamado uma vez por sessão pelo AppShell: decide se oferece diálogo, faixa ou nada. */
  async function init() {
    if (initialized) return
    initialized = true
    if (!eligible.value) return
    await refresh()
    void loadAgent()
    const offer = server.value?.offer
    if (offer === 'dialog' && !sessionStorage.getItem('tour.offered')) {
      try { sessionStorage.setItem('tour.offered', '1') } catch { /* sem sessionStorage: oferece de novo no próximo carregamento */ }
      dialog.value = 'offer'
    } else if (offer === 'strip') stripOpen.value = true
  }
  async function persist(id: PartId | null, stepId: string | null) {
    const body = { part: id, step: stepId, completedParts: server.value?.completedParts ?? [] }
    try {
      const res = await tourApi.saveProgress(body)
      server.value = res ? { ...server.value, ...res } as TourState : server.value ? { ...server.value, part: id, step: stepId, state: 'in_progress' } : server.value
    } catch { /* o progresso é regravado no próximo passo */ }
  }
  async function snooze() {
    dialog.value = null
    try { server.value = await tourApi.snooze() } catch { /* tenta de novo no próximo acesso */ }
  }
  async function dismiss() {
    dialog.value = null
    stripOpen.value = false
    try { server.value = await tourApi.dismiss() } catch { /* idem */ }
  }

  // ---------- diálogos ----------
  /** Abre o tour: boas-vindas na primeira vez, a escolha das partes depois (ou o aviso de tela estreita). */
  function begin() {
    stripOpen.value = false
    if (!eligible.value) return
    if (isNarrow()) { dialog.value = 'narrow'; return }
    void refresh()
    void loadAgent()
    dialog.value = server.value?.state === 'not_started' && !server.value.example ? 'welcome1' : 'parts'
  }
  function openParts() { void loadAgent(); dialog.value = 'parts' }
  const closeDialog = () => { dialog.value = null }

  async function prepareExample(next: PartId | null) {
    pendingPart.value = next
    dialog.value = 'preparing'
    prepare.value = { created: false, published: false, ready: false, failed: '' }
    const mine = ++token
    try {
      const res = await tourApi.createExample()
      const done = (k: string) => !!res.progress?.find((p) => p.key === k)?.done
      prepare.value = { ...prepare.value, created: done('created') || res.example.status === 'ready', published: done('published') || res.example.status === 'ready' }
      let ex = res.example
      const started = Date.now()
      while (ex.status !== 'ready' && Date.now() - started < OBSERVE_MS) {
        await sleep(2000)
        if (mine !== token || dialog.value !== 'preparing') return
        await refresh()
        ex = server.value?.example ?? ex
        prepare.value = { ...prepare.value, created: true, published: ex.status === 'ready' }
      }
      if (ex.status !== 'ready') { prepare.value.failed = 'O exemplo está demorando mais que o normal. Tente de novo em instantes.'; return }
      await refresh()
      prepare.value = { created: true, published: true, ready: true, failed: '' }
      await sleep(400)
      if (mine !== token || dialog.value !== 'preparing') return
      const next = pendingPart.value
      pendingPart.value = null
      if (next) await startPart(next, true)
      else dialog.value = 'parts'
    } catch (e) {
      prepare.value.failed = e instanceof Error ? e.message : 'Não foi possível preparar o exemplo.'
    }
  }
  function cancelPrepare() { token++; dialog.value = null; pendingPart.value = null }

  // ---------- partes e passos ----------
  async function startPart(id: PartId, skipPrepare = false, from?: string, resuming = false) {
    const p = partById(id)
    if (!p || p.soon) return
    if (isNarrow() && id !== 4) { dialog.value = 'narrow'; return }
    if (p.needsDesign && !canDesign.value) return
    if (p.needsAdmin && !canAdmin.value) return
    // as Partes 1, 2 e 3 usam o exemplo; a Parte 4 só olha
    if (id !== 4 && !skipPrepare && (!example.value || example.value.status !== 'ready')) { await prepareExample(id); return }
    const list = stepsFor(id)
    if (!list.length) return
    readOnly.value = false
    partId.value = id
    steps.value = list
    index.value = Math.max(0, from ? list.findIndex((s) => s.id === from) : 0)
    // retomada: a tela de agora pode não ser a do passo guardado; volta ao passo mais próximo cujo alvo existe aqui
    if (resuming) index.value = resumeIndex(list, index.value)
    skipped.value = []
    running.value = true
    dialog.value = null
    confirmRemove.value = false
    await runStep(1)
  }
  /** Modo leitura (tela estreita): só a Parte 4, sem destaque nem gestos. */
  function startReading() {
    if (!canAdmin.value) return
    readOnly.value = true
    partId.value = 4
    steps.value = stepsFor(4)
    index.value = 0
    running.value = true
    dialog.value = null
    target.value = null
    phase.value = 'active'
    void persist(4, steps.value[0]?.id ?? null)
  }
  async function resumeTour() {
    const r = resume.value
    if (!r) { begin(); return }
    if (isNarrow() && r.part !== 3) { dialog.value = 'narrow'; return }
    if (r.part !== 3 && example.value?.status === 'missing') { await prepareExample(r.part); return }
    await startPart(r.part, true, server.value?.step ?? undefined, true)
  }

  function resumeIndex(list: TourStep[], at: number): number {
    for (let i = at; i >= 0; i--) {
      if (editorPart.value && i >= 2 && !inExampleEditor()) continue
      const s = list[i]
      if (s.end || !s.target || findTarget(s)) return i
    }
    return 0
  }
  function disarm() { disarmers.forEach((d) => d()); disarmers = [] }
  const inExampleEditor = () => !!example.value?.flowKey && router.currentRoute.value.name === 'flow-editor' && router.currentRoute.value.params?.flowKey === example.value.flowKey
  const matchesRoute = (to: { name?: unknown; query: Record<string, unknown> }, g: NonNullable<Gesture['route']>) =>
    to.name === g.name && Object.entries(g.query ?? {}).every(([k, v]) => to.query[k] === v)

  function arm(s: TourStep) {
    disarm()
    if (editorPart.value && index.value >= 2) {
      disarmers.push(router.afterEach(() => {
        if (!inExampleEditor()) { index.value = 0; void runStep() }
      }))
    }
    if (s.kind !== 'agir' || !s.gesture || readOnly.value) return
    const g = s.gesture
    if (g.event) {
      const on = (e: Event) => {
        const detail = (e as CustomEvent<{ flowKey: string; name: string }>).detail
        if (inExampleEditor() && detail?.flowKey === example.value?.flowKey && detail.name === g.event) void gestureDone(s)
      }
      tourBus.addEventListener(EDITOR_GESTURE, on)
      disarmers.push(() => tourBus.removeEventListener(EDITOR_GESTURE, on))
    }
    if (g.click) {
      const on = (e: MouseEvent) => {
        if ((e.target as Element | null)?.closest?.(`[data-tour="${g.click}"]`)) queueMicrotask(() => void gestureDone(s))
      }
      document.addEventListener('click', on, true)
      disarmers.push(() => document.removeEventListener('click', on, true))
    }
    if (g.route) disarmers.push(router.afterEach((to) => {
      if (matchesRoute(to, g.route!) && (!editorPart.value || (!!example.value?.flowKey && to.params.flowKey === example.value.flowKey))) void gestureDone(s)
    }))
  }

  async function gestureDone(s: TourStep) {
    if (step.value?.id !== s.id) return
    disarm()
    if (s.afterClick) { observe(s); return }
    await advance()
  }
  /** Passo Observar: o tour espera o sistema, com tempo máximo. */
  function observe(s: TourStep) {
    if (!s.afterClick) return
    phase.value = 'observing'
    observingSince.value = Date.now()
    const route = s.afterClick.route
    const mine = token
    const stop = router.afterEach((to) => { if (to.name === route && mine === token) { stop(); void advance() } })
    disarmers.push(stop)
    const timer = window.setTimeout(() => { if (mine === token && phase.value === 'observing') phase.value = 'slow' }, OBSERVE_MS)
    disarmers.push(() => window.clearTimeout(timer))
    // a tela pode já ter mudado entre o clique e aqui
    if (router.currentRoute.value.name === route) { stop(); void advance() }
  }
  /** "Tentar de novo" depois de um Observar que demorou: volta a esperar o gesto. */
  function retryStep() {
    const s = step.value
    if (!s) return
    if (phase.value === 'missing') { void runStep(1); return }
    phase.value = 'active'
    arm(s)
  }
  /** Texto do passo com o nome do grupo que a tela mostrou ("{grupo}"). */
  const textOf = (s: TourStep) => s.text.split('{grupo}').join(groupName.value || 'responsável')

  async function runStep(direction: 1 | -1 = 1) {
    disarm()
    // Alvos genéricos do editor nunca podem guiar alterações em outro fluxo, inclusive na retomada.
    if (editorPart.value && index.value >= 2 && !inExampleEditor()) index.value = 0
    const mine = ++token
    const s = step.value
    if (!s) { await finishPart(); return }
    if (s.end) { await finishPart(); return }
    phase.value = s.slow ? 'waiting' : 'locating'
    target.value = null
    void persist(partId.value, s.id)
    if (!s.target || readOnly.value) { phase.value = 'active'; arm(s); return }
    const started = Date.now()
    const limit = s.slow ? SLOW_LOCATE_MS : LOCATE_MS
    let el = findTarget(s)
    let lastRefresh = started
    let menuAsked = false
    while (!el && Date.now() - started < limit) {
      await sleep(POLL_MS)
      if (mine !== token) return
      el = findTarget(s)
      const names = Array.isArray(s.target) ? s.target : s.target ? [s.target] : []
      if (!el && !menuAsked && names.some((n) => n.startsWith('menu-')) && window.innerWidth <= 960) { menuAsked = true; tourBus.dispatchEvent(new Event(OPEN_MENU)) }
      if (!el && s.slow && Date.now() - lastRefresh >= 4000) { lastRefresh = Date.now(); tourBus.dispatchEvent(new Event(REFRESH)) }
    }
    if (mine !== token) return
    if (!el && s.slow) { phase.value = 'missing'; return }
    if (!el) {
      // alvo ausente: explicar e observar são pulados e registrados; agir sem alvo é passo impossível
      if (s.kind === 'agir' && direction === 1) { dialog.value = 'impossible'; return }
      skipped.value.push(s.id)
      if (direction === -1) { if (index.value > 0) { index.value--; await runStep(-1) } else { dialog.value = 'impossible' } return }
      index.value++
      await runStep(1)
      return
    }
    target.value = el
    groupName.value = el.dataset.tourGroup ?? ''
    el.scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' })
    phase.value = 'active'
    arm(s)
  }

  async function advance() {
    if (!step.value) return
    index.value++
    await runStep(1)
  }
  /** "Já fiz": a pessoa diz que concluiu o gesto. */
  const markDone = () => advance()
  /** "Pular passo": registra e segue. */
  async function skipStep() {
    if (dialog.value === 'impossible') dialog.value = null
    if (step.value) skipped.value.push(step.value.id)
    await advance()
  }
  async function back() {
    if (index.value <= 0) return
    index.value--
    await runStep(-1)
  }
  async function finishPart() {
    disarm()
    const id = partId.value
    running.value = false
    target.value = null
    if (!id) return
    const done = [...new Set([...(server.value?.completedParts ?? []), id])]
    if (server.value) server.value = { ...server.value, completedParts: done }
    try {
      // o servidor exige o id do passo: o último da parte
      const last = steps.value[steps.value.length - 1]?.id ?? ({ 2: '2.18', 3: '3.16', 4: '4.10' } as Record<number, string>)[id] ?? '1.22'
      // o tour termina na última parte disponível para esta pessoa
      const lastAvailable = canAdmin.value
        ? 4
        : agentOn.value === true && canDesign.value
          ? 3
          : 2
      const finished = id === lastAvailable
      const res = await tourApi.saveProgress({ part: id, step: last, completedParts: done, ...(finished ? { finished: true } : {}) })
      if (res) server.value = { ...server.value, ...res } as TourState
    } catch { /* regravado depois */ }
    dialog.value = 'partEnd'
  }
  /** Esc, ou clique fora do destaque num passo de explicar: pausa e guarda o ponto. */
  function pause() {
    if (!running.value || dialog.value) return
    disarm()
    token++
    dialog.value = 'pause'
  }
  async function continueTour() {
    dialog.value = null
    if (running.value) await runStep(1)
  }
  /** "Sair do tour": o ponto já está guardado. */
  function exit() {
    disarm()
    token++
    running.value = false
    readOnly.value = false
    target.value = null
    dialog.value = null
    confirmRemove.value = false
    void refresh()
  }
  async function redoPart(id: PartId) {
    const keep = (server.value?.completedParts ?? []).filter((x) => x !== id)
    const first = stepsFor(id)[0]?.id ?? null
    if (server.value) server.value = { ...server.value, completedParts: keep, part: id, step: first }
    if (first) { try { await tourApi.saveProgress({ part: id, step: first, completedParts: keep }) } catch { /* idem */ } }
    await startPart(id)
  }
  async function removeExample() {
    if (!confirmRemove.value) { confirmRemove.value = true; return }
    busy.value = true
    try {
      await tourApi.removeExample()
      notify.success('Exemplo do tour removido.')
      confirmRemove.value = false
      exit()
      await refresh()
    } catch (e) {
      notify.error(e)
    } finally { busy.value = false }
  }

  return {
    server, dialog, stripOpen, partId, steps, index, running, phase, target, readOnly, skipped, observingSince, prepare, busy, confirmRemove,
    eligible, canDesign, canAdmin, groupName, textOf, part, step, total, number, pct, active, example, exampleVisible, resume,
    partStatus, resumeInfo, stepsFor, agentOn,
    attach, init, refresh, snooze, dismiss, begin, openParts, closeDialog, prepareExample, cancelPrepare, startPart, startReading, resumeTour,
    markDone, skipStep, back, pause, continueTour, exit, redoPart, removeExample, retryStep, runStep, advance,
    PARTS,
  }
})
