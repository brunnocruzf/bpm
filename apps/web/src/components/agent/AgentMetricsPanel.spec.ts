import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError } from '@/api/http'
import type { AiAgentMetrics } from '@/api/types'
import AgentMetricsPanel from './AgentMetricsPanel.vue'

vi.mock('@/api/http', async (original) => ({ ...await original<typeof import('@/api/http')>(), api: vi.fn() }))

const sample = (over: Partial<AiAgentMetrics> = {}): AiAgentMetrics => ({
  period: { from: '2026-12-01', to: '2026-12-05' },
  totals: { requests: 688, answered: 641, proposals: 527, applied: 332, discarded: 40, undone: 30, textOnly: 10, unsupported: 2, invalid: 45, providerUnavailable: 5, limitReached: 1, cancelled: 3, stale: 4 },
  rates: { applyRate: 0.63, undoRate: 0.09, invalidRate: 0.07 },
  latencyMs: { avg: 8400, p50: 5000, p95: 30000 },
  tokens: { input: 3_900_000, output: 710_000 },
  cost: { amount: 111.75, currency: 'BRL' },
  byDay: [{ date: '2026-12-02', requests: 18, applied: 9, invalid: 1, inputTokens: 1, outputTokens: 1 }, { date: '2026-12-04', requests: 30, applied: 20, invalid: 2, inputTokens: 1, outputTokens: 1 }],
  byModel: [
    { provider: 'anthropic', model: 'claude-sonnet-5-5', requests: 612, applyRate: 0.64, invalidRate: 0.06, avgLatencyMs: 8400, inputTokens: 1, outputTokens: 1, cost: { amount: 97.5, currency: 'BRL' } },
    { provider: 'openai_compatible', model: 'gpt-4.1-mini', requests: 76, applyRate: null, invalidRate: 0.14, avgLatencyMs: 5100, inputTokens: 1, outputTokens: 1, cost: null },
  ],
  byPromptVersion: [{ promptVersion: '2026-12-a', requests: 520, applyRate: 0.64, invalidRate: 0.06 }, { promptVersion: null, requests: 168, applyRate: 0.59, invalidRate: 0.09 }],
  topRejections: [{ message: 'A etapa “…” não existe no rascunho.', count: 14 }, { message: 'O grupo “…” não existe.', count: 6 }],
  ...over,
})
let reply: () => unknown
function serve(r: () => unknown) {
  reply = r
  vi.mocked(api).mockImplementation(async (path: string) => {
    if (path === '/admin/settings/ai-agent/metrics') return reply()
    throw new Error(`rota inesperada ${path}`)
  })
}
const metricsCalls = () => vi.mocked(api).mock.calls.filter(([p]) => p === '/admin/settings/ai-agent/metrics')
const lastQuery = () => (metricsCalls().at(-1)![1] as { query: { from: string; to: string } }).query
async function render(props: Record<string, unknown> = {}) {
  const w = mount(AgentMetricsPanel, { props })
  await flushPromises()
  return w
}
const btn = (w: Awaited<ReturnType<typeof render>>, text: string) => w.findAll('button').find((b) => b.text().includes(text))!
beforeEach(() => vi.clearAllMocks())

