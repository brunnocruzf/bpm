import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import type { AiConversation, Stage, Version } from '@/api/types'
import { agentButtonState } from '@/composables/aiAgent'
import AgentButton from './AgentButton.vue'
import ProposalDiagram from './ProposalDiagram.vue'
import ProposalFormPreview from './ProposalFormPreview.vue'

vi.mock('@/stores/session', () => ({ useSession: () => ({ groupName: (k: string) => k, can: () => true }) }))

const stage = (key: string, name: string, type: Stage['type'], lane: string | null, position: number, to: string[] = []): Stage => ({
  id: key, key, elementId: key, name, type, lane, position, description: null, config: {}, form: type === 'user_task' ? { id: key, formKey: `f_${key}`, title: name, status: 'draft', fieldCount: 1 } : null, incomingCount: 0,
  outgoing: to.map((t, i) => ({ id: `${key}${i}`, elementId: `${key}${i}`, target: t, targetName: t, condition: null, conditionText: '', isDefault: false, label: null })),
})
const version = { catalog: { name: 'Item Reprovado' }, stages: [stage('ini', 'Início', 'start', null, 0, ['s1']), stage('s1', 'Análise prévia', 'user_task', 'PPCPM', 1, ['fim']), stage('fim', 'Fim', 'end', null, 2)] } as unknown as Version
const conversation = {
  id: 'c1', status: 'proposal', createdAt: '2026-11-17T14:31:00Z', updatedAt: '2026-11-17T14:31:00Z',
  proposal: {
    baseRevision: 14, summary: '3', items: [
      { id: 'i1', type: 'stage', change: 'new', label: 'Aprovação do gestor', description: '', selected: true, preview: { stageKey: 'new:1', name: 'Aprovação do gestor', kind: 'human_task', afterStageKey: 's1' } },
      { id: 'i2', type: 'form_field', change: 'new', label: 'Valor estimado (R$)', description: '', selected: true, preview: { stageKey: 's1', stageName: 'Análise prévia', field: { key: 'valor', label: 'Valor estimado (R$)', type: 'number', required: true } } },
      { id: 'i3', type: 'route', change: 'removed', label: 'Análise → Fim', description: '', selected: true, preview: { fromKey: 's1', toKey: 'fim' } },
    ],
  },
} as unknown as AiConversation

describe('botão Agente (componente)', () => {
  const state = (reason: Parameters<typeof agentButtonState>[0]) => agentButtonState(reason, { holderName: 'Brunno', canAdmin: true })
  it('desabilitado fica focável (aria-disabled) e não abre a gaveta; a dica é lida por leitor de tela', async () => {
    const w = mount(AgentButton, { props: { open: false, state: state({ available: false, reason: 'published_read_only', usedToday: 0, dailyLimit: 30, remainingToday: 30 }) }, global: { directives: { tooltip: {} } } })
    expect(w.find('button').attributes('aria-disabled')).toBe('true')
    expect(w.find('button').attributes('disabled')).toBeUndefined()
    expect(w.find('#ag-btn-tip').text()).toContain('O agente só trabalha no rascunho.')
    await w.find('button').trigger('click')
    expect(w.emitted('toggle')).toBeUndefined()
  })
  it('para quem administra, clicar no desligado leva a Configurações', async () => {
    const w = mount(AgentButton, { props: { open: false, state: state({ available: false, reason: 'organization_disabled', usedToday: 0, dailyLimit: 30, remainingToday: 30 }) }, global: { directives: { tooltip: {} } } })
    await w.find('button').trigger('click')
    expect(w.emitted('settings')).toHaveLength(1)
  })
  it('disponível abre; limite continua clicável com o selo; sem permissão não existe', async () => {
    const ok = mount(AgentButton, { props: { open: false, state: state({ available: true, reason: 'available', usedToday: 0, dailyLimit: 30, remainingToday: 30 }) }, global: { directives: { tooltip: {} } } })
    await ok.find('button').trigger('click')
    expect(ok.emitted('toggle')).toHaveLength(1)
    const limit = mount(AgentButton, { props: { open: false, state: state({ available: false, reason: 'daily_limit_reached', usedToday: 30, dailyLimit: 30, remainingToday: 0 }) }, global: { directives: { tooltip: {} } } })
    expect(limit.text()).toContain('limite')
    await limit.find('button').trigger('click')
    expect(limit.emitted('toggle')).toHaveLength(1)
    const none = mount(AgentButton, { props: { open: false, state: state({ available: false, reason: 'forbidden', usedToday: 0, dailyLimit: 30, remainingToday: 30 }) }, global: { directives: { tooltip: {} } } })
    expect(none.find('button').exists()).toBe(false)
  })
})

