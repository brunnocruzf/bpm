import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import type { TaskSummary } from '@/api/types'
import { eligibility, listNumbers, resultCsv, resultWords, runBulk } from './bulkTasks'

vi.mock('@/api/http', () => ({ api: vi.fn() }))

const task = (number: string, extra: Partial<TaskSummary> = {}): TaskSummary => ({
  id: `id-${number}`, name: 'Aprovação do gestor', stageKey: 'k', status: 'open', candidateGroup: 'G', candidateGroupName: 'Gestor', assignee: null, completedBy: null,
  dueAt: null, createdAt: '', completedAt: null, ageHours: 0, overdue: false, rowVersion: 1, canWork: false, canClaim: true, canRelease: false, canReassign: false,
  instance: { id: 'i', number, flowKey: 'f', flowName: 'F', requesterName: 'Ana', requesterArea: null, startedAt: '', status: 'running' },
  ...extra,
})

describe('elegibilidade das ações em lote', () => {
  it('conta quem pode assumir, liberar e reatribuir, e explica o que está desligado', () => {
    const state = eligibility([task('A-1'), task('A-2', { canClaim: false, canRelease: true, status: 'claimed' })])
    expect(state.claim.map((t) => t.instance?.number)).toEqual(['A-1'])
    expect(state.release.map((t) => t.instance?.number)).toEqual(['A-2'])
    expect(state.reassign).toEqual([])
    expect(state.hints.map((h) => h.action)).toEqual(['reassign', 'complete'])
  })

  it('Concluir só liga quando todas são aprovação simples; o motivo cita as que não são', () => {
    const simple = (n: string) => task(n, { simpleApproval: true, canCompleteInBatch: true })
    expect(eligibility([simple('A-1'), simple('A-2')]).complete).toHaveLength(2)

    const mixed = eligibility([simple('A-1'), task('IRR-000004/26')])
    expect(mixed.complete).toEqual([])
    expect(mixed.hints.find((h) => h.action === 'complete')?.text).toBe('1 das selecionadas (IRR-000004/26) não é uma aprovação simples.')
  })

  it('Assumir e Reatribuir desligados explicam com o motivo da API quando ele é o mesmo para todas', () => {
    const role = { code: 'missing_role', message: 'Sua conta não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador.' }
    const forbidden = { code: 'reassign_forbidden', message: 'Só quem administra processos pode reatribuir tarefas.' }
    const blocked = (n: string, claimBlock = role) => task(n, { canClaim: false, claimBlock, reassignBlock: forbidden })
    const same = eligibility([blocked('A-1'), blocked('A-2')])
    expect(same.hints.find((h) => h.action === 'claim')?.text).toBe(role.message)
    expect(same.hints.find((h) => h.action === 'reassign')?.text).toBe(forbidden.message)

    const different = eligibility([blocked('A-1'), blocked('A-2', { code: 'assigned_to_other', message: 'Esta tarefa está com Ana.' })])
    expect(different.hints.find((h) => h.action === 'claim')?.text).toBe('nenhuma das selecionadas pode ser assumida por você.')
  })

  it('lista os números sem estourar a barra', () => {
    expect(listNumbers([task('A'), task('B'), task('C')])).toBe('A, B e C')
    expect(listNumbers(['A', 'B', 'C', 'D', 'E'].map((n) => task(n)))).toBe('A, B, C e outras 2')
  })
})

describe('resultado do lote', () => {
  const results = [
    { taskId: '1', number: 'BH-1', ok: true, message: '' },
    { taskId: '2', number: 'BH-2', ok: false, message: 'A tarefa já foi concluída por Rita às 10:31.' },
  ]

  it('mostra "3 de 4 aprovadas" e os contadores no singular/plural certo', () => {
    const four = [...results, { taskId: '3', number: 'BH-3', ok: true, message: '' }, { taskId: '4', number: 'BH-4', ok: true, message: '' }]
    const words = resultWords('complete', four, 'approve')
    expect(words).toMatchObject({ title: 'Resultado: 3 de 4 aprovadas', doneCount: 'concluídas', failedCount: 'não concluída', itemFailed: 'Não concluída.', okText: 'Aprovada.' })
    expect(resultWords('claim', results).title).toBe('Resultado: 1 de 2 assumidas')
  })

  it('gera o CSV com BOM, ponto e vírgula e aspas escapadas', () => {
    const csv = resultCsv([...results, { taskId: '3', number: 'BH-3', ok: false, message: 'Disse "não"' }])
    expect(csv.startsWith('﻿"Solicitação";"Resultado";"Detalhe"')).toBe(true)
    expect(csv).toContain('"BH-2";"Não concluída";"A tarefa já foi concluída por Rita às 10:31."')
    expect(csv).toContain('"Disse ""não"""')
  })
})

describe('envio do lote', () => {
  beforeEach(() => vi.clearAllMocks())

  it('manda a lista de tarefas com Idempotency-Key e traduz o retorno por item', async () => {
    vi.mocked(api).mockResolvedValue({ items: [{ taskId: 'id-A-1', number: 'A-1', ok: true, message: null }, { taskId: 'id-A-2', number: 'A-2', ok: false, message: 'Sem permissão.' }] } as never)
    const out = await runBulk('claim', [task('A-1'), task('A-2')], {}, 'chave-1')
    expect(api).toHaveBeenCalledWith('/tasks/batch', { method: 'POST', body: { action: 'claim', taskIds: ['id-A-1', 'id-A-2'] }, idempotencyKey: 'chave-1' })
    expect(out).toEqual([{ taskId: 'id-A-1', number: 'A-1', ok: true, message: '' }, { taskId: 'id-A-2', number: 'A-2', ok: false, message: 'Sem permissão.' }])
  })
})
