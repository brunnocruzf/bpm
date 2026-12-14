import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import type { InstanceApproval, MultiApprovalConfig, TaskApproval } from '@/api/types'
import MultiApprovalSettings from './MultiApprovalSettings.vue'
import ApprovalVotes from './ApprovalVotes.vue'
import ApprovalRoster from './ApprovalRoster.vue'

vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const users = [
  { id: 'u1', name: 'Clara', area: 'Comitê', groups: ['COMITE'], is_active: true },
  { id: 'u2', name: 'Marta', area: null, groups: ['COMITE'], is_active: true },
  { id: 'u3', name: 'Inativa', area: null, groups: ['COMITE'], is_active: false },
]
const base: MultiApprovalConfig = { approvers: { source: 'group', group: 'COMITE' }, mode: 'parallel', rule: { type: 'majority' } }

async function settings(config: MultiApprovalConfig = base) {
  vi.mocked(api).mockResolvedValue({ data: users } as never)
  const w = mount(MultiApprovalSettings, { props: { config, groups: [{ key: 'COMITE', name: 'Comitê' }], fields: [{ key: 'resp', label: 'Responsável', type: 'person', values: [], stages: [] }], editable: true } })
  await flushPromises()
  return w
}
const last = (w: Awaited<ReturnType<typeof settings>>) => w.emitted('update')!.at(-1)![0] as MultiApprovalConfig

describe('N11: configuração da aprovação múltipla', () => {
  beforeEach(() => vi.clearAllMocks())

  it('grupo: mostra quantas pessoas ativas o grupo tem hoje', async () => {
    const w = await settings()
    expect(w.text()).toContain('Hoje o grupo tem 2 pessoas ativas')
  })

  it('trocar a origem limpa os aprovadores anteriores', async () => {
    const w = await settings()
    await w.findAll('.o5-seg button').find((b) => b.text() === 'Lista fixa')!.trigger('click')
    expect(last(w)).toEqual({ ...base, approvers: { source: 'list' } })
  })

  it('lista fixa: adiciona só pessoas ativas, mantém a ordem e remove', async () => {
    const w = await settings({ ...base, approvers: { source: 'list', users: ['u1'] } })
    const add = w.find('select[aria-label="Adicionar aprovador"]')
    expect(add.findAll('option').map((o) => o.text())).toEqual(['Adicionar aprovador...', 'Marta'])
    await add.setValue('u2')
    expect(last(w).approvers.users).toEqual(['u1', 'u2'])
    await w.find('button[aria-label="Remover Clara"]').trigger('click')
    expect(last(w).approvers.users).toEqual([])
  })

  it('campo: lista campos de pessoa do fluxo', async () => {
    const w = await settings({ ...base, approvers: { source: 'field' } })
    expect(w.find('select[aria-label="Campo com os aprovadores"]').findAll('option').map((o) => o.text())).toEqual(['Selecione o campo...', 'Responsável'])
  })

  it('regra "pelo menos N" grava o mínimo; outras regras não levam min', async () => {
    const w = await settings()
    await w.findAll('input[type="radio"]')[3].setValue(true)
    expect(last(w).rule).toEqual({ type: 'min', min: 1 })
    const w2 = await settings({ ...base, rule: { type: 'min', min: 2 } })
    await w2.find('input[type="number"]').setValue('3')
    await w2.find('input[type="number"]').trigger('change')
    expect(last(w2).rule).toEqual({ type: 'min', min: 3 })
    await w2.findAll('input[type="radio"]')[0].setValue(true)
    expect(last(w2).rule).toEqual({ type: 'all' })
  })

  it('opções: reprovação encerra na hora e mostrar quem respondeu (padrão ligado)', async () => {
    const w = await settings()
    const boxes = w.findAll('.o4-chk input')
    expect((boxes[1].element as HTMLInputElement).checked).toBe(true)
    await boxes[0].setValue(true)
    expect(last(w).rejectEndsNow).toBe(true)
    await boxes[1].setValue(false)
    expect(last(w).showWho).toBe(false)
  })
})

