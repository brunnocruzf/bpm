import { describe, expect, it } from 'vitest'
import type { FormSchema } from '@/api/types'
import { composeSummary, dayLabel, describeSchemaChange, FormUndoStack, whenLabel } from './historyText'

const form = (...labels: string[]): FormSchema => ({ components: labels.map((l) => ({ key: l.toLowerCase(), label: l, type: 'textfield' })) })
const hhmm = (iso: string) => new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })

describe('composeSummary', () => {
  it('insere a hora do que foi desfeito, no fuso de quem lê', () => {
    const at = '2026-11-11T17:40:00Z'
    const text = composeSummary({ summary: 'Desfez a alteração: o diagrama voltou à organização anterior.', reverts: { id: 'e1', at } })
    expect(text).toBe(`Desfez a alteração de ${hhmm(at)}: o diagrama voltou à organização anterior.`)
  })

  it('insere a hora do ponto em "voltar a um ponto"', () => {
    const at = '2026-11-11T17:51:00Z'
    expect(composeSummary({ summary: 'Voltou o rascunho ao estado e desfez 2 alterações.', restoredTo: { id: 'e', at } }))
      .toBe(`Voltou o rascunho ao estado de ${hhmm(at)} e desfez 2 alterações.`)
  })

  it('não duplica a hora se o servidor já mandou', () => {
    const s = 'Desfez a alteração de 14:40: o diagrama voltou.'
    expect(composeSummary({ summary: s, reverts: { id: 'e', at: '2026-11-11T17:40:00Z' } })).toBe(s)
  })

  it('texto comum passa sem mudança', () => {
    expect(composeSummary({ summary: 'Adicionou 3 campos.' })).toBe('Adicionou 3 campos.')
  })
})

describe('rótulos de dia', () => {
  const now = new Date(2026, 10, 11, 15, 30)
  it('hoje, ontem e data', () => {
    expect(dayLabel(new Date(2026, 10, 11, 9).toISOString(), now)).toBe('Hoje, 11/11/2026')
    expect(dayLabel(new Date(2026, 10, 10, 17).toISOString(), now)).toBe('Ontem, 10/11/2026')
    expect(dayLabel(new Date(2026, 10, 9, 10).toISOString(), now)).toBe('09/11/2026')
    expect(whenLabel(new Date(2026, 10, 10, 17, 5).toISOString(), now)).toBe('ontem, 17:05')
  })
})

describe('describeSchemaChange', () => {
  it('campo adicionado, removido, vários e renomeado', () => {
    expect(describeSchemaChange(form('A'), form('A', 'NF'))).toBe('adicionou o campo NF')
    expect(describeSchemaChange(form('A', 'B', 'C'), form('A'))).toBe('removeu 2 campos')
    expect(describeSchemaChange(form('A'), form('A', 'B', 'C'))).toBe('adicionou 2 campos')
    expect(describeSchemaChange({ components: [{ key: 'nf', label: 'Nota fiscal' }] }, { components: [{ key: 'nf', label: 'NF' }] })).toBe('renomeou o campo Nota fiscal para NF')
  })
})

describe('FormUndoStack', () => {
  it('desfaz e refaz na ordem e informa o que volta', () => {
    const s = new FormUndoStack(form('A'))
    expect(s.canUndo).toBe(false)
    s.push(form('A', 'NF'))
    s.push(form('A', 'NF', 'TPR'))
    expect(s.undoLabel()).toBe('adicionou o campo TPR')
    expect(s.undo()?.components).toHaveLength(2)
    expect(s.canRedo).toBe(true)
    expect(s.redoLabel()).toBe('adicionou o campo TPR')
    expect(s.redo()?.components).toHaveLength(3)
    s.undo(); s.undo()
    expect(s.atBase).toBe(true)
  })

  it('mudança nova depois de desfazer descarta o refazer', () => {
    const s = new FormUndoStack(form('A'))
    s.push(form('A', 'B'))
    s.undo()
    s.push(form('A', 'C'))
    expect(s.canRedo).toBe(false)
  })

  it('eco de um desfazer (schema igual ao atual) não entra na pilha', () => {
    const s = new FormUndoStack(form('A'))
    s.push(form('A', 'B'))
    const back = s.undo()!
    expect(s.push(back)).toBe(false)
    expect(s.canRedo).toBe(true)
  })

  it('guarda no máximo 50 snapshots', () => {
    const s = new FormUndoStack(form('A'), 50)
    for (let i = 0; i < 80; i++) s.push(form('A', `C${i}`))
    let n = 0
    while (s.undo()) n++
    expect(n).toBe(49)
    expect(s.atBase).toBe(false)
  })
})
