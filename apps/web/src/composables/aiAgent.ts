/**
 * Agente de BPMN (IA), ADR-0030: único ponto de acesso à API, textos de estado e a regra do botão.
 * O servidor decide o que a pessoa pode fazer; aqui a tela só reflete o que ele devolve.
 */
import { api } from '@/api/http'
import type {
  AiAgentConfig, AiAgentMetrics, AiAgentPreferences, AiAgentUsage, AiApplyMode, AiAvailability, AiConnectionTest, AiConversation, AiFocus, AiMode, AiPersonalDataType, AiProvider, AiTestCode, AiUnavailableReason, HistoryResult,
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
  /** preço por milhão de tokens (null limpa); mudar o preço não invalida o teste de conexão */
  inputPricePerMillion?: number | null
  outputPricePerMillion?: number | null
  /** B13: preços de cache, opcionais como os de entrada e saída */
  cacheReadPricePerMillion?: number | null
  cacheWritePricePerMillion?: number | null
  currency?: 'BRL' | 'USD'
  /** B17: ausente = o modo não muda; mudar o modo não invalida o teste de conexão */
  applyMode?: AiApplyMode
  /** B03: ausente = a reserva não muda; dentro dela, chaves ausentes mantêm o valor; apiKey só escrita */
  fallback?: { enabled?: boolean; provider?: AiProvider; baseUrl?: string | null; model?: string; apiKey?: string | null }
}

/** Corpo do pedido ao agente. */
export interface AiAskBody {
  prompt: string
  regenerateConversationId?: string
  adjustmentToConversationId?: string
  origin?: 'editor' | 'new_flow'
  /** B09: confirma o envio de um pedido em que o servidor achou CPF, CNPJ, e-mail ou telefone ("Enviar mesmo assim") */
  confirmPersonalData?: boolean
  /** B12/F05: continua um fio da pessoa; omitido começa outro (ajuste e "Gerar de novo" já levam o fio da conversa de origem) */
  threadId?: string
  /** B12/F05: "explain" (Perguntar) responde só em texto e não exige a edição; omitido = "ask" */
  mode?: AiMode
  /** B12/F05: etapa ou campo apontado; o servidor confere e devolve os rótulos */
  focus?: Pick<AiFocus, 'stageKey' | 'fieldKey' | 'routeFrom' | 'routeTo'>
}

