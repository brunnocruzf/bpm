/**
 * Conversa com o Agente de BPMN (F2, ADR-0030): disponibilidade, conversas do autor, polling enquanto "Preparando",
 * aplicar, desfazer e a pré-visualização da proposta. Não altera o rascunho por conta própria: só o servidor aplica,
 * e só depois de a pessoa marcar os itens (`selectedItemIds`).
 */
import { computed, onBeforeUnmount, reactive, ref, type Ref } from 'vue'
import { ApiError, errorMessage } from '@/api/http'
import type { AiAvailability, AiConversation, AiProposalItem, HistoryResult } from '@/api/types'
import { agentApi, previewTarget } from './aiAgent'

export interface AgentPreview { conversationId: string; itemId: string | null; target: 'diagram' | 'form' }
export const POLL_MS = 2000

export function useAgentChat(base: Ref<string | null>, options: { beforeApply?: () => Promise<boolean> } = {}) {
  const availability = ref<AiAvailability | null>(null)
  const thread = ref<AiConversation[]>([])
  const consentGiven = ref(false)
  const loadingThread = ref(false)
  const busy = ref(false)
  const error = ref('')
  const pollError = ref(false)
  /** pedidos anteriores a esta hora ficam escondidos ("Nova conversa"); continuam no servidor */
  const hiddenBefore = ref(0)
  const selection = reactive<Record<string, string[]>>({})
  const undone = reactive<Record<string, boolean>>({})
  const preview = ref<AgentPreview | null>(null)
  /** "Pedir ajuste": o próximo pedido é um ajuste desta conversa */
  const adjusting = ref<string | null>(null)
  let timer: ReturnType<typeof setTimeout> | undefined
  let failures = 0
  let alive = true

  const visible = computed(() => thread.value.filter((c) => new Date(c.createdAt).getTime() >= hiddenBefore.value))
  const preparing = computed(() => visible.value.find((c) => c.status === 'preparing') ?? null)
  const consentRequired = computed(() => !!availability.value?.consentRequired && !consentGiven.value)
  const limitReached = computed(() => availability.value?.reason === 'daily_limit_reached')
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
  async function ask(prompt: string, extra: { regenerateConversationId?: string; adjustmentToConversationId?: string } = {}): Promise<boolean> {
    if (!base.value || busy.value) return false
    busy.value = true
    error.value = ''
    try {
      const adjustment = extra.adjustmentToConversationId ?? (extra.regenerateConversationId ? undefined : adjusting.value ?? undefined)
      const c = await agentApi.ask(base.value, { prompt, ...extra, ...(adjustment ? { adjustmentToConversationId: adjustment } : {}) })
      adjusting.value = null
      put(c)
      poll()
      void loadAvailability()
      return true
    } catch (e) {
      if (e instanceof ApiError && e.status === 429) void loadAvailability()
      fail(e)
      return false
    } finally { busy.value = false }
  }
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
    if (!base.value || !c?.applied || busy.value) return null
    busy.value = true
    error.value = ''
    try {
      const res = await agentApi.undo(base.value, c.applied.historyEntryId)
      undone[id] = true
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
    if (on) set.add(itemId)
    else set.delete(itemId)
    selection[id] = [...set]
  }
  const isSelected = (id: string, itemId: string) => (selection[id] ?? []).includes(itemId)
  const selectedCount = (id: string) => (selection[id] ?? []).length
  function newConversation() { hiddenBefore.value = Date.now(); adjusting.value = null; error.value = ''; preview.value = null }

  // ---------- pré-visualização: só leitura, nunca toca no rascunho ----------
  function showItem(conversationId: string, item: AiProposalItem) {
    const target = previewTarget(item)
    if (target) preview.value = { conversationId, itemId: item.id, target }
  }
  function exitPreview() { preview.value = null }

  function dispose() { alive = false; stopPolling() }
  onBeforeUnmount(dispose)

  return {
    availability, thread, visible, preparing, consentRequired, limitReached, loadingThread, busy, error, pollError, selection, undone, preview, previewConversation, adjusting,
    loadAvailability, loadThread, ask, cancel, discard, apply, undo, accept, toggle, isSelected, selectedCount, newConversation, showItem, exitPreview, stopPolling, resumePolling, dispose,
    clearError: () => { error.value = '' },
  }
}
export type AgentChat = ReturnType<typeof useAgentChat>