describe('Medição do agente: com dados', () => {
  it('mostra os cartões, o custo e as tabelas; pede 30 dias por padrão', async () => {
    serve(() => sample())
    const w = await render()
    expect(metricsCalls()).toHaveLength(1)
    expect(daysSpan(lastQuery())).toBe(30)
    const kpis = w.findAll('.mp-kpi').map((k) => k.text().replace(/\s+/g, ' '))
    expect(kpis).toHaveLength(7)
    expect(kpis[0]).toContain('Pedidos ao agente688641 respondidos pelo provedor')
    expect(kpis[1]).toContain('Propostas aplicadas63%332 de 527 propostas')
    expect(kpis[2]).toContain('Desfeitas logo depois9%30 de 332 aplicadas')
    expect(kpis[3]).toContain('Recusadas pelo validador7%45 de 641 respondidos')
    expect(kpis[4]).toContain('Tempo de resposta (p50)5 sp95: 30 s · estimativa por faixa')
    expect(kpis[5]).toContain('Tokens de entrada3,9 misaída: 710 mil')
    expect(kpis[6]).toContain('Custo estimado')
    expect(kpis[6]).toContain('111,75')
    expect(kpis[6]).toContain('com o preço informado abaixo')
    expect(w.text()).not.toContain('Informar preço')
    const rows = w.findAll('tbody tr').map((r) => r.findAll('td').map((c) => c.text()).join(' | '))
    expect(rows.some((r) => r.startsWith('Anthropic (Claude) · claude-sonnet-5-5 | 612 | 64% | 6% | 8,4 s | R$'))).toBe(true)
    expect(rows.some((r) => r.startsWith('Compatível com OpenAI · gpt-4.1-mini | 76 | — | 14% | 5,1 s | —'))).toBe(true)
    expect(rows.some((r) => r.startsWith('2026-12-a | 520 | 64% | 6%'))).toBe(true)
    expect(rows.some((r) => r.startsWith('Antes da medição | 168'))).toBe(true)
    expect(w.findAll('.mp-reasons li').map((l) => l.text().replace(/\s+/g, ' '))).toEqual(['A etapa “…” não existe no rascunho.14', 'O grupo “…” não existe.6'])
  })

  it('gráfico: um barra por dia do período (com zero nos dias sem pedido) e a alternativa em tabela', async () => {
    serve(() => sample())
    const w = await render()
    expect(w.findAll('.mp-bars i')).toHaveLength(5)
    expect(w.find('.mp-bars').attributes('role')).toBe('img')
    await btn(w, 'Ver como tabela').trigger('click')
    expect(w.find('.mp-bars').exists()).toBe(false)
    expect(w.findAll('caption').length).toBe(1)
    expect(w.text()).toContain('02/12/2026')
    expect(w.text()).toContain('04/12/2026')
    expect(w.text()).not.toContain('03/12/2026')
    await btn(w, 'Ver como gráfico').trigger('click')
    expect(w.find('.mp-bars').exists()).toBe(true)
  })

  it('custo sem preço: "—", "Sem preço informado" e "Informar preço" que avisa a tela', async () => {
    serve(() => sample({ cost: null }))
    const w = await render()
    const cost = w.findAll('.mp-kpi')[6]
    expect(cost.classes()).toContain('dash')
    expect(cost.text()).toContain('—')
    expect(cost.text()).toContain('Sem preço informado')
    await btn(w, 'Informar preço').trigger('click')
    expect(w.emitted('price')).toHaveLength(1)
  })

  it('divisor zero vira "—" e não 0%', async () => {
    serve(() => sample({ rates: { applyRate: null, undoRate: null, invalidRate: null }, latencyMs: { avg: null, p50: null, p95: null } }))
    const w = await render()
    expect(w.findAll('.mp-kpi')[1].text()).toContain('—')
    expect(w.findAll('.mp-kpi')[4].text()).toContain('p95: — · estimativa por faixa')
  })
})

describe('Medição do agente: estados', () => {
  it('carregando: aviso com aria-live e cartões de espera', async () => {
    let release: (v: unknown) => void = () => undefined
    vi.mocked(api).mockImplementation(() => new Promise((r) => { release = r }) as never)
    const w = mount(AgentMetricsPanel)
    await flushPromises()
    expect(w.find('[role="status"]').text()).toContain('Carregando a medição…')
    expect(w.find('[role="status"]').attributes('aria-live')).toBe('polite')
    expect(w.findAll('.mp-sk').length).toBeGreaterThan(0)
    release(sample())
    await flushPromises()
    expect(w.text()).not.toContain('Carregando a medição…')
  })
  it('sem dados no período: explica e não mostra cartões', async () => {
    serve(() => sample({ totals: { ...sample().totals, requests: 0 } }))
    const w = await render()
    expect(w.text()).toContain('Ainda não há pedidos neste período')
    expect(w.text()).toContain('A medição conta pedidos feitos depois de o agente ser ligado.')
    expect(w.find('.mp-kpi').exists()).toBe(false)
  })
  it('erro: mensagem com role=alert e "Tentar de novo" que pede de novo', async () => {
    let fail = true
    serve(() => { if (fail) throw new ApiError({ title: 'Erro', status: 500, detail: 'falhou' }); return sample() })
    const w = await render()
    expect(w.find('[role="alert"]').text()).toContain('Não foi possível carregar a medição.')
    fail = false
    await btn(w, 'Tentar de novo').trigger('click')
    await flushPromises()
    expect(w.find('[role="alert"]').exists()).toBe(false)
    expect(w.find('.mp-kpi').exists()).toBe(true)
  })
  it('demonstração: só o aviso, sem chamar a API', async () => {
    serve(() => sample())
    const w = await render({ demo: true })
    expect(w.text()).toContain('Na demonstração o agente não responde.')
    expect(metricsCalls()).toHaveLength(0)
    expect(w.find('.mp-seg').exists()).toBe(false)
  })
})

