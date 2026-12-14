import { describe, expect, it } from 'vitest'
import { systemDataOf, systemIn, systemThe } from './systemLabel'

describe('redação das mensagens da consulta externa', () => {
  it('trata "API" no feminino', () => {
    expect(systemDataOf('API')).toBe('Dados da API')
    expect(systemIn('API')).toBe('na API')
    expect(systemThe('API')).toBe('a API')
  })

  it('mantém o artigo masculino para os demais sistemas', () => {
    expect(systemDataOf('cadastro de usuários')).toBe('Dados do cadastro de usuários')
    expect(systemIn('AX2012')).toBe('no AX2012')
    expect(systemThe('AX2012')).toBe('o AX2012')
  })
})
