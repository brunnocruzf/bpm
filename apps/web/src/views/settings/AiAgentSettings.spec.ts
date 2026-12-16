import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError } from '@/api/http'
import type { AiAgentConfig } from '@/api/types'
import AiAgentSettings from './AiAgentSettings.vue'

const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/api/http', async (original) => ({ ...await original<typeof import('@/api/http')>(), api: vi.fn() }))

const ok = { ok: true, provider: 'anthropic', model: 'claude-sonnet-5-5', responseTimeMs: 1200, code: null, testedAt: '2026-11-17T17:36:00Z', current: true }
const base: AiAgentConfig = {
  enabled: false, provider: 'anthropic', baseUrl: null, model: 'claude-sonnet-5-5', requestsPerUserPerDay: 30, maxPromptCharacters: 2000, retentionDays: 30,
  secret: { configured: true, source: 'db', updatedAt: '2026-11-17T17:32:00Z', updatedByName: 'Ana Administradora' }, lastConnectionTest: null, demo: false, version: 1,
}
const metricsSample = {
  period: { from: '2026-11-10', to: '2026-12-09' },
  totals: { requests: 688, answered: 641, proposals: 527, applied: 332, discarded: 40, undone: 30, textOnly: 10, unsupported: 2, invalid: 45, providerUnavailable: 5, limitReached: 1, cancelled: 3, stale: 4 },
  rates: { applyRate: 0.63, undoRate: 0.09, invalidRate: 0.07 }, latencyMs: { avg: 8400, p50: 5000, p95: 30000 }, tokens: { input: 3_900_000, output: 710_000 }, cost: null,
  byDay: [{ date: '2026-12-08', requests: 30, applied: 20, invalid: 2, inputTokens: 1, outputTokens: 1 }], byModel: [], byPromptVersion: [], topRejections: [],
}
let current: AiAgentConfig
function serve(c: Partial<AiAgentConfig> = {}) {
  current = { ...base, ...c }
  vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string; body?: unknown }) => {
    if (path === '/admin/settings/ai-agent' && !opts?.method) return current
    if (path === '/admin/settings/ai-agent' && opts?.method === 'PUT') { current = { ...current, ...(opts.body as object) } as AiAgentConfig; return current }
    if (path === '/admin/settings/ai-agent/metrics') return metricsSample
    if (path === '/admin/settings/ai-agent/usage') return { date: '2026-11-17', requests: 42, people: 6, maxPerPerson: 18 }
    if (path === '/admin/settings/ai-agent/test') { current = { ...current, lastConnectionTest: ok }; return ok }
    throw new Error(`rota inesperada ${path}`)
  })
}
async function render(c: Partial<AiAgentConfig> = {}) {
  serve(c)
  const w = mount(AiAgentSettings)
  await flushPromises()
  return w
}
const putBodies = () => vi.mocked(api).mock.calls.filter(([p, o]) => p === '/admin/settings/ai-agent' && o?.method === 'PUT').map(([, o]) => o!.body as Record<string, unknown>)
beforeEach(() => vi.clearAllMocks())

