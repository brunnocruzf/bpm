import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import type { AiAvailability, AiConversation } from '@/api/types'
import { useAgentChat } from '@/composables/useAgentChat'
import AgentDrawer from './AgentDrawer.vue'

const api = vi.hoisted(() => ({
  availability: vi.fn(), conversations: vi.fn(), conversation: vi.fn(), ask: vi.fn(), cancel: vi.fn(), apply: vi.fn(), discard: vi.fn(), undo: vi.fn(), accept: vi.fn(),
}))
vi.mock('@/composables/aiAgent', async (original) => ({ ...await original<typeof import('@/composables/aiAgent')>(), agentApi: api }))

const BASE = '/definitions/irr/versions/2'
const av = (over: Partial<AiAvailability> = {}): AiAvailability => ({ available: true, reason: 'available', usedToday: 3, dailyLimit: 30, remainingToday: 27, provider: 'anthropic', ...over })
const conv = (over: Partial<AiConversation> = {}): AiConversation => ({ id: 'c1', status: 'proposal', prompt: 'Inclua uma aprovação do gestor', createdAt: '2026-11-17T14:31:00Z', updatedAt: '2026-11-17T14:31:00Z', ...over })
const items = [
  { id: 'i1', type: 'stage', change: 'new', label: 'Aprovação do gestor', description: 'Tarefa humana depois de “Análise prévia”.', selected: true, preview: { stageKey: 'new:1' } },
  { id: 'i2', type: 'form_field', change: 'new', label: 'Valor estimado (R$)', description: 'Número, obrigatório.', selected: true, preview: { stageKey: 's1', field: { key: 'v', label: 'Valor', type: 'number', required: true } } },
  { id: 'i3', type: 'route', change: 'removed', label: '“Análise” → “Fim”', description: 'Substituída.', selected: false, preview: {} },
] as never
const withProposal = (over: Partial<AiConversation> = {}) => conv({ proposal: { baseRevision: 14, summary: '3', items }, ...over })

let chat: ReturnType<typeof useAgentChat>
const mounted: { unmount(): void }[] = []
async function render(opts: { availability?: AiAvailability; threads?: AiConversation[] } = {}) {
  api.availability.mockResolvedValue(opts.availability ?? av())
  api.conversations.mockResolvedValue({ data: opts.threads ?? [] })
  const emitted: Record<string, unknown[]> = {}
  const Host = defineComponent({
    setup() {
      chat = useAgentChat(ref(BASE))
      return () => h(AgentDrawer, {
        chat, flowName: 'Item Reprovado no Recebimento', versionNumber: 2,
        onClose: () => (emitted.close = [1]), onApplied: (c: AiConversation) => (emitted.applied = [c]), onUndone: (r: unknown) => (emitted.undone = [r]), onHistory: (id: string) => (emitted.history = [id]),
      })
    },
  })
  const w = mount(Host, { attachTo: document.body })
  mounted.push(w)
  await flushPromises()
  return { w, emitted }
}
const btn = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text)) ?? { exists: () => false, attributes: () => ({}) as Record<string, string>, trigger: async () => { throw new Error(`botão "${text}" não existe`) } }
beforeEach(() => vi.clearAllMocks())
afterEach(() => { mounted.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = '' })

