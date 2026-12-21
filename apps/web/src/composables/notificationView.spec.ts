import { describe, expect, it } from 'vitest'
import type { UserNotification } from '@/api/types'
import { notificationIcon } from './notificationView'

const make = (type: UserNotification['type'], title = 'Título'): UserNotification => ({
  id: 'n1', type, title, subtitle: 'IRR-000001/26 · Item Reprovado',
  reference: { kind: 'instance', taskId: null, instanceId: 'i1' }, url: '/instances/i1', readAt: null, createdAt: '2026-11-16T10:00:00Z',
})

describe('ícone do sino', () => {
  it.each([
    ['instance_comment_mentioned', 'pi-comments'],
    ['instance_commented', 'pi-comments'],
    ['approval_cancelled', 'pi-check-circle'],
    ['comment_hidden', 'pi-eye-slash'],
    ['integration_failed', 'pi-exclamation-triangle'],
    ['call_flow_failed', 'pi-exclamation-triangle'],
    ['instance_waiting_fix', 'pi-wrench'],
    ['task_assigned', 'pi-inbox'],
  ] as const)('%s usa %s', (type, icon) => expect(notificationIcon(make(type))).toBe(icon))

  it('a aprovação concluída mostra o check, e a reprovada o X', () => {
    expect(notificationIcon(make('approval_decided', 'Aprovação concluída: Comitê (aprovada)'))).toBe('pi-check-circle')
    expect(notificationIcon(make('approval_decided', 'Aprovação concluída: Comitê (reprovada)'))).toBe('pi-times-circle')
  })

  it('revisão de documentação (N37): o pedido usa a ficha, a aprovada o check e a devolvida o "voltar"', () => {
    // formato real do servidor: sem tarefa nem solicitação, só a chave do documento e o caminho da aba Revisões
    const doc = (type: 'docflow_review_requested' | 'docflow_review_decided', title: string): UserNotification => ({
      ...make(type, title),
      subtitle: 'Rev. 1 — Primeira revisão · pedida por Diego Designer',
      reference: { kind: 'doc_flow', taskId: null, instanceId: null, flowKey: 'compra_de_materiais' },
      url: '/doc-flows/compra_de_materiais?tab=revisoes',
    })
    expect(notificationIcon(doc('docflow_review_requested', 'Revisão aguardando aprovação: Compra de materiais'))).toBe('pi-file-edit')
    expect(notificationIcon(doc('docflow_review_decided', 'Revisão aprovada: Compra de materiais'))).toBe('pi-check-circle')
    expect(notificationIcon(doc('docflow_review_decided', 'Revisão devolvida: Compra de materiais'))).toBe('pi-reply')
  })

  it('tipo desconhecido cai no sino', () => {
    expect(notificationIcon({ ...make('task_assigned'), type: 'novo_tipo' as never })).toBe('pi-bell')
  })
})