describe('pré-visualização no diagrama', () => {
  it.each(['service_task', 'timer'])('B04: desenha o símbolo de %s e os detalhes do item em foco', (kind) => {
    const p = { id: 'b04', type: 'stage', change: 'new', selected: true, label: 'Etapa de teste', description: '', preview: { stageKey: 'new:1', name: 'Etapa de teste', kind, afterStageKey: 's1', config: kind === 'timer' ? { timer: { mode: 'duration', duration: 'PT4H', text: 'Aguarda 4 horas' } } : { operation: { key: 'consulta', label: 'Consulta de fornecedor' } } } }
    const c = { ...conversation, proposal: { baseRevision: 0, summary: '', items: [p] } } as AiConversation
    const w = mount(ProposalDiagram, { props: { version, conversation: c, selected: ['b04'], focusId: 'b04' } })
    expect(w.find(`[aria-label="${kind === 'timer' ? 'Etapa de espera' : 'Etapa de integração'}"]`).exists()).toBe(true)
    expect(w.find('.pv-stage-detail').text()).toContain(kind === 'timer' ? 'Aguarda 4 horas' : 'Consulta de fornecedor')
  })
  it('mostra a faixa "Nada foi aplicado", a legenda e cada marca com cor e texto', () => {
    const w = mount(ProposalDiagram, { props: { version, conversation, selected: ['i1', 'i2', 'i3'], focusId: 'i1' } })
    expect(w.text()).toContain('Pré-visualização da proposta. Nada foi aplicado ao rascunho.')
    expect(w.text()).toContain('Item 1 selecionado na conversa.')
    expect(w.text()).toContain('Sair da pré-visualização')
    expect(w.text()).toContain('NOVA')
    expect(w.text()).toContain('REMOVIDA')
    expect(w.text()).toContain('ALTERADA')
    expect(w.text()).toContain('Legenda')
    const summary = w.findAll('ul.tm-sr-only li').map((l) => l.text())
    expect(summary).toContain('Etapa nova: Aprovação do gestor')
    expect(summary.some((l) => l.startsWith('Rota removida'))).toBe(true)
  })
  it('"Sair da pré-visualização" avisa quem usa; o rascunho recebido não é alterado', async () => {
    const before = JSON.stringify(version)
    const w = mount(ProposalDiagram, { props: { version, conversation, selected: ['i1'], focusId: null } })
    await w.find('button').trigger('click')
    expect(w.emitted('exit')).toHaveLength(1)
    expect(JSON.stringify(version)).toBe(before)
  })
})

describe('edição: rótulo de campo e nome de etapa', () => {
  const schemas = { f_s1: { components: [{ key: 'codigo', label: 'Código do fornecedor', type: 'textfield', validate: { required: false } }] } }
  const edits = {
    id: 'c2', status: 'proposal', createdAt: '2026-11-17T14:31:00Z', updatedAt: '2026-11-17T14:31:00Z',
    proposal: { baseRevision: 14, summary: '2', items: [
      { id: 'e1', type: 'form_field', change: 'changed', label: 'id do fornecedor', description: '', selected: true, pending: [], preview: { stageKey: 's1', stageName: 'Análise prévia', field: { key: 'codigo', label: 'id do fornecedor', type: 'textfield', required: false }, changes: ['label'], before: { label: 'Código do fornecedor' }, after: { label: 'id do fornecedor' } } },
      { id: 'e2', type: 'stage', change: 'changed', label: 'Análise prévia (revisada)', description: '', selected: true, pending: [], preview: { stageKey: 's1', name: 'Análise prévia (revisada)', kind: 'human_task', afterStageKey: null, assignee: null, changes: ['name'], before: { name: 'Análise prévia' }, after: { name: 'Análise prévia (revisada)' } } },
    ] },
  } as unknown as AiConversation

  it('formulário: mostra "antes → depois" do rótulo com texto (ALTERADO), e a etapa com o nome novo', () => {
    const w = mount(ProposalFormPreview, { props: { version, conversation: edits, selected: ['e1', 'e2'], focusId: 'e1', schemas } })
    expect(w.text()).toContain('ALTERADO')
    expect(w.find('.pf-diff').text()).toContain('Rótulo:')
    expect(w.find('.pf-old').text()).toBe('Código do fornecedor')
    expect(w.find('.pf-new').text()).toBe('id do fornecedor')
    expect(w.find('.pf-diff').text()).toContain('mudaria para')
    expect(w.find('.pf-list').text()).toContain('Análise prévia (revisada)')
    expect(w.find('.pf-list').text()).toContain('antes: Análise prévia')
    expect(w.text()).not.toContain('NOVO')
  })

  it('diagrama: etapa renomeada aparece com o nome novo, a marca ALTERADA e o nome de antes, sem etapa nova', () => {
    const w = mount(ProposalDiagram, { props: { version, conversation: edits, selected: ['e1', 'e2'], focusId: 'e2' } })
    expect(w.text()).toContain('ALTERADA')
    expect(w.text()).not.toContain('NOVA')
    expect(w.findAll('ul.tm-sr-only li').map((l) => l.text())).toContain('Etapa alterada: Análise prévia (revisada) (antes: Análise prévia)')
    expect(w.text()).toContain('antes: Análise prévia')
  })
})

describe('pré-visualização no formulário', () => {
  const schemas = { f_s1: { components: [{ key: 'codigo', label: 'Código do item', type: 'textfield', validate: { required: false } }] } }
  it('o campo novo aparece marcado ao lado dos existentes e as etapas novas entram na lista', () => {
    const w = mount(ProposalFormPreview, { props: { version, conversation, selected: ['i1', 'i2'], focusId: 'i2', schemas } })
    expect(w.text()).toContain('Pré-visualização da proposta. Nada foi aplicado ao rascunho.')
    expect(w.text()).toContain('Item 2 em foco.')
    expect(w.text()).toContain('Código do item')
    expect(w.text()).toContain('Valor estimado (R$)')
    expect(w.text()).toContain('NOVO')
    expect(w.text()).toContain('Aprovação do gestor')
    expect(w.text()).toContain('1 campo na proposta')
  })
})