describe('Configurações do Agente de BPMN (IA)', () => {
  it('nunca configurado: desligado, sem teste e com o interruptor travado', async () => {
    const w = await render({ secret: { configured: false, source: null, updatedAt: null } })
    expect(w.text()).toContain('Desligado')
    expect(w.text()).toContain('Desligado por padrão.')
    expect(w.find<HTMLInputElement>('input[role="switch"]').element.disabled).toBe(true)
    expect(w.find('input[type="password"]').exists()).toBe(true)
    expect(w.text()).toContain('O que o agente envia ao provedor')
  })

  it('a chave cadastrada nunca aparece: só "Chave cadastrada em … por …" e "Trocar chave"', async () => {
    const w = await render()
    expect(w.text()).toContain('Chave cadastrada em')
    expect(w.text()).toContain('por Ana Administradora')
    expect(w.find('input[type="password"]').exists()).toBe(false)
    await w.findAll('button').find((b) => b.text() === 'Trocar chave')!.trigger('click')
    expect(w.find('input[type="password"]').exists()).toBe(true)
  })

  it('a chave digitada vai só no PUT e é apagada do estado logo depois', async () => {
    const w = await render()
    await w.findAll('button').find((b) => b.text() === 'Trocar chave')!.trigger('click')
    const key = w.find<HTMLInputElement>('input[type="password"]')
    await key.setValue('sk-segredo-123')
    await w.findAll('button').find((b) => b.text().includes('Salvar configuração'))!.trigger('click')
    await flushPromises()
    expect(putBodies()[0]).toMatchObject({ provider: 'anthropic', apiKey: 'sk-segredo-123' })
    expect(w.html()).not.toContain('sk-segredo-123')
    expect(w.find('input[type="password"]').exists()).toBe(false)
  })

  it('só liga depois de teste com sucesso dos valores salvos: sem teste o interruptor fica travado', async () => {
    const w = await render({ lastConnectionTest: { ...ok, current: false } })
    expect(w.find<HTMLInputElement>('input[role="switch"]').element.disabled).toBe(true)
    expect(w.text()).toContain('mudaram desde o último teste')
  })

  it('testar conexão e ligar: Pronto para ligar → Ligado, com os valores salvos', async () => {
    const w = await render({ lastConnectionTest: null })
    await w.findAll('button').find((b) => b.text().includes('Testar conexão'))!.trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Pronto para ligar')
    expect(w.text()).toContain('Conexão ok.')
    expect(w.text()).toContain('1,2 s')
    const sw = w.find<HTMLInputElement>('input[role="switch"]')
    expect(sw.element.disabled).toBe(false)
    sw.element.checked = true
    await sw.trigger('change')
    await flushPromises()
    expect(putBodies().at(-1)).toMatchObject({ enabled: true, provider: 'anthropic', model: 'claude-sonnet-5-5' })
    expect(w.text()).toContain('Ligado')
    expect(w.text()).toContain('Uso de hoje')
    expect(w.text()).toContain('18 de 30')
    expect(notify.success).toHaveBeenCalledWith('Agente ligado.')
  })

  it('alterar o modelo trava o teste até salvar', async () => {
    const w = await render({ lastConnectionTest: ok })
    await w.find('#ag-model').setValue('outro-modelo')
    const testBtn = w.findAll('button').find((b) => b.text().includes('Testar conexão'))!
    expect(testBtn.attributes('disabled')).toBeDefined()
    expect(testBtn.attributes('title')).toBe('Salve a configuração para testar')
    expect(w.find<HTMLInputElement>('input[role="switch"]').element.disabled).toBe(true)
  })

  it.each([
    ['credential_invalid', 'O provedor recusou a chave.'],
    ['target_blocked', 'O endereço não está liberado.'],
    ['timeout', 'O provedor não respondeu em 15 segundos.'],
    ['throttled', 'O provedor pediu para esperar.'],
    ['provider_error', 'O provedor devolveu um erro.'],
  ] as const)('teste falhou com %s: texto, código e "O que fazer"', async (code, title) => {
    const w = await render({ lastConnectionTest: { ...ok, ok: false, code } })
    const alert = w.find('[role="alert"]')
    expect(alert.text()).toContain(title)
    expect(alert.text()).toContain(code)
    expect(alert.text()).toContain('O que fazer:')
  })

  it('Anthropic também exige o endereço liberado em BPM_INTEGRATION_ALLOWED_HOSTS', async () => {
    const w = await render()
    expect(w.text()).toContain('O endereço da Anthropic também precisa estar liberado em BPM_INTEGRATION_ALLOWED_HOSTS')
  })

  it('"Compatível com OpenAI" pede o endereço do serviço; Anthropic não', async () => {
    const w = await render()
    expect(w.find('#ag-url').exists()).toBe(false)
    await w.find('#ag-prov').setValue('openai_compatible')
    expect(w.find('#ag-url').exists()).toBe(true)
    expect(w.text()).toContain('BPM_INTEGRATION_ALLOWED_HOSTS')
  })

  it('demonstração: ligado só com o provedor de teste, com explicação, sem poder ligar nem salvar', async () => {
    const w = await render({ demo: true, enabled: true, provider: 'mock', model: 'mock' })
    expect(w.text()).toContain('Ligado (provedor de teste)')
    expect(w.text()).toContain('Na instância de demonstração o agente usa só o provedor de teste.')
    expect(w.find<HTMLInputElement>('input[role="switch"]').element.disabled).toBe(true)
    expect(w.find('.ag-dim').exists()).toBe(true)
  })

  it('salvar limites envia os valores salvos do provedor, sem a chave', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok })
    await w.find('#ag-lim').setValue('50')
    await w.findAll('button').find((b) => b.text().includes('Salvar limites'))!.trigger('click')
    await flushPromises()
    const body = putBodies().at(-1)!
    expect(body).toMatchObject({ enabled: true, requestsPerUserPerDay: 50, maxPromptCharacters: 2000, retentionDays: 30 })
    expect('apiKey' in body).toBe(false)
  })

  it('erro de validação do servidor aparece no campo', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok })
    vi.mocked(api).mockRejectedValueOnce(new ApiError({ title: 'Inválido', status: 422, detail: 'Inválido', errors: { requestsPerUserPerDay: ['Use de 1 a 500.'] } }))
    await w.find('#ag-lim').setValue('900')
    await w.findAll('button').find((b) => b.text().includes('Salvar limites'))!.trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Use de 1 a 500.')
  })
})