const round = (over: Partial<InstanceApproval> = {}): InstanceApproval => ({
  id: 'r1', stageKey: 'urgencia', stageName: '09 — Avaliação de urgência', status: 'open', mode: 'parallel', rule: 'majority', ruleLabel: 'Maioria · decide com 2 respostas iguais',
  total: 3, answered: 1, decided: false, result: null, approvals: null, rejections: null, summary: null, decidedAt: null,
  voters: [
    { position: 1, userId: 'u1', name: 'Clara Lima', status: 'responded', respondedAt: '2026-11-14T10:12:00Z', vote: null, justification: null, cancelReason: null, taskId: 't1' },
    { position: 2, userId: 'u2', name: 'Marta Dias', status: 'pending', respondedAt: null, vote: null, justification: null, cancelReason: null, taskId: 't2' },
  ], ...over,
})

describe('N11: votos na solicitação', () => {
  it('antes da decisão mostra só "Respondeu" e "Pendente", nunca o voto', () => {
    const w = mount(ApprovalVotes, { props: { round: round() } })
    expect(w.text()).toContain('1 de 3 responderam')
    expect(w.text()).toContain('Respondeu')
    expect(w.text()).toContain('Pendente')
    expect(w.text()).not.toMatch(/Aprovou|Reprovou/)
    expect(w.text()).toContain('O voto de cada pessoa só aparece depois da decisão.')
  })

  it('decidida mostra o resumo, o voto, a justificativa e a tarefa cancelada com o motivo', () => {
    const w = mount(ApprovalVotes, {
      props: {
        round: round({
          status: 'decided', decided: true, result: 'aprovado', approvals: 2, rejections: 0, summary: 'Aprovado por 2 de 3', answered: 2,
          voters: [
            { position: 1, userId: 'u1', name: 'Clara Lima', status: 'responded', respondedAt: '2026-11-14T10:12:00Z', vote: 'approve', justification: 'De acordo.', cancelReason: null, taskId: 't1' },
            { position: 2, userId: 'u2', name: 'Marta Dias', status: 'cancelled', respondedAt: '2026-11-14T11:05:00Z', vote: null, justification: null, cancelReason: 'decisão já tomada', taskId: 't2' },
          ],
        }),
      },
    })
    expect(w.text()).toContain('Aprovado por 2 de 3')
    expect(w.text()).toContain('Aprovou')
    expect(w.text()).toContain('«De acordo.»')
    expect(w.text()).toContain('Cancelada')
    expect(w.text()).toContain('decisão já tomada')
    expect(w.text()).not.toContain('O voto de cada pessoa só aparece')
  })

  it('sem lista de votantes (showWho desligado) explica em vez de inventar nomes', () => {
    const w = mount(ApprovalVotes, { props: { round: round({ voters: null }) } })
    expect(w.text()).toContain('Esta etapa não mostra quem já respondeu.')
  })
})

describe('N11: "Quem responde" na tarefa do aprovador', () => {
  const approval = (over: Partial<TaskApproval> = {}): TaskApproval => ({
    roundId: 'r1', position: 2, total: 3, label: 'Aprovação 2 de 3', mode: 'parallel', ruleLabel: 'Maioria', ruleText: 'Esta etapa tem 3 aprovadores.', showWho: true, decided: false, decisionField: 'decisao', answered: 1,
    roster: [
      { userId: 'u1', name: 'Clara Lima', status: 'responded', respondedAt: '2026-11-14T10:12:00Z', isYou: false },
      { userId: 'u2', name: 'Pedro', status: 'pending', respondedAt: null, isYou: true },
    ],
    note: 'O voto de cada pessoa só aparece depois da decisão.', ...over,
  })

  it('lista quem respondeu e quem falta, destacando a própria pessoa', () => {
    const w = mount(ApprovalRoster, { props: { approval: approval() } })
    expect(w.text()).toContain('Clara Lima')
    expect(w.text()).toContain('Você — Pedro')
    expect(w.text()).toContain('Aguardando a sua resposta')
    expect(w.text()).toContain('1 de 3')
    expect(w.text()).toContain('O voto de cada pessoa só aparece depois da decisão.')
  })

  it('sem lista (showWho desligado) não mostra pessoas', () => {
    const w = mount(ApprovalRoster, { props: { approval: approval({ roster: null }) } })
    expect(w.text()).toContain('Quem já respondeu não é mostrado nesta etapa.')
  })
})
