import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError } from '@/api/http'
import type { ReturnTarget } from '@/api/types'
import ReturnTaskDialog from './ReturnTaskDialog.vue'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const TASK = { id: 't1', instance: { id: 'i1', number: 'IRR-000001/26' } } as never
const target = (over: Partial<ReturnTarget> = {}): ReturnTarget => ({
  stageKey: 'urgencia', stageName: '09 — Avaliação de urgência', completedByName: 'Clara — Comitê', completedAt: '2026-10-13T13:05:00Z',
  reopensTo: { id: 'u5', name: 'Clara — Comitê' }, groupName: 'Comitê', available: true, unavailableReason: null, unavailableText: null, ...over,
})
const INTEGRATION = 'Não disponível: depois dela já houve uma integração com outro sistema, e repeti-la repetiria o efeito.'
const TARGETS = [
  target(),
  target({ stageKey: 'previa', stageName: '05–08 — Análise prévia', completedByName: 'Pedro — PPCPM', reopensTo: null, groupName: 'PPCPM' }),
  target({ stageKey: 'abrir', stageName: '01 — Item reprovado no recebimento', available: false, unavailableReason: 'integration', unavailableText: INTEGRATION }),
]

async function render(targets = TARGETS) {
  vi.mocked(api).mockResolvedValueOnce({ data: targets } as never)
  const w = mount(ReturnTaskDialog, {
    props: { task: TASK, visible: false },
    global: { stubs: { Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" class="dlg"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>' } } },
  })
  await w.setProps({ visible: true })
  await flushPromises()
  return w
}
const sendBtn = (w: Awaited<ReturnType<typeof render>>) => w.findAll('button').find((b) => b.text() === 'Devolver')!
const problem = (status: number, body: Record<string, unknown>) => new ApiError({ title: 'Erro', status, ...body } as never)

describe('devolver à etapa anterior (M09)', () => {
  beforeEach(() => vi.clearAllMocks())

  it('lista as etapas concluídas, a indisponível desabilitada com o motivo da API, e já escolhe a mais recente', async () => {
    const w = await render()
    expect(api).toHaveBeenCalledWith('/tasks/t1/return-targets')
    expect(w.find('h2').text()).toBe('Devolver a solicitação IRR-000001/26?')
    const opts = w.findAll('.o4-opt')
    expect(opts.map((o) => o.find('b').text())).toEqual(['09 — Avaliação de urgência', '05–08 — Análise prévia', '01 — Item reprovado no recebimento'])
    expect(opts[0]!.classes()).toContain('sel')
    expect(opts[0]!.find('small').text()).toMatch(/^Concluída por Clara — Comitê em .+ · reabre para Clara — Comitê$/)
    expect(opts[1]!.find('small').text()).toContain('reabre para o grupo PPCPM')
    expect(opts[2]!.classes()).toContain('off')
    expect(opts[2]!.find('input').attributes('disabled')).toBeDefined()
    expect(opts[2]!.find('small').text()).toBe(INTEGRATION)
    expect(w.find('.o4-note').text()).toBe('Se a conta de Clara — Comitê for desativada ou retirada do grupo Comitê, a tarefa vai para o grupo Comitê.')
  })

  it('põe o foco na etapa já escolhida quando a lista chega', async () => {
    vi.mocked(api).mockResolvedValueOnce({ data: TARGETS } as never)
    const w = mount(ReturnTaskDialog, {
      attachTo: document.body,
      props: { task: TASK, visible: false },
      global: { stubs: { Dialog: { props: ['visible'], template: '<div v-if="visible"><slot /></div>' } } },
    })
    await w.setProps({ visible: true })
    await flushPromises()

    expect(document.activeElement).toBe(w.findAll('.o4-opt input')[0]!.element)
    w.unmount()
  })

  it('só libera com motivo de 10 caracteres e envia a etapa escolhida', async () => {
    const w = await render()
    await w.findAll('.o4-opt')[1]!.find('input').setValue(true)
    expect(w.find('.o4-note').exists()).toBe(false)
    await w.find('textarea').setValue('curto')
    expect(w.text()).toContain('5/500')
    expect(sendBtn(w).attributes('disabled')).toBeDefined()
    await w.find('textarea').setValue(' Faltou a justificativa de urgência. ')
    vi.mocked(api).mockResolvedValueOnce({ task: {}, message: 'ok' } as never)
    await sendBtn(w).trigger('click')
    await flushPromises()

    expect(api).toHaveBeenLastCalledWith('/tasks/t1/return', expect.objectContaining({ method: 'POST', body: { targetStageKey: 'previa', reason: 'Faltou a justificativa de urgência.' } }))
    expect(w.emitted('done')).toEqual([['05–08 — Análise prévia']])
  })

  it('etapa que ficou indisponível: mostra o porquê e atualiza a lista, sem fechar', async () => {
    const w = await render()
    await w.find('textarea').setValue('Faltou a justificativa de urgência.')
    vi.mocked(api)
      .mockRejectedValueOnce(problem(409, { code: 'task_return_unavailable', detail: 'Não disponível: há caminhos paralelos em aberto nesta solicitação.' }))
      .mockResolvedValueOnce({ data: [target({ available: false, unavailableReason: 'parallel_open', unavailableText: 'Não disponível: há caminhos paralelos em aberto nesta solicitação.' })] } as never)
    await sendBtn(w).trigger('click')
    await flushPromises()

    expect(w.find('[role="alert"]').text()).toBe('Não disponível: há caminhos paralelos em aberto nesta solicitação.')
    expect(w.findAll('.o4-opt')[0]!.classes()).toContain('off')
    expect(sendBtn(w).attributes('disabled')).toBeDefined()
    expect(w.emitted('done')).toBeUndefined()
  })

  it('outros 409 fecham, mostram a mensagem da API e pedem para recarregar', async () => {
    const w = await render()
    await w.find('textarea').setValue('Faltou a justificativa de urgência.')
    const err = problem(409, { code: 'task_unavailable', detail: 'Esta tarefa já foi concluída, devolvida ou não está mais disponível.' })
    vi.mocked(api).mockRejectedValueOnce(err)
    await sendBtn(w).trigger('click')
    await flushPromises()

    expect(notify.error).toHaveBeenCalledWith(err, 'Não foi possível devolver')
    expect(w.emitted('done')).toEqual([['']])
  })

  it('sem etapa para onde devolver explica e não deixa enviar', async () => {
    const w = await render([])
    expect(w.text()).toContain('Ainda não há etapa concluída para onde devolver.')
    expect(sendBtn(w).attributes('disabled')).toBeDefined()
  })
})
