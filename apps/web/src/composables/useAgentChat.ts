/**
 * Conversa com o Agente de BPMN (F2, ADR-0030): disponibilidade, conversas do autor, polling enquanto "Preparando",
 * aplicar, desfazer e a pré-visualização da proposta. Não altera o rascunho por conta própria: só o servidor aplica,
 * e só depois de a pessoa marcar os itens (`selectedItemIds`).
 * F05 (B12): a gaveta é um fio de pedidos (`threadId`), com modo Perguntar e foco numa etapa ou campo; o servidor decide
 * o que cada modo pode fazer (`explainAvailable`).
 */
import { computed, onBeforeUnmount, reactive, ref, type Ref } from 'vue'
import { ApiError, errorMessage } from '@/api/http'
import type { AiApplyMode, AiAvailability, AiConversation, AiMode, AiPersonalDataType, AiProposalItem, HistoryResult } from '@/api/types'
import { agentApi, previewTarget, type AiAskBody } from './aiAgent'

export interface AgentPreview { conversationId: string; itemId: string | null; target: 'diagram' | 'form' }
export type AskExtra = Omit<AiAskBody, 'prompt'>
/** B09/F04: o servidor achou dados pessoais no pedido e nada foi enviado. `blocked`: a organização não deixa enviar (422). */
export interface PersonalDataNotice { blocked: boolean; types: AiPersonalDataType[]; prompt: string; extra: AskExtra }
/** F04 (board 17c): pedido preenchido fora da gaveta, no painel de validação. A gaveta põe o texto no campo e não envia. */
export interface AgentPrefill { text: string; stageName?: string | null; severity?: 'error' | 'warning' | 'info' }
/** F05 (boards 04a e 04b): etapa ou campo apontado no editor; vai no pedido só com as chaves */
export interface AgentFocus { stageKey: string; stageLabel: string; fieldKey?: string; fieldLabel?: string }
/** F05 (board 01b): um fio das conversas recentes, para "Conversas deste rascunho" */
export interface AgentThreadSummary { id: string; title: string; count: number; firstAt: string; lastAt: string }
export const POLL_MS = 2000
/** fio da conversa; a API anterior ao B12 não mandava, e cada pedido era o próprio fio */
export const threadOf = (c: AiConversation) => c.threadId ?? c.id
const byTurn = (a: AiConversation, b: AiConversation) => (a.turn ?? 1) - (b.turn ?? 1) || a.createdAt.localeCompare(b.createdAt)

