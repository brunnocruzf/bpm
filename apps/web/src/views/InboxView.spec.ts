import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import InboxView from './InboxView.vue'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ me: { id: 'u1' }, meta: { groups: [{ key: 'RH', name: 'Gestão de processos' }] } }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }))
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => ({ require: vi.fn() }) }))
vi.mock('@/api/http', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/api/http')>(),
  api: vi.fn(),
}))

const task = (number: string, extra = {}) => ({
  id: `id-${number}`, name: 'Aprovação do gestor', stageKey: 'k', status: 'open', candidateGroup: 'G', candidateGroupName: 'Gestor', assignee: null, completedBy: null,
  dueAt: null, createdAt: '', completedAt: null, ageHours: 24, overdue: false, rowVersion: 1, canWork: false, canClaim: true, canRelease: false, canReassign: false,
  instance: { id: 'i', number, flowKey: 'f', flowName: 'FOR-023', requesterName: 'Rita', requesterArea: null, startedAt: '', status: 'running' },
  ...extra,
})
const stubs = {
  Paginator: true,
  StatusPill: true,
  Dialog: { props: ['visible', 'header'], template: '<section v-if="visible" role="dialog"><h2>{{ header }}</h2><slot /></section>' },
}

async function render(tasks: unknown[], onBulk?: (path: string, opts: any) => unknown) {
  vi.mocked(api).mockImplementation(async (path: string, opts?: any) => {
    if (path === '/tasks') return { data: tasks, meta: { total: tasks.length } } as never
    if (path === '/tasks/batch') return onBulk?.(path, opts) as never
    if (path === '/catalog' || path === '/views') return { data: [] } as never
    if (path === '/admin/users') return { data: [] } as never
    return { data: [] } as never
  })
  const wrapper = mount(InboxView, { global: { stubs } })
  await flushPromises()
  return wrapper
}

describe('ações em lote na caixa de tarefas', () => {
  beforeEach(() => vi.clearAllMocks())

  it('sem seleção não há barra; marcar mostra "N selecionadas" e o contador de cada botão', async () => {
    const wrapper = await render([task('A-1'), task('A-2', { canClaim: false, canRelease: true, status: 'claimed' })])
    expect(wrapper.find('[aria-label="Ações em lote"]').exists()).toBe(false)

    await wrapper.find('input[aria-label="Selecionar A-1"]').setValue(true)
    await wrapper.find('input[aria-label="Selecionar A-2"]').setValue(true)
    const bar = wrapper.find('[aria-label="Ações em lote"]')
    expect(bar.text()).toContain('2 selecionadas')
    expect(bar.text()).toContain('de até 50 por vez')
    expect(bar.text()).toContain('Assumir (1)')
    expect(bar.text()).toContain('Liberar (1)')
    expect(wrapper.text()).toContain('Concluir está desligado: 2 das selecionadas (A-1 e A-2) não são aprovações simples.')
    expect(bar.findAll('button').find((b) => b.text().startsWith('Concluir'))!.attributes('disabled')).toBeDefined()
    // reatribuir só aparece para quem pode
    expect(bar.text()).not.toContain('Reatribuir')
  })

  it('a caixa do cabeçalho seleciona a página e Limpar seleção desmarca', async () => {
    const wrapper = await render([task('A-1'), task('A-2')])
    await wrapper.find('input[aria-label="Selecionar todas as tarefas da página"]').setValue(true)
    expect(wrapper.find('[aria-label="Ações em lote"]').text()).toContain('2 selecionadas')
    await wrapper.findAll('button').find((b) => b.text() === 'Limpar seleção')!.trigger('click')
    expect(wrapper.find('[aria-label="Ações em lote"]').exists()).toBe(false)
  })

  it('Assumir envia só as elegíveis, com chave de idempotência, e mostra o resultado por item', async () => {
    const wrapper = await render([task('A-1'), task('A-2', { canClaim: false })], () => ({ items: [{ taskId: 'id-A-1', number: 'A-1', ok: true, message: null }] }))
    await wrapper.find('input[aria-label="Selecionar todas as tarefas da página"]').setValue(true)
    await wrapper.findAll('button').find((b) => b.text().startsWith('Assumir'))!.trigger('click')
    await flushPromises()

    const call = vi.mocked(api).mock.calls.find(([path]) => path === '/tasks/batch')!
    expect(call[1]).toMatchObject({ method: 'POST', body: { action: 'claim', taskIds: ['id-A-1'] } })
    expect((call[1] as any).idempotencyKey).toMatch(/\S+/)
    const dialog = wrapper.find('[role="dialog"]')
    expect(dialog.text()).toContain('Resultado: 1 de 1 assumida')
    expect(dialog.text()).toContain('A-1')
  })

  it('Concluir liga quando todas são aprovação simples e abre o diálogo com a decisão', async () => {
    const simple = (n: string) => task(n, { simpleApproval: true, canCompleteInBatch: true })
    const wrapper = await render([simple('A-1'), simple('A-2')])
    await wrapper.find('input[aria-label="Selecionar todas as tarefas da página"]').setValue(true)
    const concluir = wrapper.findAll('[aria-label="Ações em lote"] button').find((b) => b.text().startsWith('Concluir'))!
    expect(concluir.text()).toBe('Concluir… (2)')
    expect(concluir.attributes('disabled')).toBeUndefined()
    await concluir.trigger('click')
    expect(wrapper.find('[role="dialog"] h2').text()).toBe('Concluir 2 aprovações')
    expect(wrapper.find('button[type=submit]').text()).toBe('Aprovar 2 solicitações')
  })

  it('abas de solicitações abertas e concluídas não têm caixas de seleção', async () => {
    const wrapper = await render([task('A-1')])
    expect(wrapper.findAll('input[type=checkbox]').length).toBe(2)
    await wrapper.findAll('button[role=tab]').find((b) => b.text() === 'Concluídas por mim')!.trigger('click')
    await flushPromises()
    expect(wrapper.findAll('input[type=checkbox]').length).toBe(0)
  })
})
