/**
 * M12: ações em lote na caixa de tarefas. Aqui ficam as regras que só a tela precisa (quem é elegível para cada botão,
 * o texto que explica o botão desligado, o resumo em CSV); quem decide de verdade, item a item, é o servidor.
 */
import { api } from '@/api/http'
import type { BatchResult, TaskSummary } from '@/api/types'

export const BULK_LIMIT = 50

export type BulkAction = 'claim' | 'release' | 'reassign' | 'complete'

export interface BulkItemResult {
  taskId: string
  /** número da solicitação, como na linha da caixa de tarefas */
  number: string
  ok: boolean
  /** em português: o que foi feito ou por que não foi */
  message: string
}

export interface BulkEligibility {
  claim: TaskSummary[]
  release: TaskSummary[]
  reassign: TaskSummary[]
  /** só quando todas as selecionadas são aprovação simples que a pessoa pode concluir (canCompleteInBatch) */
  complete: TaskSummary[]
  /** uma linha por botão desligado, para a barra explicar o motivo */
  hints: { action: BulkAction; label: string; text: string }[]
}

const LABEL: Record<BulkAction, string> = { claim: 'Assumir', release: 'Liberar', reassign: 'Reatribuir', complete: 'Concluir' }

const numberOf = (t: TaskSummary) => t.instance?.number ?? t.id

/** "1 das selecionadas (A)", "3 das selecionadas (A, B e C)"; passando de 3 mostra as três primeiras e "outras". */
export function listNumbers(tasks: TaskSummary[]): string {
  const numbers = tasks.map(numberOf)
  if (numbers.length <= 3) return numbers.length === 1 ? numbers[0] : `${numbers.slice(0, -1).join(', ')} e ${numbers[numbers.length - 1]}`
  return `${numbers.slice(0, 3).join(', ')} e outras ${numbers.length - 3}`
}

/** O motivo da API, quando todas as selecionadas estão bloqueadas pelo mesmo; com motivos diferentes, a barra fica no texto genérico. */
function sameBlock(tasks: TaskSummary[], field: 'claimBlock' | 'reassignBlock'): string | null {
  const messages = new Set(tasks.map((t) => t[field]?.message ?? null))
  const [only] = messages
  return messages.size === 1 && only ? only : null
}

export function eligibility(selected: TaskSummary[]): BulkEligibility {
  const claim = selected.filter((t) => t.canClaim)
  const release = selected.filter((t) => t.canRelease)
  const reassign = selected.filter((t) => t.canReassign)
  const notSimple = selected.filter((t) => !t.canCompleteInBatch)
  const complete = selected.length > 0 && notSimple.length === 0 ? selected : []
  const hints: BulkEligibility['hints'] = []
  if (selected.length) {
    if (!claim.length) hints.push({ action: 'claim', label: LABEL.claim, text: sameBlock(selected, 'claimBlock') ?? 'nenhuma das selecionadas pode ser assumida por você.' })
    if (!release.length) hints.push({ action: 'release', label: LABEL.release, text: 'nenhuma das selecionadas está assumida por você.' })
    if (!reassign.length) hints.push({ action: 'reassign', label: LABEL.reassign, text: sameBlock(selected, 'reassignBlock') ?? 'nenhuma das selecionadas pode ser reatribuída por você.' })
    if (!complete.length) {
      hints.push({
        action: 'complete',
        label: LABEL.complete,
        text: `${notSimple.length} das selecionadas (${listNumbers(notSimple)}) ${notSimple.length === 1 ? 'não é uma aprovação simples' : 'não são aprovações simples'}.`,
      })
    }
  }
  return { claim, release, reassign, complete, hints }
}

/** Cada item é uma célula entre aspas, separador ponto e vírgula e BOM para o Excel abrir em português. */
export function resultCsv(results: BulkItemResult[]): string {
  const cell = (value: string) => `"${value.replace(/"/g, '""')}"`
  const lines = [['Solicitação', 'Resultado', 'Detalhe'].map(cell).join(';')]
  for (const r of results) lines.push([r.number, r.ok ? 'Concluída' : 'Não concluída', r.message].map(cell).join(';'))
  return `﻿${lines.join('\r\n')}\r\n`
}

export function downloadText(fileName: string, text: string) {
  const url = URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' }))
  const link = document.createElement('a')
  link.href = url
  link.download = fileName
  link.click()
  URL.revokeObjectURL(url)
}

const WORDS: Record<BulkAction, { done: [string, string]; ok: string }> = {
  claim: { done: ['assumida', 'assumidas'], ok: 'Assumida.' },
  release: { done: ['liberada', 'liberadas'], ok: 'Liberada.' },
  reassign: { done: ['reatribuída', 'reatribuídas'], ok: 'Reatribuída.' },
  complete: { done: ['concluída', 'concluídas'], ok: 'Concluída.' },
}
const plural = (n: number, forms: [string, string]) => (n === 1 ? forms[0] : forms[1])

/** Textos do diálogo de resultado: título, contadores e a frase de cada item que deu certo. */
export function resultWords(action: BulkAction, results: BulkItemResult[], decision?: 'approve' | 'reject') {
  const done = results.filter((r) => r.ok).length
  const failed = results.length - done
  const forms: [string, string] = action === 'complete' && decision ? (decision === 'approve' ? ['aprovada', 'aprovadas'] : ['reprovada', 'reprovadas']) : WORDS[action].done
  const base = WORDS[action].done
  return {
    title: `Resultado: ${done} de ${results.length} ${plural(results.length, forms)}`,
    doneCount: `${plural(done, base)}`,
    failedCount: `não ${plural(failed, base)}`,
    itemFailed: `Não ${base[0]}.`,
    okText: action === 'complete' && decision ? (decision === 'approve' ? 'Aprovada.' : 'Reprovada.') : WORDS[action].ok,
    done,
    failed,
  }
}

/**
 * Envia o lote (POST /tasks/batch, um pedido com `Idempotency-Key`: repetir o mesmo pedido não faz nada duas vezes). O
 * servidor processa e audita item a item, com as mesmas checagens da ação individual, e devolve sucesso ou falha por
 * item, com o motivo em português.
 */
export async function runBulk(action: BulkAction, tasks: TaskSummary[], extra: Record<string, unknown>, idempotencyKey: string): Promise<BulkItemResult[]> {
  const res = await api<BatchResult>('/tasks/batch', { method: 'POST', body: { action, taskIds: tasks.map((t) => t.id), ...extra }, idempotencyKey })
  const byId = new Map(tasks.map((t) => [t.id, t]))
  return res.items.map((item) => ({ taskId: item.taskId, number: item.number ?? byId.get(item.taskId)?.instance?.number ?? item.taskId, ok: item.ok, message: item.message ?? '' }))
}
