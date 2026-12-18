import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import { afterEach, describe, expect, it, vi } from 'vitest'
import MappingWizard from './MappingWizard.vue'
import type { EndpointRow } from './types'

const connection = { id: 'c1', key: 'apidax', name: 'API Dynamics AX 2012', system: 'AX2012', enabled: true, allowWrites: false, environment: 'homologacao' }
const row = (id: string, method: string, path: string, name: string) =>
  ({ id, key: id, name, tag: 'Fornecedores', method, path, enabled: true, kind: method === 'GET' ? 'read' : 'write', source: 'swagger', contractStatus: 'ok', version: 1, connection,
    lookupExposed: false, boundTo: null, hasResponseFields: true, responseFieldsCount: 2, paramsCount: 1, warningsCount: 0, updatedAt: null }) as EndpointRow
const endpoints = [row('e1', 'GET', '/v1/Fornecedores/{CPF_CNPJ}', 'Lista um Fornecedor'), row('e2', 'POST', '/v1/Financeiro/CriarOrdemTransferencia', 'Criar OT')]

const endpointDetails: Record<string, Record<string, unknown>> = {
  e1: {
    ...endpoints[0], description: null, operationId: 'ListaFornCNPJ', url: 'https://apidax.tmsa.ind.br/v1/Fornecedores/{CPF_CNPJ}',
    params: [{ name: 'CPF_CNPJ', in: 'path', type: 'string', required: true, mode: 'input', constant: null, description: null }], bodyFields: [],
    responseFields: [{ path: 'nome', label: 'Nome', type: 'string', sensitive: false }, { path: 'contato.email', label: 'E-mail', type: 'string', sensitive: true }],
    responseSample: null, responseIsList: true, resultPath: null, lookup: { expose: false }, timeoutSeconds: null, warnings: [], usedInForms: 0, lookupSourceKey: 'api:e1', bindings: [],
  },
  e2: {
    ...endpoints[1], description: null, operationId: 'CriarOT', url: 'https://apidax.tmsa.ind.br/v1/Financeiro/CriarOrdemTransferencia',
    params: [],
    bodyFields: [
      { path: 'transferId', type: 'string', required: true },
      { path: 'observacao', type: 'string', required: false },
    ],
    responseFields: [{ path: 'transferId', label: 'Número OT', type: 'string', sensitive: false }],
    responseSample: null, responseIsList: false, resultPath: null, lookup: { expose: false }, timeoutSeconds: null, warnings: [], usedInForms: 0, lookupSourceKey: 'api:e2', bindings: [],
  },
}

const mountWizard = (props: { op: null; endpoints: EndpointRow[]; initialEndpointId?: string | null }) =>
  mount(MappingWizard, {
    props,
    global: { plugins: [PrimeVue, ToastService, createPinia()], stubs: { Dialog: { template: '<div><slot /><slot name="footer" /></div>' } } },
  })

