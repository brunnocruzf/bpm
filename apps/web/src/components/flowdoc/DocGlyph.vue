<script setup lang="ts">
/** Glifo vetorial BPMN 2.0 (24×18) para a paleta completa, painel do elemento e lista. */
import { computed } from 'vue'
import type { GlyphSpec } from './docPaletteData'

const props = defineProps<{ spec: GlyphSpec }>()

const MK: Record<string, string> = {
  message: '<rect x="-5" y="-3.5" width="10" height="7" rx=".6"/><path d="M-5 -3.5L0 .9L5 -3.5"/>',
  timer: '<circle r="5.2"/><path d="M0 -3.2V0L2.4 1.5"/>',
  conditional: '<rect x="-4" y="-5" width="8" height="10" rx=".5"/><path d="M-2.2 -2.8h4.4M-2.2 -.8h4.4M-2.2 1.2h4.4M-2.2 3h4.4" stroke-width=".9"/>',
  link: '<path d="M-5 -1.7H.4V-4.5L5 0L.4 4.5V1.7H-5Z"/>',
  signal: '<path d="M0 -5.2L5.2 4.2H-5.2Z"/>',
  error: '<path d="M-4.6 4.4L-2 -2.6L.8 1.2L4.6 -4.6L2.2 3L-.6 -.8Z"/>',
  escalation: '<path d="M0 -5.4L4.6 4.6L0 1.8L-4.6 4.6Z"/>',
  compensation: '<path d="M-5.2 0L0 -4V4ZM0 0L5.2 -4V4Z"/>',
  cancel: '<path d="M-3.8 -3.8L3.8 3.8M3.8 -3.8L-3.8 3.8" stroke-width="2"/>',
  terminate: '<circle r="4.4" fill="currentColor"/>',
}

const FILLABLE = new Set(['message', 'link', 'signal', 'error', 'escalation', 'compensation'])

const TM: Record<string, string> = {
  user: '<circle cx="0" cy="-2.2" r="2"/><path d="M-3.6 4V2a3.6 3.6 0 017.2 0V4Z"/>',
  manual: '<path d="M-4 4V0l.9-3.2h1.1l.5 2.3V-4.6h1.1V-2h.8V-5h1.1V-2h.8V-4h1.1V1.6L3.2 4Z"/>',
  service: '<circle r="1.9"/><circle r="3.8" stroke-dasharray="1.5 1.4" stroke-width="2.2"/>',
  send: '<rect x="-5" y="-3.5" width="10" height="7" rx=".6" fill="currentColor"/><path d="M-5 -3.5L0 .9L5 -3.5" stroke="#fff"/>',
  receive: '<rect x="-5" y="-3.5" width="10" height="7" rx=".6"/><path d="M-5 -3.5L0 .9L5 -3.5"/>',
  rule: '<rect x="-5" y="-4" width="10" height="8"/><path d="M-5 -1.4H5M-5 1.3H5M-1.7 -4V4"/>',
  script: '<path d="M-3 -5H4.2V3.4a1.6 1.6 0 01-1.6 1.6H-4.6A1.6 1.6 0 00-3 3.4Z"/><path d="M-1.4 -2.4h3.6M-1.4 0h3.6" stroke-width="1"/>',
}

const GW: Record<string, string> = {
  exclusive: '<path d="M-3 -3L3 3M3 -3L-3 3" stroke-width="2.2"/>',
  parallel: '<path d="M-4 0H4M0 -4V4" stroke-width="2.2"/>',
  inclusive: '<circle r="3.8" stroke-width="1.8"/>',
  complex: '<path d="M-4 0H4M0 -4V4M-3 -3L3 3M3 -3L-3 3" stroke-width="1.6"/>',
  event: '<circle r="4.6" stroke-width="1"/><circle r="3.5" stroke-width="1"/><path d="M0 -2.4L2.3 -.7L1.4 2L-1.4 2L-2.3 -.7Z" stroke-width="1"/>',
}

const taskBox = (x: number, y: number, w: number, h: number, o: { rx?: number; dash?: boolean; sw?: number; double?: boolean } = {}) =>
  `<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="${o.rx ?? 3}" ${o.dash ? 'stroke-dasharray="3 2"' : ''} ${o.sw ? `stroke-width="${o.sw}"` : ''}/>${o.double ? `<rect x="${x + 1.8}" y="${y + 1.8}" width="${w - 3.6}" height="${h - 3.6}" rx="${(o.rx ?? 3) - 1}" stroke-width="1"/>` : ''}`

