import { describe, expect, it } from 'vitest'
import { overlaps, placeBubble } from './placement'

const VIEW = { width: 1440, height: 900 }
const BUBBLE = { width: 352, height: 220 }

describe('posição do balão', () => {
  it('usa o lado preferido quando cabe e aponta a seta para o centro do alvo', () => {
    const target = { left: 20, top: 300, width: 200, height: 40 }
    const p = placeBubble(target, BUBBLE, VIEW, 'right')
    expect(p.side).toBe('right')
    expect(p.left).toBe(20 + 200 + 18)
    expect(p.caret).toBe(Math.max(16, 40 / 2 + 300 - p.top - 7))
  })

  it('troca de lado quando o preferido não cabe, sem sair da janela nem cobrir o alvo', () => {
    const target = { left: 1300, top: 300, width: 120, height: 40 }
    const p = placeBubble(target, BUBBLE, VIEW, 'right')
    expect(p.side).not.toBe('right')
    const box = { left: p.left, top: p.top, width: BUBBLE.width, height: BUBBLE.height }
    expect(box.left).toBeGreaterThanOrEqual(10)
    expect(box.left + box.width).toBeLessThanOrEqual(VIEW.width - 10)
    expect(box.top + box.height).toBeLessThanOrEqual(VIEW.height - 10)
    expect(overlaps(box, target)).toBe(false)
  })

  it('alvo no rodapé: o balão sobe', () => {
    const target = { left: 600, top: 860, width: 160, height: 30 }
    const p = placeBubble(target, BUBBLE, VIEW, 'bottom')
    expect(p.side).toBe('top')
    expect(p.top + BUBBLE.height).toBeLessThanOrEqual(target.top)
  })

  it('a seta nunca sai da borda do balão', () => {
    const p = placeBubble({ left: 5, top: 5, width: 20, height: 20 }, BUBBLE, VIEW, 'bottom')
    expect(p.caret).toBeGreaterThanOrEqual(16)
    expect(p.caret).toBeLessThanOrEqual(BUBBLE.width - 28)
  })

  it('alvo grande: o balão vai para o lado com espaço livre e não cobre o alvo', () => {
    // painel largo (como o formulário de abertura) com uma coluna livre à direita
    const target = { left: 262, top: 200, width: 790, height: 640 }
    const p = placeBubble(target, BUBBLE, VIEW, 'left')
    const box = { left: p.left, top: p.top, width: BUBBLE.width, height: BUBBLE.height }
    expect(overlaps(box, target)).toBe(false)
    expect(p.side).toBe('right')
  })

  it('alvo maior que a janela: cobre o mínimo possível, nunca o centro do alvo visível por inteiro', () => {
    const target = { left: 262, top: 100, width: 1100, height: 1400 }
    const p = placeBubble(target, BUBBLE, VIEW, 'left')
    const box = { left: p.left, top: p.top, width: BUBBLE.width, height: BUBBLE.height }
    expect(box.left).toBeGreaterThanOrEqual(10)
    expect(box.left + box.width).toBeLessThanOrEqual(VIEW.width - 10)
    // fica na faixa livre (à esquerda do alvo ou à direita dele), sem sobrepor a maior parte
    const overlap = Math.max(0, Math.min(box.left + box.width, target.left + target.width) - Math.max(box.left, target.left)) * Math.max(0, Math.min(box.top + box.height, VIEW.height) - Math.max(box.top, 0))
    expect(overlap).toBeLessThan(BUBBLE.width * BUBBLE.height)
  })

  it('em janela pequena o balão fica preso à janela', () => {
    const p = placeBubble({ left: 100, top: 100, width: 100, height: 40 }, BUBBLE, { width: 390, height: 500 }, 'bottom')
    expect(p.left).toBeGreaterThanOrEqual(10)
    expect(p.left + BUBBLE.width).toBeLessThanOrEqual(390 - 10 + 1)
  })
})
