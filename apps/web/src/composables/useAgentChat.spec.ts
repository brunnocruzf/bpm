import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { ApiError } from '@/api/http'
import type { AiConversation } from '@/api/types'
import { POLL_MS, useAgentChat } from './useAgentChat'

const api = vi.hoisted(() => ({
  availability: vi.fn(), conversations: vi.fn(), conversation: vi.fn(), ask: vi.fn(), cancel: vi.fn(), apply: vi.fn(), discard: vi.fn(), undo: vi.fn(), accept: vi.fn(),
}))
vi.mock('./aiAgent', async (original) => ({ ...await original<typeof import('./aiAgent')>(), agentApi: api }))

const BASE = '/definitions/irr/versions/2'
const conv = (over: Partial<AiConversation> = {}): AiConversation => ({ id: 'c1', status: 'preparing', prompt: 'Inclua uma aprovação', createdAt: '2026-11-17T14:31:00Z', updatedAt: '2026-11-17T14:31:00Z', ...over })
const proposal = (): AiConversation => conv({
  status: 'proposal',
  proposal: {
    baseRevision: 14, summary: '2 mudanças', items: [
      { id: 'i1', type: 'stage', change: 'new', label: 'Aprovação do gestor', description: '', selected: true, preview: { stageKey: 'new:1' } },
      { id: 'i2', type: 'form_field', change: 'new', label: 'Valor estimado', description: '', selected: false, preview: { stageKey: 's2' } },
    ],
  },
})

let chat: ReturnType<typeof useAgentChat>
let beforeApply: ReturnType<typeof vi.fn<() => Promise<boolean>>>
function setup() {
  beforeApply = vi.fn<() => Promise<boolean>>(async () => true)
  const base = ref<string | null>(BASE)
  const w = mount(defineComponent({ setup() { chat = useAgentChat(base, { beforeApply }); return () => h('div') } }))
  return w
}
beforeEach(() => {
  vi.useFakeTimers()
  vi.clearAllMocks()
  api.availability.mockResolvedValue({ available: true, reason: 'available', usedToday: 3, dailyLimit: 30, remainingToday: 27 })
  api.conversations.mockResolvedValue({ data: [] })
})
afterEach(() => vi.useRealTimers())

