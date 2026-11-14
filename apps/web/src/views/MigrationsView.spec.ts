import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import type { Migration } from '@/api/types'
import MigrationsView from './MigrationsView.vue'

vi.mock('@/api/http', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/api/http')>(),
  api: vi.fn(),
}))

const mockMigrations: Migration[] = [
  {
    id: 'mig-1',
    fromVersion: 1,
    toVersion: 2,
    status: 'done',
    requestedBy: { name: 'Carlos Gestor' },
    createdAt: '2026-11-14T10:00:00Z',
    finishedAt: '2026-11-14T10:05:00Z',
    undoneAt: null,
    counts: { migrated: 10, migratedDraftKept: 2, failed: 0, pending: 0, undone: 0, undoFailed: 0, total: 12 },
    canUndo: true,
    undoBlockedReason: null,
  },
]

describe('N14: lista de migrações (MigrationsView)', () => {
  beforeEach(() => vi.clearAllMocks())

  it('renderiza lista de migrações com versão, situação, total e link para relatório', async () => {
    vi.mocked(api).mockImplementation(((path: string) => {
      if (path.startsWith('/flows/')) return Promise.resolve({ name: 'Fluxo de Compras' })
      return Promise.resolve({ data: mockMigrations })
    }) as never)

    const w = mount(MigrationsView, {
      props: { flowKey: 'compras' },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    await flushPromises()

    expect(w.text()).toContain('Migrações entre versões')
    expect(w.text()).toContain('Para a v2')
    expect(w.text()).toContain('(da v1)')
    expect(w.text()).toContain('Concluída')
    expect(w.text()).toContain('12')
    expect(w.text()).toContain('Carlos Gestor')
    expect(w.text()).toContain('Abrir relatório')
  })

  it('exibe mensagem quando não há migrações', async () => {
    vi.mocked(api).mockImplementation(((path: string) => {
      if (path.startsWith('/flows/')) return Promise.resolve({ name: 'Fluxo Novo' })
      return Promise.resolve({ data: [] })
    }) as never)

    const w = mount(MigrationsView, {
      props: { flowKey: 'novo' },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    await flushPromises()

    expect(w.text()).toContain('Nenhuma solicitação foi migrada neste fluxo.')
  })
})
