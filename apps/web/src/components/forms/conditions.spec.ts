import { describe, expect, it } from 'vitest'
import {
  changeField, coerceValue, fieldsFromFlow, fieldsFromSchema, fromConditional, newRow, operatorsFor, summarize, toConditional, validateConditions,
  type ConditionState, type FieldInfo,
} from './conditions'

const schema = [
  { type: 'panel', key: 'p', components: [
    { type: 'textfield', key: 'motivoTexto', label: 'Motivo (texto)' },
    { type: 'select', key: 'motivo', label: 'Motivo da reprovação', data: { values: [{ label: 'Avaria', value: 'avaria' }, { label: 'Falta', value: 'falta' }] } },
  ] },
  { type: 'columns', key: 'c', columns: [{ components: [{ type: 'number', key: 'quantidade', label: 'Quantidade reprovada' }] }, { components: [{ type: 'checkbox', key: 'urgente', label: 'Urgente' }] }] },
  { type: 'radio', key: 'turno', label: 'Turno', values: [{ label: 'Manhã', value: 'm' }, { label: 'Tarde', value: 't' }] },
  { type: 'datetime', key: 'data', label: 'Data' },
  { type: 'time', key: 'hora', label: 'Hora' },
  { type: 'textfield', key: 'self', label: 'Este campo' },
  { type: 'datagrid', key: 'acoes', label: 'Ações', components: [{ type: 'textfield', key: 'acao', label: 'Ação' }] },
  { type: 'file', key: 'anexo', label: 'Anexo' },
  { type: 'selectboxes', key: 'tipos', label: 'Tipos', values: [{ label: 'A', value: 'a' }] },
  { type: 'content', key: 'texto', html: '<p>x</p>' },
  { type: 'button', key: 'enviar', label: 'Enviar' },
]

const fields = fieldsFromSchema(schema, 'self')
const byKey = (k: string) => fields.find((f) => f.key === k) as FieldInfo

describe('campos disponíveis para a condição', () => {
  it('traz os campos do mesmo nível, também dentro de painéis e colunas', () => {
    expect(fields.map((f) => f.key)).toEqual(['motivoTexto', 'motivo', 'quantidade', 'urgente', 'turno', 'data', 'hora'])
  })

  it('não traz o próprio componente, repetidor (nem o que há dentro), arquivo, seleção múltipla, layout e botão', () => {
    const keys = fields.map((f) => f.key)
    for (const k of ['self', 'acoes', 'acao', 'anexo', 'tipos', 'texto', 'enviar', 'p', 'c']) expect(keys).not.toContain(k)
  })

  it('guarda o tipo e as opções de lista e rádio', () => {
    expect(byKey('motivo')).toMatchObject({ kind: 'choice', values: [{ label: 'Avaria', value: 'avaria' }, { label: 'Falta', value: 'falta' }] })
    expect(byKey('turno').values.map((v) => v.value)).toEqual(['m', 't'])
    expect(byKey('quantidade').kind).toBe('number')
    expect(byKey('urgente').kind).toBe('checkbox')
    expect(byKey('data').kind).toBe('date')
    expect(byKey('hora').kind).toBe('time')
  })
})

