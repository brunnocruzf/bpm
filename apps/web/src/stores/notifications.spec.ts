import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import { connectUserChannel, type RealtimeState, type UserChannelHandlers } from '@/realtime/userChannel'
import { useNotifications } from './notifications'

vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))
vi.mock('@/realtime/userChannel', async (importOriginal) => ({ ...await importOriginal<typeof import('@/realtime/userChannel')>(), connectUserChannel: vi.fn() }))

const item = (id: string, over = {}) => ({
  id, type: 'task_assigned', title: `Nova tarefa ${id}`, subtitle: 'IRR-000001/26 · Item Reprovado',
  reference: { kind: 'task', taskId: `t-${id}`, instanceId: 'i1' }, url: `/tasks/t-${id}`, readAt: null, createdAt: new Date().toISOString(), ...over,
})

const CONFIG = { key: 'chave-publica', path: '/ws' }

describe('central de notificações em tempo real (ADR-0028)', () => {
  let server: { data: ReturnType<typeof item>[]; unread: number }
  let handlers: UserChannelHandlers
  const close = vi.fn()
  const hooks = { one: vi.fn(), many: vi.fn() }

  const emit = (id?: string) => handlers.onEvent('notification.created', { id })
  const state = (s: RealtimeState) => handlers.onState(s)
  /** Um evento: espera a junção dos eventos e a busca da lista. */
  const settle = async () => { await vi.advanceTimersByTimeAsync(300) }

  beforeEach(() => {
    vi.useFakeTimers()
    setActivePinia(createPinia())
    vi.clearAllMocks()
    server = { data: [], unread: 0 }
    vi.mocked(api).mockImplementation(async (path: string) => (path.includes('summary') ? { unreadCount: server.unread } : { data: server.data, unreadCount: server.unread, meta: {} }) as never)
    vi.mocked(connectUserChannel).mockImplementation((_cfg, _user, h) => { handlers = h; return { close } })
  })
  afterEach(() => { useNotifications().stop(); vi.useRealTimers() })

  async function started(realtime: typeof CONFIG | null = CONFIG) {
    const store = useNotifications()
    store.start({ userId: 'u1', realtime, ...hooks })
    await vi.advanceTimersByTimeAsync(0)
    return store
  }

  it('abre o canal privado da pessoa só quando o servidor manda a configuração', async () => {
    await started(null)
    expect(connectUserChannel).not.toHaveBeenCalled()
    useNotifications().stop()
    await started()
    expect(connectUserChannel).toHaveBeenCalledWith(CONFIG, 'u1', expect.any(Object))
  })

  it('evento: atualiza a lista e o contador sozinho e avisa da notificação nova', async () => {
    const store = await started()
    state('connected')
    server.data = [item('n1')]; server.unread = 1
    emit('n1'); await settle()
    expect(api).toHaveBeenCalledWith('/me/notifications?perPage=8')
    expect(store.items.map((n) => n.id)).toEqual(['n1'])
    expect(store.unreadCount).toBe(1)
    expect(hooks.one).toHaveBeenCalledOnce()
    expect(hooks.one.mock.calls[0][0]).toMatchObject({ id: 'n1', title: 'Nova tarefa n1', url: '/tasks/t-n1' })
    expect(hooks.many).not.toHaveBeenCalled()
  })

  it('eventos seguidos viram uma busca só', async () => {
    await started()
    state('connected')
    server.data = [item('n2'), item('n1')]; server.unread = 2
    emit('n1'); emit('n2'); await settle()
    expect(vi.mocked(api).mock.calls.filter(([p]) => String(p).includes('perPage=8'))).toHaveLength(1)
    expect(hooks.one).toHaveBeenCalledTimes(2)
  })

  it('só avisa do que a API devolve: a que a pessoa não pode ver ou já leu não vira aviso', async () => {
    await started()
    state('connected')
    server.data = [item('lida', { readAt: new Date().toISOString() })]; server.unread = 0
    emit('lida'); emit('escondida'); await settle()
    expect(hooks.one).not.toHaveBeenCalled()
    expect(hooks.many).not.toHaveBeenCalled()
  })

  it('rajada: acima de três vira um aviso só com a quantidade', async () => {
    await started()
    state('connected')
    server.data = ['a', 'b', 'c', 'd'].map((id) => item(id)); server.unread = 4
    for (const id of ['a', 'b', 'c', 'd']) emit(id)
    await settle()
    expect(hooks.one).not.toHaveBeenCalled()
    expect(hooks.many).toHaveBeenCalledWith(4)
  })

  it('com o WebSocket conectado a consulta periódica espaça e não avisa (o evento já avisou)', async () => {
    await started()
    state('connected')
    vi.mocked(api).mockClear()
    server.unread = 5
    await vi.advanceTimersByTimeAsync(31000)
    expect(api).not.toHaveBeenCalled() // 30 s não consulta mais: a rede de segurança é de 2 min
    await vi.advanceTimersByTimeAsync(90000)
    expect(api).toHaveBeenCalledWith('/me/notifications/summary')
    expect(hooks.many).not.toHaveBeenCalled()
  })

  it('sem WebSocket é a consulta periódica que percebe a notificação nova e avisa', async () => {
    const store = await started(null)
    expect(store.unreadCount).toBe(0)
    expect(hooks.many).not.toHaveBeenCalled() // a primeira leitura só marca o ponto de partida
    server.unread = 2
    await vi.advanceTimersByTimeAsync(30000)
    expect(store.unreadCount).toBe(2)
    expect(hooks.many).toHaveBeenCalledWith(2)
    await vi.advanceTimersByTimeAsync(30000) // nada novo: nada de aviso repetido
    expect(hooks.many).toHaveBeenCalledOnce()
  })

  it('queda e volta do WebSocket: confere a lista e avisa se o contador subiu enquanto estava fora', async () => {
    const store = await started()
    state('connecting'); state('connected')
    expect(store.live).toBe(true)
    state('disconnected')
    expect(store.live).toBe(false)
    server.data = [item('n9')]; server.unread = 1
    state('connected'); await vi.advanceTimersByTimeAsync(0)
    expect(store.unreadCount).toBe(1)
    expect(hooks.many).toHaveBeenCalledWith(1)
  })

  it('a primeira conexão não dispara a conferência de volta', async () => {
    await started()
    state('connecting'); state('connected'); await vi.advanceTimersByTimeAsync(0)
    expect(vi.mocked(api).mock.calls.filter(([p]) => String(p).includes('perPage=8'))).toHaveLength(0)
  })

  it('parar fecha o canal e cancela o que estava na espera', async () => {
    const store = await started()
    state('connected')
    emit('n1')
    store.stop()
    expect(close).toHaveBeenCalledOnce()
    await settle()
    expect(vi.mocked(api).mock.calls.filter(([p]) => String(p).includes('perPage=8'))).toHaveLength(0)
    expect(hooks.one).not.toHaveBeenCalled()
  })
})