export function useAgentChat(base: Ref<string | null>, options: { beforeApply?: () => Promise<boolean> } = {}) {
  const availability = ref<AiAvailability | null>(null)
  /** as conversas recentes da pessoa nesta versão (até 50, de todos os fios) */
  const thread = ref<AiConversation[]>([])
  const consentGiven = ref(false)
  const loadingThread = ref(false)
  const busy = ref(false)
  const error = ref('')
  const pollError = ref(false)
  /** F05: fio mostrado na gaveta; null = conversa nova ("Nova"), o próximo pedido começa outro fio */
  const currentThread = ref<string | null>(null)
  /** a pessoa já escolheu o fio (pedido, "Nova" ou "Retomar"); antes disso a gaveta abre no fio mais recente */
  const threadChosen = ref(false)
  /** F05: modo do campo de pedido; sem poder pedir mudanças aqui, vale sempre "explain" (ver `effectiveMode`) */
  const mode = ref<AiMode>('ask')
  const focus = ref<AgentFocus | null>(null)
  /** F05 (board 06): "Apontar uma etapa"; o editor espera a pessoa escolher a etapa no diagrama */
  const picking = ref(false)
  const selection = reactive<Record<string, string[]>>({})
  const selectionNotice = reactive<Record<string, string>>({})
  const undone = reactive<Record<string, boolean>>({})
  // hora do Desfazer fica junto de `undone`, para sobreviver à gaveta ser remontada
  const undoneAt = reactive<Record<string, string>>({})
  const preview = ref<AgentPreview | null>(null)
  /** "Pedir ajuste": o próximo pedido é um ajuste desta conversa */
  const adjusting = ref<string | null>(null)
  /** F07/B17: preferência da pessoa sobre a aplicação automática; null = ainda não carregada */
  const prefsAutoApply = ref<'organization' | 'never' | null>(null)
  /** F07 (boards 17a a 17c): carrega e troca "Nunca aplicar sozinho"; trocar muda o modo efetivo na disponibilidade */
  const prefsBusy = ref(false)
  /** board 17b: o modo da organização (sem a preferência pessoal); null = a API não informou */
  const prefsOrgMode = ref<AiApplyMode | null>(null)
  async function loadPrefs() {
    try {
      const p = await agentApi.preferences()
      prefsAutoApply.value = p.autoApply
      prefsOrgMode.value = p.organizationApplyMode ?? null
    } catch { prefsAutoApply.value = null; prefsOrgMode.value = null }
  }
  async function saveAutoApply(autoApply: 'organization' | 'never') {
    if (prefsBusy.value) return
    prefsBusy.value = true
    try {
      const saved = await agentApi.savePreferences({ autoApply })
      prefsAutoApply.value = autoApply
      if (saved?.organizationApplyMode) prefsOrgMode.value = saved.organizationApplyMode
      void loadAvailability()
    } catch (e) { fail(e) } finally { prefsBusy.value = false }
  }
  const personalData = ref<PersonalDataNotice | null>(null)
  const prefill = ref<AgentPrefill | null>(null)
  let timer: ReturnType<typeof setTimeout> | undefined
  let failures = 0
  let alive = true

  /** os pedidos do fio atual, na ordem do fio */
  const visible = computed(() => (currentThread.value ? thread.value.filter((c) => threadOf(c) === currentThread.value).sort(byTurn) : []))
  const lastTurn = computed(() => visible.value[visible.value.length - 1] ?? null)
  const threads = computed<AgentThreadSummary[]>(() => {
    const groups = new Map<string, AiConversation[]>()
    for (const c of thread.value) groups.set(threadOf(c), [...(groups.get(threadOf(c)) ?? []), c])
    return [...groups.entries()]
      .map(([id, list]) => {
        const turns = [...list].sort(byTurn)
        const times = list.map((c) => c.createdAt).sort()
        return { id, title: turns[0].prompt ?? '', count: list.length, firstAt: times[0], lastAt: times[times.length - 1] }
      })
      .sort((a, b) => b.lastAt.localeCompare(a.lastAt))
  })
  const preparing = computed(() => visible.value.find((c) => c.status === 'preparing') ?? null)
  const consentRequired = computed(() => !!availability.value?.consentRequired && !consentGiven.value)
  // a cota é a mesma para pedir mudança e para perguntar
  const limitReached = computed(() => availability.value?.reason === 'daily_limit_reached' || availability.value?.explainReason === 'daily_limit_reached')
  /** F05 (boards 03b e 03c): versão publicada ou edição de outra pessoa; o servidor ainda deixa perguntar */
  const explainOnly = computed(() => {
    const a = availability.value
    return !!a && (a.reason === 'published_read_only' || a.reason === 'edit_locked') && a.explainAvailable !== undefined
  })
  const effectiveMode = computed<AiMode>(() => (explainOnly.value ? 'explain' : mode.value))
  const previewConversation = computed(() => (preview.value ? thread.value.find((c) => c.id === preview.value!.conversationId) ?? null : null))

  function put(conversation: AiConversation) {
    const i = thread.value.findIndex((c) => c.id === conversation.id)
    if (i < 0) thread.value = [...thread.value, conversation]
    else thread.value = thread.value.map((c) => (c.id === conversation.id ? conversation : c))
    if (conversation.proposal && !selection[conversation.id]) selection[conversation.id] = conversation.proposal.items.filter((it) => it.selected && it.type !== 'text').map((it) => it.id)
  }
  async function loadAvailability() {
    if (!base.value) return
    try { availability.value = await agentApi.availability(base.value) } catch { availability.value = null }
  }
  async function loadThread() {
    if (!base.value) return
    loadingThread.value = true
    try {
      const res = await agentApi.conversations(base.value)
      thread.value = []
      for (const c of [...res.data].sort((a, b) => a.createdAt.localeCompare(b.createdAt))) put(c)
      // abre no fio mais recente; o fio escolhido continua, a não ser que tenha saído da lista (prazo de guarda)
      const gone = !!currentThread.value && !thread.value.some((c) => threadOf(c) === currentThread.value)
      if (!threadChosen.value || gone) currentThread.value = threads.value[0]?.id ?? null
      poll()
    } catch (e) {
      error.value = errorMessage(e)
    } finally { loadingThread.value = false }
  }

  // ---------- polling: só enquanto há pedido em preparo; para ao sair da gaveta ou da página ----------
  function stopPolling() { if (timer) clearTimeout(timer); timer = undefined }
  function poll() {
    stopPolling()
    if (!alive || !base.value || !thread.value.some((c) => c.status === 'preparing')) return
    timer = setTimeout(tick, POLL_MS)
  }
  async function tick() {
    const url = base.value
    if (!alive || !url) return
    let finished = false
    for (const c of thread.value.filter((x) => x.status === 'preparing')) {
      try {
        const fresh = await agentApi.conversation(url, c.id)
        failures = 0
        pollError.value = false
        put(fresh)
        if (fresh.status !== 'preparing') finished = true
      } catch (e) {
        if (e instanceof ApiError && e.status === 404) { thread.value = thread.value.filter((x) => x.id !== c.id); continue }
        if (++failures >= 3) { pollError.value = true; return }
      }
    }
    if (finished) void loadAvailability()
    poll()
  }
  /** Retoma o acompanhamento (depois de "Tentar de novo" na falha de rede). */
  function resumePolling() { failures = 0; pollError.value = false; poll() }

  // ---------- ações ----------
  function fail(e: unknown) { error.value = errorMessage(e) }
  async function ask(prompt: string, extra: AskExtra = {}): Promise<boolean> {
    if (!base.value || busy.value) return false
    busy.value = true
    error.value = ''
    personalData.value = null
    const adjustment = extra.adjustmentToConversationId ?? (extra.regenerateConversationId ? undefined : adjusting.value ?? undefined)
    const body: AskExtra = { ...extra, ...(adjustment ? { adjustmentToConversationId: adjustment } : {}) }
    // F05: o pedido continua o fio da gaveta; ajuste e "Gerar de novo" já levam o fio da conversa de origem (e são pedidos de mudança)
    const continues = !!(body.adjustmentToConversationId || body.regenerateConversationId)
    if (!continues && body.threadId === undefined && currentThread.value) body.threadId = currentThread.value
    if (!continues && body.mode === undefined && effectiveMode.value === 'explain') body.mode = 'explain'
    if (body.focus === undefined && focus.value) body.focus = { stageKey: focus.value.stageKey, ...(focus.value.fieldKey ? { fieldKey: focus.value.fieldKey } : {}) }
    try {
      const c = await agentApi.ask(base.value, { prompt, ...body })
      adjusting.value = null
      currentThread.value = threadOf(c)
      threadChosen.value = true
      put(c)
      poll()
      void loadAvailability()
      return true
    } catch (e) {
      // B09: dados pessoais não são erro, viram o aviso junto do campo. Nada foi enviado e o limite do dia não foi gasto.
      if (e instanceof ApiError && ((e.status === 409 && e.code === 'ai_prompt_personal_data') || (e.status === 422 && e.code === 'ai_prompt_personal_data_blocked'))) {
        personalData.value = { blocked: e.status === 422, types: e.problem.types ?? [], prompt, extra: body }
        return false
      }
      if (e instanceof ApiError && e.status === 429) void loadAvailability()
      fail(e)
      return false
    } finally { busy.value = false }
  }
  /** "Enviar mesmo assim" (board 15): repete o pedido avisado com a confirmação; o servidor registra só os tipos e as contagens. */
  async function confirmPersonalData(): Promise<boolean> {
    const notice = personalData.value
    if (!notice || notice.blocked) return false
    return ask(notice.prompt, { ...notice.extra, confirmPersonalData: true })
  }
  function dismissPersonalData() { personalData.value = null }
  async function cancel(id: string) {
    if (!base.value) return
    try {
      await agentApi.cancel(base.value, id)
      const c = thread.value.find((x) => x.id === id)
      if (c) put({ ...c, status: 'cancelled' })
    } catch (e) {
      // já terminou entre um polling e outro: mostra o resultado em vez do erro
      if (e instanceof ApiError && e.status === 409) { try { put(await agentApi.conversation(base.value, id)) } catch { fail(e) } } else fail(e)
    }
  }
  async function discard(id: string) {
    if (!base.value) return
    try {
      await agentApi.discard(base.value, id)
      const c = thread.value.find((x) => x.id === id)
      if (c) put({ ...c, status: 'discarded' })
      if (preview.value?.conversationId === id) preview.value = null
    } catch (e) { fail(e) }
  }
  /** Aplica só o que a pessoa marcou. 409: a proposta ficou desatualizada, recarrega a conversa para mostrar o aviso. */
  async function apply(id: string): Promise<AiConversation | null> {
    if (!base.value || busy.value) return null
    const ids = selection[id] ?? []
    if (!ids.length) return null
    busy.value = true
    error.value = ''
    try {
      // o que ainda está só no navegador (formulários não salvos) precisa estar no servidor antes de ele comparar a revisão
      if (options.beforeApply && !(await options.beforeApply())) return null
      const res = await agentApi.apply(base.value, id, ids)
      put(res.conversation)
      preview.value = null
      void loadAvailability()
      return res.conversation
    } catch (e) {
      if (e instanceof ApiError && e.status === 409) {
        try { put(await agentApi.conversation(base.value, id)) } catch { fail(e) }
      } else fail(e)
      return null
    } finally { busy.value = false }
  }
  async function undo(id: string): Promise<HistoryResult | null> {
    const c = thread.value.find((x) => x.id === id)
    if (!base.value || !c?.applied?.historyEntryId || busy.value) return null
    busy.value = true
    error.value = ''
    try {
      const res = await agentApi.undo(base.value, c.applied.historyEntryId)
      undone[id] = true
      undoneAt[id] = new Date().toISOString()
      return res
    } catch (e) {
      fail(e)
      return null
    } finally { busy.value = false }
  }
  async function accept() {
    try { await agentApi.accept(); consentGiven.value = true } catch (e) { fail(e) }
  }

  function toggle(id: string, itemId: string, on: boolean) {
    const set = new Set(selection[id] ?? [])
    const previous = [...set]
    selectionNotice[id] = ''
    const items = thread.value.find(c => c.id === id)?.proposal?.items ?? []
    if (on) {
      const add = (key: string) => {
        if (set.has(key)) return
        const item = items.find(i => i.id === key)
        if (!item || item.type === 'text') return
        set.add(key)
        for (const dependency of item.dependsOn ?? []) add(dependency)
      }
      add(itemId)
    } else {
      set.delete(itemId)
      let changed = true
      while (changed) {
        changed = false
        for (const item of items) if (set.has(item.id) && item.dependsOn?.some(key => !set.has(key))) { set.delete(item.id); changed = true }
      }
    }
    selection[id] = [...set]
    const removed = items.filter(item => item.id !== itemId && previous.includes(item.id) && !set.has(item.id))
    if (removed.length) selectionNotice[id] = `Também desmarcou: ${removed.map(item => item.label).join('; ')}.`
  }
  const isSelected = (id: string, itemId: string) => (selection[id] ?? []).includes(itemId)
  const selectedCount = (id: string) => (selection[id] ?? []).length
  function leaveTurn() { adjusting.value = null; error.value = ''; preview.value = null; personalData.value = null }
  /** "Nova" (F05): o próximo pedido começa outro fio, sem a memória deste; as conversas continuam no servidor e em "Conversas" */
  function newConversation() {
    currentThread.value = null
    threadChosen.value = true
    leaveTurn()
  }
  /** "Retomar" (board 01b): o próximo pedido continua aquele fio */
  function resumeThread(id: string) {
    currentThread.value = id
    threadChosen.value = true
    leaveTurn()
  }
  /** Outra versão ou outro fluxo: nada da conversa anterior vale aqui. */
  function reset() {
    thread.value = []
    currentThread.value = null
    threadChosen.value = false
    mode.value = 'ask'
    focus.value = null
    picking.value = false
    leaveTurn()
  }

  // ---------- pré-visualização: só leitura, nunca toca no rascunho ----------
  function showItem(conversationId: string, item: AiProposalItem) {
    const target = previewTarget(item)
    if (target) preview.value = { conversationId, itemId: item.id, target }
  }
  function exitPreview() { preview.value = null }

  function dispose() { alive = false; stopPolling() }
  onBeforeUnmount(dispose)

  return {
    availability, thread, visible, preparing, consentRequired, limitReached, loadingThread, busy, error, pollError, selection, selectionNotice, undone, undoneAt, preview, previewConversation, adjusting,
    personalData, prefill,
    currentThread, threads, lastTurn, mode, effectiveMode, explainOnly, focus, picking, prefsAutoApply, prefsOrgMode, prefsBusy, loadPrefs, saveAutoApply,
    loadAvailability, loadThread, ask, confirmPersonalData, dismissPersonalData, cancel, discard, apply, undo, accept, toggle, isSelected, selectedCount, newConversation, resumeThread, reset, showItem, exitPreview, stopPolling, resumePolling, dispose,
    clearError: () => { error.value = '' },
  }
}
export type AgentChat = ReturnType<typeof useAgentChat>