describe('operadores por tipo de campo', () => {
  const keys = (kind: FieldInfo['kind']) => operatorsFor(kind).map((o) => o.key)

  it('batem com a tabela do ticket', () => {
    expect(keys('text')).toEqual(['isEqual', 'isNotEqual', 'includes', 'notIncludes', 'isEmpty', 'isNotEmpty'])
    expect(keys('number')).toEqual(['isEqual', 'isNotEqual', 'lessThan', 'lessThanOrEqual', 'greaterThan', 'greaterThanOrEqual', 'isEmpty', 'isNotEmpty'])
    expect(keys('date')).toEqual(['isEmpty', 'isNotEmpty'])
    expect(keys('time')).toEqual(['isEqual', 'isNotEqual', 'isEmpty', 'isNotEmpty'])
    expect(keys('choice')).toEqual(['isEqual', 'isNotEqual', 'isEmpty', 'isNotEmpty'])
    expect(keys('checkbox')).toEqual(['isEqual', 'isNotEqual'])
  })

  it('só oferece operadores que o servidor aceita', () => {
    const accepted = ['isEqual', 'isNotEqual', 'includes', 'notIncludes', 'isEmpty', 'isNotEmpty', 'lessThan', 'lessThanOrEqual', 'greaterThan', 'greaterThanOrEqual']
    for (const kind of ['text', 'number', 'date', 'time', 'choice', 'checkbox'] as const) for (const k of keys(kind)) expect(accepted).toContain(k)
  })

  it('data só oferece vazio: o valor gravado tem hora e fuso e "10/11/2026" nunca é igual a ele; hora (HH:mm) compara igualdade', () => {
    expect(keys('date')).not.toContain('isEqual')
    expect(keys('date')).not.toContain('greaterThan')
    expect(keys('time')).toContain('isEqual')
    expect(keys('time')).not.toContain('greaterThan')
  })
})

describe('leitura do conditional do componente', () => {
  it('formato novo: mantém ordem, conector e Ocultar quando', () => {
    const state = fromConditional({ show: false, conjunction: 'any', conditions: [{ component: 'a', operator: 'isEqual', value: 'x' }, { component: 'b', operator: 'isEmpty' }] })
    expect(state).toEqual({ show: false, conjunction: 'any', conditions: [{ component: 'a', operator: 'isEqual', value: 'x' }, { component: 'b', operator: 'isEmpty', value: null }] })
  })

  it('formato antigo (when/eq) vira uma condição "é igual a" já preenchida', () => {
    expect(fromConditional({ show: true, when: 'motivo', eq: 'avaria' })).toEqual({ show: true, conjunction: 'all', conditions: [{ component: 'motivo', operator: 'isEqual', value: 'avaria' }] })
    expect(fromConditional({ show: 'false', when: 'motivo', eq: 'avaria' }).show).toBe(false)
  })

  it('padrão do Form.io (sem condição) abre vazio e "Mostrar quando"', () => {
    expect(fromConditional({ show: null, when: null, eq: '' })).toEqual({ show: true, conjunction: 'all', conditions: [] })
    expect(fromConditional(undefined)).toEqual({ show: true, conjunction: 'all', conditions: [] })
  })
})

describe('gravação do conditional', () => {
  it('todas + duas condições: grava conjunction, conditions e nenhum when/eq', () => {
    const state: ConditionState = { show: true, conjunction: 'all', conditions: [{ component: 'motivo', operator: 'isEqual', value: 'avaria' }, { component: 'quantidade', operator: 'greaterThan', value: '10' }] }
    const out = toConditional(state, fields)
    expect(out).toEqual({ show: true, conjunction: 'all', conditions: [{ component: 'motivo', operator: 'isEqual', value: 'avaria' }, { component: 'quantidade', operator: 'greaterThan', value: 10 }] })
    expect(out).not.toHaveProperty('when')
    expect(out).not.toHaveProperty('eq')
  })

  it('Ocultar quando + qualquer uma: show false e conjunction any', () => {
    const out = toConditional({ show: false, conjunction: 'any', conditions: [{ component: 'urgente', operator: 'isEqual', value: false }] }, fields)
    expect(out).toMatchObject({ show: false, conjunction: 'any' })
  })

  it('número como número, caixa de seleção como booleano, e sem value nos operadores de vazio', () => {
    const out = toConditional({ show: true, conjunction: 'all', conditions: [
      { component: 'quantidade', operator: 'lessThan', value: '2,5' },
      { component: 'urgente', operator: 'isEqual', value: 'true' },
      { component: 'motivo', operator: 'isEmpty', value: 'avaria' },
    ] }, fields) as any
    expect(out.conditions[0].value).toBe(2.5)
    expect(out.conditions[1].value).toBe(true)
    expect(out.conditions[2]).toEqual({ component: 'motivo', operator: 'isEmpty' })
  })

  it('sem condições volta ao padrão do Form.io: o campo fica sempre visível', () => {
    expect(toConditional({ show: false, conjunction: 'any', conditions: [] }, fields)).toEqual({ show: null, when: null, eq: '' })
  })

  it('migração: o componente antigo sai só com conditions', () => {
    const out = toConditional(fromConditional({ show: true, when: 'motivo', eq: 'avaria' }), fields)
    expect(out).toEqual({ show: true, conjunction: 'all', conditions: [{ component: 'motivo', operator: 'isEqual', value: 'avaria' }] })
  })

  it('coerceValue', () => {
    expect(coerceValue('number', '10')).toBe(10)
    expect(coerceValue('number', 'abc')).toBeNull()
    expect(coerceValue('checkbox', 'false')).toBe(false)
    expect(coerceValue('text', 5)).toBe('5')
  })
})

