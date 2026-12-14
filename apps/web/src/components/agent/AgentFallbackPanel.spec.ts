import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { ApiError } from '@/api/http'
import type { AiAgentConfig, AiAgentFallback } from '@/api/types'
import AgentFallbackPanel from './AgentFallbackPanel.vue'

const api = vi.hoisted(() => ({ test: vi.fn() }))
vi.mock('@/composables/aiAgent', async (original) => ({ ...await original<typeof import('@/composables/aiAgent')>(), agentApi: api }))

const Dialog = { props: ['visible'], emits: ['after-hide'], template: '<div v-if="visible" role="dialog"><slot name="header" /><slot /><slot name="footer" /></div>' }
const okTest = { current: true, ok: true, provider: 'openai_compatible', model: 'gpt-4.1-mini', responseTimeMs: 1500, code: null, testedAt: '2026-12-09T14:04:00Z' }
const fallback = (over: Partial<AiAgentFallback> = {}): AiAgentFallback => ({
  enabled: false, provider: 'openai_compatible', baseUrl: 'https://api.exemplo.ia/v1', model: 'gpt-4.1-mini', secretConfigured: true,
  secret: { configured: true, source: 'db', updatedAt: '2026-12-09T14:02:00Z' }, lastConnectionTest: null, ...over,
})
const cfg = (fb: AiAgentFallback | null): AiAgentConfig => ({
  enabled: true, provider: 'anthropic', baseUrl: null, model: 'claude-sonnet-5-5', requestsPerUserPerDay: 30, maxPromptCharacters: 2000, retentionDays: 30,
  secret: { configured: true, source: 'db', updatedAt: null }, lastConnectionTest: null, demo: false, version: 1, fallback: fb,
})

const save = vi.fn()
const reload = vi.fn()
function mountPanel(fb: AiAgentFallback | null, extra: Record<string, unknown> = {}) {
  const props = reactive({ config: cfg(fb), errors: {} as Record<string, string[]>, save, reload, locked: false, allowMock: false, ...extra })
  const w = mount(AgentFallbackPanel, { props: props as never, global: { stubs: { Dialog } } })
  return { w, props }
}
const btn = (w: ReturnType<typeof mountPanel>['w'], text: string) => w.findAll('button').find((b) => b.text().includes(text))!
const sw = (w: ReturnType<typeof mountPanel>['w']) => w.find<HTMLInputElement>('input[role="switch"]')
beforeEach(() => { vi.clearAllMocks(); save.mockResolvedValue(true); reload.mockResolvedValue(undefined) })