const plusBox = (cx: number, cy: number, k = 1) =>
  `<g transform="translate(${cx} ${cy}) scale(${k})"><rect x="-3" y="-3" width="6" height="6" stroke-width="1"/><path d="M-1.6 0h3.2M0 -1.6v3.2" stroke-width="1"/></g>`

const adhocTilde = (cx: number, cy: number) =>
  `<path transform="translate(${cx} ${cy})" d="M-3 0Q-1.5 -2 0 0T3 0" stroke-width="1.1"/>`

function renderMarker(m?: string, filled?: boolean, s = 0.85) {
  if (!m || !MK[m]) return ''
  const fill = filled && FILLABLE.has(m) ? 'fill="currentColor" stroke="none"' : ''
  const msgFlap = filled && m === 'message' ? '<path d="M-5 -3.5L0 .9L5 -3.5" stroke="#fff" stroke-width="1"/>' : ''
  return `<g transform="scale(${s})" ${fill}>${MK[m]}${msgFlap}</g>`
}

const inner = computed(() => {
  const sp = props.spec
  switch (sp.t) {
    case 'event': {
      const r = 7.4
      const w = 1.2
      const dash = sp.ni ? 'stroke-dasharray="3 2"' : ''
      let s = ''
      if (sp.pos === 'start') s += `<circle r="${r}" stroke-width="${w}" ${dash}/>`
      else if (sp.pos === 'end') s += `<circle r="${r}" stroke-width="${w * 2.2}"/>`
      else s += `<circle r="${r}" stroke-width="${w}" ${dash}/><circle r="${(r - 2.4).toFixed(1)}" stroke-width="${(w * 0.8).toFixed(1)}" ${sp.ni ? 'stroke-dasharray="2.4 1.6"' : ''}/>`
      s += renderMarker(sp.m, sp.filled, 0.85)
      return `<g transform="translate(12 9)">${s}</g>`
    }
    case 'task': return `${taskBox(2.5, 2.5, 19, 13)}<g transform="translate(7.2 7) scale(.78)">${TM[sp.m] ?? ''}</g>`
    case 'task-plain': return taskBox(2.5, 2.5, 19, 13)
    case 'call': return `${taskBox(2.5, 2.5, 19, 13, { sw: 2.6 })}${sp.plus ? plusBox(12, 13, 0.75) : ''}`
    case 'sub-collapsed': return `${taskBox(2.5, 2.5, 19, 13)}${plusBox(12, 13.2, 0.8)}`
    case 'sub-expanded': return `${taskBox(1.5, 1.5, 21, 15)}<rect x="5" y="5.5" width="5" height="3.5" rx=".8" stroke-width="1"/><rect x="13" y="9.5" width="5" height="3.5" rx=".8" stroke-width="1"/><path d="M10 7.2h2v4h1" stroke-width=".9"/>`
    case 'sub-adhoc': return `${taskBox(2.5, 2.5, 19, 13)}${plusBox(9, 13.2, 0.72)}${adhocTilde(15, 13.2)}`
    case 'sub-adhoc-exp': return `${taskBox(1.5, 1.5, 21, 15)}${adhocTilde(12, 14.2)}<rect x="5.5" y="5" width="5" height="3.5" rx=".8" stroke-width="1"/><rect x="13" y="6.5" width="5" height="3.5" rx=".8" stroke-width="1"/>`
    case 'transaction': return `${taskBox(2.5, 2.5, 19, 13, { double: true })}${plusBox(12, 13.2, 0.7)}`
    case 'sub-event': return `${taskBox(2.5, 2.5, 19, 13, { dash: true })}<g transform="translate(7.6 7.3)"><circle r="2.6" stroke-dasharray="1.6 1" stroke-width="1"/></g>${plusBox(12, 13.2, 0.7)}`
    case 'gateway': return `<g transform="translate(12 9)"><path d="M0 -7.6L7.6 0L0 7.6L-7.6 0Z" stroke-width="1.3"/><g transform="scale(.84)">${GW[sp.k]}</g></g>`
    case 'data-object': return '<path d="M6 1.5H14L18 5.5V16.5H6Z"/><path d="M14 1.5V5.5H18" stroke-width="1"/>'
    case 'data-store': return '<path d="M5 4.5C5 2 19 2 19 4.5V13.5C19 16 5 16 5 13.5Z"/><path d="M5 4.5C5 7 19 7 19 4.5M5 8C5 10.5 19 10.5 19 8" stroke-width="1"/>'
    case 'data-assoc': return '<path d="M2.5 14.5L19 4" stroke-dasharray="2 2"/><path d="M14 3.8L19.5 3.6L18.4 9"/>'
    case 'pool': return '<rect x="1.5" y="3" width="21" height="12" rx="1"/><path d="M6 3V15"/>'
    case 'pool-collapsed': return '<rect x="1.5" y="6" width="21" height="6" rx="1"/><path d="M6 6V12"/>'
    case 'lane': return '<rect x="1.5" y="2" width="21" height="14" rx="1"/><path d="M6 2V16M6 9H22.5"/>'
    case 'lane-above': return '<rect x="1.5" y="2" width="21" height="14" rx="1"/><path d="M6 2V16M6 6H22.5"/><path d="M14 9V13M12 11H16" stroke-width="1.2"/>'
    case 'lane-below': return '<rect x="1.5" y="2" width="21" height="14" rx="1"/><path d="M6 2V16M6 12H22.5"/><path d="M14 4.5V8.5M12 6.5H16" stroke-width="1.2"/>'
    case 'group': return '<rect x="2" y="2.5" width="20" height="13" rx="3" stroke-dasharray="5 2.6 1.4 2.6"/>'
    case 'annotation': return '<path d="M8 2.5H4V15.5H8"/><path d="M10 6H20M10 9H20M10 12H17" stroke-width="1"/>'
    case 'flow': return '<path d="M2.5 9H18"/><path d="M15 5.6L19.5 9L15 12.4Z" fill="currentColor"/>'
    case 'flow-cond': return '<path d="M7 9H18"/><path d="M2.4 9L4.7 6.6L7 9L4.7 11.4Z"/><path d="M15 5.6L19.5 9L15 12.4Z" fill="currentColor"/>'
    case 'flow-default': return '<path d="M2.5 9H18"/><path d="M6 12.6L9 5.4" stroke-width="1.2"/><path d="M15 5.6L19.5 9L15 12.4Z" fill="currentColor"/>'
    case 'flow-msg': return '<circle cx="4" cy="9" r="1.7"/><path d="M5.8 9H17" stroke-dasharray="2.4 2"/><path d="M16 5.6L20.5 9L16 12.4Z"/>'
    case 'assoc': return '<path d="M2.5 9H21" stroke-dasharray="1.2 2.4" stroke-width="1.6"/>'
    case 'tool-hand': return '<path d="M6.5 11V6.2a1 1 0 012 0V9M8.5 8V4.8a1 1 0 012 0V8.6M10.5 8V5.6a1 1 0 012 0V9M12.5 8.4V7.2a1 1 0 012 0V12a4 4 0 01-4 4H10a4 4 0 01-3.2-1.6L4.4 11.2a1 1 0 011.6-1.2Z" stroke-width="1.1"/>'
    case 'tool-lasso': return '<ellipse cx="12" cy="8" rx="8" ry="5" stroke-dasharray="2.4 2"/><circle cx="16" cy="13.5" r="1.4"/>'
    case 'tool-space': return '<path d="M12 2V16M12 2L9.6 4.6M12 2L14.4 4.6M12 16L9.6 13.4M12 16L14.4 13.4"/><path d="M4 9H8M16 9H20" stroke-dasharray="1.6 1.6" stroke-width="1.2"/>'
    case 'tool-connect': return '<circle cx="4.5" cy="9" r="2.4"/><circle cx="19.5" cy="9" r="2.4"/><path d="M7 9H17M14.4 6.6L17 9L14.4 11.4" stroke-width="1.2"/>'
    default: return '<rect x="3" y="3" width="18" height="12" rx="3"/>'
  }
})
</script>

<template>
  <!-- eslint-disable-next-line vue/no-v-html -->
  <svg class="dg-glyph" viewBox="0 0 24 18" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true" v-html="inner" />
</template>
