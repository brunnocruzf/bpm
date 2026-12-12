import { describe, expect, it } from 'vitest'
import type { FieldInfo } from './conditions'
import {
  MAX_FILL, addAll, isServerOnly, isServerTarget, readRows, suggestServerKey, summarizeFill, validateFill, validateKey, writeRows,
  type SourceField,
} from './fillmap'

const field = (key: string, label: string, readOnly = false): FieldInfo => ({ key, label, kind: 'text', values: [], readOnly })
const fields = [field('nomeCliente', 'Nome do cliente', true), field('codigoCliente', 'Código do cliente'), field('matricula', 'Matrícula'), field('nome', 'Nome')]

const cliente: SourceField[] = [{ key: 'cliente', label: 'Cliente' }, { key: 'codigoCliente', label: 'Código do cliente' }]
const colaborador: SourceField[] = [
  { key: 'name', label: 'Nome' }, { key: 'matricula', label: 'Matrícula' },
  { key: 'userId', label: 'ID do colaborador (referência interna)', serverOnly: true }, { key: 'managerUserId', label: 'ID do gestor (referência interna)', serverOnly: true },
]

describe('quais dados oferecem "só no servidor"', () => {
  it('usa a marca serverOnly da API', () => {
    expect(colaborador.filter(isServerOnly).map((s) => s.key)).toEqual(['userId', 'managerUserId'])
    expect(cliente.some(isServerOnly)).toBe(false)
  })

  it('sem a marca (API antiga), vale a lista fixa userId e managerUserId', () => {
    expect(isServerOnly({ key: 'userId', label: 'x' })).toBe(true)
    expect(isServerOnly({ key: 'managerUserId', label: 'x' })).toBe(true)
    expect(isServerOnly({ key: 'matricula', label: 'x' })).toBe(false)
  })

  it('a marca da API vale mais que a lista fixa', () => {
    expect(isServerOnly({ key: 'userId', label: 'x', serverOnly: false })).toBe(false)
  })

  it('o destino é "só no servidor" só para dado interno com chave que não é de campo do formulário', () => {
    expect(isServerTarget({ from: 'userId', to: 'idColab' }, colaborador, fields)).toBe(true)
    expect(isServerTarget({ from: 'userId', to: 'matricula' }, colaborador, fields)).toBe(false)
    expect(isServerTarget({ from: 'matricula', to: 'idColab' }, colaborador, fields)).toBe(false)
    expect(isServerTarget({ from: 'userId', to: '' }, colaborador, fields)).toBe(false)
  })
})

describe('o JSON do fillMap não muda de formato', () => {
  it('lê e grava só from e to', () => {
    const rows = readRows([{ from: 'cliente', to: 'nomeCliente', extra: 1 }, null, { from: 'codigoCliente', to: 'codigoCliente' }])
    expect(rows).toEqual([{ from: 'cliente', to: 'nomeCliente' }, { from: 'codigoCliente', to: 'codigoCliente' }])
    expect(writeRows(rows)).toEqual(rows)
    expect(readRows(undefined)).toEqual([])
  })

  it('um mapeamento já salvo abre sem erro', () => {
    expect(validateFill([{ from: 'cliente', to: 'nomeCliente' }, { from: 'codigoCliente', to: 'codigoCliente' }], cliente, fields)).toEqual([])
    expect(validateFill([{ from: 'name', to: 'nome' }, { from: 'userId', to: 'userId' }], colaborador, fields)).toEqual([])
  })
})

describe('erros da linha', () => {
  it('dado vazio, e dado que a nova fonte não tem', () => {
    expect(validateFill([{ from: '', to: 'nome' }], cliente, fields)).toMatchObject([{ row: 0, part: 'from', message: 'Linha 1: escolha o dado da consulta.' }])
    expect(validateFill([{ from: 'name', to: 'nome' }], cliente, fields)).toMatchObject([{ part: 'from', message: 'Linha 1: escolha o dado da consulta.' }])
  })

  it('destino vazio', () => {
    expect(validateFill([{ from: 'cliente', to: '' }], cliente, fields)).toMatchObject([{ part: 'to', message: 'Linha 1: escolha o campo que será preenchido.' }])
  })

  it('destino repetido aponta a primeira linha que o usa', () => {
    const p = validateFill([{ from: 'cliente', to: 'nomeCliente' }, { from: 'codigoCliente', to: 'nomeCliente' }], cliente, fields)
    expect(p).toMatchObject([{ row: 1, part: 'to', message: 'Linha 2: o campo "Nome do cliente" já recebe outro dado (linha 1). Escolha outro campo.' }])
  })

  it('destino removido do formulário: aviso que bloqueia até escolher outro', () => {
    const p = validateFill([{ from: 'cliente', to: 'setor' }], cliente, fields)
    expect(p).toMatchObject([{ row: 0, part: 'to', gone: true, message: 'Linha 1: o campo "setor" não existe mais neste formulário. Escolha outro campo.' }])
  })

  it('dois "só no servidor" com o mesmo nome também contam como repetidos', () => {
    const p = validateFill([{ from: 'userId', to: 'idInterno' }, { from: 'managerUserId', to: 'idInterno' }], colaborador, fields)
    expect(p).toHaveLength(1)
    expect(p[0].message).toContain('já recebe outro dado (linha 1)')
  })
})

