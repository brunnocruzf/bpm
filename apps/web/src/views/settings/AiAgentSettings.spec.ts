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
let current: AiAgentConfig
function serve(c: Partial<AiAgentConfig> = {}) {
  current = { ...base, ...c }
  vi.mocked(api).mockImplementation(async (path: string, opts?: { method?: string; body?: unknown }) => {
    if (path === '/admin/settings/ai-agent' && !opts?.method) return current
    if (path === '/admin/settings/ai-agent' && opts?.method === 'PUT') { current = { ...current, ...(opts.body as object) } as AiAgentConfig; return current }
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

  it('demonstração: indisponível, com explicação, sem poder ligar nem salvar', async () => {
    const w = await render({ demo: true, enabled: false })
    expect(w.text()).toContain('Indisponível')
    expect(w.text()).toContain('O agente é sempre indisponível na instância de demonstração.')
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