describe('validação (mensagens do ticket)', () => {
  const state = (...conditions: ConditionState['conditions']): ConditionState => ({ show: true, conjunction: 'all', conditions })

  it('sem campo', () => {
    expect(validateConditions(state({ component: '', operator: '', value: '' }), fields).map((p) => p.message)).toEqual(['Condição 1: escolha o campo que será comparado.'])
  })

  it('sem valor', () => {
    const p = validateConditions(state({ component: 'quantidade', operator: 'greaterThan', value: '' }), fields)
    expect(p).toMatchObject([{ row: 0, part: 'value', message: 'Condição 1: digite um valor.' }])
  })

  it('operador de vazio não exige valor; "false" da caixa de seleção e 0 são valores', () => {
    expect(validateConditions(state({ component: 'motivo', operator: 'isEmpty', value: null }, { component: 'urgente', operator: 'isEqual', value: false }, { component: 'quantidade', operator: 'isEqual', value: 0 }), fields)).toEqual([])
  })

  it('campo removido: aponta o campo guardado e pede outro', () => {
    const p = validateConditions(state({ component: 'setor', operator: 'isEqual', value: 'x' }), fields)
    expect(p).toMatchObject([{ row: 0, part: 'component', gone: true, message: 'Condição 1: o campo "setor" não existe mais neste formulário. Escolha outro campo.' }])
  })

  it('opção que não existe mais na lista conta como sem valor', () => {
    expect(validateConditions(state({ component: 'motivo', operator: 'isEqual', value: 'quebra' }), fields)).toMatchObject([{ part: 'value' }])
  })

  it('operador que o tipo do campo não oferece', () => {
    expect(validateConditions(state({ component: 'data', operator: 'isEqual', value: '2026-01-01' }), fields)).toMatchObject([{ part: 'operator', message: 'Condição 1: escolha o operador.' }])
  })

  it('mais de 10 condições (JSON importado) bloqueia', () => {
    const many = Array.from({ length: 11 }, () => ({ component: 'motivo', operator: 'isEqual', value: 'avaria' }))
    expect(validateConditions(state(...many), fields).map((p) => p.message)).toEqual(['Há 11 condições; o máximo é 10. Remova 1 para salvar.'])
  })
})

describe('troca de campo e linha nova', () => {
  it('linha nova: primeiro campo, primeiro operador, valor inicial', () => {
    expect(newRow(fields)).toEqual({ component: 'motivoTexto', operator: 'isEqual', value: '' })
  })

  it('trocar o tipo do campo redefine operador e valor', () => {
    const row = { component: 'quantidade', operator: 'greaterThan', value: '10' }
    changeField(row, byKey('motivo'), byKey('quantidade'))
    expect(row).toEqual({ component: 'motivo', operator: 'isEqual', value: 'avaria' })
    changeField(row, byKey('urgente'), byKey('motivo'))
    expect(row).toEqual({ component: 'urgente', operator: 'isEqual', value: true })
  })

  it('mesmo tipo mantém o operador', () => {
    const row = { component: 'motivo', operator: 'isNotEqual', value: 'avaria' }
    changeField(row, byKey('turno'), byKey('motivo'))
    expect(row.operator).toBe('isNotEqual')
  })
})

