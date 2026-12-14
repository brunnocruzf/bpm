import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import type { AiProposalItem } from '@/api/types'
import AgentProposal from './AgentProposal.vue'
import StageProposalDetails from './StageProposalDetails.vue'
import { itemHeading } from '@/composables/aiAgent'

const stage = (preview: AiProposalItem['preview'], change: AiProposalItem['change'] = 'new'): AiProposalItem => ({ id: 's', type: 'stage', change, label: 'Etapa', description: '', selected: true, preview })
describe('B04: revisão de integração, espera e prazo', () => {
  it.each([
    ['service_task', { operation: { key: 'api:consulta', label: 'Consulta de fornecedor' } }, 'Etapa de integração nova', 'Consulta de fornecedor'],
    ['service_task', { operation: null }, 'Etapa de integração nova', 'Integração não escolhida'],
    ['timer', { timer: { mode: 'duration' as const, duration: 'PT4H', text: 'Aguarda 4 horas' } }, 'Etapa de espera nova', 'Aguarda 4 horas'],
    ['timer', { timer: { mode: 'date' as const, dateField: 'entrega', text: 'Aguarda até a data do campo “Data de entrega”' } }, 'Etapa de espera nova', 'Aguarda até a data do campo “Data de entrega”'],
  ])('%s mostra os textos de configuração enviados pelo servidor', (kind, config, heading, text) => {
    const item = stage({ kind, config, description: 'Descrição enviada pela API' })
    expect(itemHeading(item)).toBe(heading)
    const w = mount(StageProposalDetails, { props: { item } })
    expect(w.text()).toContain(text)
    expect(w.text()).toContain('Descrição enviada pela API')
    expect(w.text()).not.toContain('[object Object]')
  })
  it.each([null, { value: 3, unit: 'days' as const, text: '3 dias' }])('prazo mostra antes/depois e lembrete sem calcular texto (%j)', (before) => {
    const item = stage({ changes: ['sla'], before: { sla: before }, after: { sla: { value: 2, unit: 'business_days', text: '2 dias úteis', reminders: { enabled: true, beforePercent: 80, text: 'Lembrete aos 80% do prazo' } } } }, 'changed')
    expect(itemHeading(item)).toBe('Prazo alterado')
    const w = mount(StageProposalDetails, { props: { item } })
    expect(w.text()).toContain(before?.text ?? 'Sem prazo')
    expect(w.text()).toContain('2 dias úteis')
    expect(w.text()).toContain('Lembrete aos 80% do prazo')
  })
  it('item sem integração mantém a pendência visível antes de aplicar', () => {
    const item = { ...stage({ kind: 'service_task', config: { operation: null } }), pending: ['Selecione a integração executada pela etapa.'] }
    const w = mount(AgentProposal, { props: { conversation: { id: 'c', status: 'proposal', createdAt: '', updatedAt: '', proposal: { baseRevision: 0, summary: '', items: [item] } }, selected: ['s'] } })
    expect(w.find('.ag-pend').text()).toBe('Falta decidir: Selecione a integração executada pela etapa.')
    expect(w.text()).not.toContain('Integração não escolhida')
  })
  it('cartão não repete o que a frase do servidor já diz; o painel do diagrama mostra tudo', () => {
    const op = stage({ kind: 'service_task', config: { operation: { key: 'api:ax', label: 'AX: diário de transferência' } }, description: 'Consulta feita automaticamente pelo sistema.' })
    op.description = 'Etapa automática depois de “Análise”: AX: diário de transferência.'
    const card = mount(StageProposalDetails, { props: { item: op, card: true } })
    expect(card.text()).toBe('')
    const panel = mount(StageProposalDetails, { props: { item: op } })
    expect(panel.text()).toContain('AX: diário de transferência')
    expect(panel.text()).toContain('Consulta feita automaticamente pelo sistema.')
    const wait = stage({ kind: 'timer', config: { timer: { mode: 'duration', duration: 'P2D', text: 'Aguarda 2 dias' } } })
    wait.description = 'Etapa de espera depois de “Análise”: aguarda 2 dias.'
    expect(mount(StageProposalDetails, { props: { item: wait, card: true } }).text()).toBe('')
    expect(mount(StageProposalDetails, { props: { item: wait } }).text()).toContain('Aguarda 2 dias')
  })
  it('integração sem operação: o painel mostra o rótulo e o grafo marca a etapa', () => {
    const item = stage({ kind: 'service_task', config: { operation: null }, stageKey: 'new:1' } as AiProposalItem['preview'])
    expect(mount(StageProposalDetails, { props: { item } }).text()).toContain('Integração não escolhida')
  })
})
