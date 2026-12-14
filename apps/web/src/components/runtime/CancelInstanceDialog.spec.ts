import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError } from '@/api/http'
import type { InstanceDetail } from '@/api/types'
import CancelInstanceDialog from './CancelInstanceDialog.vue'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const task = (over = {}) => ({ id: 't1', name: '11 — Gerar RACF', status: 'open', candidateGroupName: 'GEF', assignee: null, ...over })
const instance = (over: Partial<InstanceDetail> = {}) => ({
  id: 'i1', number: 'IRR-000001/26', tasks: [task()], cancel: { allowed: true, blockedReason: null, completedIntegrations: [] }, ...over,
}) as unknown as InstanceDetail
const AX = [{ name: 'Marcar OCDev', stageName: 'AX: diário, marcação OCDev e bloqueio', at: '2026-11-13T09:00:00Z' }]

async function render(inst = instance()) {
  const w = mount(CancelInstanceDialog, {
    props: { instance: inst, visible: false },
    global: { stubs: { Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" class="dlg"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>' } } },
  })
  await w.setProps({ visible: true })
  return w
}
const sendBtn = (w: Awaited<ReturnType<typeof render>>) => w.findAll('button').find((b) => b.text().includes('Cancelar solicitação'))!

describe('cancelar solicitação (N01)', () => {
  beforeEach(() => vi.clearAllMocks())

  it('explica o que acontece e só libera com motivo de 10 caracteres ou mais, com contador', async () => {
    const w = await render()
    expect(w.find('h2').text()).toBe('Cancelar a solicitação IRR-000001/26?')
    expect(w.text()).toContain('A etapa em aberto, "11 — Gerar RACF", será encerrada e o grupo GEF será avisado por e-mail.')
    expect(w.text()).toContain('Não dá para desfazer.')
    expect(sendBtn(w).attributes('disabled')).toBeDefined()
    await w.find('textarea').setValue('curto')
    expect(w.text()).toContain('5/500')
    expect(sendBtn(w).attributes('disabled')).toBeDefined()
    await w.find('textarea').setValue('O item foi devolvido ao fornecedor por outro processo.')
    expect(sendBtn(w).attributes('disabled')).toBeUndefined()
  })

  it('envia o motivo com Idempotency-Key e avisa a tela', async () => {
    vi.mocked(api).mockResolvedValue({ instance: {}, cancellation: { status: 'requested' }, message: 'Cancelamento registrado.' } as never)
    const w = await render()
    await w.find('textarea').setValue('  O item foi devolvido ao fornecedor.  ')
    await sendBtn(w).trigger('click')
    await flushPromises()
    const [path, opts] = vi.mocked(api).mock.calls[0]!
    expect(path).toBe('/process-instances/i1/cancel')
    expect(opts).toMatchObject({ method: 'POST', body: { reason: 'O item foi devolvido ao fornecedor.' } })
    expect((opts as { idempotencyKey?: string }).idempotencyKey).toBeTruthy()
    expect(w.emitted('done')).toHaveLength(1)
    expect(w.emitted('update:visible')!.at(-1)).toEqual([false])
  })

  it('com integração de escrita já feita, exige confirmar que nada é desfeito na API', async () => {
    vi.mocked(api).mockResolvedValue({ instance: {}, cancellation: {}, message: 'ok' } as never)
    const w = await render(instance({ cancel: { allowed: true, blockedReason: null, completedIntegrations: AX } }))
    expect(w.text()).toContain('Esta solicitação já gravou dados na API.')
    expect(w.text()).toContain('A etapa "AX: diário, marcação OCDev e bloqueio" foi executada.')
    await w.find('textarea').setValue('O item foi devolvido ao fornecedor.')
    expect(sendBtn(w).attributes('disabled')).toBeDefined()
    await w.find('input[type="checkbox"]').setValue(true)
    await sendBtn(w).trigger('click')
    await flushPromises()
    expect(vi.mocked(api).mock.calls[0]![1]).toMatchObject({ body: { confirmIntegrations: true } })
  })

  it('se a API descobrir integração que a tela não sabia, mostra o aviso e pede a confirmação', async () => {
    vi.mocked(api).mockRejectedValue(new ApiError({ title: 'Confirmação', status: 409, code: 'integrations_confirmation_required', completedIntegrations: AX }))
    const w = await render()
    await w.find('textarea').setValue('O item foi devolvido ao fornecedor.')
    await sendBtn(w).trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Esta solicitação já gravou dados na API.')
    expect(sendBtn(w).attributes('disabled')).toBeDefined()
    expect(notify.error).not.toHaveBeenCalled()
    expect(w.emitted('done')).toBeUndefined()
  })

  it('sem etapa aberta, avisa só que a solicitação será encerrada', async () => {
    const w = await render(instance({ tasks: [] }))
    expect(w.text()).toContain('A solicitação será encerrada. Anexos e respostas continuam guardados.')
  })
})
