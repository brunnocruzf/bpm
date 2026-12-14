import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import ExecutionsPanel from './ExecutionsPanel.vue'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ can: () => true }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const row = { id: 'e2', at: '2026-11-13T13:42:40Z', system: 'AX', operation: 'ax.registrarRecebimento', transport: 'REST', endpoint: 'ax.registrarRecebimento', result: 'success', httpStatus: 200, attempt: 2, durationMs: 1200, correlationId: 'c1', processInstanceId: null, idempotencyKey: null, request: {}, response: {}, explain: null }
const detail = {
  id: 'e2', endpoint: 'ax.registrarRecebimento', operation: 'ax.registrarRecebimento', system: 'AX', transport: 'REST', processInstanceId: null, correlationId: 'c1',
  idempotencyHeader: { name: 'Idempotency-Key', value: '01a13c7e2' }, result: 'success', attemptCount: 2,
  attempts: [
    { n: 1, id: 'e1', at: '2026-11-13T13:42:05Z', result: 'timeout', httpStatus: null, durationMs: 30000, message: 'Sem resposta (tempo esgotado em 30 s)', willRetry: true, explain: null },
    { n: 2, id: 'e2', at: '2026-11-13T13:42:40Z', result: 'success', httpStatus: 200, durationMs: 1200, message: null, willRetry: false, explain: null },
  ],
}

describe('detalhe da execução com tentativas (M18)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(api).mockImplementation(async (path: string) => (path.endsWith('/e2') ? detail : { data: [row], next: null, stats: {} }) as never)
  })

  it('mostra o cabeçalho enviado, cada tentativa com o resultado e o aviso de que a chave foi a mesma', async () => {
    const wrapper = mount(ExecutionsPanel, { global: { stubs: { Dialog: true, RouterLink: true } } })
    await flushPromises()
    await wrapper.find('button.tm-link-btn').trigger('click')
    await flushPromises()

    expect(api).toHaveBeenCalledWith('/admin/integrations/executions/e2')
    const text = wrapper.find('tr.det').text()
    expect(text).toContain('Idempotency-Key: 01a13c7e2')
    expect(text).toContain('(o mesmo nas 2 tentativas)')
    expect(text).toContain('Tentativa 1')
    expect(text).toContain('Sem resposta (tempo esgotado em 30 s)')
    expect(text).toContain('repetida automaticamente')
    expect(text).toContain('Tentativa 2')
    expect(text).toContain('200 OK em 1,2 s')
    expect(text).toContain('A mesma chave foi enviada nas 2 tentativas')
  })

  it('se as tentativas não carregam, avisa sem derrubar o detalhe', async () => {
    vi.mocked(api).mockImplementation(async (path: string) => { if (path.endsWith('/e2')) throw new Error('falhou'); return { data: [row], next: null, stats: {} } as never })
    const wrapper = mount(ExecutionsPanel, { global: { stubs: { Dialog: true, RouterLink: true } } })
    await flushPromises()
    await wrapper.find('button.tm-link-btn').trigger('click')
    await flushPromises()
    expect(wrapper.find('tr.det').text()).toContain('Não foi possível carregar as tentativas')
  })
})