describe('Medição e preço (F01)', () => {
  const saveBtn = (w: Awaited<ReturnType<typeof render>>) => w.findAll('button').find((b) => b.text().includes('Salvar limites e preços'))!

  it('a seção Medição aparece com os números e o painel de limites vira "Limites, guarda das conversas e preços"', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok })
    expect(w.text()).toContain('Medição do agente')
    expect(w.text()).toContain('Pedidos ao agente')
    expect(w.text()).toContain('Limites, guarda das conversas e preços')
    expect(w.text()).toContain('Preço para estimar o custo')
  })
  it('mostra o preço salvo em pt-BR e a moeda', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok, inputPricePerMillion: 15, outputPricePerMillion: 75, currency: 'USD' })
    expect(w.find<HTMLInputElement>('#ag-pin').element.value).toBe('15,00')
    expect(w.find<HTMLInputElement>('#ag-pout').element.value).toBe('75,00')
    expect(w.find<HTMLSelectElement>('#ag-cur').element.value).toBe('USD')
    expect(w.findAll('#ag-cur option').map((o) => o.text())).toEqual(['BRL (R$)', 'USD (US$)'])
  })
  it('salvar envia os preços como número e a moeda; "Salvar" só liga depois de mudar algo', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok })
    expect(saveBtn(w).attributes('disabled')).toBeDefined()
    await w.find('#ag-pin').setValue('15,00')
    await w.find('#ag-pout').setValue('75,5')
    await w.find('#ag-cur').setValue('USD')
    expect(saveBtn(w).attributes('disabled')).toBeUndefined()
    await saveBtn(w).trigger('click')
    await flushPromises()
    expect(putBodies().at(-1)).toMatchObject({ enabled: true, inputPricePerMillion: 15, outputPricePerMillion: 75.5, currency: 'USD' })
    expect(notify.success).toHaveBeenCalledWith('Limites e preços do agente salvos.')
    // o teste de conexão do principal continua valendo: nada pediu novo teste
    expect(vi.mocked(api).mock.calls.some(([p]) => p === '/admin/settings/ai-agent/test')).toBe(false)
  })
  it('limpar o campo salva null; os outros salvamentos mantêm o preço (não o apagam)', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok, inputPricePerMillion: 15, outputPricePerMillion: 75, currency: 'BRL' })
    await w.find('#ag-lim').setValue('40')
    await saveBtn(w).trigger('click'); await flushPromises()
    expect(putBodies().at(-1)).toMatchObject({ requestsPerUserPerDay: 40, inputPricePerMillion: 15, outputPricePerMillion: 75, currency: 'BRL' })
    await w.find('#ag-pin').setValue('')
    await saveBtn(w).trigger('click'); await flushPromises()
    expect(putBodies().at(-1)).toMatchObject({ inputPricePerMillion: null, outputPricePerMillion: 75 })
  })
  it('ligar o agente não apaga o preço salvo', async () => {
    const w = await render({ enabled: false, lastConnectionTest: ok, inputPricePerMillion: 15, outputPricePerMillion: 75, currency: 'USD' })
    await w.find('input[role="switch"]').setValue(true)
    await flushPromises()
    expect(putBodies().at(-1)).toMatchObject({ enabled: true, inputPricePerMillion: 15, outputPricePerMillion: 75, currency: 'USD' })
  })
  it('preço inválido: mensagem no campo e "Salvar" bloqueado', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok })
    await w.find('#ag-pin').setValue('abc')
    expect(w.text()).toContain('Informe um número entre 0 e 1.000.000.')
    expect(w.find('#ag-pin').attributes('aria-invalid')).toBe('true')
    expect(saveBtn(w).attributes('disabled')).toBeDefined()
  })
  it('salvar o preço recalcula a medição', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok })
    const before = vi.mocked(api).mock.calls.filter(([p]) => p === '/admin/settings/ai-agent/metrics').length
    await w.find('#ag-pin').setValue('10')
    await w.find('#ag-pout').setValue('20')
    await saveBtn(w).trigger('click'); await flushPromises()
    expect(vi.mocked(api).mock.calls.filter(([p]) => p === '/admin/settings/ai-agent/metrics').length).toBe(before + 1)
  })
  it('"Informar preço" (custo sem preço) leva o foco ao campo de preço de entrada', async () => {
    serve({ enabled: true, lastConnectionTest: ok })
    const w = mount(AiAgentSettings, { attachTo: document.body })
    await flushPromises()
    await w.findAll('button').find((b) => b.text() === 'Informar preço')!.trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(w.find('#ag-pin').element)
    w.unmount()
  })
  it('na demonstração a medição não mostra o aviso de agente mudo, porque o provedor de teste responde', async () => {
    const w = await render({ demo: true, enabled: true, provider: 'mock', model: 'mock' })
    expect(w.text()).not.toContain('Na demonstração o agente não responde.')
  })
})

