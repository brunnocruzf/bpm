import { beforeEach, describe, expect, it, vi } from 'vitest'
import { allows, canOpen, type Permission } from './permissions'

const session = vi.hoisted(() => ({ me: { id: 'u1' } as unknown, granted: [] as string[], can: (p: string) => session.granted.includes(p), load: async () => {} }))
vi.mock('./stores/session', () => ({ useSession: () => session }))
vi.mock('./auth', () => ({ auth: { isAuthenticated: () => true, loginRoute: () => 'login' } }))

const { router } = await import('./router')
const as = (...perms: Permission[]) => (p: Permission) => perms.includes(p)
const opens = (can: (p: Permission) => boolean, name: string, params: Record<string, string> = {}) => canOpen(can, router.resolve({ name, params }))

describe('quem vê cada tela (M25)', () => {
  it('basta uma das permissões da lista', () => {
    expect(allows(as('publish'), ['design', 'publish'])).toBe(true)
    expect(allows(as('work'), ['design', 'publish'])).toBe(false)
    expect(allows(as(), undefined)).toBe(true)
  })

  it('quem só abre e executa tarefas: catálogo, tarefas e acompanhar; nada de análise, administração ou configurações', () => {
    const can = as('start', 'work')
    for (const name of ['catalog', 'inbox', 'monitor']) expect(opens(can, name)).toBe(true)
    expect(opens(can, 'flow-start', { flowKey: 'irr' })).toBe(true)
    for (const name of ['reports', 'audit', 'admin-groups', 'admin-integrations', 'settings', 'settings-email']) expect(opens(can, name)).toBe(false)
    expect(opens(can, 'flow-editor', { flowKey: 'irr' })).toBe(false)
    expect(opens(can, 'flow-test', { flowKey: 'irr', id: 't1' })).toBe(false)
  })

  it('auditor: auditoria, integrações e o editor só para ver; sem usuários e grupos', () => {
    const can = as('audit', 'auditRead')
    for (const name of ['audit', 'admin-integrations']) expect(opens(can, name)).toBe(true)
    expect(opens(can, 'flow-editor', { flowKey: 'irr' })).toBe(true)
    expect(opens(can, 'admin-groups')).toBe(false)
    expect(opens(can, 'flow-test', { flowKey: 'irr', id: 't1' })).toBe(false)
  })

  it('as telas filhas de Configurações herdam a regra do layout', () => {
    expect(opens(as('settingsManage'), 'settings-backups')).toBe(true)
    expect(opens(as('admin'), 'settings-backups')).toBe(false)
  })
})

describe('guarda do roteador', () => {
  beforeEach(() => { session.granted = [] })

  it('sem a permissão, o endereço digitado cai em "Página não encontrada"', async () => {
    session.granted = ['start', 'work']
    await router.push('/reports')
    expect(router.currentRoute.value.name).toBe('not-found')
    await router.push('/admin/groups')
    expect(router.currentRoute.value.name).toBe('not-found')
  })

  it('com a permissão, abre a tela', async () => {
    session.granted = ['reportsOperational']
    await router.push('/reports')
    expect(router.currentRoute.value.name).toBe('reports')
  })
})
