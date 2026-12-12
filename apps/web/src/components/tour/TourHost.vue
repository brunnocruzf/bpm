<script setup lang="ts">
/**
 * Destaque (spotlight) e balão do passo atual, sobre a tela real. A pessoa usa a tela por baixo nos passos de ação;
 * cliques fora do destaque não fazem nada (agir) ou pausam (explicar). O tour nunca clica por ela.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { findTarget, isNarrow, useTour } from '@/tour/useTour'
import { FILL_EXAMPLE, tourBus } from '@/tour/bus'
import { placeBubble, type Box, type Placement } from '@/tour/placement'
import { pieces, plain } from '@/tour/richText'
import TourDialogs from './TourDialogs.vue'

const tour = useTour()
const PAD = 6
const spot = ref<Box | null>(null)
const place = ref<Placement | null>(null)
const bubble = ref<HTMLElement | null>(null)
const vw = ref(window.innerWidth)
const vh = ref(window.innerHeight)
const now = ref(Date.now())
const narrow = ref(isNarrow())
let raf = 0
let clock = 0

const step = computed(() => tour.step)
const visibleStep = computed(() => tour.active && !!step.value && !step.value.end && tour.phase !== 'locating')
const waitingForTarget = computed(() => tour.phase === 'waiting' || tour.phase === 'missing')
const reading = computed(() => tour.readOnly)
const centered = computed(() => !tour.target || reading.value)
const kindLabel = computed(() => (waitingForTarget.value ? 'Observar' : reading.value ? 'Explicar' : step.value?.kind === 'agir' ? 'Agir' : step.value?.kind === 'observar' || tour.phase === 'observing' || tour.phase === 'slow' ? 'Observar' : 'Explicar'))
const kindClass = computed(() => kindLabel.value.toLowerCase())
const header = computed(() => (reading.value ? `Modo leitura · ${tour.number} de ${tour.total}` : `Passo ${tour.number} de ${tour.total} · Parte ${tour.part?.id}: ${tour.part?.title}`))
const observing = computed(() => tour.phase === 'observing' || tour.phase === 'slow')
const waited = computed(() => Math.max(0, Math.round((now.value - tour.observingSince) / 1000)))
const stepText = computed(() => (step.value ? tour.textOf(step.value) : ''))
const announce = computed(() => (step.value ? `Passo ${tour.number} de ${tour.total}. ${step.value.title}. ${plain(stepText.value)}` : ''))
const manual = computed(() => step.value?.kind === 'agir' && !step.value.gesture && !reading.value)

function measure() {
  vw.value = window.innerWidth
  vh.value = window.innerHeight
  let el = tour.target
  if (tour.active && step.value?.target && !reading.value && (!el || !el.isConnected)) {
    el = findTarget(step.value)
    tour.target = el
  }
  if (tour.active && el && el.isConnected && !reading.value) {
    const r = el.getBoundingClientRect()
    const next = { left: Math.round(r.left - PAD), top: Math.round(r.top - PAD), width: Math.round(r.width + PAD * 2), height: Math.round(r.height + PAD * 2) }
    const old = spot.value
    if (!old || old.left !== next.left || old.top !== next.top || old.width !== next.width || old.height !== next.height) spot.value = next
  } else if (spot.value) spot.value = null
  if (bubble.value && !centered.value && spot.value) {
    const p = placeBubble(spot.value, { width: bubble.value.offsetWidth, height: bubble.value.offsetHeight }, { width: vw.value, height: vh.value }, step.value?.side ?? 'bottom')
    const o = place.value
    if (!o || o.left !== p.left || o.top !== p.top || o.side !== p.side || o.caret !== p.caret) place.value = p
  } else if (place.value) place.value = null
}
function loop() { measure(); raf = requestAnimationFrame(loop) }

const bubbleStyle = computed(() => (place.value && !centered.value && !narrow.value ? { left: `${place.value.left}px`, top: `${place.value.top}px`, '--caret': `${place.value.caret}px` } : {}))
const blockers = computed(() => {
  const s = spot.value
  if (!s || step.value?.workspace) return []
  const bottom = s.top + s.height
  const right = s.left + s.width
  return [
    { left: '0px', top: '0px', width: '100vw', height: `${Math.max(0, s.top)}px` },
    { left: '0px', top: `${bottom}px`, width: '100vw', height: `${Math.max(0, vh.value - bottom)}px` },
    { left: '0px', top: `${Math.max(0, s.top)}px`, width: `${Math.max(0, s.left)}px`, height: `${s.height}px` },
    { left: `${right}px`, top: `${Math.max(0, s.top)}px`, width: `${Math.max(0, vw.value - right)}px`, height: `${s.height}px` },
  ]
})
const spotStyle = computed(() => (spot.value ? { left: `${spot.value.left}px`, top: `${spot.value.top}px`, width: `${spot.value.width}px`, height: `${spot.value.height}px` } : {}))

/** clique fora do destaque: em explicar pausa; em agir e observar não faz nada além do pedido */
function outside() { if (step.value?.kind === 'explicar' && !observing.value) tour.pause() }
function wheel(e: WheelEvent) { window.scrollBy({ top: e.deltaY, left: e.deltaX }) }

