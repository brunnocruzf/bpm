/**
 * Agente de BPMN (IA), ADR-0030: único ponto de acesso à API, textos de estado e a regra do botão.
 * O servidor decide o que a pessoa pode fazer; aqui a tela só reflete o que ele devolve.
 */
import { api } from '@/api/http'
import type {
  AiAgentConfig, AiAgentUsage, AiAvailability, AiConnectionTest, AiConversation, AiProvider, AiTestCode, AiUnavailableReason, HistoryResult,
} from '@/api/types'

// ---------- API ----------
export interface AiAgentConfigInput {
  enabled: boolean
  provider: AiProvider
  baseUrl?: string | null
  model: string
  /** só escrita: omitir mantém a chave cadastrada */
  apiKey?: string | null
  requestsPerUserPerDay?: number
  maxPromptCharacters?: number
  retentionDays?: number
}

export const agentApi = {
  config: () => api<AiAgentConfig>('/admin/settings/ai-agent'),
  saveConfig: (body: AiAgentConfigInput) => api<AiAgentConfig>('/admin/settings/ai-agent', { method: 'PUT', body }),
  test: () => api<AiConnectionTest>('/admin/settings/ai-agent/test', { method: 'POST' }),
  usage: () => api<AiAgentUsage>('/admin/settings/ai-agent/usage'),
  consent: () => api<{ accepted: boolean; acceptedAt: string | null }>('/me/ai-agent/consent'),
  accept: () => api<void>('/me/ai-agent/consent', { method: 'POST' }),
  availability: (base: string) => api<AiAvailability>(`${base}/ai-agent/availability`),
  conversations: (base: string) => api<{ data: AiConversation[] }>(`${base}/ai-agent/conversations`),
  conversation: (base: string, id: string) => api<AiConversation>(`${base}/ai-agent/conversations/${id}`),
  ask: (base: string, body: { prompt: string; regenerateConversationId?: string; adjustmentToConversationId?: string }) =>
    api<AiConversation>(`${base}/ai-agent/conversations`, { method: 'POST', body }),
  cancel: (base: string, id: string) => api<void>(`${base}/ai-agent/conversations/${id}`, { method: 'DELETE' }),
  apply: (base: string, id: string, selectedItemIds: string[]) =>
    api<{ conversation: AiConversation; validation: { valid: boolean; problems: Record<string, unknown>[] } }>(`${base}/ai-agent/conversations/${id}/apply`, { method: 'POST', body: { selectedItemIds } }),
  discard: (base: string, id: string) => api<void>(`${base}/ai-agent/conversations/${id}/discard`, { method: 'POST' }),
  undo: (base: string, historyEntryId: string) => api<HistoryResult>(`${base}/history/${historyEntryId}/undo`, { method: 'POST' }),
}

// ---------- textos ----------
export const PROVIDER_LABEL: Record<AiProvider, string> = { anthropic: 'Anthropic (Claude)', openai_compatible: 'Compatível com OpenAI', mock: 'Simulado (MOCK)' }
/** Provedor nas frases ("O serviço da Anthropic não respondeu"): já com a contração. */
export const PROVIDER_SHORT: Record<AiProvider, string> = { anthropic: 'da Anthropic', openai_compatible: 'do provedor compatível com OpenAI', mock: 'do provedor simulado' }
export const MODEL_SUGGESTIONS: Record<AiProvider, string[]> = {
  anthropic: ['claude-sonnet-5-5', 'claude-opus-5-5', 'claude-haiku-5-5'],
  openai_compatible: [],
  mock: ['mock'],
}

export const TEST_FAILURE: Record<AiTestCode, { title: string; todo: string }> = {
  credential_invalid: { title: 'O provedor recusou a chave.', todo: 'confira se a chave está ativa e tem acesso ao modelo, troque a chave e teste de novo.' },
  target_blocked: { title: 'O endereço não está liberado.', todo: 'peça a quem administra o servidor para liberar o endereço em BPM_INTEGRATION_ALLOWED_HOSTS e teste de novo.' },
  timeout: { title: 'O provedor não respondeu em 15 segundos.', todo: 'confira o endereço e a rede do servidor. Se o provedor estiver lento, tente de novo em alguns minutos.' },
  throttled: { title: 'O provedor pediu para esperar.', todo: 'o limite de chamadas da chave foi atingido. Espere um minuto ou use uma chave com limite maior.' },
  provider_error: { title: 'O provedor devolveu um erro.', todo: 'tente de novo. Se persistir, veja o estado do serviço do provedor; o código recebido fica no registro do teste.' },
}

export const seconds = (ms: number) => `${(ms / 1000).toFixed(1).replace('.', ',')} s`

