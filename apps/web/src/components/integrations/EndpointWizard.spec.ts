import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import { afterEach, describe, expect, it, vi } from 'vitest'
import EndpointWizard from './EndpointWizard.vue'
import type { Connection } from './types'

const connections: Connection[] = [{
  id: 'c1', key: 'apidax', name: 'API Dynamics AX 2012', system: 'AX2012', baseUrl: 'https://apidax.tmsa.ind.br',
  environment: 'homologacao', enabled: true, timeoutSeconds: 15, authType: 'login', authConfig: {},
  credential: { configured: true, source: 'database', updatedAt: null, readable: true },
  openapiUrl: null, openapiTitle: null, openapiVersion: null, openapiImportedAt: null, openapiCheckedAt: null,
  allowWrites: false, writesApproval: null, lastTest: null, lastTestedAt: null, lastTestExplain: null,
  endpointsCount: 1, enabledEndpointsCount: 1, changedEndpoints: 0,
  policy: { ok: true, message: 'OK', via: 'connection' }, hostDeclared: false, updatedAt: null,
}]

const mountWizard = (endpointId: string | null) =>
  mount(EndpointWizard, {
    props: { endpointId, connections },
    global: { plugins: [PrimeVue, ToastService, createPinia()], stubs: { Dialog: { template: '<div><slot /><slot name="footer" /></div>' } } },
  })

describe('EndpointWizard', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('mostra 3 etapas focadas no contrato REST, deriva Leitura/Escrita e permite "Salvar e mapear no BPM" sem enviar lookup', async () => {
    const calls: { url: string; method: string; body: any }[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
      calls.push({ url: String(url), method: init?.method ?? 'GET', body: init?.body ? JSON.parse(String(init.body)) : null })
      return new Response(JSON.stringify({ id: 'ep-new-1' }), { status: 201 })
    }))

    const w = mountWizard(null)
    expect(w.findAll('button.step').map((b) => b.text().replace(/^\d+\s*/, '').trim())).toEqual(['Contrato REST', 'Entrada', 'Saída e teste'])
    expect(w.text()).toContain('GET · Leitura')

    await w.find('#w-m').setValue('POST')
    expect(w.text()).toContain('POST · Escrita')
    expect(w.text()).toContain('modo somente leitura')

    await w.find('#w-m').setValue('GET')
    await w.find('#w-key').setValue('Fornecedores.PorCnpj')
    await w.find('#w-name').setValue('Fornecedor por CNPJ')
    await w.find('#w-p').setValue('/v1/Fornecedores/{CPF_CNPJ}')

    // etapa 3: sem bloco legado de publicação direta; orienta para Mapeamentos
    await w.findAll('button.step')[2].trigger('click')
    expect(w.find('.legacy-box').exists()).toBe(false)
    expect(w.text()).toContain('Salvar e mapear no BPM')

    await w.findAll('button').find((b) => b.text().includes('Salvar e mapear no BPM'))!.trigger('click')
    await flushPromises()

    const post = calls.find((c) => c.url.endsWith('/admin/integrations/endpoints') && c.method === 'POST')
    expect(post?.body.key).toBe('Fornecedores.PorCnpj')
    expect(post?.body.lookup).toBeUndefined()
    expect(w.emitted('saved')?.[0]).toEqual([{ id: 'ep-new-1', openMapping: true }])
  })

  it('mantém editável a publicação direta legada (api:*) apenas quando o endpoint já a tinha ativa', async () => {
    const calls: { url: string; method: string; body: any }[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
      calls.push({ url: String(url), method: init?.method ?? 'GET', body: init?.body ? JSON.parse(String(init.body)) : null })
      if (init?.method === 'PUT') return new Response(JSON.stringify({ id: 'ep-legacy' }), { status: 200 })
      return new Response(JSON.stringify({
        id: 'ep-legacy', key: 'CepViaCep', name: 'Consulta CEP', tag: 'Geral', method: 'GET', path: '/ws/{cep}/json',
        enabled: true, kind: 'read', source: 'manual', contractStatus: 'ok', version: 1,
        connection: { id: 'c1', key: 'apidax', name: 'API Dynamics AX 2012', system: 'AX2012', enabled: true, allowWrites: false, environment: 'homologacao' },
        lookupExposed: true, boundTo: null, hasResponseFields: true, responseFieldsCount: 1, paramsCount: 1, warningsCount: 0, updatedAt: null,
        description: null, operationId: null, url: 'https://apidax.tmsa.ind.br/ws/{cep}/json',
        params: [{ name: 'cep', in: 'path', type: 'string', required: true, mode: 'input', constant: null, description: null }],
        bodyFields: [], responseFields: [{ path: 'logradouro', label: 'Logradouro', type: 'string', sensitive: false }],
        responseSample: null, responseIsList: false, resultPath: null,
        lookup: { expose: true, label: 'ViaCEP', inputParam: 'cep', fields: ['logradouro'], allowSensitive: false },
        timeoutSeconds: null, warnings: [], usedInForms: 2, lookupSourceKey: 'api:CepViaCep', bindings: [],
      }), { status: 200 })
    }))

    const w = mountWizard('ep-legacy')
    await flushPromises()
    await w.findAll('button.step')[2].trigger('click')

    expect(w.find('.legacy-box').exists()).toBe(true)
    expect(w.find('.legacy-box').text()).toContain('api:CepViaCep')
    expect(w.find('.legacy-box').text()).toContain('Usada em 2 formulário(s)')

    await w.findAll('button').find((b) => b.text().trim() === 'Salvar')!.trigger('click')
    await flushPromises()

    const put = calls.find((c) => c.url.endsWith('/admin/integrations/endpoints/ep-legacy') && c.method === 'PUT')
    expect(put?.body.lookup).toMatchObject({ expose: true, label: 'ViaCEP', inputParam: 'cep', fields: ['logradouro'] })
    expect(w.emitted('saved')?.[0]).toEqual([{ id: 'ep-legacy', openMapping: false }])
  })
})
