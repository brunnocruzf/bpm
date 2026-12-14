import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import { dayGroup, relativeTime } from '@/composables/notificationView'
import NotificationBell from './NotificationBell.vue'

const push = vi.hoisted(() => vi.fn())
const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push }), useRoute: () => ({ fullPath: '/' }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const item = (over = {}) => ({
  id: 'n1', type: 'task_assigned', title: 'Nova tarefa: 11 — Gerar RACF', subtitle: 'IRR-000001/26 · Item Reprovado',
  reference: { kind: 'task', taskId: 't1', instanceId: 'i1' }, url: '/tasks/t1', readAt: null, createdAt: new Date().toISOString(), ...over,
})

async function render(list = [item()], unreadCount = list.filter((n) => !n.readAt).length) {
  vi.mocked(api).mockImplementation(async (path: string) => (path.includes('summary') ? { unreadCount } : { data: list, unreadCount, meta: {} }) as never)
  const { useNotifications } = await import('@/stores/notifications')
  await useNotifications().refreshCount()
  return mount(NotificationBell, { global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } }, attachTo: document.body })
}

describe('sino de notificações (N08)', () => {
  beforeEach(() => { setActivePinia(createPinia()); vi.clearAllMocks() })

  it('mostra a contagem no selo e no nome acessível', async () => {
    const w = await render([item(), item({ id: 'n2' })])
    expect(w.find('button').attributes('aria-label')).toBe('Notificações, 2 não lidas')
    expect(w.find('.o4-badge').text()).toBe('2')
  })

  it('abre o painel, lista os itens e fecha com Esc devolvendo o foco ao sino', async () => {
    const w = await render()
    await w.find('button').trigger('click'); await flushPromises()
    expect(w.find('.o4-npanel').exists()).toBe(true)
    expect(w.text()).toContain('Nova tarefa: 11 — Gerar RACF')
    expect(w.text()).toContain('Ver todas as notificações')
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' })); await flushPromises()
    expect(w.find('.o4-npanel').exists()).toBe(false)
    expect(document.activeElement).toBe(w.find('button').element)
    w.unmount()
  })

  it('vazio: mostra a mensagem de que nada há de novo', async () => {
    const w = await render([], 0)
    await w.find('button').trigger('click'); await flushPromises()
    expect(w.text()).toContain('Nada novo por aqui.')
    expect(w.find('.o4-badge').exists()).toBe(false)
    w.unmount()
  })

  it('clicar num item marca como lido e vai direto ao destino', async () => {
    const w = await render()
    await w.find('button').trigger('click'); await flushPromises()
    await w.find('a.o4-n').trigger('click'); await flushPromises()
    expect(api).toHaveBeenCalledWith('/me/notifications/read', { method: 'POST', body: { ids: ['n1'] } })
    expect(push).toHaveBeenCalledWith('/tasks/t1')
    w.unmount()
  })
})

describe('tempo das notificações', () => {
  const now = new Date(2026, 10, 13, 12, 0)
  it('relativo e por grupo de dia', () => {
    expect(relativeTime(new Date(2026, 10, 13, 11, 58).toISOString(), now)).toBe('há 2 min')
    expect(relativeTime(new Date(2026, 10, 13, 9, 0).toISOString(), now)).toBe('há 3 h')
    expect(relativeTime(new Date(2026, 10, 12, 18, 0).toISOString(), now)).toBe('ontem')
    expect(dayGroup(new Date(2026, 10, 13, 1, 0).toISOString(), now)).toBe('Hoje')
    expect(dayGroup(new Date(2026, 10, 12, 23, 0).toISOString(), now)).toBe('Ontem')
  })
})