function isTyping(e: KeyboardEvent) {
  const t = e.target as HTMLElement | null
  return !!t && (['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName) || t.isContentEditable)
}
function key(e: KeyboardEvent) {
  if (!tour.active || tour.dialog) return
  if (e.key === 'Escape') { e.preventDefault(); tour.pause(); return }
  if (isTyping(e) || e.altKey || e.ctrlKey || e.metaKey) return
  const explicar = (step.value?.kind === 'explicar' || reading.value) && !observing.value
  if (e.key === 'ArrowLeft') { e.preventDefault(); void tour.back() }
  else if ((e.key === 'ArrowRight' || (e.key === 'Enter' && !(e.target as HTMLElement)?.closest?.('button,a'))) && explicar) { e.preventDefault(); void tour.advance() }
}

function onResize() { narrow.value = isNarrow() }
onMounted(() => {
  raf = requestAnimationFrame(loop)
  clock = window.setInterval(() => { now.value = Date.now() }, 1000)
  window.addEventListener('keydown', key)
  window.addEventListener('resize', onResize)
})
onBeforeUnmount(() => {
  cancelAnimationFrame(raf)
  window.clearInterval(clock)
  window.removeEventListener('keydown', key)
  window.removeEventListener('resize', onResize)
})
// em passo de explicar o foco vai para "Próximo" (Enter avança); nos de ação a pessoa usa a tela, o balão só é anunciado
watch(() => [step.value?.id, tour.phase, tour.active], async () => {
  if (!visibleStep.value) return
  await nextTick()
  if ((step.value?.kind === 'explicar' || reading.value) && !observing.value) bubble.value?.querySelector<HTMLElement>('[data-next]')?.focus({ preventScroll: true })
})
const fillExample = () => tourBus.dispatchEvent(new Event(FILL_EXAMPLE))
</script>

<template>
  <Teleport to="body">
    <template v-if="visibleStep && step">
      <div v-if="!spot" class="tr-scrim" @click="outside" />
      <template v-else>
        <div class="tr-spot" :style="spotStyle" />
        <div v-for="(b, i) in blockers" :key="i" class="tr-block" :style="b" @click="outside" @wheel.prevent="wheel" />
      </template>
      <section
        ref="bubble" class="tr-bubble" :class="{ center: centered }" :data-side="centered ? 'none' : place?.side ?? 'bottom'" :style="bubbleStyle"
        role="dialog" :aria-label="`Passo ${tour.number} de ${tour.total}`" aria-describedby="tr-bubble-text"
      >
        <div class="tr-b-top">
          <span class="tr-kind" :class="kindClass">{{ kindLabel }}</span>
          <span class="tr-prog-txt">{{ header }}</span>
        </div>
        <div class="tr-bar" role="progressbar" :aria-valuenow="tour.number" aria-valuemin="1" :aria-valuemax="tour.total" :aria-label="header"><i :style="{ width: `${Math.round((tour.number / Math.max(1, tour.total)) * 100)}%` }" /></div>

        <template v-if="waitingForTarget && step.wait">
          <h3>{{ step.wait.title }}</h3>
          <div id="tr-bubble-text" class="tr-wait" role="status">
            <i v-if="tour.phase === 'waiting'" class="pi pi-spinner pi-spin" aria-hidden="true" />
            <p v-if="tour.phase === 'waiting'">{{ step.wait.text }}</p>
            <p v-else><b>Ainda não apareceu.</b> A tarefa pode levar um pouco mais para aparecer. Você pode tentar de novo ou pular este passo.</p>
          </div>
          <div class="tr-b-foot">
            <button v-if="tour.phase === 'missing'" class="tm-btn" type="button" @click="tour.retryStep()">Tentar de novo</button>
            <button v-if="tour.phase === 'missing'" class="tm-btn" type="button" @click="tour.skipStep()">Pular passo</button>
            <span class="sp" /><button class="tm-btn" type="button" @click="tour.exit()">Sair do tour</button>
          </div>
        </template>
        <template v-else-if="observing && step.afterClick">
          <h3>{{ step.afterClick.title }}</h3>
          <div id="tr-bubble-text" class="tr-wait" role="status">
            <i class="pi pi-spinner pi-spin" aria-hidden="true" />
            <p v-if="tour.phase === 'observing'"><template v-for="(p, i) in pieces(step.afterClick.text)" :key="i"><b v-if="p.bold">{{ p.text }}</b><template v-else>{{ p.text }}</template></template></p>
            <p v-else><b>Está demorando mais que o normal.</b> Você pode continuar esperando, tentar o passo de novo ou pular.</p>
          </div>
          <div class="tr-clock">Aguardando há {{ waited }} s · espera máxima de 30 s</div>
          <div class="tr-b-foot">
            <button v-if="tour.phase === 'slow'" class="tm-btn" type="button" @click="tour.retryStep()">Tentar de novo</button>
            <button v-if="tour.phase === 'slow'" class="tm-btn" type="button" @click="tour.skipStep()">Pular passo</button>
            <span class="sp" /><button class="tm-btn" type="button" @click="tour.exit()">Sair do tour</button>
          </div>
        </template>
        <template v-else>
          <h3>{{ step.title }}</h3>
          <p id="tr-bubble-text"><template v-for="(p, i) in pieces(stepText)" :key="i"><b v-if="p.bold">{{ p.text }}</b><template v-else>{{ p.text }}</template></template></p>
          <div v-if="step.term" class="tr-term"><span><b>Termo: {{ step.term.name }}.</b> {{ step.term.text }}</span></div>
          <div v-if="step.why" class="tr-why"><b>Por que isso existe</b>{{ step.why }}</div>
          <p v-if="step.hint && !reading" class="tr-hint">{{ step.hint }}</p>
          <div v-if="step.action && !reading" class="tr-b-foot" style="margin-top:8px"><button class="tm-btn" type="button" @click="fillExample"><i class="pi pi-pencil" aria-hidden="true" /> {{ step.action.label }}</button></div>
          <div v-if="step.kind === 'agir' && !reading && !manual" class="tr-alt">A tela não reagiu? <button class="tm-link-btn" type="button" @click="tour.markDone()">Já fiz</button> · <button class="tm-link-btn" type="button" @click="tour.skipStep()">Pular passo</button></div>
          <div class="tr-b-foot">
            <button v-if="tour.index > 0" class="tm-btn" type="button" @click="tour.back()"><i class="pi pi-angle-left" aria-hidden="true" /> Voltar</button>
            <span class="sp" />
            <button class="tm-btn" type="button" @click="tour.exit()">Sair do tour</button>
            <button v-if="step.kind === 'explicar' || reading" data-next class="tm-btn primary" type="button" @click="tour.advance()">Próximo</button>
            <span v-else-if="manual" class="tr-step-actions">
              <button class="tm-btn" type="button" @click="tour.skipStep()">Pular passo</button>
              <button data-next class="tm-btn primary" type="button" @click="tour.markDone()">Já fiz</button>
            </span>
          </div>
        </template>
      </section>
      <div class="tr-sr-live" aria-live="polite" role="status">{{ announce }}</div>
    </template>
    <TourDialogs />
  </Teleport>
</template>