describe('conversa com o agente', () => {
  it('pedido novo fica "Preparando" e é consultado por polling até sair desse estado', async () => {
    const w = setup()
    api.ask.mockResolvedValue(conv())
    api.conversation.mockResolvedValueOnce(conv()).mockResolvedValueOnce(proposal())
    expect(await chat.ask('Inclua uma aprovação')).toBe(true)
    expect(chat.preparing.value?.id).toBe('c1')
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(api.conversation).toHaveBeenCalledTimes(1)
    expect(chat.preparing.value).not.toBeNull()
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(chat.thread.value[0].status).toBe('proposal')
    // só o item que veio marcado entra na seleção
    expect(chat.selection.c1).toEqual(['i1'])
    await vi.advanceTimersByTimeAsync(POLL_MS * 3)
    expect(api.conversation).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('para o polling ao sair da página (desmontar) e ao fechar a gaveta', async () => {
    const w = setup()
    api.ask.mockResolvedValue(conv())
    api.conversation.mockResolvedValue(conv())
    await chat.ask('x')
    chat.stopPolling()
    await vi.advanceTimersByTimeAsync(POLL_MS * 3)
    expect(api.conversation).not.toHaveBeenCalled()
    await chat.ask('y').catch(() => {})
    w.unmount()
    await vi.advanceTimersByTimeAsync(POLL_MS * 3)
    expect(api.conversation).not.toHaveBeenCalled()
  })

  it('três falhas de rede seguidas param o polling e pedem para tentar de novo', async () => {
    const w = setup()
    api.ask.mockResolvedValue(conv())
    api.conversation.mockRejectedValue(new ApiError({ title: 'Sem conexão', status: 0, detail: 'Sem conexão' }))
    await chat.ask('x')
    await vi.advanceTimersByTimeAsync(POLL_MS * 5)
    expect(api.conversation).toHaveBeenCalledTimes(3)
    expect(chat.pollError.value).toBe(true)
    api.conversation.mockResolvedValue(proposal())
    chat.resumePolling()
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(chat.thread.value[0].status).toBe('proposal')
    w.unmount()
  })

  it('cancelar marca a conversa como cancelada', async () => {
    const w = setup()
    api.ask.mockResolvedValue(conv())
    await chat.ask('x')
    api.cancel.mockResolvedValue(null)
    await chat.cancel('c1')
    expect(api.cancel).toHaveBeenCalledWith(BASE, 'c1')
    expect(chat.thread.value[0].status).toBe('cancelled')
    expect(chat.preparing.value).toBeNull()
    w.unmount()
  })

  it('"Pedir ajuste" e "Gerar de novo" nunca vão juntos', async () => {
    const w = setup()
    api.ask.mockResolvedValue(conv())
    chat.adjusting.value = 'c0'
    await chat.ask('ajuste')
    expect(api.ask).toHaveBeenLastCalledWith(BASE, { prompt: 'ajuste', adjustmentToConversationId: 'c0' })
    expect(chat.adjusting.value).toBeNull()
    chat.adjusting.value = 'c0'
    await chat.ask('de novo', { regenerateConversationId: 'c1' })
    expect(api.ask).toHaveBeenLastCalledWith(BASE, { prompt: 'de novo', regenerateConversationId: 'c1' })
    w.unmount()
  })

  it('aplicar manda só os itens marcados, depois de salvar o que está só no navegador', async () => {
    const w = setup()
    api.conversations.mockResolvedValue({ data: [proposal()] })
    await chat.loadThread()
    chat.toggle('c1', 'i2', true)
    api.apply.mockResolvedValue({ conversation: conv({ status: 'applied', applied: { at: 'x', itemIds: ['i1', 'i2'], skippedItemIds: [], historyEntryId: 'h1', validation: { valid: true, problems: [] } } }), validation: { valid: true, problems: [] } })
    const result = await chat.apply('c1')
    expect(beforeApply).toHaveBeenCalled()
    expect(api.apply).toHaveBeenCalledWith(BASE, 'c1', ['i1', 'i2'])
    expect(result?.status).toBe('applied')
    w.unmount()
  })

  it('sem nenhum item marcado nada é enviado; se o salvamento falha, também não', async () => {
    const w = setup()
    api.conversations.mockResolvedValue({ data: [proposal()] })
    await chat.loadThread()
    chat.toggle('c1', 'i1', false)
    expect(await chat.apply('c1')).toBeNull()
    chat.toggle('c1', 'i1', true)
    beforeApply.mockResolvedValue(false)
    expect(await chat.apply('c1')).toBeNull()
    expect(api.apply).not.toHaveBeenCalled()
    w.unmount()
  })

  it('409 desatualizada: recarrega a conversa e ela passa a "stale", sem erro solto', async () => {
    const w = setup()
    api.conversations.mockResolvedValue({ data: [proposal()] })
    await chat.loadThread()
    api.apply.mockRejectedValue(new ApiError({ title: 'Desatualizada', status: 409, detail: 'Desatualizada', code: 'ai_proposal_stale' }))
    api.conversation.mockResolvedValue({ ...proposal(), status: 'stale', staleBy: { name: 'Brunno da Cruz', changedAt: '2026-11-17T14:34:00Z' } })
    expect(await chat.apply('c1')).toBeNull()
    expect(chat.thread.value[0].status).toBe('stale')
    expect(chat.error.value).toBe('')
    w.unmount()
  })

  it('desfazer chama o endpoint do histórico com o evento único e devolve o resultado', async () => {
    const w = setup()
    api.conversations.mockResolvedValue({ data: [conv({ status: 'applied', applied: { at: 'x', itemIds: ['i1'], skippedItemIds: [], historyEntryId: 'h1', validation: { valid: true, problems: [] } } })] })
    await chat.loadThread()
    api.undo.mockResolvedValue({ version: { id: 'v' } })
    expect(await chat.undo('c1')).toEqual({ version: { id: 'v' } })
    expect(api.undo).toHaveBeenCalledWith(BASE, 'h1')
    expect(chat.undone.c1).toBe(true)
    w.unmount()
  })

  it('429 recarrega a disponibilidade e mostra o texto do servidor', async () => {
    const w = setup()
    api.ask.mockRejectedValue(new ApiError({ title: 'Limite', status: 429, detail: 'Você usou os 30 pedidos de hoje.' }))
    expect(await chat.ask('x')).toBe(false)
    expect(chat.error.value).toBe('Você usou os 30 pedidos de hoje.')
    expect(api.availability).toHaveBeenCalled()
    w.unmount()
  })

  it('primeiro uso: a ciência é registrada uma vez e a tela libera', async () => {
    const w = setup()
    api.availability.mockResolvedValue({ available: true, reason: 'available', usedToday: 0, dailyLimit: 30, remainingToday: 30, consentRequired: true })
    await chat.loadAvailability()
    expect(chat.consentRequired.value).toBe(true)
    api.accept.mockResolvedValue(null)
    await chat.accept()
    expect(chat.consentRequired.value).toBe(false)
    w.unmount()
  })

  it('"Nova conversa" esconde as anteriores sem apagá-las', async () => {
    const w = setup()
    api.conversations.mockResolvedValue({ data: [conv({ status: 'text_only', createdAt: '2026-01-01T00:00:00Z' })] })
    await chat.loadThread()
    expect(chat.visible.value).toHaveLength(1)
    chat.newConversation()
    expect(chat.visible.value).toHaveLength(0)
    expect(chat.thread.value).toHaveLength(1)
    w.unmount()
    await flushPromises()
  })
})
