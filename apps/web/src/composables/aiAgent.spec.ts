import { describe, expect, it } from 'vitest'
import type { AiAgentConfig, AiAvailability } from '@/api/types'
import { agentButtonState, settingsState } from './aiAgent'

const av = (over: Partial<AiAvailability>): AiAvailability => ({ available: false, reason: null, usedToday: 3, dailyLimit: 30, remainingToday: 27, ...over })
const ctx = { holderName: 'Brunno da Cruz', canAdmin: false }

describe('botão Agente: os seis estados do board 09', () => {
  it('disponível: habilitado e sem dica', () => {
    expect(agentButtonState(av({ available: true, reason: 'available' }), ctx)).toEqual({ visible: true, disabled: false, tip: '', limit: false, toSettings: false })
  })
  it('desligado pela organização: desabilitado; a dica leva a Configurações só para quem administra', () => {
    const user = agentButtonState(av({ reason: 'organization_disabled' }), ctx)
    expect(user).toMatchObject({ visible: true, disabled: true, toSettings: false, tip: 'O administrador ainda não ligou o agente.' })
    const admin = agentButtonState(av({ reason: 'organization_disabled' }), { ...ctx, canAdmin: true })
    expect(admin).toMatchObject({ disabled: true, toSettings: true })
    expect(admin.tip).toContain('Configurações → Agente de BPMN (IA).')
  })
  it('sem permissão e demonstração: o botão não aparece', () => {
    expect(agentButtonState(av({ reason: 'forbidden' }), ctx).visible).toBe(false)
    expect(agentButtonState(av({ reason: 'demo_unavailable' }), ctx).visible).toBe(false)
    expect(agentButtonState(null, ctx).visible).toBe(false)
  })
  it('outra pessoa está editando: desabilitado, com o nome de quem tem a edição', () => {
    expect(agentButtonState(av({ reason: 'edit_locked' }), ctx)).toMatchObject({ disabled: true, tip: 'Brunno da Cruz está com a edição. Assuma a edição para usar o agente.' })
  })
  it('versão publicada: desabilitado com a explicação', () => {
    expect(agentButtonState(av({ reason: 'published_read_only' }), ctx)).toMatchObject({ disabled: true, tip: 'O agente só trabalha no rascunho. Crie uma nova versão para pedir mudanças.' })
  })
  it('limite do dia: continua clicável, com o selo "limite"', () => {
    expect(agentButtonState(av({ reason: 'daily_limit_reached', usedToday: 30 }), ctx)).toMatchObject({ visible: true, disabled: false, limit: true, tip: 'Você usou os 30 pedidos de hoje.' })
  })
})

const cfg = (over: Partial<AiAgentConfig> = {}): AiAgentConfig => ({
  enabled: false, provider: 'anthropic', baseUrl: null, model: 'claude-sonnet-5-5', requestsPerUserPerDay: 30, maxPromptCharacters: 2000, retentionDays: 30,
  secret: { configured: true, source: 'db', updatedAt: null }, lastConnectionTest: null, version: 1, ...over,
})
const ok = { ok: true, provider: 'anthropic', model: 'm', responseTimeMs: 1200, code: null, current: true }

describe('estado da configuração do agente', () => {
  it('nunca configurado: desligado', () => expect(settingsState(cfg())).toBe('off'))
  it('teste com sucesso e valores iguais aos salvos: pronto para ligar', () => expect(settingsState(cfg({ lastConnectionTest: ok }))).toBe('ready'))
  it('teste invalidado por mudança de valores: volta a desligado, sem poder ligar', () => expect(settingsState(cfg({ lastConnectionTest: { ...ok, current: false } }))).toBe('off'))
  it('teste que falhou: aparece como falha', () => expect(settingsState(cfg({ lastConnectionTest: { ...ok, ok: false, code: 'timeout' } }))).toBe('failed'))
  it('ligado e demonstração', () => {
    expect(settingsState(cfg({ enabled: true, lastConnectionTest: ok }))).toBe('on')
    expect(settingsState(cfg({ enabled: true, demo: true }))).toBe('unavailable')
  })
  it('testando tem prioridade sobre o resto', () => expect(settingsState(cfg({ lastConnectionTest: ok }), true)).toBe('testing'))
})