describe('MappingWizard', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('cria uma consulta em tela única: autopreenche entrada e saída segura, só aceita GET e envia o escolhido', async () => {
    const calls: { url: string; method: string; body: any }[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
      calls.push({ url: String(url), method: init?.method ?? 'GET', body: init?.body ? JSON.parse(String(init.body)) : null })
      if (String(url).includes('/admin/integrations/endpoints/e1')) return new Response(JSON.stringify(endpointDetails.e1), { status: 200 })
      return new Response(JSON.stringify(String(url).includes('/bindings') ? { data: [] } : {}), { status: String(url).includes('/bindings') ? 201 : 200 })
    }))
    const w = mountWizard({ op: null, endpoints })

    await w.find('#m-label').setValue('Fornecedor por CNPJ')
    expect((w.find('#m-key').element as HTMLInputElement).value).toBe('fornecedorPorCnpj')

    const options = w.findAll('#m-ep option').map((o) => o.text())
    expect(options.some((t) => t.startsWith('GET /v1/Fornecedores'))).toBe(true)
    expect(options.some((t) => t.startsWith('POST')), 'consulta só lista endpoints de leitura').toBe(false)
    await w.find('#m-ep').setValue('e1')
    await flushPromises()

    // autopreenchimento inteligente: entrada única já vem ligada ao valor digitado e saída não sensível marcada
    expect((w.find('select[aria-label="Origem de CPF_CNPJ"]').element as HTMLSelectElement).value).toBe('value')
    expect((w.find('input[aria-label="Usar nome"]').element as HTMLInputElement).checked).toBe(true)
    expect((w.find('input[aria-label="Usar contato.email"]').element as HTMLInputElement).checked).toBe(false)
    expect((w.find('input[aria-label="Chave de contato.email"]').element as HTMLInputElement).value).toBe('contatoEmail')

    await w.find('input[aria-label="Chave de nome"]').setValue('nomeFornecedor')
    await w.find('.activate input').setValue(true)
    await w.findAll('button').find((b) => b.text().includes('Salvar'))!.trigger('click')
    await flushPromises()

    const post = calls.find((c) => c.url.endsWith('/admin/integrations/bindings') && c.method === 'POST')
    expect(post?.body).toEqual({
      key: 'fornecedorPorCnpj', kind: 'lookup', label: 'Fornecedor por CNPJ', description: null, endpointId: 'e1', enabled: true,
      inputMap: { CPF_CNPJ: 'input:value' }, outputs: [{ key: 'nomeFornecedor', label: 'Nome', path: 'nome' }],
    })
    expect(w.emitted('saved')).toBeTruthy()
  })

  it('atalho initialEndpointId: pré-seleciona endpoint GET como consulta e sugere nome/chave', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string) => {
      if (String(url).includes('/admin/integrations/endpoints/e1')) return new Response(JSON.stringify(endpointDetails.e1), { status: 200 })
      return new Response(JSON.stringify({}), { status: 200 })
    }))
    const w = mountWizard({ op: null, endpoints, initialEndpointId: 'e1' })
    await flushPromises()

    expect((w.find('#m-label').element as HTMLInputElement).value).toBe('Lista um Fornecedor')
    expect((w.find('#m-key').element as HTMLInputElement).value).toBe('listaUmFornecedor')
    expect((w.find('select[aria-label="Origem de CPF_CNPJ"]').element as HTMLSelectElement).value).toBe('value')
    expect((w.find('input[aria-label="Usar nome"]').element as HTMLInputElement).checked).toBe(true)
  })

  it('atalho initialEndpointId com POST: abre como etapa automática e mapeia campos obrigatórios do corpo', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string) => {
      if (String(url).includes('/admin/integrations/endpoints/e2')) return new Response(JSON.stringify(endpointDetails.e2), { status: 200 })
      return new Response(JSON.stringify({}), { status: 200 })
    }))
    const w = mountWizard({ op: null, endpoints, initialEndpointId: 'e2' })
    await flushPromises()

    expect((w.find('input[type="radio"][value="task"]').element as HTMLInputElement).checked).toBe(true)
    expect((w.find('#m-label').element as HTMLInputElement).value).toBe('Criar OT')
    expect((w.find('select[aria-label="Origem de transferId"]').element as HTMLSelectElement).value).toBe('field')
    expect((w.find('input[aria-label="Valor de transferId"]').element as HTMLInputElement).value).toBe('transferId')
    expect((w.find('select[aria-label="Origem de observacao"]').element as HTMLSelectElement).value).toBe('')
    expect(w.text()).toContain('grava')
  })

  describe('filtro de endpoint', () => {
    afterEach(() => vi.useRealTimers())
    const wizard = (eps: EndpointRow[]) => mountWizard({ op: null, endpoints: eps })
    const projeto = { ...row('e3', 'GET', '/v1/Projeto/Cliente/{TPR}', 'Cliente por TPR'), operationId: 'GetNomeClientePorProjeto' } as EndpointRow
    const all = [...endpoints, projeto]
    const type = async (w: ReturnType<typeof wizard>, text: string) => { await w.find('#m-ep-q').setValue(text); await vi.advanceTimersByTimeAsync(450) }

    it('mostra "N de M" e acha pelo operationId digitado; a frase só muda quando a digitação para', async () => {
      vi.useFakeTimers()
      const w = wizard(all)
      expect(w.find('#m-ep-note').text()).toBe('2 endpoint(s) de leitura disponíveis.')
      expect(w.find('#m-ep-note').attributes('aria-live')).toBe('polite')
      await w.find('#m-ep-q').setValue('GetNome')
      expect(w.find('#m-ep-note').text()).toBe('2 endpoint(s) de leitura disponíveis.')
      await type(w, 'GetNomeClientePorProjeto')
      expect(w.find('#m-ep-note').text()).toBe('1 de 2 endpoint(s) de leitura.')
      expect(w.find('#m-ep-note .tm-note').exists()).toBe(false)
      expect(w.findAll('#m-ep option').map((o) => o.text()).filter((t) => t.includes('Projeto'))).toHaveLength(1)
    })

    it('sem resultado mostra o aviso âmbar com o texto e os endpoints de gravação que corresponderiam', async () => {
      vi.useFakeTimers()
      const w = wizard(all)
      await type(w, 'Criar OT')
      expect(w.findAll('#m-ep option')).toHaveLength(1)
      const note = w.find('#m-ep-note .tm-note.warn')
      expect(note.exists()).toBe(true)
      expect(note.text()).toContain('Nenhum endpoint de leitura encontrado para “Criar OT”.')
      expect(note.text()).toContain('1 endpoint(s) de gravação que correspondem')
      await type(w, 'xyz')
      expect(w.find('#m-ep-note').text()).not.toContain('gravação')
      expect(w.find('#m-ep-note .err').exists()).toBe(false)
    })

    it('a nota ocupa a linha de baixo do grid, fora da coluna do filtro', () => {
      const w = wizard(all)
      expect(w.find('.g-ep > #m-ep-note').exists()).toBe(true)
      expect(w.find('#m-ep-q').element.closest('#m-ep-note')).toBeNull()
    })

    it('sem nenhum endpoint de leitura cadastrado, diz isso em vez de ficar mudo', () => {
      const w = wizard([endpoints[1]])
      expect(w.find('#m-ep-note').text()).toContain('Nenhum endpoint de leitura (GET) cadastrado')
    })
  })
})