describe('Provedor reserva na tela (F01, B03)', () => {
  const fb = { enabled: false, provider: 'openai_compatible', baseUrl: 'https://api.exemplo.ia/v1', model: 'gpt-4.1-mini', secretConfigured: true, secret: { configured: true, source: 'db', updatedAt: '2026-12-09T14:02:00Z' }, lastConnectionTest: null } as const
  const testCalls = () => vi.mocked(api).mock.calls.filter(([p]) => p === '/admin/settings/ai-agent/test')

  it('a seção fica logo abaixo de "Provedor e modelo" e nunca configurada oferece configurar', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok })
    const titles = w.findAll('.tm-panel-title').map((t) => t.text())
    expect(titles.indexOf('Provedor reserva')).toBe(titles.indexOf('Provedor e modelo') + 1)
    expect(w.text()).toContain('Nunca configurado.')
  })
  it('salvar a reserva envia os valores salvos do principal mais só o bloco fallback', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok })
    await w.findAll('button').find((b) => b.text().includes('Configurar provedor reserva'))!.trigger('click')
    await w.find('#fb-url').setValue('https://api.exemplo.ia/v1')
    await w.find('#fb-model').setValue('gpt-4.1-mini')
    await w.find('#fb-key').setValue('sk-reserva')
    await w.findAll('button').find((b) => b.text().includes('Salvar reserva'))!.trigger('click')
    await flushPromises()
    expect(putBodies().at(-1)).toMatchObject({ enabled: true, provider: 'anthropic', model: 'claude-sonnet-5-5', fallback: { provider: 'openai_compatible', model: 'gpt-4.1-mini', baseUrl: 'https://api.exemplo.ia/v1', apiKey: 'sk-reserva' } })
    expect(w.html()).not.toContain('sk-reserva')
  })
  it('salvar limites não leva o bloco fallback (a reserva não muda)', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok, fallback: { ...fb } as never })
    await w.find('#ag-lim').setValue('50')
    await w.findAll('button').find((b) => b.text().includes('Salvar limites e preços'))!.trigger('click')
    await flushPromises()
    expect('fallback' in putBodies().at(-1)!).toBe(false)
  })
  it('testar a reserva chama POST com target=fallback e não mexe no teste do principal', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok, fallback: { ...fb } as never })
    await w.findAll('button').find((b) => b.text().includes('Testar conexão') && b.element.closest('[aria-labelledby="fb-title"]'))!.trigger('click')
    await flushPromises()
    expect(testCalls()).toHaveLength(1)
    expect(testCalls()[0][1]).toMatchObject({ method: 'POST', body: { target: 'fallback' } })
  })
  it('testar o principal continua sem corpo (target padrão)', async () => {
    const w = await render({ enabled: true, lastConnectionTest: { ...ok, current: true } })
    await w.findAll('button').find((b) => b.text().includes('Testar conexão') && !b.element.closest('[aria-labelledby="fb-title"]'))!.trigger('click')
    await flushPromises()
    expect(testCalls()[0][1]).toEqual({ method: 'POST' })
  })
  it('erro 422 pontuado do servidor aparece no campo da reserva', async () => {
    const w = await render({ enabled: true, lastConnectionTest: ok })
    await w.findAll('button').find((b) => b.text().includes('Configurar provedor reserva'))!.trigger('click')
    await w.find('#fb-model').setValue('x')
    await w.find('#fb-url').setValue('https://a.b')
    await w.find('#fb-key').setValue('k')
    vi.mocked(api).mockRejectedValueOnce(new ApiError({ title: 'Inválido', status: 422, detail: 'Inválido', errors: { 'fallback.model': ['Modelo desconhecido.'] } }))
    await w.findAll('button').find((b) => b.text().includes('Salvar reserva'))!.trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Modelo desconhecido.')
  })
})