describe('Medição do agente: período', () => {
  it('7, 30 e 90 dias pedem a janela certa e marcam o botão', async () => {
    serve(() => sample())
    const w = await render()
    await btn(w, '7 dias').trigger('click'); await flushPromises()
    expect(daysSpan(lastQuery())).toBe(7)
    expect(btn(w, '7 dias').attributes('aria-pressed')).toBe('true')
    expect(btn(w, '30 dias').attributes('aria-pressed')).toBe('false')
    await btn(w, '90 dias').trigger('click'); await flushPromises()
    expect(daysSpan(lastQuery())).toBe(90)
  })
  it('personalizado: bloqueia "Aplicar" acima de 400 dias e explica; um período válido é enviado', async () => {
    serve(() => sample())
    const w = await render()
    await btn(w, 'Personalizado').trigger('click')
    await w.find('#mp-from').setValue('2025-11-02')
    await w.find('#mp-to').setValue('2026-12-09')
    expect(btn(w, 'Aplicar').attributes('disabled')).toBeDefined()
    expect(w.find('#mp-range-err').text()).toBe('O período pode ter no máximo 400 dias. Este tem 403.')
    expect(w.find('#mp-to').attributes('aria-invalid')).toBe('true')
    const before = metricsCalls().length
    await w.find('#mp-from').setValue('2026-11-01')
    expect(btn(w, 'Aplicar').attributes('disabled')).toBeUndefined()
    await btn(w, 'Aplicar').trigger('click'); await flushPromises()
    expect(metricsCalls()).toHaveLength(before + 1)
    expect(lastQuery()).toEqual({ from: '2026-11-01', to: '2026-12-09' })
  })
  it('422 do servidor no período personalizado fica ao lado das datas', async () => {
    serve(() => sample())
    const w = await render()
    await btn(w, 'Personalizado').trigger('click')
    await w.find('#mp-from').setValue('2026-11-01')
    await w.find('#mp-to').setValue('2026-12-09')
    reply = () => { throw new ApiError({ title: 'Erro', status: 422, errors: { to: ['O período máximo é de 400 dias.'] } }) }
    await btn(w, 'Aplicar').trigger('click'); await flushPromises()
    expect(w.find('#mp-range-err').text()).toBe('O período máximo é de 400 dias.')
    expect(w.text()).not.toContain('Não foi possível carregar a medição.')
  })
  it('"Atualizar" pede de novo e a mudança do refreshKey recalcula', async () => {
    serve(() => sample())
    const w = await render()
    await btn(w, 'Atualizar').trigger('click'); await flushPromises()
    expect(metricsCalls()).toHaveLength(2)
    await w.setProps({ refreshKey: 1 }); await flushPromises()
    expect(metricsCalls()).toHaveLength(3)
  })
})

/** dias entre from e to, contando as duas pontas */
function daysSpan(q: { from: string; to: string }): number {
  const d = (s: string) => { const [y, m, dd] = s.split('-').map(Number); return new Date(y, m - 1, dd).getTime() }
  return Math.round((d(q.to) - d(q.from)) / 86_400_000) + 1
}