describe('gaveta do agente: estados', () => {
  it('primeiro uso: aviso do que vai ao provedor e "Entendi, continuar" só uma vez', async () => {
    const { w } = await render({ availability: av({ consentRequired: true }) })
    expect(w.text()).toContain('Antes de usar o agente')
    expect(w.text()).toContain('Anthropic (Claude)')
    expect(w.text()).toContain('Este aviso aparece uma vez por pessoa.')
    expect(w.find('textarea').exists()).toBe(false)
    api.accept.mockResolvedValue(null)
    await btn(w, 'Entendi, continuar').trigger('click')
    await flushPromises()
    expect(api.accept).toHaveBeenCalledTimes(1)
    expect(w.find('textarea').exists()).toBe(true)
  })

  it('vazio: exemplos clicáveis preenchem o campo, com contador e pedidos de hoje', async () => {
    const { w } = await render()
    expect(w.text()).toContain('O que você quer mudar neste fluxo?')
    await btn(w, 'Adicione uma aprovação do gestor depois da abertura.').trigger('click')
    const ta = w.find<HTMLTextAreaElement>('textarea')
    expect(ta.element.value).toBe('Adicione uma aprovação do gestor depois da abertura.')
    expect(w.text()).toContain('52 / 2.000')
    expect(w.text()).toContain('Pedidos de hoje: 3 de 30')
    expect(w.text()).toContain('Não escreva dados pessoais.')
    expect(w.find('[role="region"]').attributes('aria-label')).toBe('Agente de BPMN')
  })

  it('enviar chama a API, limpa o campo e mostra "Preparando" com Cancelar', async () => {
    const { w } = await render()
    api.ask.mockResolvedValue(conv({ status: 'preparing' }))
    await w.find('textarea').setValue('Inclua uma aprovação do gestor')
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    expect(api.ask).toHaveBeenCalledWith(BASE, { prompt: 'Inclua uma aprovação do gestor' })
    expect(w.text()).toContain('Preparando a proposta')
    expect(w.text()).toContain('Pode levar até 1 minuto.')
    expect(btn(w, 'Cancelar').exists()).toBe(true)
    expect(btn(w, 'Enviar').attributes('disabled')).toBeDefined()
    api.cancel.mockResolvedValue(null)
    await btn(w, 'Cancelar').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Pedido cancelado.')
  })

  it('proposta: lista numerada, caixa por item, contador de selecionadas e Aplicar só com seleção', async () => {
    const { w } = await render({ threads: [withProposal()] })
    expect(w.text()).toContain('Montei uma proposta com 3 mudanças')
    expect(w.text()).toContain('Nada foi aplicado ainda.')
    const boxes = w.findAll<HTMLInputElement>('input[type="checkbox"]')
    expect(boxes.map((b) => b.element.checked)).toEqual([true, true, false])
    expect(w.text()).toContain('2 selecionadas')
    expect(btn(w, 'Aplicar selecionadas (2)').exists()).toBe(true)
    expect(boxes[0].attributes('aria-label')).toContain('Aprovação do gestor')
    expect(w.text()).toContain('Ver no diagrama')
    expect(w.text()).toContain('Ver no formulário')
    await boxes[0].setValue(false)
    await boxes[1].setValue(false)
    expect(btn(w, 'Aplicar selecionadas (0)').attributes('disabled')).toBeDefined()
    expect(api.apply).not.toHaveBeenCalled()
  })

  it('pendências do item aparecem antes de aplicar', async () => {
    const pend = withProposal({ proposal: { baseRevision: 14, summary: '1', items: [{ ...(items as never[])[0] as object, pending: ['Defina o grupo responsável pela etapa.'] }] as never } })
    const { w } = await render({ threads: [pend] })
    expect(w.find('.ag-pend').text()).toContain('Fica pendente depois de aplicar:')
    expect(w.find('.ag-pend').text()).toContain('Defina o grupo responsável pela etapa.')
  })

  it('observação do agente é nota: fora da lista numerada, sem caixa e fora da contagem de mudanças', async () => {
    const withNote = withProposal({ proposal: { baseRevision: 14, summary: '3', items: [...(items as never[]), { id: 'n1', type: 'text', change: 'new', label: 'Observação', description: 'Depois de aplicar, revise o prazo.', selected: true, preview: {} }] as never } })
    const { w } = await render({ threads: [withNote] })
    expect(w.text()).toContain('Montei uma proposta com 3 mudanças')
    expect(w.findAll('input[type="checkbox"]')).toHaveLength(3)
    expect(w.find('.ag-notes').text()).toContain('Depois de aplicar, revise o prazo.')
    expect(btn(w, 'Aplicar selecionadas (2)').exists()).toBe(true)
    const applied = { ...withNote, status: 'applied', applied: { at: '2026-11-17T14:36:00Z', itemIds: ['i1', 'i2', 'n1'], skippedItemIds: [], historyEntryId: 'h1', validation: { valid: true, problems: [] } } } as AiConversation
    api.apply.mockResolvedValue({ conversation: applied, validation: applied.applied!.validation })
    await btn(w, 'Aplicar selecionadas (2)').trigger('click')
    await flushPromises()
    expect(api.apply).toHaveBeenCalledWith(BASE, 'c1', ['i1', 'i2'])
    expect(w.text()).toContain('Aplicado: 2 de 3 mudanças.')
  })

  it('"Ver no diagrama" e "Ver no formulário" ligam a pré-visualização sem aplicar nada', async () => {
    const { w } = await render({ threads: [withProposal()] })
    await w.findAll('button').filter((b) => b.text() === 'Ver no diagrama')[0].trigger('click')
    expect(chat.preview.value).toMatchObject({ conversationId: 'c1', itemId: 'i1', target: 'diagram' })
    await w.findAll('button').find((b) => b.text() === 'Ver no formulário')!.trigger('click')
    expect(chat.preview.value).toMatchObject({ itemId: 'i2', target: 'form' })
    expect(api.apply).not.toHaveBeenCalled()
  })

  it('aplicar: manda só as marcadas, avisa o editor e mostra o resultado com Desfazer e o validador', async () => {
    const { w, emitted } = await render({ threads: [withProposal()] })
    const applied = withProposal({ status: 'applied', applied: { at: '2026-11-17T14:36:00Z', itemIds: ['i1', 'i2'], skippedItemIds: ['i3'], historyEntryId: 'h1', validation: { valid: true, problems: [{ message: '“Aprovação do Financeiro” ainda não tem prazo definido.', stageKey: 'new:2' }] } } })
    api.apply.mockResolvedValue({ conversation: applied, validation: applied.applied!.validation })
    await btn(w, 'Aplicar selecionadas (2)').trigger('click')
    await flushPromises()
    expect(api.apply).toHaveBeenCalledWith(BASE, 'c1', ['i1', 'i2'])
    expect(emitted.applied).toHaveLength(1)
    expect(w.text()).toContain('Aplicado: 2 de 3 mudanças.')
    expect(w.text()).toContain('Um único Desfazer reverte tudo.')
    expect(w.text()).toContain('Validador: 1 aviso.')
    expect(w.text()).toContain('Não aplicada: a pessoa não selecionou.')
    api.undo.mockResolvedValue({ version: { id: 'v' } })
    await btn(w, 'Desfazer o que o agente aplicou').trigger('click')
    await flushPromises()
    expect(api.undo).toHaveBeenCalledWith(BASE, 'h1')
    expect(emitted.undone).toHaveLength(1)
    expect(w.text()).toContain('Desfeito.')
  })

  it('"Ver no histórico" leva ao evento único', async () => {
    const { w, emitted } = await render({ threads: [withProposal({ status: 'applied', applied: { at: '2026-11-17T14:36:00Z', itemIds: ['i1'], skippedItemIds: [], historyEntryId: 'h9', validation: { valid: true, problems: [] } } })] })
    expect(w.text()).toContain('Validador: sem problemas.')
    await btn(w, 'Ver no histórico').trigger('click')
    expect(emitted.history).toEqual(['h9'])
  })

  it('desatualizada: aviso, Aplicar bloqueado e "Gerar de novo" pede sobre a revisão atual', async () => {
    const { w } = await render({ threads: [withProposal({ status: 'stale', staleBy: { name: 'Brunno da Cruz', changedAt: '2026-11-17T14:34:00Z' } })] })
    expect(w.text()).toContain('O rascunho mudou desde esta proposta.')
    expect(w.text()).toContain('Brunno da Cruz alterou o rascunho')
    expect(btn(w, 'Aplicar selecionadas').attributes('disabled')).toBeDefined()
    expect(w.findAll<HTMLInputElement>('input[type="checkbox"]').every((b) => b.element.disabled)).toBe(true)
    api.ask.mockResolvedValue(conv({ id: 'c2', status: 'preparing' }))
    await btn(w, 'Gerar de novo').trigger('click')
    await flushPromises()
    expect(api.ask).toHaveBeenCalledWith(BASE, { prompt: 'Inclua uma aprovação do gestor', regenerateConversationId: 'c1' })
  })

  it('só texto: resposta, aviso "Nada para aplicar" e "Propor a correção"', async () => {
    const { w } = await render({ threads: [conv({ status: 'text_only', responseText: 'Porque a etapa não tem saída.' })] })
    expect(w.text()).toContain('Porque a etapa não tem saída.')
    expect(w.text()).toContain('Resposta só em texto. Nada para aplicar.')
    api.ask.mockResolvedValue(conv({ id: 'c2', status: 'preparing' }))
    await btn(w, 'Propor a correção').trigger('click')
    await flushPromises()
    expect(api.ask.mock.calls[0][1]).toMatchObject({ adjustmentToConversationId: 'c1' })
  })

  it('fora do suportado: explica e lista as alternativas', async () => {
    const { w } = await render({ threads: [conv({ status: 'unsupported', responseText: 'Isso o BPM ainda não faz.\n\nO que dá para fazer hoje:\n- Uma etapa de tarefa humana\n- Um timer de 2 dias' })] })
    expect(w.text()).toContain('Isso o BPM ainda não faz.')
    expect(w.findAll('li').map((l) => l.text())).toEqual(['Uma etapa de tarefa humana', 'Um timer de 2 dias'])
    expect(btn(w, 'Aplicar').exists()).toBe(false)
  })

  it('proposta inválida: nada aplicado, o que foi recusado, "Tentar de novo" e "Reescrever o pedido"', async () => {
    const { w } = await render({ threads: [conv({ status: 'invalid', errorCode: 'invalid_proposal', responseText: 'o campo “Valor” usa um tipo que não existe.' })] })
    expect(w.text()).toContain('O agente sugeriu algo que o BPM não aceita.')
    expect(w.text()).toContain('Nada foi aplicado e o rascunho continua como estava.')
    expect(w.text()).toContain('O que foi recusado:')
    await btn(w, 'Reescrever o pedido').trigger('click')
    expect(w.find<HTMLTextAreaElement>('textarea').element.value).toBe('Inclua uma aprovação do gestor')
    expect(btn(w, 'Tentar de novo').exists()).toBe(true)
  })

  it('provedor indisponível: código, "não conta no limite" e tentar de novo', async () => {
    const { w } = await render({ threads: [conv({ status: 'provider_unavailable', errorCode: 'timeout' })] })
    expect(w.text()).toContain('Não consegui falar com o provedor.')
    expect(w.text()).toContain('timeout')
    expect(w.text()).toContain('esta tentativa não conta no limite do dia')
    expect(btn(w, 'Tentar de novo').exists()).toBe(true)
  })

  it('limit_reached na conversa é o provedor pedindo para esperar, não o limite do dia', async () => {
    const { w } = await render({ threads: [conv({ status: 'limit_reached', errorCode: 'throttled' })] })
    expect(w.text()).toContain('O provedor pediu para esperar.')
    expect(w.text()).toContain('Esta tentativa não conta no limite do dia.')
    expect(w.text()).not.toContain('Volte amanhã')
    expect(btn(w, 'Tentar de novo').exists()).toBe(true)
  })

  it('depois de desfazer, o título da proposta aplicada passa a dizer "desfeitas"', async () => {
    const { w } = await render({ threads: [withProposal({ status: 'applied', applied: { at: '2026-11-17T14:36:00Z', itemIds: ['i1'], skippedItemIds: [], historyEntryId: 'h1', validation: { valid: true, problems: [] } } })] })
    api.undo.mockResolvedValue({ version: { id: 'v' } })
    await btn(w, 'Desfazer o que o agente aplicou').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Proposta · 3 mudanças desfeitas')
    expect(w.text()).not.toContain('Agente: aplicou')
  })

  it('limite do dia: campo bloqueado, texto do board 19 e propostas antigas ainda aplicáveis', async () => {
    const { w } = await render({ availability: av({ reason: 'daily_limit_reached', available: false, usedToday: 30 }), threads: [withProposal()] })
    expect(w.find<HTMLTextAreaElement>('textarea').element.disabled).toBe(true)
    expect(w.text()).toContain('Você usou os 30 pedidos de hoje.')
    expect(w.text()).toContain('Volte amanhã, a partir da meia-noite.')
    expect(w.text()).toContain('As conversas de hoje continuam aqui para consulta')
    expect(w.text()).toContain('Pedidos de hoje: 30 de 30')
    expect(btn(w, 'Aplicar selecionadas (2)').attributes('disabled')).toBeUndefined()
    expect(btn(w, 'Enviar').attributes('disabled')).toBeDefined()
  })

  it('Esc fecha a gaveta; o erro do servidor aparece no rodapé', async () => {
    const { w, emitted } = await render()
    await w.find('aside').trigger('keydown', { key: 'Escape' })
    expect(emitted.close).toBeDefined()
    api.ask.mockRejectedValue(new Error('Sem conexão com o provedor.'))
    await w.find('textarea').setValue('x')
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    expect(w.find('[role="alert"]').text()).toContain('Sem conexão com o provedor.')
  })

  it('o pedido acima do limite não envia e o contador avisa', async () => {
    const { w } = await render({ availability: av({ maxPromptCharacters: 10 }) })
    await w.find('textarea').setValue('x'.repeat(11))
    expect(btn(w, 'Enviar').attributes('disabled')).toBeDefined()
    expect(w.find('#ag-count').classes()).toContain('over')
  })
})