export type AgentSettingsState = 'off' | 'testing' | 'failed' | 'ready' | 'on' | 'unavailable'
/** Estado da configuração para o selo do menu e o bloco de topo (boards 01 a 06). */
export function settingsState(config: AiAgentConfig | null, testing = false): AgentSettingsState {
  if (!config) return 'off'
  if (config.demo) return 'unavailable'
  if (testing) return 'testing'
  if (config.enabled) return 'on'
  const t = config.lastConnectionTest
  if (t && t.current !== false) return t.ok ? 'ready' : 'failed'
  return 'off'
}
export const STATE_PILL: Record<AgentSettingsState, { label: string; tone: string }> = {
  off: { label: 'Desligado', tone: 'neutral' },
  testing: { label: 'Testando', tone: 'blue' },
  failed: { label: 'Desligado', tone: 'neutral' },
  ready: { label: 'Pronto para ligar', tone: 'amber' },
  on: { label: 'Ligado', tone: 'green' },
  unavailable: { label: 'Indisponível', tone: 'neutral' },
}

// ---------- botão "Agente" no editor (board 09) ----------
export interface AgentButtonState {
  visible: boolean
  disabled: boolean
  /** dica do botão; vazia quando disponível */
  tip: string
  /** "limite": clicável, mas o campo de pedido fica bloqueado */
  limit: boolean
  /** a dica leva a Configurações (só quem administra) */
  toSettings: boolean
}
const HIDDEN: AgentButtonState = { visible: false, disabled: false, tip: '', limit: false, toSettings: false }

export function agentButtonState(av: AiAvailability | null, ctx: { holderName?: string | null; canAdmin: boolean }): AgentButtonState {
  if (!av) return HIDDEN
  const reason = av.reason
  if (av.available || reason === 'available') return { visible: true, disabled: false, tip: '', limit: false, toSettings: false }
  const off = (tip: string, toSettings = false): AgentButtonState => ({ visible: true, disabled: true, tip, limit: false, toSettings })
  switch (reason as AiUnavailableReason | null) {
    case 'organization_disabled':
      return off(ctx.canAdmin ? 'O administrador ainda não ligou o agente. Configurações → Agente de BPMN (IA).' : 'O administrador ainda não ligou o agente.', ctx.canAdmin)
    case 'edit_locked':
      return off(`${ctx.holderName || 'Outra pessoa'} está com a edição. Assuma a edição para usar o agente.`)
    case 'published_read_only':
      return off('O agente só trabalha no rascunho. Crie uma nova versão para pedir mudanças.')
    case 'daily_limit_reached':
      return { visible: true, disabled: false, tip: `Você usou os ${av.dailyLimit} pedidos de hoje.`, limit: true, toSettings: false }
    default:
      // forbidden e demo_unavailable: o botão não existe para esta pessoa ou instância
      return HIDDEN
  }
}

// ---------- conversa ----------
export const TERMINAL = new Set(['text_only', 'proposal', 'stale', 'unsupported', 'invalid', 'provider_unavailable', 'limit_reached', 'applied', 'discarded', 'cancelled'])
export const isPreparing = (c: AiConversation | null) => !!c && c.status === 'preparing'
export const hasProposal = (c: AiConversation | null) => !!c && (c.status === 'proposal' || c.status === 'stale') && !!c.proposal?.items.length

export const CHANGE_TAG: Record<'new' | 'changed' | 'removed', { cls: string; label: string }> = {
  new: { cls: 'new', label: 'Nova' },
  changed: { cls: 'chg', label: 'Alterada' },
  removed: { cls: 'del', label: 'Removida' },
}
const NOUN: Record<string, [string, string]> = {
  'stage:new': ['Etapa nova', 'Etapa'],
  'stage:changed': ['Etapa alterada', 'Etapa'],
  'stage:removed': ['Etapa removida', 'Etapa'],
  'route:new': ['Rota nova', 'Rota'],
  'route:changed': ['Rota alterada', 'Rota'],
  'route:removed': ['Rota removida', 'Rota'],
  'condition:new': ['Decisão nova', 'Decisão'],
  'condition:changed': ['Decisão alterada', 'Decisão'],
  'condition:removed': ['Decisão removida', 'Decisão'],
  'assignee:new': ['Responsável novo', 'Responsável'],
  'assignee:changed': ['Responsável alterado', 'Responsável'],
  'assignee:removed': ['Responsável removido', 'Responsável'],
  'form_field:new': ['Campo novo', 'Campo'],
  'form_field:changed': ['Campo alterado', 'Campo'],
  'form_field:removed': ['Campo removido', 'Campo'],
  'text:new': ['Observação', 'Observação'],
  'text:changed': ['Observação', 'Observação'],
  'text:removed': ['Observação', 'Observação'],
}
export function itemHeading(item: { type: string; change: string }): string {
  return (NOUN[`${item.type}:${item.change}`] ?? ['Mudança', 'Mudança'])[0]
}

/** Quando "ver" leva ao formulário em vez do diagrama (campo novo ou alterado). */
export const previewTarget = (item: { type: string }): 'diagram' | 'form' | null => (item.type === 'text' ? null : item.type === 'form_field' ? 'form' : 'diagram')