export const agentApi = {
  config: () => api<AiAgentConfig>('/admin/settings/ai-agent'),
  saveConfig: (body: AiAgentConfigInput) => api<AiAgentConfig>('/admin/settings/ai-agent', { method: 'PUT', body }),
  /** target 'fallback' testa o provedor reserva salvo; o resultado fica em config.fallback.lastConnectionTest */
  test: (target: 'primary' | 'fallback' = 'primary') => api<AiConnectionTest>('/admin/settings/ai-agent/test', { method: 'POST', ...(target === 'fallback' ? { body: { target } } : {}) }),
  usage: () => api<AiAgentUsage>('/admin/settings/ai-agent/usage'),
  /** B01: medição do período (AAAA-MM-DD); o servidor recusa mais de 400 dias (422) */
  metrics: (range: { from: string; to: string }) => api<AiAgentMetrics>('/admin/settings/ai-agent/metrics', { query: range }),
  consent: () => api<{ accepted: boolean; acceptedAt: string | null }>('/me/ai-agent/consent'),
  accept: () => api<void>('/me/ai-agent/consent', { method: 'POST' }),
  /** B17/F07: preferência da pessoa sobre a aplicação automática; o efeito volta em availability.applyMode */
  preferences: () => api<AiAgentPreferences>('/me/ai-agent/preferences'),
  savePreferences: (body: AiAgentPreferences) => api<AiAgentPreferences>('/me/ai-agent/preferences', { method: 'PUT', body }),
  availability: (base: string) => api<AiAvailability>(`${base}/ai-agent/availability`),
  /** B08/F03: disponibilidade sem rascunho (diálogo de fluxo novo); mesmos motivos, nunca edit_locked/published_read_only */
  availabilityGlobal: () => api<AiAvailability>('/ai-agent/availability'),
  conversations: (base: string) => api<{ data: AiConversation[] }>(`${base}/ai-agent/conversations`),
  conversation: (base: string, id: string) => api<AiConversation>(`${base}/ai-agent/conversations/${id}`),
  ask: (base: string, body: AiAskBody) => api<AiConversation>(`${base}/ai-agent/conversations`, { method: 'POST', body }),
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

export type AgentSettingsState = 'off' | 'testing' | 'failed' | 'ready' | 'on' | 'unavailable' | 'demo'
/** Estado da configuração para o selo do menu e o bloco de topo (boards 01 a 06). */
export function settingsState(config: AiAgentConfig | null, testing = false): AgentSettingsState {
  if (!config) return 'off'
  if (config.demo) return config.enabled ? 'demo' : 'unavailable'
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
  demo: { label: 'Ligado (provedor de teste)', tone: 'green' },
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
  /** B12/F05: versão publicada ou rascunho com a edição de outra pessoa: a gaveta abre só para perguntas (modo "Perguntar") */
  explainOnly?: boolean
}
const HIDDEN: AgentButtonState = { visible: false, disabled: false, tip: '', limit: false, toSettings: false }

export function agentButtonState(av: AiAvailability | null, ctx: { holderName?: string | null; canAdmin: boolean }): AgentButtonState {
  if (!av) return HIDDEN
  const reason = av.reason
  if (av.available || reason === 'available') return { visible: true, disabled: false, tip: '', limit: false, toSettings: false }
  // B12/F05: sem poder pedir mudanças aqui, o modo Perguntar continua (o servidor decide em explainAvailable)
  if ((reason === 'published_read_only' || reason === 'edit_locked') && av.explainAvailable !== undefined) {
    if (av.explainAvailable) return { visible: true, disabled: false, tip: '', limit: false, toSettings: false, explainOnly: true }
    if (av.explainReason === 'daily_limit_reached') return { visible: true, disabled: false, tip: `Você usou os ${av.dailyLimit} pedidos de hoje.`, limit: true, toSettings: false, explainOnly: true }
  }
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

// ---------- "Perguntar ao agente" no painel de validação (F04, boards 17 e 17b) ----------
export interface ProblemAskState { visible: boolean; disabled: boolean; tip: string }
/** Segue o botão do editor: sem permissão ou na demonstração não aparece; indisponível ou no limite do dia, desabilitado com o motivo. */
export function problemAskState(button: AgentButtonState, av: AiAvailability | null): ProblemAskState {
  if (!button.visible) return { visible: false, disabled: false, tip: '' }
  if (button.limit) return { visible: true, disabled: true, tip: `Você usou os ${av?.dailyLimit ?? 0} pedidos de hoje. Volte amanhã.` }
  if (!button.disabled) return { visible: true, disabled: false, tip: '' }
  if (av?.reason === 'organization_disabled') return { visible: true, disabled: true, tip: 'O agente de IA está desligado pela organização. Quem administra pode ligá-lo em Configurações.' }
  return { visible: true, disabled: true, tip: button.tip }
}
/** Pedido padrão do board 17c: só a mensagem do problema (mensagens de validação não têm dado pessoal). */
export const problemPrompt = (message: string) => `Por que a validação acusa isto? “${message}” Explique o que está errado e diga o que eu preciso corrigir.`
export const SEVERITY_LABEL: Record<'error' | 'warning' | 'info', string> = { error: 'erro', warning: 'aviso', info: 'informação' }

// ---------- dados pessoais no pedido (B09, boards 15 e 16): só tipos e contagens, nunca o valor ----------
const PERSONAL_DATA_LABEL: Record<AiPersonalDataType['type'], string> = { cpf: 'CPF', cnpj: 'CNPJ', email: 'e-mail', phone: 'telefone' }
/** ["CPF (1)", "e-mail (2)"] */
export const personalDataLabels = (types: AiPersonalDataType[] | null | undefined): string[] =>
  (types ?? []).filter((t) => t.count > 0).map((t) => `${PERSONAL_DATA_LABEL[t.type] ?? t.type} (${t.count})`)

// ---------- conversa ----------
export const TERMINAL =new Set(['text_only', 'proposal', 'stale', 'unsupported', 'invalid', 'provider_unavailable', 'limit_reached', 'applied', 'discarded', 'cancelled'])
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
  'assignee:changed': ['Quem executa alterado', 'Quem executa'],
  'assignee:removed': ['Responsável removido', 'Responsável'],
  'form_field:new': ['Campo novo', 'Campo'],
  'form_field:changed': ['Campo alterado', 'Campo'],
  'form_field:removed': ['Campo removido', 'Campo'],
  'flow_info:changed': ['Dados do fluxo', 'Dados do fluxo'],
  'text:new': ['Observação', 'Observação'],
  'text:changed': ['Observação', 'Observação'],
  'text:removed': ['Observação', 'Observação'],
  // etapa nova com configuração própria (B04 e B14: subprocesso e aprovação vêm pela config) e mudança de uma configuração da etapa (preview.changes)
  'stage:new:service_task': ['Etapa de integração nova', 'Etapa de integração'],
  'stage:new:timer': ['Etapa de espera nova', 'Etapa de espera'],
  'stage:new:call_flow': ['Subprocesso novo', 'Subprocesso'],
  'stage:new:multi_approval': ['Aprovação por várias pessoas nova', 'Aprovação por várias pessoas'],
  'stage:sla': ['Prazo alterado', 'Prazo'],
  'stage:notification': ['E-mail da etapa', 'E-mail da etapa'],
  'stage:return': ['Devolução', 'Devolução'],
  'stage:multiApproval': ['Aprovação por várias pessoas', 'Aprovação por várias pessoas'],
}
type HeadingItem = { type: string; change: string; preview?: { kind?: string; changes?: string[]; config?: { callFlow?: unknown; multiApproval?: unknown; operation?: unknown } | null } }
/** Chave da variante de um item de etapa em NOUN: a etapa nova pelo tipo, ou a configuração que o item muda. */
function stageVariant(item: HeadingItem): string | null {
  const p = item.preview
  if (item.type !== 'stage' || !p) return null
  if (item.change === 'new') return `stage:new:${p.config?.callFlow ? 'call_flow' : p.config?.multiApproval ? 'multi_approval' : (p.kind ?? '')}`
  return (p.changes ?? []).map((c) => `stage:${c}`).find((k) => k in NOUN) ?? null
}
export function itemHeading(item: HeadingItem): string {
  const variant = stageVariant(item)
  return (NOUN[variant ?? ''] ?? NOUN[`${item.type}:${item.change}`] ?? ['Mudança', 'Mudança'])[0]
}
/** B14: itens que mudam a configuração da etapa, e não o desenho dela (quem executa, e-mail, devolução): o botão diz "Ver na etapa" (boards 07, 09 e 10). */
export const changesStageSettings = (item: { type: string; preview?: { changes?: string[] } }): boolean =>
  item.type === 'assignee' || (item.type === 'stage' && !!item.preview?.changes?.some((c) => c === 'notification' || c === 'return'))

/** Quando "ver" leva ao formulário em vez do diagrama (campo novo ou alterado). flow_info e texto não têm pré-visualização. */
export const previewTarget = (item: { type: string }): 'diagram' | 'form' | null => (item.type === 'text' || item.type === 'flow_info' ? null : item.type === 'form_field' ? 'form' : 'diagram')
