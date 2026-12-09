import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import NewFlowDialog from './NewFlowDialog.vue'
import { api, ApiError } from '@/api/http'

vi.mock('@/composables/notify', () => ({ useNotify: () => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }) }))
const session = reactive({ meta: { categories: ['Qualidade', 'Compras', 'Outros'] } })
vi.mock('@/stores/session', () => ({ useSession: () => session }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const Dialog = { props: ['visible'], template: '<div v-if="visible"><slot /></div>' }
const open = async () => {
  const w = mount(NewFlowDialog, { props: { visible: true }, global: { stubs: { Dialog } } })
  await flushPromises()
  return w
}
beforeEach(() => { vi.mocked(api).mockReset(); session.meta.categories = ['Qualidade', 'Compras', 'Outros'] })
afterEach(() => { document.body.innerHTML = '' })

describe('Novo fluxo e as áreas (N31)', () => {
  it('lista só as áreas atuais e começa numa que existe', async () => {
    const w = await open()
    expect(w.findAll('#nf-cat option').map((o) => o.text())).toEqual(['Qualidade', 'Compras', 'Outros'])
    expect((w.find('#nf-cat').element as HTMLSelectElement).value).toBe('Qualidade')
  })
  it('sem a área Qualidade na lista, começa na primeira área do menu (nunca numa que foi excluída)', async () => {
    session.meta.categories = ['Compras', 'Operações', 'Outros']
    const w = await open()
    expect((w.find('#nf-cat').element as HTMLSelectElement).value).toBe('Compras')
    expect(w.findAll('#nf-cat option').map((o) => o.text())).not.toContain('Qualidade')
  })
  it('a área escolhida some com a janela aberta: volta ao padrão e avisa', async () => {
    const w = await open()
    await w.find('#nf-cat').setValue('Compras')
    session.meta.categories = ['Qualidade', 'Outros']
    await flushPromises()
    expect((w.find('#nf-cat').element as HTMLSelectElement).value).toBe('Qualidade')
    expect(w.find('[role="status"]').text()).toBe('Compras não aparece mais: foi excluída.')
  })
  it('Outros explica que reúne fluxos sem área', async () => {
    const w = await open()
    await w.find('#nf-cat').setValue('Outros')
    expect(w.text()).toContain('Outros reúne fluxos sem área.')
  })
})

describe('Novo fluxo e o ícone', () => {
  const nameInput = (w: Awaited<ReturnType<typeof open>>) => w.find('#nf-name')
  const submit = async (w: Awaited<ReturnType<typeof open>>) => { await w.find('form').trigger('submit'); await flushPromises() }
  const body = () => (vi.mocked(api).mock.calls[0][1] as { body: Record<string, unknown> }).body

  it('o campo Ícone vem logo depois do nome e antes da área, sem ícone e com o painel fechado', async () => {
    const w = await open()
    const labels = w.findAll('.tm-field > label').map((l) => l.text())
    expect(labels.slice(0, 3)).toEqual(['Nome do fluxo *', 'Ícone', 'Área / categoria'])
    expect(w.find('.if-name b').text()).toBe('Padrão')
    expect(w.find('.ip').exists()).toBe(false)
  })
  it('sem escolha, o POST não leva a chave icon', async () => {
    vi.mocked(api).mockResolvedValue({ flow: { key: 'novo' } } as never)
    const w = await open()
    await nameInput(w).setValue('Compra de materiais')
    await submit(w)
    expect(vi.mocked(api).mock.calls[0][0]).toBe('/flows')
    expect('icon' in body()).toBe(false)
  })
  it('com escolha, o POST leva icon', async () => {
    vi.mocked(api).mockResolvedValue({ flow: { key: 'novo' } } as never)
    const w = await open()
    await nameInput(w).setValue('Compra de materiais')
    await w.find('.if-row button').trigger('click')
    await w.find('[role="radio"][aria-label="Caminhão"]').trigger('click')
    expect(w.find('.if-name b').text()).toBe('Caminhão')
    expect(w.find('.ip').exists()).toBe(true)
    await submit(w)
    expect(body().icon).toBe('truck')
  })
  it('"Usar ícone padrão" antes de criar volta a omitir a chave', async () => {
    vi.mocked(api).mockResolvedValue({ flow: { key: 'novo' } } as never)
    const w = await open()
    await nameInput(w).setValue('Compra de materiais')
    await w.find('.if-row button').trigger('click')
    await w.find('[role="radio"][aria-label="Caminhão"]').trigger('click')
    await w.findAll('.ip-foot button')[0].trigger('click')
    await submit(w)
    expect('icon' in body()).toBe(false)
  })
  it('reabrir o diálogo limpa a escolha e fecha o painel', async () => {
    const w = await open()
    await w.find('.if-row button').trigger('click')
    await w.find('[role="radio"][aria-label="Caminhão"]').trigger('click')
    await w.setProps({ visible: false })
    await w.setProps({ visible: true })
    await flushPromises()
    expect(w.find('.if-name b').text()).toBe('Padrão')
    expect(w.find('.ip').exists()).toBe(false)
  })
  it('422 no icon mostra a mensagem abaixo do campo', async () => {
    vi.mocked(api).mockRejectedValue(new ApiError({ title: 'Erro', status: 422, errors: { icon: ['Escolha um ícone da lista.'] } }))
    const w = await open()
    await nameInput(w).setValue('Compra de materiais')
    await submit(w)
    expect(w.find('[data-testid="icon-error"]').text()).toBe('Escolha um ícone da lista.')
  })
})