describe('Provedor reserva: estados (board 02a)', () => {
  it('1 · nunca configurado: desligado, interruptor travado, explica quando entra e oferece configurar', () => {
    const { w } = mountPanel(null)
    expect(w.text()).toContain('Desligado')
    expect(sw(w).element.disabled).toBe(true)
    expect(w.text()).toContain('Nunca configurado.')
    expect(w.text()).toContain('Não entra quando a chave do principal é inválida')
    expect(w.find('#fb-model').exists()).toBe(false)
    expect(btn(w, 'Configurar provedor reserva')).toBeTruthy()
  })
  it('a API devolve valores padrão sem reserva (provedor e modelo sugeridos, sem chave): continua "nunca configurado"', () => {
    const { w } = mountPanel(fallback({ provider: 'anthropic', baseUrl: null, model: 'claude-sonnet-5-5', secretConfigured: false, secret: { configured: false, source: null, updatedAt: null } }))
    expect(w.text()).toContain('Nunca configurado.')
    expect(w.find('#fb-model').exists()).toBe(false)
  })
  it('2 · configurando: campos, salvar habilitado só com dado, testar desabilitado até salvar', async () => {
    const { w } = mountPanel(null)
    await btn(w, 'Configurar provedor reserva').trigger('click')
    expect(w.find('#fb-prov').exists()).toBe(true)
    expect(btn(w, 'Salvar reserva').attributes('disabled')).toBeDefined()
    await w.find('#fb-prov').setValue('openai_compatible')
    await w.find('#fb-url').setValue('https://api.exemplo.ia/v1')
    await w.find('#fb-model').setValue('gpt-4.1-mini')
    await w.find('#fb-key').setValue('sk-reserva-segredo')
    expect(btn(w, 'Salvar reserva').attributes('disabled')).toBeUndefined()
    expect(btn(w, 'Testar conexão').attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('Salve primeiro: o teste usa os valores salvos.')
    expect(w.text()).toContain('A chave fica no cofre e nunca volta para a tela.')
  })
  it('salvar envia só o que é da reserva (com a chave) e apaga a chave do estado', async () => {
    const { w } = mountPanel(null)
    await btn(w, 'Configurar provedor reserva').trigger('click')
    await w.find('#fb-url').setValue('https://api.exemplo.ia/v1')
    await w.find('#fb-model').setValue('gpt-4.1-mini')
    await w.find('#fb-key').setValue('sk-reserva-segredo')
    await btn(w, 'Salvar reserva').trigger('click'); await flushPromises()
    expect(save).toHaveBeenCalledWith({ provider: 'openai_compatible', model: 'gpt-4.1-mini', baseUrl: 'https://api.exemplo.ia/v1', apiKey: 'sk-reserva-segredo' }, 'Provedor reserva salvo.')
    expect(w.html()).not.toContain('sk-reserva-segredo')
  })
  it('chave cadastrada nunca aparece; "Trocar chave" pede a nova; sem mexer na chave, o PUT não leva apiKey', async () => {
    const { w } = mountPanel(fallback())
    expect(w.text()).toContain('Chave cadastrada em')
    expect(w.find('input[type="password"]').exists()).toBe(false)
    await w.find('#fb-model').setValue('gpt-4.1')
    await btn(w, 'Salvar reserva').trigger('click'); await flushPromises()
    expect('apiKey' in (save.mock.calls[0][0] as object)).toBe(false)
    await btn(w, 'Trocar chave').trigger('click')
    expect(w.find('input[type="password"]').exists()).toBe(true)
  })
  it('3 · testando: aviso com role=status e botão "Testando…" desabilitado', async () => {
    let release: (v?: unknown) => void = () => undefined
    api.test.mockImplementation(() => new Promise((r) => { release = r }))
    const { w } = mountPanel(fallback())
    await btn(w, 'Testar conexão').trigger('click')
    expect(w.find('[role="status"]').text()).toContain('Testando a conexão da reserva…')
    expect(btn(w, 'Testando…').attributes('disabled')).toBeDefined()
    release(okTest); await flushPromises()
    expect(api.test).toHaveBeenCalledWith('fallback')
    expect(reload).toHaveBeenCalledTimes(1)
  })
  it.each([
    ['credential_invalid', 'O provedor recusou a chave.'],
    ['target_blocked', 'O endereço não está liberado.'],
    ['timeout', 'O provedor não respondeu em 15 segundos.'],
    ['throttled', 'O provedor pediu para esperar.'],
    ['provider_error', 'O provedor devolveu um erro.'],
  ] as const)('4 · teste com erro %s: mesmo texto, código e "O que fazer" do principal', (code, title) => {
    const { w } = mountPanel(fallback({ lastConnectionTest: { ...okTest, ok: false, code } }))
    const alert = w.find('[role="alert"]')
    expect(alert.text()).toContain(title)
    expect(alert.text()).toContain(code)
    expect(alert.text()).toContain('O que fazer:')
    expect(sw(w).element.disabled).toBe(true)
  })
  it('erro do teste vindo do servidor (409 provedor real não aprovado) fica no bloco', async () => {
    api.test.mockRejectedValue(new ApiError({ title: 'Conflito', status: 409, detail: 'Provedor real ainda não aprovado.' }))
    const { w } = mountPanel(fallback())
    await btn(w, 'Testar conexão').trigger('click'); await flushPromises()
    expect(w.find('[role="alert"]').text()).toContain('Provedor real ainda não aprovado.')
    expect(reload).not.toHaveBeenCalled()
  })
  it('5 · pronto para ligar: "Conexão ok", interruptor liberado, só entra na falha do principal', () => {
    const { w } = mountPanel(fallback({ lastConnectionTest: okTest }))
    expect(w.find('[role="status"]').text()).toContain('A reserva respondeu em 1,5 s com o modelo')
    expect(sw(w).element.disabled).toBe(false)
    expect(w.text()).toContain('Só entra em ação quando o provedor principal falha')
  })
  it('teste desatualizado (valores mudaram depois): aviso e interruptor travado', () => {
    const { w } = mountPanel(fallback({ lastConnectionTest: { ...okTest, current: false } }))
    expect(w.text()).toContain('mudaram desde o último teste')
    expect(sw(w).element.disabled).toBe(true)
  })
  it('só liga com os valores salvos: editar campo trava o interruptor e o teste', async () => {
    const { w } = mountPanel(fallback({ lastConnectionTest: okTest }))
    await w.find('#fb-model').setValue('outro-modelo')
    expect(sw(w).element.disabled).toBe(true)
    expect(btn(w, 'Testar conexão').attributes('disabled')).toBeDefined()
  })
  it('6 · ligado: resumo, aviso de que mudar desliga e o interruptor ligado', () => {
    const { w } = mountPanel(fallback({ enabled: true, lastConnectionTest: okTest }))
    expect(w.text()).toContain('Ligado')
    expect(w.find('dl').text()).toContain('Compatível com OpenAI')
    expect(w.find('dl').text()).toContain('gpt-4.1-mini')
    expect(w.text()).toContain('Mudar provedor, endereço, modelo ou chave da reserva exige novo teste e desliga a reserva até ele passar.')
    expect(sw(w).element.checked).toBe(true)
    expect(w.find('#fb-model').exists()).toBe(false)
  })
  it('demonstração/travado: nada se altera', () => {
    const { w } = mountPanel(fallback({ lastConnectionTest: okTest }), { locked: true })
    expect(sw(w).element.disabled).toBe(true)
    expect(btn(w, 'Salvar reserva').attributes('disabled')).toBeDefined()
  })
  it('erros 422 pontuados aparecem no campo', () => {
    const { w } = mountPanel(fallback(), { errors: { 'fallback.model': ['Informe o modelo.'], 'fallback.baseUrl': ['Endereço inválido.'] } })
    expect(w.text()).toContain('Informe o modelo.')
    expect(w.text()).toContain('Endereço inválido.')
    expect(w.find('#fb-model').attributes('aria-invalid')).toBe('true')
  })
})

describe('Provedor reserva: confirmação ao ligar (board 02b)', () => {
  it('ligar abre a confirmação com o texto final e o botão desabilitado até marcar a ciência', async () => {
    const { w } = mountPanel(fallback({ lastConnectionTest: okTest }))
    await sw(w).setValue(true)
    const dlg = w.find('[role="dialog"]')
    expect(dlg.exists()).toBe(true)
    expect(dlg.text()).toContain('Ligar o provedor reserva?')
    expect(dlg.text()).toContain('o pedido será enviado uma vez ao provedor reserva')
    expect(dlg.text()).toContain('Compatível com OpenAI · gpt-4.1-mini')
    expect(dlg.text()).toContain('Isto muda quem pode receber os dados.')
    expect(dlg.text()).toContain('vão só para a Anthropic')
    expect(dlg.text()).toContain('Nenhuma solicitação, resposta, anexo, pessoa, e-mail ou segredo é enviado.')
    expect(dlg.text()).toContain('A aprovação da organização não fica registrada aqui.')
    expect(save).not.toHaveBeenCalled()
    expect(btn(w, 'Ligar provedor reserva').attributes('disabled')).toBeDefined()
    await dlg.find('input[type="checkbox"]').setValue(true)
    expect(btn(w, 'Ligar provedor reserva').attributes('disabled')).toBeUndefined()
  })
  it('confirmar envia só enabled=true da reserva; cancelar não envia nada', async () => {
    const { w } = mountPanel(fallback({ lastConnectionTest: okTest }))
    await sw(w).setValue(true)
    await btn(w, 'Cancelar').trigger('click')
    expect(w.find('[role="dialog"]').exists()).toBe(false)
    expect(save).not.toHaveBeenCalled()
    await sw(w).setValue(true)
    await w.find('[role="dialog"] input[type="checkbox"]').setValue(true)
    await btn(w, 'Ligar provedor reserva').trigger('click'); await flushPromises()
    expect(save).toHaveBeenCalledWith({ enabled: true }, 'Provedor reserva ligado.')
    expect(w.find('[role="dialog"]').exists()).toBe(false)
  })
  it('a ciência é pedida de novo a cada vez que abre a confirmação', async () => {
    const { w } = mountPanel(fallback({ lastConnectionTest: okTest }))
    await sw(w).setValue(true)
    await w.find('[role="dialog"] input[type="checkbox"]').setValue(true)
    await btn(w, 'Cancelar').trigger('click')
    await sw(w).setValue(true)
    expect((w.find('[role="dialog"] input[type="checkbox"]').element as HTMLInputElement).checked).toBe(false)
  })
  it('falha ao ligar mantém a confirmação aberta e nada liga', async () => {
    save.mockResolvedValue(false)
    const { w } = mountPanel(fallback({ lastConnectionTest: okTest }))
    await sw(w).setValue(true)
    await w.find('[role="dialog"] input[type="checkbox"]').setValue(true)
    await btn(w, 'Ligar provedor reserva').trigger('click'); await flushPromises()
    expect(w.find('[role="dialog"]').exists()).toBe(true)
  })
  it('desligar é imediato, sem confirmação', async () => {
    const { w } = mountPanel(fallback({ enabled: true, lastConnectionTest: okTest }))
    await sw(w).setValue(false); await flushPromises()
    expect(w.find('[role="dialog"]').exists()).toBe(false)
    expect(save).toHaveBeenCalledWith({ enabled: false }, 'Provedor reserva desligado.')
  })
})