describe('resumo em uma frase', () => {
  const text = (state: ConditionState) => summarize(state, fields, 'Justificativa').map((p) => p.text).join('')

  it('mostrar, todas: usa "e" e o rótulo das opções', () => {
    expect(text({ show: true, conjunction: 'all', conditions: [{ component: 'motivo', operator: 'isEqual', value: 'avaria' }, { component: 'quantidade', operator: 'greaterThan', value: 10 }] }))
      .toBe('Mostrar Justificativa quando Motivo da reprovação é igual a Avaria e Quantidade reprovada é maior que 10.')
  })

  it('ocultar, qualquer uma: usa ", ou"; sem valor nos operadores de vazio; Marcado/Desmarcado', () => {
    expect(text({ show: false, conjunction: 'any', conditions: [{ component: 'urgente', operator: 'isEqual', value: false }, { component: 'motivo', operator: 'isEmpty', value: null }] }))
      .toBe('Ocultar Justificativa quando Urgente é igual a Desmarcado, ou Motivo da reprovação está vazio.')
  })

  it('destaca campos e valores', () => {
    const strong = summarize({ show: true, conjunction: 'all', conditions: [{ component: 'quantidade', operator: 'lessThan', value: 3 }] }, fields, 'X').filter((p) => p.strong).map((p) => p.text)
    expect(strong).toEqual(['X', 'Quantidade reprovada', '3'])
  })
})

describe('visibilidade da etapa (ADR-0029)', () => {
  const flow = [
    { key: 'valor', label: 'Valor', type: 'number' },
    { key: 'tipo', label: 'Tipo', type: 'select', values: [{ value: 'a', label: 'A' }, { value: '', label: 'vazio' }] },
    { key: 'ativo', label: 'Ativo', type: 'checkbox' },
    { key: 'tipo', label: 'Repetido', type: 'select' },
    { key: 'anexo', label: 'Anexo', type: 'file' },
    { key: 'acoes', label: 'Ações', type: 'datagrid' },
    { key: 'marcas', label: 'Marcas', type: 'selectboxes' },
    { key: 'pessoa', label: 'Pessoa', type: 'person' },
    { key: 'semRotulo', label: ' ', type: 'textfield' },
  ]

  it('traz os campos de todo o fluxo que o servidor sabe comparar, sem repetir', () => {
    const list = fieldsFromFlow(flow)

    expect(list.map((f) => f.key)).toEqual(['valor', 'tipo', 'ativo', 'semRotulo'])
    expect(list.find((f) => f.key === 'tipo')).toMatchObject({ kind: 'choice', values: [{ value: 'a', label: 'A' }] })
    expect(list.find((f) => f.key === 'semRotulo')?.label).toBe('semRotulo')
  })

  it('lista vazia de condições guarda o Mostrar/Ocultar e o conector só com keepEmpty', () => {
    const raw = { show: false, conjunction: 'any', conditions: [] }

    expect(fromConditional(raw, { keepEmpty: true })).toEqual({ show: false, conjunction: 'any', conditions: [] })
    expect(fromConditional(raw)).toEqual({ show: true, conjunction: 'all', conditions: [] })
    expect(fromConditional({ show: null, conjunction: 'all', conditions: [] }, { keepEmpty: true })).toEqual({ show: true, conjunction: 'all', conditions: [] })
    expect(toConditional({ show: false, conjunction: 'any', conditions: [] }, [], { keepEmpty: true })).toEqual({ show: false, conjunction: 'any', conditions: [] })
    expect(toConditional({ show: false, conjunction: 'any', conditions: [] }, [])).toEqual({ show: null, when: null, eq: '' })
  })
})
