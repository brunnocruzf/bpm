import { describe, expect, it } from 'vitest'
import { changedHunks, hasChanges, lineDiff } from './lineDiff'

describe('lineDiff', () => {
  it('marca linhas acrescentadas e removidas', () => {
    const out = lineDiff('um\ndois\ntrês', 'um\nquatro\ntrês')
    expect(out).toEqual([
      { kind: 'same', text: 'um' },
      { kind: 'del', text: 'dois' },
      { kind: 'add', text: 'quatro' },
      { kind: 'same', text: 'três' },
    ])
  })

  it('só espaçamento não é mudança: tabela realinhada, recuo e linhas em branco', () => {
    const before = '| Campo | Valor |\n|---|---|\n| a | b |\n\nTexto\n  - item'
    const after = '| Campo   | Valor |\n| ------- | ----- |\n| a       | b     |\nTexto\n- item'
    expect(hasChanges(lineDiff(before, after))).toBe(false)
  })

  it('acha a linha nova mesmo com a tabela realinhada em volta', () => {
    const before = '| a | b |\n|---|---|\n| 1 | 2 |'
    const after = '| a   | b   |\n| --- | --- |\n| 1   | 2   |\n| 3   | 4   |'
    const out = lineDiff(before, after)
    expect(out.filter((l) => l.kind === 'add').map((l) => l.text)).toEqual(['| 3   | 4   |'])
    expect(out.some((l) => l.kind === 'del')).toBe(false)
  })

  it('textos iguais não têm mudança', () => {
    expect(hasChanges(lineDiff('a\nb', 'a\nb'))).toBe(false)
  })

  it('changedHunks mantém só o contexto em volta da mudança', () => {
    const all = lineDiff('1\n2\n3\n4\n5\n6\n7', '1\n2\n3\nX\n5\n6\n7')
    const hunks = changedHunks(all, 1)
    expect(hunks.map((l) => l.text)).toEqual(['3', '4', 'X', '5'])
  })

  it('textos enormes e sem nada em comum não estouram a memória', () => {
    const a = Array.from({ length: 3000 }, (_, i) => `a${i}`).join('\n')
    const b = Array.from({ length: 3000 }, (_, i) => `b${i}`).join('\n')
    expect(lineDiff(a, b).length).toBe(6000)
  })
})
