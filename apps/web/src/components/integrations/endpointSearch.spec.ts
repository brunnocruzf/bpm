import { describe, expect, it } from 'vitest'
import { endpointMatches } from './endpointSearch'
import type { EndpointRow } from './types'

const connection = { id: 'c1', key: 'apidax', name: 'API Dynamics AX 2012', system: 'AX2012', enabled: true, allowWrites: false, environment: 'homologacao' }
const ep = (over: Partial<EndpointRow> = {}) => ({ id: 'e1', key: 'cliente_projeto', name: 'Cliente por TPR', tag: 'Projeto', method: 'GET', path: '/v1/Projeto/Cliente/{TPR}', enabled: true, kind: 'read', source: 'swagger', contractStatus: 'ok', version: 1, connection,
  lookupExposed: false, boundTo: null, hasResponseFields: true, paramsCount: 1, warningsCount: 0, updatedAt: null, ...over }) as EndpointRow

describe('filtro de endpoint do assistente de mapeamento', () => {
  it('sem texto casa tudo', () => expect(endpointMatches(ep(), '   ')).toBe(true))
  it('ignora caixa e acento', () => {
    expect(endpointMatches(ep(), 'CLIENTE')).toBe(true)
    expect(endpointMatches(ep({ name: 'Obtém fornecedor' }), 'obtem')).toBe(true)
  })
  it('casa o operationId do Swagger quando a lista o traz, mesmo escrito de outro jeito', () => {
    const e = ep({ operationId: 'GetNomeClientePorProjeto' })
    expect(endpointMatches(e, 'GetNomeClientePorProjeto')).toBe(true)
    expect(endpointMatches(e, 'get nome cliente por projeto')).toBe(true)
    expect(endpointMatches(ep(), 'GetNomeClientePorProjeto')).toBe(false)
  })
  it('separadores do identificador não atrapalham', () => {
    expect(endpointMatches(ep({ key: 'get_nome_cliente_por_projeto' }), 'GetNomeClientePorProjeto')).toBe(true)
    expect(endpointMatches(ep({ key: 'get-nome-cliente' }), 'getnomecliente')).toBe(true)
  })
  it('várias palavras em qualquer ordem, em campos diferentes', () => {
    expect(endpointMatches(ep(), 'projeto cliente')).toBe(true)
    expect(endpointMatches(ep(), 'TPR projeto')).toBe(true)
    expect(endpointMatches(ep(), 'cliente fornecedor')).toBe(false)
  })
  it('pesquisa também a aba e a conexão', () => {
    expect(endpointMatches(ep(), 'dynamics')).toBe(true)
    expect(endpointMatches(ep({ tag: 'Financeiro' }), 'financeiro')).toBe(true)
  })
})