describe('chave interna "só no servidor"', () => {
  it('sugere a chave do dado; com campo ou linha usando, acrescenta um número', () => {
    expect(suggestServerKey('userId', fields, [])).toBe('userId')
    expect(suggestServerKey('matricula', fields, [])).toBe('matricula2')
    expect(suggestServerKey('userId', fields, [{ from: 'x', to: 'userId' }, { from: 'y', to: 'userId2' }])).toBe('userId3')
  })

  it('formato (KEY_PATTERN do servidor) e unicidade', () => {
    expect(validateKey('idColab', fields, [], 0)).toBeNull()
    expect(validateKey('1abc', fields, [], 0)).toContain('começando por letra')
    expect(validateKey('com espaço', fields, [], 0)).toContain('só letras e números')
    expect(validateKey('a.b', fields, [], 0)).toContain('só letras e números')
    expect(validateKey('x'.repeat(64), fields, [], 0)).toContain('até 63')
    expect(validateKey('matricula', fields, [], 0)).toBe('Esse nome já é de outro campo ou de outra linha.')
    expect(validateKey('idColab', fields, [{ from: 'a', to: 'idColab' }], 1)).toBe('Esse nome já é de outro campo ou de outra linha.')
    expect(validateKey('idColab', fields, [{ from: 'a', to: 'idColab' }], 0)).toBeNull() // a própria linha
  })
})

describe('adicionar todos os dados da consulta', () => {
  it('cria uma linha por dado ainda sem linha; destino pela chave ou pelo rótulo iguais; internos como só no servidor', () => {
    const out = addAll([], colaborador, fields)
    expect(out).toEqual([
      { from: 'name', to: 'nome' }, // rótulo "Nome"
      { from: 'matricula', to: 'matricula' }, // chave igual
      { from: 'userId', to: 'userId' },
      { from: 'managerUserId', to: 'managerUserId' },
    ])
    expect(validateFill(out, colaborador, fields)).toEqual([])
  })

  it('não repete linha de dado que já tem e deixa o destino vazio quando não acha campo', () => {
    const out = addAll([{ from: 'cliente', to: 'nomeCliente' }], cliente, fields)
    expect(out).toEqual([{ from: 'cliente', to: 'nomeCliente' }, { from: 'codigoCliente', to: 'codigoCliente' }])
    expect(addAll([], [{ key: 'telefone', label: 'Telefone' }], fields)).toEqual([{ from: 'telefone', to: '' }])
  })

  it('não usa um campo que outra linha já recebe', () => {
    const out = addAll([{ from: 'x', to: 'nome' }], colaborador, fields)
    expect(out.find((r) => r.from === 'name')).toEqual({ from: 'name', to: '' })
  })

  it('para em 10 linhas', () => {
    const many: SourceField[] = Array.from({ length: 14 }, (_, i) => ({ key: `d${i}`, label: `Dado ${i}` }))
    expect(addAll([], many, fields)).toHaveLength(MAX_FILL)
    expect(addAll(Array.from({ length: 10 }, (_, i) => ({ from: `d${i}`, to: '' })), many, fields)).toHaveLength(10)
  })
})

describe('frase-resumo', () => {
  const text = (rows: Parameters<typeof summarizeFill>[0], src = cliente) => summarizeFill(rows, src, fields).map((p) => p.text).join('')

  it('dois pares ligados por "e"', () => {
    expect(text([{ from: 'cliente', to: 'nomeCliente' }, { from: 'codigoCliente', to: 'codigoCliente' }])).toBe('Ao consultar, Nome do cliente recebe Cliente e Código do cliente recebe Código do cliente.')
  })

  it('três ou mais: vírgula entre eles e "e" antes do último', () => {
    expect(text([{ from: 'name', to: 'nome' }, { from: 'matricula', to: 'matricula' }, { from: 'userId', to: 'idInterno' }], colaborador))
      .toBe('Ao consultar, Nome recebe Nome, Matrícula recebe Matrícula e o valor interno idInterno recebe ID do colaborador (referência interna).')
  })

  it('sem linha válida, sem frase; campos e dados em destaque', () => {
    expect(summarizeFill([], cliente, fields)).toEqual([])
    expect(summarizeFill([{ from: 'cliente', to: '' }], cliente, fields)).toEqual([])
    const strong = summarizeFill([{ from: 'cliente', to: 'nomeCliente' }], cliente, fields).filter((p) => p.strong).map((p) => p.text)
    expect(strong).toEqual(['Nome do cliente', 'Cliente'])
  })
})
