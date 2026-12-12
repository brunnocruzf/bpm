import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { ApiError } from '@/api/http'
import type { AiAvailability, AiConversation } from '@/api/types'
import { useAgentChat } from '@/composables/useAgentChat'
import AgentDrawer from './AgentDrawer.vue'

const api = vi.hoisted(() => ({
  availability: vi.fn(), conversations: vi.fn(), conversation: vi.fn(), ask: vi.fn(), cancel: vi.fn(), apply: vi.fn(), discard: vi.fn(), undo: vi.fn(), accept: vi.fn(), preferences: vi.fn(), savePreferences: vi.fn(),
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
async function render(opts: { availability?: AiAvailability; threads?: AiConversation[]; props?: Record<string, unknown> } = {}) {
  api.availability.mockResolvedValue(opts.availability ?? av())
  api.conversations.mockResolvedValue({ data: opts.threads ?? [] })
  api.preferences.mockResolvedValue({ autoApply: 'organization' })
  api.savePreferences.mockResolvedValue({ autoApply: 'never' })
  const emitted: Record<string, unknown[]> = {}
  const Host = defineComponent({
    setup() {
      chat = useAgentChat(ref(BASE))
      return () => h(AgentDrawer, {
        chat, flowName: 'Item Reprovado no Recebimento', versionNumber: 2,
        ...(opts.props ?? {}),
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
    const boxes = w.findAll<HTMLInputElement>('.ag-chg input[type="checkbox"]')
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
    expect(w.find('.ag-pend').text()).toContain('Falta decidir:')
    expect(w.find('.ag-pend').text()).toContain('Defina o grupo responsável pela etapa.')
  })

  it('consome a contingência final do B05 literalmente, sem prefixo duplicado', async () => {
    const pending = 'Escolha um grupo de contingência em “Quem executa”.'
    const c = withProposal({ proposal: { baseRevision: 14, summary: '1', items: [{ id: 'assignee', type: 'assignee', change: 'changed', label: 'Quem executa', description: 'Quem executa passa a ser o gestor de quem abriu.', selected: true, preview: { stageKey: 's1', after: { kind: 'requester_manager', name: 'Gestor de quem abriu', fallbackGroup: null } }, pending: [pending] }] } })
    const { w } = await render({ threads: [c] })
    expect(w.find('.ag-pend').text()).toBe(`Falta decidir: ${pending}`)
    expect(w.text()).not.toContain('Vai ficar pendente:')
  })

  it('remoção: a pendência igual ao texto da referência não se repete em "Falta decidir" (revisão 11/12)', async () => {
    const text = 'A regra “Alçada de aprovação por valor” aponta para a etapa removida.'
    const c = withProposal({ proposal: { baseRevision: 14, summary: '1', items: [{ id: 'rm1', type: 'stage', change: 'removed', label: 'Conferência', description: 'A etapa sai e as rotas são religadas.', selected: false, preview: { stageKey: 's2', name: 'Conferência', kind: 'user_task', reconnect: [{ fromName: 'Análise', toName: 'Fim' }], references: [{ kind: 'decision_input', severity: 'warning', where: 'FOR-023', text }] }, pending: [text, 'Escolha um grupo de contingência em “Quem executa”.'] }] } })
    const { w } = await render({ threads: [c] })
    const pend = w.find('.ag-pend')
    expect(pend.exists()).toBe(true)
    expect(pend.text()).not.toContain(text)
    expect(pend.text()).toContain('Escolha um grupo de contingência')
    expect(w.find('[aria-label="O que depende disto"]').text()).toContain(text)
  })

  it('observação do agente é nota: fora da lista numerada, sem caixa e fora da contagem de mudanças', async () => {
    const withNote = withProposal({ proposal: { baseRevision: 14, summary: '3', items: [...(items as never[]), { id: 'n1', type: 'text', change: 'new', label: 'Observação', description: 'Depois de aplicar, revise o prazo.', selected: true, preview: {} }] as never } })
    const { w } = await render({ threads: [withNote] })
    expect(w.text()).toContain('Montei uma proposta com 3 mudanças')
    expect(w.findAll('.ag-chg input[type="checkbox"]')).toHaveLength(3)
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

  it('só texto (board 18 do F04): resposta legível e "Propor a correção" escreve o pedido no campo, sem enviar', async () => {
    const text = 'A etapa **Conferência** não tem saída.\n\n### O que costuma resolver\n- Ligar a etapa ao Fim.\n- Ou à etapa seguinte.'
    const { w } = await render({ threads: [conv({ status: 'text_only', responseText: text })] })
    expect(w.text()).toContain('A etapa Conferência não tem saída.')
    expect(w.text()).not.toContain('**')
    expect(w.find('h4').text()).toBe('O que costuma resolver')
    expect(w.findAll('.ag-msg.bot li').map((li) => li.text())).toEqual(['Ligar a etapa ao Fim.', 'Ou à etapa seguinte.'])
    expect(w.text()).toContain('Resposta só em texto. Nada para aplicar.')
    expect(w.text()).toContain('“Propor a correção” escreve um novo pedido na caixa abaixo, para você revisar e enviar.')
    await btn(w, 'Propor a correção').trigger('click')
    await flushPromises()
    expect(api.ask).not.toHaveBeenCalled()
    const field = w.find('textarea').element as HTMLTextAreaElement
    expect(field.value).toBe('Proponha a correção.')
    expect(document.activeElement).toBe(field)
    expect(w.text()).toContain('Continuando a resposta das')
    api.ask.mockResolvedValue(conv({ id: 'c2', status: 'preparing' }))
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    expect(api.ask.mock.calls[0][1]).toEqual({ prompt: 'Proponha a correção.', adjustmentToConversationId: 'c1' })
  })

  it('só texto: "Perguntar outra coisa" cancela o ajuste e leva ao campo', async () => {
    const { w } = await render({ threads: [conv({ status: 'text_only', responseText: 'Resposta.' })] })
    await btn(w, 'Propor a correção').trigger('click')
    await btn(w, 'Perguntar outra coisa').trigger('click')
    await flushPromises()
    expect(chat.adjusting.value).toBeNull()
    expect(document.activeElement).toBe(w.find('textarea').element)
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

describe('gaveta do agente: provedor reserva (F01, B03)', () => {
  const nota = 'Respondido pelo provedor reserva, porque o principal falhou nesta tentativa.'
  it('conversa respondida pela reserva mostra a nota discreta, sem alarme', async () => {
    const { w } = await render({ threads: [withProposal({ usedFallback: true })] })
    const via = w.find('[data-testid="used-fallback"]')
    expect(via.exists()).toBe(true)
    expect(via.text()).toBe(nota)
    expect(via.attributes('role')).toBeUndefined()
    expect(via.classes()).not.toContain('ag-banner')
  })
  it('sem usedFallback (ou false) não mostra a nota', async () => {
    const { w } = await render({ threads: [withProposal({ usedFallback: false }), conv({ id: 'c2', status: 'text_only', responseText: 'Só texto' })] })
    expect(w.find('[data-testid="used-fallback"]').exists()).toBe(false)
    expect(w.text()).not.toContain('provedor reserva')
  })
  it('a nota também aparece em resposta só de texto', async () => {
    const { w } = await render({ threads: [conv({ status: 'text_only', responseText: 'Explicação', usedFallback: true })] })
    expect(w.find('[data-testid="used-fallback"]').text()).toBe(nota)
  })
})

describe('gaveta do agente: fluxo novo (F03)', () => {
  it('preparando o fluxo novo: texto de vários minutos e o fluxo continua em branco', async () => {
    const { w } = await render({ threads: [conv({ status: 'preparing', origin: 'new_flow', prompt: '#mock:new_flow Monte um fluxo' })] })
    expect(w.text()).toContain('Preparando a proposta')
    expect(w.text()).toContain('Montar um fluxo completo pode levar vários minutos.')
    expect(w.text()).toContain('o botão Agente mostra uma bolinha')
    expect(w.text()).toContain('Ainda não aplicamos nada: o fluxo continua em branco até você revisar a proposta.')
    expect(btn(w, 'Cancelar').exists()).toBe(true)
  })
  it('proposta de fluxo novo: premissas em destaque acima da lista agrupada', async () => {
    const { w } = await render({ threads: [withProposal({ origin: 'new_flow', responseText: 'Assumi o limite de 5 mil reais. Usei os grupos que já existem.' })] })
    expect(w.text()).toContain('Montei um fluxo com')
    expect(w.text()).toContain('Leia antes de aplicar: o agente assumiu coisas.')
    expect(w.text()).toContain('Assumi o limite de 5 mil reais.')
    expect(w.text()).toContain('Até 40 mudanças por pedido. Revise por grupo.')
  })
  it('“Tentar de novo” de uma conversa de fluxo novo repassa origin new_flow (o fio continua: F05/B12)', async () => {
    api.ask.mockResolvedValue(conv({ id: 'c9', status: 'preparing', origin: 'new_flow' }))
    const { w } = await render({ threads: [conv({ status: 'provider_unavailable', origin: 'new_flow', prompt: '#mock:new_flow Monte um fluxo' })] })
    await btn(w, 'Tentar de novo').trigger('click')
    await flushPromises()
    expect(api.ask).toHaveBeenCalledWith(BASE, { prompt: '#mock:new_flow Monte um fluxo', origin: 'new_flow', threadId: 'c1' })
  })
  it('cancelado de fluxo novo oferece “Pedir de novo” com origin new_flow (e o fio continua)', async () => {
    api.ask.mockResolvedValue(conv({ id: 'c9', status: 'preparing', origin: 'new_flow' }))
    const { w } = await render({ threads: [conv({ status: 'cancelled', origin: 'new_flow', prompt: '#mock:new_flow Monte um fluxo' })] })
    await btn(w, 'Pedir de novo').trigger('click')
    await flushPromises()
    expect(api.ask).toHaveBeenCalledWith(BASE, { prompt: '#mock:new_flow Monte um fluxo', origin: 'new_flow', threadId: 'c1' })
  })
  it('aplicado só o flow_info: sem Desfazer/Histórico, com a nota do cadastro do fluxo', async () => {
    const fi = { id: 'fi1', type: 'flow_info', change: 'changed', label: 'Dados do fluxo', description: 'Preenche o ícone do fluxo.', selected: true, preview: { before: { icon: null }, after: { icon: 'truck' }, note: 'A descrição e o ícone ficam no cadastro do fluxo: o Desfazer do editor não os reverte.' } }
    const c = conv({ status: 'applied', origin: 'new_flow', proposal: { baseRevision: 1, summary: '', items: [fi] } as never, applied: { at: '2026-12-10T14:36:00Z', itemIds: ['fi1'], skippedItemIds: [], historyEntryId: null, validation: { valid: true, problems: [] } } })
    const { w } = await render({ threads: [c] })
    expect(w.text()).toContain('Aplicado: 1 de 1 mudança.')
    expect(w.text()).toContain('A descrição e o ícone ficam no cadastro do fluxo: o Desfazer não os reverte.')
    // F03 (revisão 11/12): a descrição do item repetia o quadro "Dados do fluxo"; no cartão vale só ele + a dica
    expect(w.text()).not.toContain('Preenche o ícone do fluxo.')
    expect(w.text()).toContain('Só preenche o que está vazio.')
    expect(btn(w, 'Desfazer o que o agente aplicou').exists()).toBe(false)
    expect(btn(w, 'Ver no histórico').exists()).toBe(false)
  })
})

describe('gaveta do agente: dados pessoais no pedido (F04, boards 15 e 16)', () => {
  const personal = (status: 409 | 422) => new ApiError({
    title: 'Dados pessoais no pedido', status, code: status === 409 ? 'ai_prompt_personal_data' : 'ai_prompt_personal_data_blocked',
    detail: 'Este pedido parece ter dados pessoais.', types: [{ type: 'cpf', count: 1 }, { type: 'email', count: 2 }],
  })
  const field = (w: ReturnType<typeof mount>) => w.find('textarea').element as HTMLTextAreaElement

  it('409: aviso com tipos e contagens, nunca o valor; "Voltar e editar" mantém o texto e volta ao campo', async () => {
    const { w } = await render()
    const text = 'Confira o CPF 529.982.247-25 e avise ana@exemplo.com e bia@exemplo.com'
    await w.find('textarea').setValue(text)
    api.ask.mockRejectedValueOnce(personal(409))
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    const alert = w.find('[data-testid="personal-data"]')
    expect(alert.attributes('role')).toBe('alert')
    expect(alert.classes()).toContain('warn')
    expect(alert.text()).toContain('Este pedido parece ter dados pessoais.')
    expect(alert.text()).toContain('Encontrei: CPF (1) e e-mail (2).')
    expect(alert.text()).toContain('Se enviar, o pedido vai como está escrito para Anthropic (Claude).')
    expect(alert.text()).not.toContain('529.982.247-25')
    expect(alert.text()).not.toContain('ana@exemplo.com')
    expect(w.find('.ag-dfoot .ag-banner.err').exists()).toBe(false)
    expect(document.activeElement?.textContent).toContain('Voltar e editar')
    await btn(w, 'Voltar e editar').trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="personal-data"]').exists()).toBe(false)
    expect(field(w).value).toBe(text)
    expect(document.activeElement).toBe(field(w))
  })

  it('"Enviar mesmo assim" reenvia o mesmo pedido com confirmPersonalData e limpa o campo', async () => {
    const { w } = await render()
    await w.find('textarea').setValue('Avise ana@exemplo.com')
    api.ask.mockRejectedValueOnce(personal(409)).mockResolvedValueOnce(conv({ id: 'c9', status: 'preparing', prompt: 'Avise ana@exemplo.com' }))
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    await btn(w, 'Enviar mesmo assim').trigger('click')
    await flushPromises()
    expect(api.ask).toHaveBeenCalledTimes(2)
    expect(api.ask.mock.calls[1][1]).toEqual({ prompt: 'Avise ana@exemplo.com', confirmPersonalData: true })
    expect(field(w).value).toBe('')
    expect(w.find('[data-testid="personal-data"]').exists()).toBe(false)
  })

  it('vale para "Pedir ajuste": o reenvio mantém o ajuste', async () => {
    const { w } = await render({ threads: [withProposal()] })
    await btn(w, 'Pedir ajuste').trigger('click')
    await w.find('textarea').setValue('Use o CPF 529.982.247-25')
    api.ask.mockRejectedValueOnce(personal(409)).mockResolvedValueOnce(conv({ id: 'c2', status: 'preparing' }))
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    await btn(w, 'Enviar mesmo assim').trigger('click')
    await flushPromises()
    expect(api.ask.mock.calls[1][1]).toEqual({ prompt: 'Use o CPF 529.982.247-25', adjustmentToConversationId: 'c1', confirmPersonalData: true })
  })

  it('mudar o texto avisado tira o aviso', async () => {
    const { w } = await render()
    await w.find('textarea').setValue('CPF 529.982.247-25')
    api.ask.mockRejectedValueOnce(personal(409))
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    await w.find('textarea').setValue('Confira o CPF do fornecedor')
    await flushPromises()
    expect(w.find('[data-testid="personal-data"]').exists()).toBe(false)
  })

  it('422: a organização bloqueia; só "Voltar e editar", sem opção de enviar e sem apagar o texto', async () => {
    const { w } = await render()
    await w.find('textarea').setValue('CPF 529.982.247-25')
    api.ask.mockRejectedValueOnce(personal(422))
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    const alert = w.find('[data-testid="personal-data"]')
    expect(alert.classes()).toContain('err')
    expect(alert.text()).toContain('A organização não permite dados pessoais no pedido.')
    expect(alert.text()).toContain('Tire esses dados do texto e envie de novo.')
    expect(alert.text()).toContain('Nada foi enviado e o pedido não gastou o limite do dia.')
    expect(btn(w, 'Enviar mesmo assim').exists()).toBe(false)
    expect(btn(w, 'Voltar e editar').exists()).toBe(true)
    expect(field(w).value).toBe('CPF 529.982.247-25')
  })
})

describe('gaveta do agente: pedido preenchido pela validação (F04, board 17c)', () => {
  it('preenche o campo, mostra a etapa e o tipo do problema e não envia nada', async () => {
    const { w } = await render()
    const text = 'Por que a validação acusa isto? “A etapa “Conferência” não tem caminho para o Fim.” Explique o que está errado e diga o que eu preciso corrigir.'
    chat.prefill.value = { text, stageName: 'Conferência', severity: 'error' }
    await flushPromises()
    expect((w.find('textarea').element as HTMLTextAreaElement).value).toBe(text)
    const info = w.find('[data-testid="prefilled"]')
    expect(info.text()).toContain('Pedido preenchido a partir da validação. Revise o texto e clique em Enviar. Nada foi enviado ainda.')
    expect(info.text()).toContain('Etapa: Conferência')
    expect(info.text()).toContain('Problema: erro')
    expect(api.ask).not.toHaveBeenCalled()
    expect(chat.prefill.value).toBeNull()
    expect(document.activeElement).toBe(w.find('textarea').element)
  })

  it('com conversas na gaveta o aviso fica no fim, e some ao enviar', async () => {
    const { w } = await render({ threads: [conv({ status: 'text_only', responseText: 'Resposta antiga.' })] })
    chat.prefill.value = { text: 'Por que a validação acusa isto?', stageName: null, severity: 'warning' }
    await flushPromises()
    const body = w.find('.ag-dbody').element
    expect(body.lastElementChild?.getAttribute('data-testid')).toBe('prefilled')
    expect(w.find('[data-testid="prefilled"]').text()).toContain('Problema: aviso')
    expect(w.find('[data-testid="prefilled"]').text()).not.toContain('Etapa:')
    api.ask.mockResolvedValue(conv({ id: 'c3', status: 'preparing', prompt: 'Por que a validação acusa isto?', createdAt: '2026-11-17T14:40:00Z' }))
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="prefilled"]').exists()).toBe(false)
  })
})

describe('Novo fluxo com o agente: estados de erro (board 14)', () => {
  const novo = (over: Partial<AiConversation> = {}) => conv({ origin: 'new_flow', prompt: 'Compra emergencial: o solicitante descreve o item', ...over })
  const semCota = () => av({ reason: 'daily_limit_reached', available: false, usedToday: 30, remainingToday: 0 })

  it('1 · limite do dia com o fluxo novo ainda em branco', async () => {
    const { w } = await render({ availability: semCota(), threads: [novo({ status: 'provider_unavailable', errorCode: 'timeout' })] })
    expect(w.get('[data-testid="limit-new-flow"]').text()).toBe('Você usou os 30 pedidos de hoje. O fluxo foi criado em branco. Volte amanhã para pedir ao agente, ou monte o fluxo à mão agora.')
    expect(w.text()).not.toContain('a partir da meia-noite')
  })
  it('1 · limite do dia depois de aplicar a proposta do fluxo novo volta ao texto comum', async () => {
    const aplicada = novo({ status: 'applied', proposal: { baseRevision: 1, summary: '', items } as never, applied: { at: '2026-12-10T14:36:00Z', itemIds: ['i1'], skippedItemIds: [], historyEntryId: 'h1', validation: { valid: true, problems: [] } } })
    const { w } = await render({ availability: semCota(), threads: [aplicada] })
    expect(w.find('[data-testid="limit-new-flow"]').exists()).toBe(false)
    expect(w.text()).toContain('Volte amanhã, a partir da meia-noite.')
  })
  it('1 · limite do dia fora do fluxo novo mantém o texto comum', async () => {
    const { w } = await render({ availability: semCota(), threads: [conv({ status: 'text_only', responseText: 'Explicação' })] })
    expect(w.find('[data-testid="limit-new-flow"]').exists()).toBe(false)
    expect(w.text()).toContain('Volte amanhã, a partir da meia-noite.')
  })
  it('2 · provedor indisponível diz que o fluxo continua em branco', async () => {
    const { w } = await render({ threads: [novo({ status: 'provider_unavailable', errorCode: 'timeout' })] })
    expect(w.get('.ag-banner.err').text()).toBe('Não consegui falar com o provedor. O serviço da Anthropic não respondeu (timeout). O fluxo continua em branco, e esta tentativa não conta no limite do dia.')
    expect(btn(w, 'Tentar de novo').exists()).toBe(true)
  })
  it('2 · provedor indisponível fora do fluxo novo mantém o pedido', async () => {
    const { w } = await render({ threads: [conv({ status: 'provider_unavailable', errorCode: 'timeout' })] })
    expect(w.get('.ag-banner.err').text()).toContain('Seu pedido foi mantido e esta tentativa não conta no limite do dia.')
    expect(w.text()).not.toContain('continua em branco')
  })
  it('proposta recusada no fluxo novo: nada aplicado e o fluxo em branco', async () => {
    const { w } = await render({ threads: [novo({ status: 'invalid', errorCode: 'invalid_proposal', responseText: 'o campo “Valor” usa um tipo que não existe.' })] })
    expect(w.get('.ag-banner.err').text()).toContain('Nada foi aplicado e o fluxo continua em branco.')
    expect(w.text()).not.toContain('o rascunho continua como estava')
    expect(btn(w, 'Reescrever o pedido').exists()).toBe(true)
  })
  it('6 · cancelado no fluxo novo: “Você cancelou.” e “Pedir de novo” secundário', async () => {
    const { w } = await render({ threads: [novo({ status: 'cancelled' })] })
    expect(w.get('.ag-banner.info').text()).toBe('Você cancelou. Nada foi aplicado e o fluxo continua em branco.')
    const pedir = w.findAll('button').find((b) => b.text() === 'Pedir de novo')!
    expect(pedir.classes()).not.toContain('primary')
    expect(w.text()).not.toContain('Pedido cancelado.')
  })
  it('6 · cancelado fora do fluxo novo mantém a frase curta, sem “Pedir de novo”', async () => {
    const { w } = await render({ threads: [conv({ status: 'cancelled' })] })
    expect(w.text()).toContain('Pedido cancelado. Esta tentativa não conta no limite do dia.')
    expect(btn(w, 'Pedir de novo').exists()).toBe(false)
  })
})

describe('gaveta do agente: conversa em fio (F05, boards 01 a 06)', () => {
  const hour = 3600_000
  const ago = (h: number) => new Date(Date.now() - h * hour).toISOString()
  const turn = (n: number, over: Partial<AiConversation> = {}): AiConversation =>
    conv({ threadId: 'tA', turn: n, ...over })
  const itens2 = (items as unknown[]).slice(0, 2) as never

  it('board 01: turnos antigos recolhidos com pedido e resultado; o último fica aberto; nota da memória', async () => {
    const { w } = await render({ threads: [
      turn(1, { id: 'c1', prompt: 'Depois da análise, inclua a aprovação do gestor imediato.', status: 'applied', createdAt: ago(3), applied: { at: ago(3), itemIds: ['i1'], skippedItemIds: [], historyEntryId: 'h1', validation: { valid: true, problems: [] } }, proposal: { baseRevision: 1, summary: '', items: itens2 } }),
      turn(2, { id: 'c2', prompt: 'Se o valor passar de R$ 5.000, envie também ao Financeiro.', status: 'discarded', createdAt: ago(2), proposal: { baseRevision: 1, summary: '', items: itens2 } }),
      turn(3, { id: 'c3', prompt: 'Use o prazo de 2 dias úteis nas duas aprovações.', status: 'proposal', createdAt: ago(1), proposal: { baseRevision: 2, summary: '1', items: [items[0]] as never } }),
    ] })
    const turns = w.findAll('.ag-turn')
    expect(turns).toHaveLength(2)
    expect(turns[0].text()).toContain('Pedido 1')
    expect(turns[0].text()).toContain('Depois da análise, inclua a aprovação do gestor imediato.')
    expect(turns[0].text()).toContain('Propôs 2 mudanças · aplicadas')
    expect(turns[1].text()).toContain('Pedido 2')
    expect(turns[1].text()).toContain('Propôs 2 mudanças · descartada')
    expect(turns[1].attributes('aria-expanded')).toBe('false')
    expect(w.text()).toContain('Montei uma proposta com 1 mudança.')
    expect(w.text()).toContain('O agente lembra dos últimos 6 pedidos desta conversa. Outra conversa começa do zero.')
    expect(w.find('button.tm-btn.ghost[aria-pressed="false"]').text()).toContain('Conversas')
    await turns[1].trigger('click')
    await flushPromises()
    expect(w.findAll('.ag-turn')).toHaveLength(1)
    expect(w.text()).toContain('Proposta descartada. Nada foi aplicado.')
  })

  it('board 01b: "Conversas deste rascunho" lista os fios com Em andamento e Retomar', async () => {
    const { w } = await render({ threads: [
      turn(1, { id: 'c1', prompt: 'Depois da análise, inclua a aprovação do gestor imediato.', status: 'applied', createdAt: ago(3), applied: { at: ago(3), itemIds: ['i1'], skippedItemIds: [], historyEntryId: 'h1', validation: { valid: true, problems: [] } }, proposal: { baseRevision: 1, summary: '', items: itens2 } }),
      turn(2, { id: 'c2', prompt: 'Use o prazo de 2 dias úteis.', status: 'proposal', createdAt: ago(1), proposal: { baseRevision: 2, summary: '1', items: [items[0]] as never } }),
      conv({ id: 'c9', threadId: 'tB', turn: 1, prompt: 'Renomeie as etapas para o padrão da área', status: 'text_only', responseText: 'Feito.', createdAt: ago(30) }),
    ] })
    await btn(w, 'Conversas').trigger('click')
    await flushPromises()
    const panel = w.find('.ag-conv')
    expect(panel.text()).toContain('Conversas deste rascunho')
    expect(panel.text()).toContain('2 pedidos · hoje,')
    expect(panel.text()).toContain('1 pedido · ontem,')
    expect(panel.text()).toContain('Só as suas 50 conversas mais recentes neste rascunho.')
    expect(panel.find('.tm-pill').text()).toBe('Em andamento')
    expect(chat.currentThread.value).toBe('tA')
    const ta = w.find<HTMLTextAreaElement>('textarea')
    expect(ta.element.disabled).toBe(true)
    expect(ta.attributes('placeholder')).toBe('Escolha uma conversa para retomar…')
    await btn(w, 'Retomar').trigger('click')
    await flushPromises()
    expect(chat.currentThread.value).toBe('tB')
    expect(chat.visible.value).toHaveLength(1)
    expect(w.find('.ag-conv').exists()).toBe(false)
    expect(ta.element.disabled).toBe(false)
  })

  it('board 01b: "Voltar à conversa" fecha o painel', async () => {
    const { w } = await render({ threads: [turn(1, { id: 'c1', status: 'text_only', responseText: 'Resposta.', createdAt: ago(1) })] })
    await btn(w, 'Conversas').trigger('click')
    await flushPromises()
    expect(w.find('.ag-conv').exists()).toBe(true)
    await btn(w, 'Voltar à conversa').trigger('click')
    await flushPromises()
    expect(w.find('.ag-conv').exists()).toBe(false)
  })

  it('board 02a: só perguntas — chips preenchem o campo, "Assuma o que achar melhor" envia a frase', async () => {
    const { w } = await render({ threads: [turn(1, { id: 'c1', status: 'text_only', responseText: 'Antes de montar, preciso de algumas respostas.', questions: ['Quem aprova a compra emergencial: o gestor de quem abriu ou o grupo Compras?', 'A nota fiscal é obrigatória na abertura?'], createdAt: ago(1) })] })
    const q = w.find('.ag-q')
    expect(q.find('.cap').text()).toBe('Perguntas do agente')
    expect(q.attributes('aria-live')).toBe('polite')
    expect(w.text()).not.toContain('Resposta só em texto')
    expect(btn(w, 'Propor a correção').exists()).toBe(false)
    expect(w.text()).toContain('Aguardando a sua resposta.')
    expect(w.find('textarea').attributes('placeholder')).toBe('Responda ou peça outra coisa…')
    await q.findAll('button')[0].trigger('click')
    expect((w.find('textarea').element as HTMLTextAreaElement).value).toBe('Quem aprova a compra emergencial: o gestor de quem abriu ou o grupo Compras?')
    expect(api.ask).not.toHaveBeenCalled()
    api.ask.mockResolvedValue(conv({ id: 'c2', status: 'preparing', prompt: 'Assuma o que achar melhor' }))
    await btn(w, 'Assuma o que achar melhor').trigger('click')
    await flushPromises()
    expect(api.ask).toHaveBeenCalledWith(BASE, { prompt: 'Assuma o que achar melhor', threadId: 'tA' })
  })

  it('board 02b: proposta e perguntas no mesmo turno; as perguntas não são obrigatórias', async () => {
    const { w } = await render({ threads: [turn(1, { id: 'c1', status: 'proposal', createdAt: ago(1), proposal: { baseRevision: 2, summary: '2', items: itens2 }, questions: ['A nota fiscal é obrigatória na abertura?', 'Existe um limite de valor para a compra emergencial?'] })] })
    expect(w.text()).toContain('Montei uma proposta com 2 mudanças.')
    const q = w.find('.ag-q')
    expect(q.find('.cap').text()).toBe('Perguntas em aberto')
    expect(q.text()).toContain('Responder gera uma nova proposta; esta continua valendo até você decidir.')
    expect(w.find('textarea').attributes('placeholder')).toBe('Responda ou peça um ajuste…')
    expect(w.text()).not.toContain('Aguardando a sua resposta.')
    expect(btn(w, 'Aplicar selecionadas (2)').exists()).toBe(true)
  })

  it('board 03a: o modo Perguntar manda mode explain e a resposta só de texto mostra o seletor', async () => {
    const { w } = await render()
    const seg = w.find('.ag-seg')
    expect(seg.text()).toContain('Pedir mudança')
    expect(seg.text()).toContain('Perguntar')
    await seg.findAll('button')[1].trigger('click')
    expect(seg.findAll('button')[1].attributes('aria-pressed')).toBe('true')
    expect(w.find('textarea').attributes('placeholder')).toBe('Pergunte sobre este fluxo…')
    api.ask.mockResolvedValue(conv({ id: 'c2', status: 'text_only', responseText: 'A etapa Aprovação do gestor envia a solicitação ao gestor de quem abriu.' }))
    await w.find('textarea').setValue('O que a etapa “Aprovação do gestor” faz?')
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    expect(api.ask).toHaveBeenCalledWith(BASE, { prompt: 'O que a etapa “Aprovação do gestor” faz?', mode: 'explain' })
    expect(w.text()).toContain('Resposta só em texto. Nada para aplicar.')
    await btn(w, 'Pedir mudança').trigger('click')
    await flushPromises()
    expect(w.find('textarea').attributes('placeholder')).toBe('Peça um ajuste ou outra mudança…')
  })

  it('board 03b: versão publicada fica só em Perguntar, com o aviso e o cabeçalho v3 publicada', async () => {
    const { w } = await render({ availability: av({ available: false, reason: 'published_read_only', explainAvailable: true }), props: { versionStatus: 'published' } })
    expect(w.text()).toContain('v2 publicada')
    expect(w.get('.ag-dfoot .ag-banner.info').text()).toBe('Esta versão está publicada e não pode ser alterada. Você pode perguntar sobre ela; para mudar, crie um rascunho.')
    const pedir = segButton(w, 'Pedir mudança')
    expect(pedir.attributes('disabled')).toBeDefined()
    expect(segButton(w, 'Perguntar').attributes('aria-pressed')).toBe('true')
    expect(w.find('textarea').attributes('placeholder')).toBe('Pergunte sobre esta versão…')
    // F05 (revisão 11/12): o convite do fio vazio fala de pergunta na versão publicada
    expect(w.find('.ag-empty').text()).toContain('O que você quer saber sobre este fluxo?')
    expect(w.find('.ag-empty').text()).toContain('O agente responde com base nesta versão publicada (v2), sem alterá-la.')
    expect(w.text()).toContain('O que a etapa de aprovação do gestor faz?')
    api.ask.mockResolvedValue(conv({ id: 'c2', status: 'text_only', responseText: 'Explicação.' }))
    await w.find('textarea').setValue('Quem aprova uma compra acima de R$ 5.000?')
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    expect(api.ask).toHaveBeenCalledWith(BASE, { prompt: 'Quem aprova uma compra acima de R$ 5.000?', mode: 'explain' })
  })

  it('board 03c: rascunho de outra pessoa mostra quem está com a edição e só pergunta', async () => {
    const { w } = await render({ availability: av({ available: false, reason: 'edit_locked', explainAvailable: true }), props: { holderName: 'Brunno da Cruz' } })
    expect(w.get('.ag-dfoot .ag-banner.info').text()).toBe('Brunno da Cruz está com a edição deste rascunho. Você pode perguntar; só ele pode pedir mudanças.')
    expect(segButton(w, 'Pedir mudança').attributes('disabled')).toBeDefined()
    expect(w.find('textarea').attributes('placeholder')).toBe('Pergunte sobre este rascunho…')
    // F05 (revisão 11/12): convite de pergunta com o rodapé do rascunho
    expect(w.find('.ag-empty').text()).toContain('O que você quer saber sobre este fluxo?')
    expect(w.find('.ag-empty').text()).toContain('O agente responde com base neste rascunho (v2), sem alterá-lo.')
  })

  it('fio vazio no modo Perguntar do próprio rascunho: o convite fala de pergunta e volta ao de mudança (revisão 11/12)', async () => {
    const { w } = await render()
    await segButton(w, 'Perguntar').trigger('click')
    const empty = w.find('.ag-empty')
    expect(empty.text()).toContain('O que você quer saber sobre este fluxo?')
    expect(empty.text()).toContain('O agente responde em texto, com base no que está registrado no fluxo; nada é alterado.')
    expect(empty.text()).toContain('O agente responde com base neste rascunho (v2), sem alterá-lo.')
    expect(w.text()).toContain('Quem aprova uma compra acima de R$ 5.000?')
    await segButton(w, 'Pedir mudança').trigger('click')
    expect(w.find('.ag-empty').text()).toContain('O que você quer mudar neste fluxo?')
    expect(w.find('.ag-empty').text()).toContain('O agente propõe as mudanças e você escolhe o que aplicar.')
  })

  it('board 04a: o foco vira etiqueta removível e vai no pedido; o modo volta ao pedir mudança', async () => {
    const { w } = await render()
    chat.focus.value = { stageKey: 's1', stageLabel: 'Análise do comprador' }
    await flushPromises()
    const tag = w.find('.ag-focus')
    expect(tag.text()).toContain('Foco: etapa “Análise do comprador”')
    expect(w.find('textarea').attributes('placeholder')).toBe('Pergunte ou peça uma mudança nesta etapa…')
    expect(chat.focus.value).toEqual({ stageKey: 's1', stageLabel: 'Análise do comprador' })
    await tag.get('button[aria-label="Remover o foco"]').trigger('click')
    await flushPromises()
    expect(chat.focus.value).toBeNull()
    expect(w.find('.ag-focus').exists()).toBe(false)
    chat.focus.value = { stageKey: 's1', stageLabel: 'Análise do comprador' }
    api.ask.mockResolvedValue(conv({ id: 'c2', status: 'preparing', prompt: 'Esta etapa precisa de formulário?' }))
    await w.find('textarea').setValue('Esta etapa precisa de formulário?')
    await btn(w, 'Enviar').trigger('click')
    await flushPromises()
    expect(api.ask).toHaveBeenCalledWith(BASE, { prompt: 'Esta etapa precisa de formulário?', focus: { stageKey: 's1' } })
  })

  it('board 05: autocorreção é nota discreta com o resumo do servidor, sem ação', async () => {
    const { w } = await render({ threads: [turn(1, { id: 'c1', status: 'proposal', createdAt: ago(1), corrected: true, correction: { reason: 'new_errors', summary: 'A primeira resposta citava a etapa “Conferência final”, que não existe; o agente usou “Conferência”.' }, proposal: { baseRevision: 1, summary: '1', items: [items[0]] as never } })] })
    const corr = w.find('.ag-corr')
    expect(corr.attributes('role')).toBe('status')
    expect(corr.text()).toBe('O agente corrigiu a própria resposta. A primeira resposta citava a etapa “Conferência final”, que não existe; o agente usou “Conferência”.')
  })

  it('board 06: context_too_large aponta etapa ou pede por partes, sem gastar o limite', async () => {
    const { w } = await render({ threads: [turn(1, { id: 'c1', status: 'invalid', errorCode: 'context_too_large', prompt: 'Monte o fluxo completo de compras, com todas as etapas, formulários e regras.', createdAt: ago(1) })] })
    const banner = w.get('.ag-banner.warn')
    expect(banner.text()).toBe('O fluxo é grande demais para um único pedido. Aponte uma etapa ou peça por partes. Nada foi aplicado e este pedido não conta no limite do dia.')
    expect(btn(w, 'Tentar de novo').exists()).toBe(false)
    await btn(w, 'Apontar uma etapa').trigger('click')
    expect(chat.picking.value).toBe(true)
    await btn(w, 'Pedir por partes').trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(w.find('textarea').element)
  })

  it('board 06: recusa depois da autocorreção explica a tentativa', async () => {
    const { w } = await render({ threads: [turn(1, { id: 'c1', status: 'invalid', errorCode: 'invalid_proposal', corrected: true, responseText: 'a etapa “Conferência final” não existe.', createdAt: ago(1) })] })
    expect(w.get('.ag-banner.err').text()).toContain('O agente sugeriu algo que o BPM não aceita. Ele tentou corrigir a resposta uma vez e não conseguiu. Nada foi aplicado e o rascunho continua como estava.')
  })
})

describe('gaveta do agente: preferências e aplicação automática (F07, boards 17 e 18)', () => {
  const ago = (h: number) => new Date(Date.now() - h * 3600_000).toISOString()
  it('board 17: abre as preferências, mostra o modo de hoje e troca para "Nunca aplicar sozinho"', async () => {
    const { w } = await render({ availability: av({ applyMode: 'auto_low_risk' }) })
    await btn(w, 'Preferências').trigger('click')
    await flushPromises()
    const pop = w.find('.ag-prefs')
    expect(pop.attributes('role')).toBe('dialog')
    expect(pop.text()).toContain('Preferências do agente')
    const radios = pop.findAll('input[type="radio"]')
    expect(radios).toHaveLength(2)
    expect((radios[0].element as HTMLInputElement).checked).toBe(true)
    expect(pop.text()).toContain('Hoje: aplicar sozinho o que for só texto.')
    expect(pop.text()).toContain('Para você, o agente aplica sozinho o que for só texto.')
    await radios[1].setValue(true)
    await flushPromises()
    expect(api.savePreferences).toHaveBeenCalledWith({ autoApply: 'never' })
    expect(chat.prefsAutoApply.value).toBe('never')
    expect((radios[1].element as HTMLInputElement).checked).toBe(true)
  })

  it('board 17c: a organização exige confirmação — o painel não tem o que escolher', async () => {
    const { w } = await render({ availability: av({ applyMode: 'confirm' }) })
    await btn(w, 'Preferências').trigger('click')
    await flushPromises()
    const pop = w.find('.ag-prefs')
    expect(pop.text()).toContain('A organização exige confirmação em toda proposta. Aqui não há o que escolher.')
    expect(pop.findAll('input[type="radio"]')).toHaveLength(0)
    expect(pop.text()).toContain('Para você, o agente nunca aplica sozinho.')
  })

  it('board 18: aplicada automaticamente tem Desfazer, Ver no histórico e a nota de preferências', async () => {
    const c = conv({
      id: 'c1', status: 'applied', autoApplied: true, prompt: 'Renomeie o campo “Telefone” para “Telefone de contato”.', createdAt: ago(1),
      responseText: 'Mudou o rótulo do campo “Telefone” para “Telefone de contato”.',
      proposal: { baseRevision: 1, summary: '', items: [{ id: 'f1', type: 'form_field', change: 'changed', label: 'Telefone', description: '', selected: true, preview: { stageKey: 's1', field: { key: 't', label: 'Telefone', type: 'text', required: false } } }] as never },
      applied: { at: ago(1), itemIds: ['f1'], skippedItemIds: [], historyEntryId: 'h1', validation: { valid: true, problems: [] } },
    })
    const { w, emitted } = await render({ threads: [c] })
    const ok = w.get('.ag-banner.ok')
    expect(ok.text()).toContain('Aplicado automaticamente. Mudou o rótulo do campo “Telefone” para “Telefone de contato”.')
    expect(ok.text()).toContain('Desfazer')
    expect(w.text()).toContain('Só texto é aplicado sozinho. Para mudar isso, use Preferências.')
    expect(btn(w, 'Aplicar selecionadas').exists()).toBe(false)
    expect(w.findAll('button').map((b) => b.text())).toContain('Ver no histórico')
    api.undo.mockResolvedValue({ version: { id: 'v' } })
    await btn(w, 'Desfazer').trigger('click')
    await flushPromises()
    expect(api.undo).toHaveBeenCalledWith(BASE, 'h1')
    expect(emitted.undone).toHaveLength(1)
    expect(w.get('.ag-banner.info').text()).toMatch(/Aplicação automática desfeita às \d{2}:\d{2}\. O rascunho voltou ao que era antes\./)
  })

  it('board 17b: "Hoje:" mostra o modo da ORGANIZAÇÃO mesmo com "nunca" (organizationApplyMode)', async () => {
    const { w } = await render({ availability: av({ applyMode: 'confirm' }) })
    api.preferences.mockResolvedValue({ autoApply: 'never', organizationApplyMode: 'auto_low_risk' })

    await btn(w, 'Preferências').trigger('click')
    await flushPromises()
    const pop = w.find('.ag-prefs')
    expect(pop.findAll('input[type="radio"]')).toHaveLength(2)
    expect((pop.findAll('input[type="radio"]')[1].element as HTMLInputElement).checked).toBe(true)
    expect(pop.text()).toContain('Hoje: aplicar sozinho o que for só texto.')
    expect(pop.text()).toContain('Para você, o agente nunca aplica sozinho.')
  })

  it('board 17c: organização "confirm" mostra só o aviso, qualquer que seja a preferência', async () => {
    const { w } = await render({ availability: av({ applyMode: 'confirm' }) })
    api.preferences.mockResolvedValue({ autoApply: 'never', organizationApplyMode: 'confirm' })

    await btn(w, 'Preferências').trigger('click')
    await flushPromises()
    const pop = w.find('.ag-prefs')
    expect(pop.text()).toContain('Aqui não há o que escolher.')
    expect(pop.findAll('input[type="radio"]')).toHaveLength(0)
  })
})

describe('gaveta do agente: textos do Designer (resumos dos turnos, "Nova", chip do 02b)', () => {
  const ago = (h: number) => new Date(Date.now() - h * 3600_000).toISOString()
  const last = conv({ id: 'z', threadId: 'tS', turn: 9, status: 'text_only', responseText: 'ok', createdAt: ago(0.1) })
  const sum = async (over: Partial<AiConversation>) => {
    const { w } = await render({ threads: [conv({ id: 'a', threadId: 'tS', turn: 1, createdAt: ago(1), ...over }), last] })
    return w.findAll('.ag-turn')[0].find('.res').text()
  }
  it('resumo de cada estado', async () => {
    expect(await sum({ status: 'text_only', responseText: 'x', questions: ['a?'] })).toBe('Fez 1 pergunta')
    expect(await sum({ status: 'text_only', responseText: 'x', questions: ['a?', 'b?'] })).toBe('Fez 2 perguntas')
    expect(await sum({ status: 'text_only', responseText: 'x' })).toBe('Respondeu, sem propor mudanças')
    expect(await sum({ status: 'unsupported' })).toBe('Não atendeu o pedido')
    expect(await sum({ status: 'invalid' })).toBe('Proposta recusada pelo BPM')
    expect(await sum({ status: 'invalid', errorCode: 'context_too_large' })).toBe('Fluxo grande demais para um pedido')
    expect(await sum({ status: 'provider_unavailable' })).toBe('Sem resposta do provedor')
    expect(await sum({ status: 'limit_reached' })).toBe('O provedor pediu para esperar')
    expect(await sum({ status: 'cancelled' })).toBe('Cancelado')
    expect(await sum({ status: 'applied', autoApplied: true, proposal: { baseRevision: 1, summary: '', items: [items[0]] as never } })).toBe('Propôs 1 mudança · aplicada automaticamente')
    expect(await sum({ status: 'applied', proposal: { baseRevision: 1, summary: '', items: (items as unknown[]).slice(0, 2) as never } })).toBe('Propôs 2 mudanças · aplicadas')
  })
  it('cabeçalho diz "Nova" com nome acessível completo', async () => {
    const { w } = await render({ threads: [last] })
    const b = w.findAll('button').find((x) => x.text() === 'Nova')!
    expect(b.attributes('aria-label')).toBe('Nova conversa')
    expect(b.attributes('title')).toBe('Nova conversa')
  })
  it('board 02b: sem o chip "Assuma o que achar melhor"', async () => {
    const { w } = await render({ threads: [conv({ id: 'p', threadId: 'tS', turn: 1, status: 'proposal', createdAt: ago(1), proposal: { baseRevision: 2, summary: '1', items: [items[0]] as never }, questions: ['A nota é obrigatória?'] })] })
    expect(w.find('.ag-q').exists()).toBe(true)
    expect(btn(w, 'Assuma o que achar melhor').exists()).toBe(false)
  })
})

const segButton = (w: ReturnType<typeof mount>, text: string) => w.findAll('.ag-seg button').find((b) => b.text() === text) ?? ({ attributes: () => ({}) as Record<string, string>, trigger: async () => { throw new Error(`segmento "${text}" não existe`) } } as never)

