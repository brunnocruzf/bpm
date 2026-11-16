import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError } from '@/api/http'
import PassTaskDialog from './PassTaskDialog.vue'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const TASK = { id: 't1', name: '11 — Gerar RACF', candidateGroupName: 'GEF' }
const COLLEAGUES = [
  { id: 'u2', name: 'Helena — GEF', area: 'Engenharia', openTasks: 2 },
  { id: 'u3', name: 'Geraldo — GEF', area: null, openTasks: 1 },
  { id: 'u4', name: 'Gilda — GEF', area: null, openTasks: 0 },
]

async function render(colleagues = COLLEAGUES) {
  vi.mocked(api).mockResolvedValueOnce({ data: colleagues } as never)
  const w = mount(PassTaskDialog, {
    props: { task: TASK, visible: false },
    global: { stubs: { Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" class="dlg"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>' } } },
  })
  await w.setProps({ visible: true })
  await flushPromises()
  return w
}
const sendBtn = (w: Awaited<ReturnType<typeof render>>) => w.findAll('button').find((b) => b.text().includes('Passar tarefa'))!
const problem = (status: number, body: Record<string, unknown>) => new ApiError({ title: 'Erro', status, ...body } as never)

describe('passar a tarefa a um colega (M13)', () => {
  beforeEach(() => vi.clearAllMocks())

  it('lista os colegas do grupo em cartões e só libera com colega e justificativa de 10 caracteres', async () => {
    const w = await render()
    expect(api).toHaveBeenCalledWith('/tasks/t1/colleagues')
    expect(w.find('h2').text()).toBe('Passar a tarefa “11 — Gerar RACF” a um colega?')
    expect(w.text()).toContain('Colega do grupo GEF *')
    const opts = w.findAll('.o4-opt')
    expect(opts.map((o) => o.find('b').text())).toEqual(['Helena — GEF', 'Geraldo — GEF', 'Gilda — GEF'])
    expect(opts[0]!.find('small').text()).toBe('GEF · 2 tarefas abertas')
    expect(opts[1]!.find('small').text()).toBe('GEF · 1 tarefa aberta')
    expect(opts[2]!.find('small').text()).toBe('GEF · nenhuma tarefa aberta')
    expect(w.text()).toContain('De 10 a 500 caracteres. Aparece na linha do tempo da solicitação.')
    expect(sendBtn(w).attributes('disabled')).toBeDefined()

    await opts[0]!.find('input').setValue(true)
    expect(w.findAll('.o4-opt')[0]!.classes()).toContain('sel')
    await w.find('textarea').setValue('curto')
    expect(w.text()).toContain('5/500')
    expect(sendBtn(w).attributes('disabled')).toBeDefined()
    await w.find('textarea').setValue('Estou de férias a partir de amanhã.')
    expect(sendBtn(w).attributes('disabled')).toBeUndefined()
  })

  it('envia o colega e a justificativa e avisa o nome de quem recebeu', async () => {
    const w = await render()
    await w.findAll('.o4-opt')[1]!.find('input').setValue(true)
    await w.find('textarea').setValue('  Ela conhece este tipo de RACF.  ')
    vi.mocked(api).mockResolvedValueOnce({} as never)
    await sendBtn(w).trigger('click')
    await flushPromises()

    expect(api).toHaveBeenLastCalledWith('/tasks/t1/pass', { method: 'POST', body: { userId: 'u3', justification: 'Ela conhece este tipo de RACF.' } })
    expect(w.emitted('done')).toEqual([['Geraldo — GEF']])
    expect(w.emitted('update:visible')).toEqual([[false]])
  })

  it('erro de campo fica no campo, sem fechar', async () => {
    const w = await render()
    await w.findAll('.o4-opt')[0]!.find('input').setValue(true)
    await w.find('textarea').setValue('Justificativa suficiente.')
    vi.mocked(api).mockRejectedValueOnce(problem(422, { errors: { userId: ['Helena — GEF está no grupo GEF, mas não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador.'] } }))
    await sendBtn(w).trigger('click')
    await flushPromises()

    expect(w.text()).toContain('Helena — GEF está no grupo GEF, mas não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador.')
    expect(w.emitted('done')).toBeUndefined()
    expect(notify.error).not.toHaveBeenCalled()
  })

  it('409 fecha, mostra a mensagem da API e pede para recarregar a tarefa', async () => {
    const w = await render()
    await w.findAll('.o4-opt')[0]!.find('input').setValue(true)
    await w.find('textarea').setValue('Justificativa suficiente.')
    const err = problem(409, { code: 'task_pass_disabled', detail: 'Esta etapa não permite passar a tarefa a um colega.' })
    vi.mocked(api).mockRejectedValueOnce(err)
    await sendBtn(w).trigger('click')
    await flushPromises()

    expect(notify.error).toHaveBeenCalledWith(err, 'Não foi possível passar a tarefa')
    expect(w.emitted('done')).toEqual([['']])
  })

  it('sem colega disponível explica e não deixa enviar', async () => {
    const w = await render([])
    expect(w.text()).toContain('Não há outra pessoa ativa neste grupo para receber a tarefa.')
    expect(w.find('.o4-opt').exists()).toBe(false)
    expect(sendBtn(w).attributes('disabled')).toBeDefined()
  })
})
