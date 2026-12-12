import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import BulkActionDialog from './BulkActionDialog.vue'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ me: { id: 'u1' }, meta: { groups: [{ key: 'RH', name: 'Gestão de processos' }] } }) }))
vi.mock('@/api/http', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/api/http')>(),
  api: vi.fn(),
}))

const task = (number: string) => ({
  id: `id-${number}`, name: '04 — Aprovação do gestor', candidateGroupName: 'Gestor', assignee: null, overdue: false,
  instance: { number, requesterName: 'Rita' },
}) as never
const tasks = [task('BH-1'), task('BH-2')]
const stubs = { Dialog: { props: ['visible', 'header'], template: '<section v-if="visible" role="dialog"><h2>{{ header }}</h2><slot /></section>' } }

async function render(action: 'reassign' | 'complete') {
  const wrapper = mount(BulkActionDialog, { props: { action: null, tasks }, global: { stubs } })
  await wrapper.setProps({ action })
  await flushPromises()
  return wrapper
}
const submit = (w: Awaited<ReturnType<typeof render>>) => w.find('button[type=submit]')

describe('Reatribuir e Concluir em lote', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(api).mockImplementation(async (path: string) => {
      if (path === '/admin/users') return { data: [{ id: 'gis', name: 'Gisele', area: 'Comitê', roles: ['Bpm.TaskWorker'], groups: [], is_active: true }, { id: 'off', name: 'Gisela Inativa', area: null, roles: ['Bpm.TaskWorker'], groups: [], is_active: false }] } as never
      return { items: [{ taskId: 'id-BH-1', number: 'BH-1', ok: true, message: null }, { taskId: 'id-BH-2', number: 'BH-2', ok: false, message: 'Já concluída.' }] } as never
    })
  })

  it('Reatribuir pede destino e motivo; pessoa inativa não aparece; envia a pessoa e o motivo', async () => {
    const wrapper = await render('reassign')
    expect(wrapper.find('h2').text()).toBe('Reatribuir 2 tarefas')
    expect(wrapper.text()).toContain('Cada tarefa é reatribuída e registrada uma a uma.')
    expect(submit(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.find('#bulk-target').setValue('gis')
    const options = wrapper.findAll('[role=option]').map((o) => o.text())
    expect(options).toHaveLength(1)
    expect(options[0]).toContain('Gisele')
    await wrapper.find('[role=option]').trigger('click')
    await wrapper.find('#bulk-reason').setValue('curto')
    expect(submit(wrapper).attributes('disabled')).toBeDefined()
    await wrapper.find('#bulk-reason').setValue('Reorganização da equipe de segunda a sexta')
    await submit(wrapper).trigger('submit')
    await flushPromises()

    const call = vi.mocked(api).mock.calls.find(([path]) => path === '/tasks/batch')!
    expect(call[1]).toMatchObject({ method: 'POST', body: { action: 'reassign', taskIds: ['id-BH-1', 'id-BH-2'], target: { type: 'user', id: 'gis' }, justification: 'Reorganização da equipe de segunda a sexta' } })
    expect(wrapper.emitted('done')![0]![0]).toBe('reassign')
    expect((wrapper.emitted('done')![0]![1] as { ok: boolean }[]).map((r) => r.ok)).toEqual([true, false])
  })

  it('Reatribuir aceita um grupo como destino', async () => {
    const wrapper = await render('reassign')
    await wrapper.find('#bulk-target').setValue('gest')
    await wrapper.find('[role=option]').trigger('click')
    await wrapper.find('#bulk-reason').setValue('Fila passa para o grupo de gestão')
    await submit(wrapper).trigger('submit')
    await flushPromises()
    expect(vi.mocked(api).mock.calls.find(([path]) => path === '/tasks/batch')![1]).toMatchObject({ body: { target: { type: 'group', id: 'RH' } } })
  })

  it('Concluir: o botão diz Aprovar/Reprovar N solicitações e envia a decisão e a observação', async () => {
    const wrapper = await render('complete')
    expect(wrapper.find('h2').text()).toBe('Concluir 2 aprovações')
    expect(submit(wrapper).text()).toBe('Aprovar 2 solicitações')
    await wrapper.findAll('input[type=radio]')[1]!.setValue(true)
    expect(submit(wrapper).text()).toBe('Reprovar 2 solicitações')
    await wrapper.find('#bulk-note').setValue('Sem saldo')
    await submit(wrapper).trigger('submit')
    await flushPromises()

    const call = vi.mocked(api).mock.calls.find(([path]) => path === '/tasks/batch')!
    expect(call[1]).toMatchObject({ body: { action: 'complete', taskIds: ['id-BH-1', 'id-BH-2'], decision: 'reject', note: 'Sem saldo' } })
    expect(wrapper.emitted('done')![0]![2]).toBe('reject')
  })
})
