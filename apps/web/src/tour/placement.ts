/** Onde fica o balão em relação ao alvo (puro, testável): ao lado, sem sair da janela e sem cobrir o alvo. */
import type { Side } from './types'

export interface Box { left: number; top: number; width: number; height: number }
export interface Placement { left: number; top: number; side: Side | 'none'; caret: number }

const GAP = 18
const MARGIN = 10

const fits = (b: Box, vw: number, vh: number) => b.left >= MARGIN && b.top >= MARGIN && b.left + b.width <= vw - MARGIN && b.top + b.height <= vh - MARGIN

function at(side: Side, target: Box, w: number, h: number): Box {
  if (side === 'bottom') return { left: target.left, top: target.top + target.height + GAP, width: w, height: h }
  if (side === 'top') return { left: target.left, top: target.top - h - GAP, width: w, height: h }
  if (side === 'right') return { left: target.left + target.width + GAP, top: target.top, width: w, height: h }
  return { left: target.left - w - GAP, top: target.top, width: w, height: h }
}

const ORDER: Record<Side, Side[]> = {
  right: ['right', 'left', 'bottom', 'top'],
  left: ['left', 'right', 'bottom', 'top'],
  bottom: ['bottom', 'top', 'right', 'left'],
  top: ['top', 'bottom', 'right', 'left'],
}

/** Parte do alvo que está na janela (um alvo maior que a janela só é coberto onde se vê). */
function visiblePart(t: Box, vw: number, vh: number): Box {
  const left = Math.max(0, t.left)
  const top = Math.max(0, t.top)
  const right = Math.min(vw, t.left + t.width)
  const bottom = Math.min(vh, t.top + t.height)
  return { left, top, width: Math.max(0, right - left), height: Math.max(0, bottom - top) }
}
function overlapArea(a: Box, b: Box): number {
  const w = Math.min(a.left + a.width, b.left + b.width) - Math.max(a.left, b.left)
  const h = Math.min(a.top + a.height, b.top + b.height) - Math.max(a.top, b.top)
  return w > 0 && h > 0 ? w * h : 0
}

/**
 * Tenta o lado preferido e depois os outros (primeiro que cabe inteiro, sem cobrir o alvo). Se nenhum couber, escolhe o lado em
 * que o balão preso à janela cobre menos do alvo: um alvo grande recebe o balão ao lado, no espaço livre, e não por cima.
 */
export function placeBubble(target: Box, size: { width: number; height: number }, viewport: { width: number; height: number }, prefer: Side = 'bottom'): Placement {
  const { width: w, height: h } = size
  const seen = visiblePart(target, viewport.width, viewport.height)
  const clamp = (b: Box): Box => ({ left: Math.max(MARGIN, Math.min(b.left, viewport.width - w - MARGIN)), top: Math.max(MARGIN, Math.min(b.top, viewport.height - h - MARGIN)), width: w, height: h })
  let chosen: { side: Side; box: Box } | null = null
  for (const side of ORDER[prefer]) {
    const box = at(side, target, w, h)
    if (fits(box, viewport.width, viewport.height) && overlapArea(box, seen) === 0) { chosen = { side, box }; break }
  }
  if (!chosen) {
    let best = Infinity
    for (const side of ORDER[prefer]) {
      const box = clamp(at(side, target, w, h))
      const covered = overlapArea(box, seen)
      if (covered < best) { best = covered; chosen = { side, box } }
    }
  }
  chosen = chosen!
  const left = Math.max(MARGIN, Math.min(chosen.box.left, viewport.width - w - MARGIN))
  const top = Math.max(MARGIN, Math.min(chosen.box.top, viewport.height - h - MARGIN))
  const horizontal = chosen.side === 'bottom' || chosen.side === 'top'
  const centre = horizontal ? target.left + target.width / 2 - left - 7 : target.top + target.height / 2 - top - 7
  const limit = (horizontal ? w : h) - 28
  return { left, top, side: chosen.side, caret: Math.max(16, Math.min(centre, limit)) }
}

/** O balão cobre o alvo? (só acontece com janela muito pequena) */
export function overlaps(a: Box, b: Box): boolean {
  return a.left < b.left + b.width && a.left + a.width > b.left && a.top < b.top + b.height && a.top + a.height > b.top
}
