import { beforeEach, describe, expect, it, vi } from 'vitest'

// A camada real do N37 (/api/v1/doc-flows) sem rede: o que importa aqui é verbo, caminho, corpo e o formato do retorno,
// que são os que o Back-end 2 entrega (conferidos contra a API em 2026-12-19).
const http = vi.hoisted(() => ({ api: vi.fn(), apiBlob: vi.fn(), setEditSession: vi.fn() }))
vi.mock('./http', () => ({ ...http, ApiError: class ApiError extends Error {} }))
vi.mock('@/composables/useEditLock', () => ({ holdEdit: vi.fn(), releaseDraftEdit: vi.fn(), tabSessionId: () => 'tab-1' }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ me: { id: 'u1', name: 'Diego Designer' } }) }))

import { flowDocApi, isRealFlowDocApi } from './flowDoc'

const flow = { key: 'compra_de_materiais', permissions: { canManageAccess: true } }

beforeEach(() => {
  http.api.mockReset()
  http.apiBlob.mockReset()
  http.api.mockResolvedValue({})
})

describe('camada real do N37, Back-end 2', () => {
  it('fala com o servidor: a simulação só existe com VITE_FLOWDOC_API=mock', () => {
    expect(isRealFlowDocApi).toBe(true)
  })

  it('fechar revisão: POST /revisions devolve a revisão e o item já atualizado', async () => {
    http.api.mockResolvedValue({ revision: { number: 1, status: 'pending' }, flow })
    const res = await flowDocApi.requestRevision('compra_de_materiais', { title: 'Primeira revisão', reviewer: { type: 'group', id: 'COMITE' } })
    expect(http.api).toHaveBeenCalledWith('/doc-flows/compra_de_materiais/revisions', {
      method: 'POST',
      body: { title: 'Primeira revisão', reviewer: { type: 'group', id: 'COMITE' } },
    })
    expect(res.revision.number).toBe(1)
    expect(res.flow.key).toBe('compra_de_materiais')
  })

  it('aprovar, devolver e retirar também devolvem o item; o comentário vazio da aprovação vai como null', async () => {
    http.api.mockResolvedValue({ revision: { number: 2 }, flow })
    await flowDocApi.approveRevision('k', 2, '')
    expect(http.api).toHaveBeenLastCalledWith('/doc-flows/k/revisions/2/approve', { method: 'POST', body: { comment: null } })
    await flowDocApi.approveRevision('k', 2, 'Conferido.')
    expect(http.api).toHaveBeenLastCalledWith('/doc-flows/k/revisions/2/approve', { method: 'POST', body: { comment: 'Conferido.' } })

    const returned = await flowDocApi.returnRevision('k', 2, 'Faltou detalhar a conferência.')
    expect(http.api).toHaveBeenLastCalledWith('/doc-flows/k/revisions/2/return', { method: 'POST', body: { comment: 'Faltou detalhar a conferência.' } })
    expect(returned.flow.key).toBe('compra_de_materiais')

    const withdrawn = await flowDocApi.withdrawRevision('k', 2)
    expect(http.api).toHaveBeenLastCalledWith('/doc-flows/k/revisions/2/withdraw', { method: 'POST' })
    expect(withdrawn.flow.key).toBe('compra_de_materiais')
  })

  it('rascunho a partir de uma revisão e a chave do documento é escapada no caminho', async () => {
    await flowDocApi.draftFromRevision('a b/c', 3)
    expect(http.api).toHaveBeenCalledWith('/doc-flows/a%20b%2Fc/revisions/3/draft', { method: 'POST' })
  })

  it('comparar leva as duas pontas na query (draft, current ou o número da revisão)', async () => {
    await flowDocApi.compare('k', 'current', 'draft')
    expect(http.api).toHaveBeenCalledWith('/doc-flows/k/compare', { query: { from: 'current', to: 'draft' } })
  })

  it('controle de acesso: a leitura devolve só o acesso, e a gravação devolve também o item (o dono trocado muda as permissões)', async () => {
    http.api.mockResolvedValueOnce({ access: { ownerId: 'u1', readers: 'all' } })
    const read = await flowDocApi.access('k')
    expect(read).toEqual({ ownerId: 'u1', readers: 'all' })

    http.api.mockResolvedValueOnce({ access: { ownerId: 'u9', readers: { groups: [] } }, flow })
    const saved = await flowDocApi.saveAccess('k', { ownerId: 'u9', readers: { groupIds: [] } })
    expect(http.api).toHaveBeenLastCalledWith('/doc-flows/k/access', { method: 'PUT', body: { ownerId: 'u9', readers: { groupIds: [] } } })
    expect(saved.access.ownerId).toBe('u9')
    expect(saved.flow.key).toBe('compra_de_materiais')
  })

  it('PDF: a revisão vai na query e o nome do arquivo vem do servidor', async () => {
    http.apiBlob.mockResolvedValue({ blob: new Blob(['%PDF-']), fileName: 'k-rev-1.pdf' })
    const res = await flowDocApi.pdf('k', 'current')
    expect(http.apiBlob).toHaveBeenCalledWith('/doc-flows/k/pdf', { revision: 'current' })
    expect(res.fileName).toBe('k-rev-1.pdf')
  })
})
