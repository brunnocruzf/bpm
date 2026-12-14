import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import type { Migration } from '@/api/types'
import MigrationView from './MigrationView.vue'
import { migrationState } from '@/components/migration/migration'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
const require_ = vi.hoisted(() => vi.fn())
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => ({ require: require_ }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const counts = { migrated: 5, migratedDraftKept: 1, failed: 1, pending: 0, undone: 0, undoFailed: 0, total: 7 }
const migration = (over: Partial<Migration> = {}): Migration => ({
  id: 'm1', fromVersion: 1, toVersion: 2, status: 'done', requestedBy: { name: 'Ana Administradora' }, createdAt: '2026-11-14T11:20:00Z', finishedAt: '2026-11-14T11:22:00Z', undoneAt: null,
  counts, canUndo: true, undoBlockedReason: null,
  items: [
    { instanceId: 'i1', number: 'IRR-000004/26', status: 'migrated', reason: null, draftKept: false, processedAt: null },
    { instanceId: 'i2', number: 'IRR-000006/26', status: 'migrated_draft', reason: null, draftKept: true, processedAt: null },
    { instanceId: 'i3', number: 'IRR-000010/26', status: 'failed', reason: 'A solicitação está processando uma ação do motor; tente de novo.', draftKept: false, processedAt: null },
  ], ...over,
})

async function render(m: Migration) {
  vi.mocked(api).mockImplementation(((path: string) => Promise.resolve(path.startsWith('/flows/') ? { name: 'Item Reprovado no Recebimento' } : m)) as never)
  const w = mount(MigrationView, { props: { flowKey: 'irr', id: 'm1' }, global: { stubs: { RouterLink: RouterLinkStub } } })
  await flushPromises()
  return w
}

describe('N14: relatório da migração', () => {
  beforeEach(() => vi.clearAllMocks())

  it('mostra os contadores, a situação com a falha e uma linha por solicitação com o motivo', async () => {
    const w = await render(migration())
    expect(w.text()).toContain('Migração para a v2')
    expect(w.text()).toContain('Concluída com 1 falha')
    expect(w.text()).toContain('iniciada por Ana Administradora')
    const sums = w.findAll('.mg-sumi').map((s) => s.text())
    expect(sums[0]).toContain('5')
    expect(sums[1]).toContain('migrada, com rascunho mantido')
    expect(sums[2]).toContain('não migrada')
    expect(w.text()).toContain('Migrada, rascunho mantido')
    expect(w.text()).toContain('Estava sendo preenchida; o rascunho continua.')
    expect(w.text()).toContain('Não migrada')
    expect(w.text()).toContain('A solicitação está processando uma ação do motor; tente de novo.')
    expect(w.text()).toContain('Linha do tempo: «Passou para a versão 2»')
  })

  it('tentar de novo chama POST retry; desfazer pede confirmação e só então chama a API', async () => {
    const w = await render(migration())
    await w.findAll('button').find((b) => b.text().includes('Tentar de novo'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/definitions/irr/migrations/m1/retry', { method: 'POST' })

    await w.findAll('button').find((b) => b.text().includes('Desfazer a migração'))!.trigger('click')
    expect(require_).toHaveBeenCalledTimes(1)
    expect(vi.mocked(api).mock.calls.some((c) => String(c[0]).endsWith('/undo'))).toBe(false)
    await require_.mock.calls[0][0].accept()
    expect(api).toHaveBeenCalledWith('/definitions/irr/migrations/m1/undo', { method: 'POST' })
  })

  it('sem como desfazer, o botão fica desabilitado e o motivo do servidor aparece', async () => {
    const w = await render(migration({ canUndo: false, undoBlockedReason: 'A versão anterior não existe mais no engine.', counts: { ...counts, failed: 0 } }))
    expect(w.findAll('button').find((b) => b.text().includes('Desfazer a migração'))!.attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('A versão anterior não existe mais no engine.')
    expect(w.text()).toContain('Concluída')
    expect(w.text()).not.toContain('Tentar de novo')
  })

  it('em andamento acompanha sozinha e não oferece ações', async () => {
    vi.useFakeTimers()
    const w = await render(migration({ status: 'running', counts: { ...counts, migrated: 1, failed: 0, pending: 6 } }))
    expect(w.text()).toContain('Em andamento')
    expect(w.text()).toContain('aguardando')
    expect(w.findAll('button').some((b) => b.text().includes('Desfazer'))).toBe(false)
    const calls = vi.mocked(api).mock.calls.length
    await vi.advanceTimersByTimeAsync(4100)
    expect(vi.mocked(api).mock.calls.length).toBeGreaterThan(calls)
    w.unmount()
    vi.useRealTimers()
  })

  it('regras de situação', () => {
    expect(migrationState({ status: 'done', counts }).label).toBe('Concluída com 1 falha')
    expect(migrationState({ status: 'done', counts: { ...counts, failed: 0 } })).toEqual({ label: 'Concluída', tone: 'green' })
    expect(migrationState({ status: 'undone', counts }).label).toBe('Desfeita')
  })
})
